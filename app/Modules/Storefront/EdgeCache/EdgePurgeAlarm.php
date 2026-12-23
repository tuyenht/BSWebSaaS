<?php

declare(strict_types=1);

namespace App\Modules\Storefront\EdgeCache;

use App\Modules\Tenancy\Context\SiteDirectory;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Says so when something has waited in the purge line for more than ten minutes (purges that do not
 * go through, a queue that runs nothing): an error in the log and a report to the exception
 * reporting, once per half hour, naming up to 100 of the hosts that still show old pages and which
 * of them the edge refused. Run by the scheduled command only, so it never holds up a purge.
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

        try {
            $refused = $this->hosts($this->line->refusedAmong($overdue));
            $hosts = $this->hosts($overdue);
        } catch (Throwable $e) {
            report($e);
            // the names cannot be read now: say it with the members themselves (s:<website id>, h:<host name>)
            $refused = [];
            $hosts = $overdue;
        }

        Log::error('A purge of edge-cached pages has waited more than ten minutes: these sites show old pages.', ['hosts' => $hosts, 'refused' => $refused]);
        $this->line->alarmed();
        report(EdgePurgeRefused::stillWaiting($hosts, $refused));
    }

    /**
     * The hosts of these members inside the platform's zone, at most NAMED of them.
     *
     * @param  list<string>  $members
     * @return list<string>
     */
    private function hosts(array $members): array
    {
        $split = EdgePurgeLine::split($members);
        $hosts = PurgeSiteEdgeCache::inZone(array_values(array_unique(array_merge(
            array_values($split['hosts']),
            ...array_values($this->sites->hostsOfMany(array_values($split['sites']))),
        ))));

        return array_slice($hosts, 0, self::NAMED);
    }
}
