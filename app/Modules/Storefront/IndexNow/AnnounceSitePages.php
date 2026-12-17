<?php

declare(strict_types=1);

namespace App\Modules\Storefront\IndexNow;

use App\Modules\Cms\Routing\PathBuilder;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\EdgeCachePause;
use App\Modules\Storefront\EdgeCache\PurgeSiteEdgeCache;
use App\Modules\Storefront\Support\SitemapRoutes;
use App\Modules\Storefront\Tracking\Leads\SendLeadConversion;
use App\Modules\Tenancy\Actions\RememberModuleState;
use App\Modules\Tenancy\Context\SiteDirectory;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Context\SiteSettings;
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
 * What: every page of its sitemap list until one complete run was taken for where the website stands
 * now — its domain, its default language, its public languages. That is remembered with the website
 * (site_settings, RememberModuleState), so whatever kept an earlier run from happening or from being
 * taken, the next one still sends everything; it is forgotten while the website is closed to search
 * engines, is out of service or goes by a platform address, where its pages leave the results. After that only the pages
 * changed since the last run, with the addresses pages left meanwhile (SitemapRoutes::gone). That
 * moment lives in the cache; without one the last day is sent.
 *
 * How: at most perCall() addresses a call, read in keyset order inside the website's context and sent
 * after that transaction, so no database connection waits on the network. One call per job: when more
 * pages are left, the next job goes on from the cursor, or starts over when the website moved in
 * between. The last one also sends the addresses left, and records the run.
 *
 * One waiting job per website: changes made while it waits go with it, one made while it runs queues
 * the next. What the service answers:
 *  - "later" (429, 5xx, no connection): tried again with growing pauses. It also holds back every other
 *    website's job for a while (PAUSE_KEY): the limit, or the outage, is the same for all of them, and
 *    the workers are shared with what must reach other receivers. A job held back goes back on the queue
 *    as it is, with the tries it has left, a few seconds apart from the others.
 *  - the addresses refused (422): logged once and counted as sent, since the same addresses would be
 *    refused again and keep everything after them from being announced.
 *  - any other refusal (403, the key): logged once. Nothing is recorded, so the next change of the
 *    website sends the same pages again.
 */
final class AnnounceSitePages implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    private const string ENDPOINT = 'https://api.indexnow.org/indexnow';

    /** The setting that holds what the last complete run covered (group SiteSettings::INDEXNOW). */
    private const string COVERED_KEY = 'announced';

    /** The cache key of the moment (Unix time) until which the platform leaves the service alone. */
    private const string PAUSE_KEY = 'indexnow:pause:v1';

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

    /** The longest wait of one website's job the service may ask for (Retry-After). */
    private const int LONGEST_WAIT = 21600;

    /** Seconds every website waits after a "later" that names no time, and the most it waits for one that does. */
    private const int PAUSE = 300;

    private const int LONGEST_PAUSE = 1800;

    /** Seconds over which the jobs held back start again, each website at its own second. */
    private const int SPREAD = 60;

    public int $tries = 5;

    /**
     * Three calls at most (the last pages, then the addresses left) of 10 s and the read, below the 40 s
     * of the queue's supervisor (config/horizon.php).
     */
    public int $timeout = 38;

    /** The longest wait before a job starts, with room for a busy queue. */
    public int $uniqueFor = self::LONGEST_PAUSE + 1200;

    /**
     * @param  array{0: string, 1: int}|null  $after  the (path, id) the previous call ended at
     * @param  int|null  $since  the moment the first call of this run looked from (Unix time); null when every page goes
     * @param  int|null  $startedAt  when the first call of this run read its pages (Unix time)
     * @param  array{host: string, default: string, public: list<string>}|null  $covers  where the website stood at the first call of a run of every page
     * @param  int  $tried  tries made before this job was held back by the platform's pause
     */
    public function __construct(
        public readonly int $siteId,
        public readonly ?array $after = null,
        public readonly ?int $since = null,
        public readonly ?int $startedAt = null,
        public readonly ?array $covers = null,
        public readonly int $tried = 0,
    ) {
        $this->onQueue(SendLeadConversion::QUEUE);
    }

    public function uniqueId(): string
    {
        // a next call is never dropped as a duplicate of a change queued meanwhile
        return $this->after === null ? (string) $this->siteId : $this->siteId.':'.$this->startedAt.':'.$this->after[1];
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

    public function handle(
        Tenancy $tenancy,
        SiteDirectory $sites,
        SiteSeo $seo,
        SiteLocale $locales,
        SiteSettings $settings,
        SitemapRoutes $routes,
        PathBuilder $paths,
        RememberModuleState $state,
        EdgeCachePause $edge,
    ): void {
        if (! IndexNowNotices::on()) {
            return;
        }
        $address = $sites->addressInService($this->siteId);
        if ($address === null) {
            $tenancy->enter($this->siteId, static fn () => self::remember($state, $edge, null));

            return;
        }
        $host = $address['host'];
        $onPlatform = ! $address['own'] || PurgeSiteEdgeCache::inZone([$host]) !== [];

        $run = $tenancy->enter($this->siteId, function () use ($host, $onPlatform, $seo, $locales, $settings, $routes, $paths, $state, $edge): ?array {
            if ($onPlatform || ! $seo->indexable()) {
                self::remember($state, $edge, null);

                return null;
            }
            $wait = self::pausedFor();
            if ($wait > 0) {
                return ['wait' => $wait];
            }

            $public = $locales->public();
            sort($public);
            $stands = ['host' => $host, 'default' => $locales->default(), 'public' => $public];
            $covers = self::covered($settings) === $stands ? null : $stands;
            // the next call of a run goes on only while that run is still the one to make
            $goesOn = $this->after !== null && $this->covers === $covers;
            $after = $goesOn ? $this->after : null;
            $startedAt = ($goesOn ? $this->startedAt : null) ?? now()->getTimestamp();
            $since = $covers !== null ? null
                : ($goesOn ? $this->since : null) ?? Cast::int(Cache::get(self::sentKey($this->siteId)), $startedAt - self::LOOK_BACK);

            $limit = self::perCall();
            $rows = $routes->changed($since, $after, $limit + 1);
            $more = count($rows) > $limit;
            $rows = array_slice($rows, 0, $limit);
            $last = $more ? $rows[$limit - 1] : null;
            if (! $more && $since !== null) {
                $rows = [...$rows, ...$routes->gone($since, $limit)];
            }

            return [
                'wait' => 0,
                'urls' => array_values(array_unique(array_map(static fn (array $row): string => 'https://'.$host.$paths->publicUrl($row['path'], $row['locale']), $rows))),
                'next' => $last === null ? null : [$last['path'], $last['id']],
                'first' => ! $goesOn,
                'since' => $since,
                'startedAt' => $startedAt,
                'covers' => $covers,
            ];
        });

        if ($run === null) {
            return;
        }
        if (! isset($run['urls'])) {
            self::dispatch($this->siteId, $this->after, $this->since, $this->startedAt, $this->covers, $this->tried + $this->attempts() - 1)->delay($run['wait'] + $this->siteId % self::SPREAD);

            return;
        }
        if ($run['urls'] === [] && $run['first']) {
            return;
        }
        foreach (array_chunk($run['urls'], self::perCall()) as $batch) {
            if (! $this->send($host, $batch)) {
                return;
            }
        }

        if ($run['next'] !== null) {
            self::dispatch($this->siteId, $run['next'], $run['since'], $run['startedAt'], $run['covers']);

            return;
        }
        if ($run['covers'] !== null) {
            $tenancy->enter($this->siteId, static fn () => self::remember($state, $edge, $run['covers']));
        }
        Cache::put(self::sentKey($this->siteId), $run['startedAt'] - self::OVERLAP, self::REMEMBER);
    }

    /**
     * What the last complete run covered, null when none was taken. Rebuilt key by key: jsonb keeps no
     * order of keys, and a row of any other shape counts as none.
     *
     * @return array{host: string, default: string, public: list<string>}|null
     */
    private static function covered(SiteSettings $settings): ?array
    {
        $stored = $settings->value(SiteSettings::INDEXNOW, self::COVERED_KEY);

        return $stored === null ? null : [
            'host' => Cast::string($stored['host'] ?? null),
            'default' => Cast::string($stored['default'] ?? null),
            'public' => Cast::strings($stored['public'] ?? null),
        ];
    }

    /**
     * Keeps what a complete run covered; null forgets it. Written inside the edge cache's pause: it shows
     * on no page, so it neither drops the website's cached pages nor queues another announcement.
     *
     * @param  array{host: string, default: string, public: list<string>}|null  $covered
     */
    private static function remember(RememberModuleState $state, EdgeCachePause $edge, ?array $covered): void
    {
        $edge->during(static fn () => $state->handle(SiteSettings::INDEXNOW, self::COVERED_KEY, $covered));
    }

    /** Seconds left of the platform's quiet, 0 when there is none. */
    private static function pausedFor(): int
    {
        return max(0, Cast::int(Cache::get(self::PAUSE_KEY)) - now()->getTimestamp());
    }

    /** Holds every website's announcements back: as long as the service asks for, within LONGEST_PAUSE. */
    private static function pause(?Response $response): void
    {
        $asked = Cast::int($response?->header('Retry-After'));
        $seconds = $asked > 0 ? min(self::LONGEST_PAUSE, $asked) : self::PAUSE;
        if ($seconds > self::pausedFor()) {
            Cache::put(self::PAUSE_KEY, now()->getTimestamp() + $seconds, $seconds);
        }
    }

    /**
     * One call. False when it was not taken: put back on the queue, or given up with a warning. Addresses
     * the service refuses count as taken (see the class comment).
     *
     * @param  list<string>  $urls
     */
    private function send(string $host, array $urls): bool
    {
        $key = IndexNowKey::of($this->siteId);

        try {
            $response = Http::connectTimeout(5)->timeout(10)->withoutRedirecting()->acceptJson()->post(self::ENDPOINT, [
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

            return $response->status() === 422;
        }

        self::pause($response);
        $attempt = $this->tried + $this->attempts();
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
