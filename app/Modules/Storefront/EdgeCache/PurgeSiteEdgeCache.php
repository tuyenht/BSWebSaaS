<?php

declare(strict_types=1);

namespace App\Modules\Storefront\EdgeCache;

use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\TurnstileHosts;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Puts one website, and the hosts it no longer has (`$alsoHosts`), in the purge line
 * (EdgePurgeLine). A change goes to the line directly; this job runs for those queued before the
 * line existed, and when Valkey refused the direct way. One waiting job per site and set of names.
 *
 * Only names inside the edge's one zone are ever purged (purgeable()): a purge call speaks for one
 * Cloudflare zone and cannot name a host of another. A customer's own domain, and a platform domain
 * that is not that zone, is not purged; its pages are kept only
 * `storefront.edge_cache.unpurged_s_maxage` (EdgeCacheHeaders) and age out (Cloudflare for SaaS
 * would cover it later).
 */
final class PurgeSiteEdgeCache implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $uniqueFor = 600;

    public int $tries = 5;

    /** Seconds before another try when Valkey refuses. */
    public int $backoff = 60;

    /** @param list<string> $alsoHosts hosts the site no longer has, purged with its own */
    public function __construct(public readonly int $siteId, public readonly array $alsoHosts = []) {}

    public function uniqueId(): string
    {
        if ($this->alsoHosts === []) {
            return (string) $this->siteId;
        }

        $names = array_values(array_unique(array_map(static fn (string $host): string => strtolower(rtrim($host, '.')), $this->alsoHosts)));
        sort($names);

        return $this->siteId.':'.hash('xxh128', implode("\n", $names));
    }

    public function handle(EdgePurgeLine $line): void
    {
        $line->add($this->siteId, $this->alsoHosts);
        PurgeEdgeLine::dispatch();
    }

    /**
     * The hosts a purge can name: those in the edge's zone, which is `storefront.edge_cache.zone` or,
     * when that is not set, the platform's first base domain. The one place that decides it, for every
     * purge and for how long the edge may keep a page (EdgeCacheHeaders).
     *
     * @param  list<string>  $hosts
     * @return list<string>
     */
    public static function purgeable(array $hosts): array
    {
        $zone = Cast::string(config('storefront.edge_cache.zone')) ?: (TurnstileHosts::bases()[0] ?? '');

        return array_values(array_filter($hosts, static fn (string $host): bool => TurnstileHosts::within($host, $zone)));
    }

    /**
     * The hosts that are a platform base domain or one of its subdomains, whichever of them it is
     * (TurnstileHosts). Not what a purge can name: that is purgeable().
     *
     * @param  list<string>  $hosts
     * @return list<string>
     */
    public static function inZone(array $hosts): array
    {
        return array_values(array_filter($hosts, static fn (string $host): bool => TurnstileHosts::covers($host)));
    }
}
