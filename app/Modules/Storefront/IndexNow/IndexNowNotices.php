<?php

declare(strict_types=1);

namespace App\Modules\Storefront\IndexNow;

use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\EdgeCachePause;
use App\Modules\Storefront\EdgeCache\PurgeSiteEdgeCache;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\ResolvedHost;
use App\Modules\Tenancy\Events\DomainNeedsAttention;
use App\Modules\Tenancy\Events\PublicSiteChanged;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Queues the announcement of a website's public pages to search engines (AnnounceSitePages) when they
 * change. It learns of a change where the edge cache does — the query listener for a write inside the
 * website's context, Tenancy's events for one made outside it — but whatever the edge cache driver is.
 *
 *  - A change queues one job per website, WAIT seconds later: everything saved meanwhile goes with it.
 *  - Which pages go — the changed ones or the whole website — is the job's to know: it remembers where
 *    the website stood when it was last announced, so a new primary domain, opening to search engines
 *    or another public language only has to queue it like any change.
 *  - It asks the database nothing. The one thing known for free is the host the request came in on: a
 *    website that still goes by its platform subdomain queues nothing. Everything else about who may
 *    be announced is checked by the job.
 *  - A cache or queue that is down is reported, never thrown at the person who saved.
 *
 * Per request or job (scoped): what this operation has marked.
 */
final class IndexNowNotices
{
    /** Seconds a change waits, so an import or a series of saves goes as one announcement. */
    public const int WAIT = 600;

    /** @var array<int, true> */
    private array $marked = [];

    public function __construct(
        private readonly CurrentSite $current,
        private readonly EdgeCachePause $pause,
    ) {}

    public static function on(): bool
    {
        return Cast::bool(config('services.indexnow.enabled'));
    }

    /** A public table was written: announce the current site's changes once this transaction commits. */
    public function written(): void
    {
        if (! self::on() || $this->pause->active() || ! $this->current->hasId()) {
            return;
        }
        $siteId = $this->current->id();
        if (isset($this->marked[$siteId]) || self::onPlatformSubdomain($siteId)) {
            return;
        }
        $this->marked[$siteId] = true;

        DB::afterCommit(function () use ($siteId): void {
            unset($this->marked[$siteId]);
            self::queue($siteId);
        });
    }

    /** A transaction (or savepoint) rolled back: its after-commit work is gone, so mark again. */
    public function rolledBack(): void
    {
        $this->marked = [];
    }

    /** Where the website answers, its plan or its status changed, or its owner asked for a refresh. */
    public function site(PublicSiteChanged $event): void
    {
        if (self::on()) {
            self::queue($event->siteId);
        }
    }

    /** A domain that had stopped pointing here is back: what changed meanwhile was not announced. */
    public function domain(DomainNeedsAttention $event): void
    {
        if (self::on() && $event->variant === 'recovered') {
            self::queue($event->siteId);
        }
    }

    private static function queue(int $siteId): void
    {
        try {
            AnnounceSitePages::dispatch($siteId)->delay(self::WAIT);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Whether this request came in for the website and found it on a platform subdomain. */
    private static function onPlatformSubdomain(int $siteId): bool
    {
        $host = request()->attributes->get(ResolvedHost::class);

        return $host instanceof ResolvedHost && $host->siteId === $siteId && PurgeSiteEdgeCache::inZone([$host->primaryHost]) !== [];
    }
}
