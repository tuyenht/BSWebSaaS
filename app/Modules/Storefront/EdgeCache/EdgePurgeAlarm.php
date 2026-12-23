<?php

declare(strict_types=1);

namespace App\Modules\Storefront\EdgeCache;

use App\Modules\Tenancy\Context\SiteDirectory;
use Illuminate\Support\Facades\Log;

/**
 * Says so when something has waited in the purge line for more than ten minutes (refused purges, a
 * queue that runs nothing): an error in the log and a report to the exception reporting, at most
 * once per half hour, naming up to 100 of the hosts that still show old pages.
 */
final readonly class EdgePurgeAlarm
{
    private const int NAMED = 100;

    public function __construct(private EdgePurgeLine $line, private SiteDirectory $sites) {}

    public function check(): void
    {
        $overdue = $this->line->overdue(self::NAMED);
        if ($overdue === []) {
            return;
        }

        $members = EdgePurgeLine::split($overdue);
        $hosts = PurgeSiteEdgeCache::inZone(array_values(array_unique(array_merge(
            array_values($members['hosts']),
            ...array_values($this->sites->hostsOfMany(array_values($members['sites']))),
        ))));
        $hosts = array_slice($hosts, 0, self::NAMED);

        Log::error('A purge of edge-cached pages has waited more than ten minutes: these sites show old pages.', ['hosts' => $hosts]);
        report(EdgePurgeRefused::stillWaiting($hosts));
    }
}
