<?php

declare(strict_types=1);

namespace App\Modules\Storefront\IndexNow;

use App\Modules\Cms\Routing\PathBuilder;
use App\Modules\Shared\Support\Cast;
use App\Modules\Storefront\EdgeCache\PurgeSiteEdgeCache;
use App\Modules\Storefront\Support\SitemapRoutes;
use App\Modules\Tenancy\Context\SiteDirectory;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Theme\Theming\SiteSeo;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Tells Bing, Yandex and the other IndexNow search engines which pages of one website to read again.
 * One call to api.indexnow.org reaches all of them.
 *
 * Who: a running website whose primary is its own domain (not a platform domain or a subdomain of
 * one) with HTTPS on, open to search engines. Checked here at every run, since the job may wait; any
 * other website sends nothing.
 *
 * What: every page of its sitemap list (`$all`, after its domain became the primary), or the pages
 * changed since the last successful send, with the addresses pages left meanwhile (SitemapRoutes::gone).
 * That moment lives in the cache; without one the last day is sent, never the whole website.
 *
 * How: at most perCall() addresses a call, read in keyset order inside the website's context and sent
 * after that transaction, so no database connection waits on the network. One call per job: when more
 * pages are left, the next job goes on from the cursor. The last one also sends the addresses left,
 * and records the moment once every call was taken.
 *
 * One waiting job per website: changes made while it waits go with it, one made while it runs queues
 * the next. An answer that says "later" (429, 5xx, no connection) is tried again with growing pauses; a
 * refusal (403 the key, 422 the addresses, any other 4xx) is logged once and not repeated.
 */
final class AnnounceSitePages implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    private const string ENDPOINT = 'https://api.indexnow.org/indexnow';

    /** The most addresses the protocol takes in one call. */
    private const int MAX_PER_CALL = 10000;

    /** Seconds looked back when no successful send is known. */
    private const int LOOK_BACK = 86400;

    /**
     * Seconds the recorded moment stays behind the run: a save still inside its transaction while the
     * pages were read carries an earlier time (a request ends within 30 s, a queued job within 60 s).
     */
    private const int OVERLAP = 120;

    /** Seconds the moment is kept: a website quiet for longer starts again from LOOK_BACK. */
    private const int REMEMBER = 30 * 86400;

    /** Seconds to wait before each try after the first. */
    private const array BACKOFF = [300, 900, 3600, 10800];

    /** The longest wait the service may ask for (Retry-After). */
    private const int LONGEST_WAIT = 21600;

    public int $tries = 5;

    /** Three calls at most (the last pages, then the addresses left) and the read, below the worker's 60 s. */
    public int $timeout = 55;

    /** The wait before a job starts, with room for a busy queue. */
    public int $uniqueFor = IndexNowNotices::WAIT + 1200;

    /**
     * @param  bool  $all  every page, not only the changed ones
     * @param  array{0: string, 1: int}|null  $after  the (path, id) the previous call ended at
     * @param  int|null  $since  the moment the first call of this run looked from (Unix time)
     * @param  int|null  $startedAt  when the first call of this run read its pages (Unix time)
     */
    public function __construct(
        public readonly int $siteId,
        public readonly bool $all = false,
        public readonly ?array $after = null,
        public readonly ?int $since = null,
        public readonly ?int $startedAt = null,
    ) {}

    public function uniqueId(): string
    {
        $id = $this->siteId.($this->all ? ':all' : ':changed');

        // a next call is never dropped as a duplicate of a change queued meanwhile
        return $this->after === null ? $id : $id.':'.$this->startedAt.':'.$this->after[1];
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return self::BACKOFF;
    }

    /** The cache key of the moment (Unix time) up to which a website's changes were announced. */
    public static function sentKey(int $siteId): string
    {
        return 'indexnow:sent:v1:'.$siteId;
    }

    /**
     * Addresses per call: config, clamped to what the protocol allows.
     *
     * @return int<1, 10000>
     */
    public static function perCall(): int
    {
        return min(self::MAX_PER_CALL, max(1, Cast::int(config('services.indexnow.urls_per_call'), self::MAX_PER_CALL)));
    }

    public function handle(Tenancy $tenancy, SiteDirectory $sites, SiteSeo $seo, SitemapRoutes $routes, PathBuilder $paths): void
    {
        $host = IndexNowNotices::on() ? $sites->ownDomainInService($this->siteId) : null;
        if ($host === null || PurgeSiteEdgeCache::inZone([$host]) !== []) {
            return;
        }

        $startedAt = $this->startedAt ?? now()->getTimestamp();
        $since = $this->all ? null : $this->since ?? Cast::int(Cache::get(self::sentKey($this->siteId)), $startedAt - self::LOOK_BACK);

        [$urls, $next] = $tenancy->enter($this->siteId, function () use ($host, $since, $seo, $routes, $paths): array {
            if (! $seo->indexable()) {
                return [[], null];
            }
            $limit = self::perCall();
            $rows = $routes->changed($since, $this->after, $limit + 1);
            $more = count($rows) > $limit;
            $rows = array_slice($rows, 0, $limit);
            $last = $more ? $rows[$limit - 1] : null;
            if (! $more && $since !== null) {
                $rows = [...$rows, ...$routes->gone($since, $limit)];
            }

            return [
                array_values(array_unique(array_map(static fn (array $row): string => 'https://'.$host.$paths->publicUrl($row['path'], $row['locale']), $rows))),
                $last === null ? null : [$last['path'], $last['id']],
            ];
        });

        if ($urls === []) {
            return;
        }
        foreach (array_chunk($urls, self::perCall()) as $batch) {
            if (! $this->send($host, $batch)) {
                return;
            }
        }

        if ($next !== null) {
            self::dispatch($this->siteId, $this->all, $next, $since, $startedAt);

            return;
        }
        Cache::put(self::sentKey($this->siteId), $startedAt - self::OVERLAP, self::REMEMBER);
    }

    /**
     * One call. False when it was not taken: put back on the queue, or given up with a warning.
     *
     * @param  list<string>  $urls
     */
    private function send(string $host, array $urls): bool
    {
        $key = IndexNowKey::of($this->siteId);

        try {
            $response = Http::connectTimeout(5)->timeout(15)->withoutRedirecting()->acceptJson()->post(self::ENDPOINT, [
                'host' => $host,
                'key' => $key,
                'keyLocation' => 'https://'.$host.'/'.$key.'.txt',
                'urlList' => $urls,
            ]);
        } catch (ConnectionException) {
            $response = null;
        }

        if ($response?->successful() === true) {
            return true;
        }

        $context = ['site_id' => $this->siteId, 'host' => $host, 'status' => $response?->status(), 'urls' => count($urls)];
        if ($response !== null && $response->status() !== 429 && ! $response->serverError()) {
            Log::warning('IndexNow refused a website\'s pages.', $context);

            return false;
        }

        $attempt = $this->attempts();
        if ($attempt < $this->tries) {
            $this->release($this->wait($attempt, $response));
        } else {
            Log::warning('IndexNow took none of a website\'s pages after every try.', $context);
        }

        return false;
    }

    /** Seconds before the next try: the planned pause, or the longer one the service asks for. */
    private function wait(int $attempt, ?Response $response): int
    {
        $asked = min(self::LONGEST_WAIT, Cast::int($response?->header('Retry-After')));

        return max(self::BACKOFF[min($attempt, count(self::BACKOFF)) - 1], $asked);
    }
}
