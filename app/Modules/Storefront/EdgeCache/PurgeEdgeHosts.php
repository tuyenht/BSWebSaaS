<?php

declare(strict_types=1);

namespace App\Modules\Storefront\EdgeCache;

use App\Modules\Shared\Contracts\EdgeCache;
use App\Modules\Shared\Support\EdgePurgeAnswer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/**
 * Drops every edge-cached page of a batch of host names, whatever sites they belong to: one
 * Cloudflare call for up to 100 names (EdgeHostBatches fills them). Queued by `storefront:purge-edge`
 * and by a change to a plan's grants. Only names inside the edge's zone go. A call the edge could
 * not take is pursued as RetriesHostPurge says; one it refused for what it names goes to the purge
 * line, which finds the refused name and purges the others. While the edge refuses every call
 * (EdgePurgeLine), a refused one is pursued like one it could not take.
 *
 * It shares the pace of the purge line (EdgePurgePace) and leaves some of it unused, so a sweep over
 * every website does not hold back the purges of the sites' own edits. Without a token it queues
 * itself again for later instead of using up a try. After ten minutes of that it asks for any token
 * there is, in the one turn a minute it shares with what waits too long in the line, and after an hour
 * it says so once (log and report) and goes on asking.
 */
final class PurgeEdgeHosts implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use RetriesHostPurge;

    /** Seconds it leaves tokens for the purge line, and seconds until it says that it still waits. */
    private const int PATIENT = 600;

    private const int OVERDUE = 3600;

    /** The most seconds added to a wait, so jobs waiting together do not all wake for one token. */
    private const int SPREAD = 30;

    // The three below have defaults, so jobs queued before they existed still load.

    /** Tries made before this job was queued again to wait for the pace. */
    public int $earlierTries = 0;

    /** When it first found no token (Unix time). */
    public ?int $waitingSince = null;

    /** It has said that it waits too long. */
    public bool $saidSo = false;

    /** @param list<string> $hosts */
    public function __construct(public readonly array $hosts) {}

    public function handle(EdgeCache $edge, EdgePurgePace $pace, EdgePurgeLine $line): void
    {
        $hosts = PurgeSiteEdgeCache::purgeable($this->hosts);
        if ($hosts === []) {
            return;
        }

        $now = (int) now()->getTimestamp();
        $waited = $now - ($this->waitingSince ?? $now);
        $late = $waited >= self::PATIENT && $line->takeTurn();
        $wait = $pace->take($late ? 0 : EdgePurgePace::LEAVE);
        if ($late && $wait > 0) {
            $line->giveTurnBack();
        }
        // a synchronous queue cannot hold a job back, so there the call goes now
        if ($wait > 0 && $this->job?->getConnectionName() !== 'sync') {
            $again = new self($this->hosts);
            $again->earlierTries = $this->earlierTries + $this->attempts() - 1;
            $again->waitingSince = $this->waitingSince ?? $now;
            $again->saidSo = $this->saidSo || $waited >= self::OVERDUE;
            dispatch($again->delay((int) ceil($wait / 1000) + random_int(0, self::SPREAD)));

            if ($again->saidSo && ! $this->saidSo) {
                Log::error('A sweep of edge-cached pages has waited more than an hour for its turn: these sites show old pages until it goes out.', ['hosts' => $hosts]);
                report(EdgePurgeRefused::noTurn($hosts));
            }

            return;
        }

        match ($edge->purgeHosts($hosts)) {
            EdgePurgeAnswer::Done => $line->accepted(),
            EdgePurgeAnswer::NotNow => $this->retryLater($edge, $hosts),
            EdgePurgeAnswer::Refused => $line->refused([], count($hosts))['every'] ? $this->retryLater($edge, $hosts) : $this->handOver($line, $hosts),
        };
    }

    /** @param list<string> $hosts */
    private function handOver(EdgePurgeLine $line, array $hosts): void
    {
        $line->addRefused($hosts);
        PurgeEdgeLine::dispatch();
    }
}
