<?php

declare(strict_types=1);

namespace App\Modules\Storefront\EdgeCache;

use App\Modules\Shared\Contracts\EdgeCache;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Drops every edge-cached page of a batch of host names, whatever sites they belong to: one
 * Cloudflare call for up to 100 names (EdgeHostBatches fills them). Queued by `storefront:purge-edge`
 * and by a change to a plan's grants. Only names inside the platform's zone go; a refusal is pursued
 * as RetriesHostPurge says.
 *
 * It shares the pace of the purge line (EdgePurgePace) and leaves some of it unused, so a sweep over
 * every website never holds back the purges of the sites' own edits. Without a token it queues
 * itself again for later instead of using up a try.
 */
final class PurgeEdgeHosts implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use RetriesHostPurge;

    /** Tokens a sweep leaves for the purge line. */
    private const int LEAVE = 5;

    /** Tries made before this job was queued again to wait for the pace (a default, so jobs queued earlier still load). */
    public int $earlierTries = 0;

    /** @param list<string> $hosts */
    public function __construct(public readonly array $hosts) {}

    public function handle(EdgeCache $edge, EdgePurgePace $pace): void
    {
        $hosts = PurgeSiteEdgeCache::inZone($this->hosts);
        if ($hosts === []) {
            return;
        }

        $wait = $pace->take(1, self::LEAVE);
        // a synchronous queue cannot hold a job back, so there the call goes now
        if ($wait > 0 && $this->job?->getConnectionName() !== 'sync') {
            $again = new self($this->hosts);
            $again->earlierTries = $this->earlierTries + $this->attempts() - 1;
            dispatch($again->delay((int) ceil($wait / 1000)));

            return;
        }

        $this->purgeOrRetry($edge, $hosts);
    }
}
