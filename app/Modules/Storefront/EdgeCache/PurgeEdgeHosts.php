<?php

declare(strict_types=1);

namespace App\Modules\Storefront\EdgeCache;

use App\Modules\Shared\Contracts\EdgeCache;
use App\Modules\Shared\Support\EdgePurgeAnswer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Drops every edge-cached page of a batch of host names, whatever sites they belong to: one
 * Cloudflare call for up to 100 names (EdgeHostBatches fills them). Queued by `storefront:purge-edge`
 * and by a change to a plan's grants. Only names inside the edge's zone go.
 *
 * When the edge could not take the call (Cloudflare limits host purges per minute), the home page of
 * each host goes by URL at once, the edit a site owner looks at first, and the call is tried again
 * later, a minute more each time. After the last try, or when the job itself fails, its hosts go to
 * the purge line (EdgePurgeLine), which purges them once calls go through and raises the alarm
 * meanwhile: nothing is given up. A call the edge refused for what it names goes there at once, and
 * the line finds the refused name and purges the others; while the edge refuses every call, it is
 * tried again like one it could not take.
 *
 * It shares the pace of the purge line (EdgePurgePace) and leaves some of it unused, so a sweep over
 * every website does not hold back the purges of the sites' own edits. Without a token it queues
 * itself again for later instead of using up a try. After ten minutes of that it asks for any token
 * there is, in the one turn a minute it shares with what waits too long in the line, and after an hour
 * it says so (log and report, once an hour for all such jobs together) and goes on asking.
 */
final class PurgeEdgeHosts implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 5;

    /** Seconds added to the wait before each new try. */
    private const int RETRY_STEP = 60;

    /** Seconds it leaves tokens for the purge line, and seconds until it says that it still waits, and between two such reports. */
    private const int PATIENT = 600;

    private const int OVERDUE = 3600;

    /** The most seconds added to a wait, so jobs waiting together do not all wake for one token. */
    private const int SPREAD = 30;

    // The two below have defaults, so jobs queued before they existed still load.

    /** Tries made before this job was queued again to wait for the pace. */
    public int $earlierTries = 0;

    /** When it first found no token (Unix time). */
    public ?int $waitingSince = null;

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
            dispatch($again->delay((int) ceil($wait / 1000) + random_int(0, self::SPREAD)));

            if ($waited >= self::OVERDUE && Cache::add('edge-purge:sweep-overdue', true, self::OVERDUE)) {
                Log::error('A sweep of edge-cached pages has waited more than an hour for its turn: these sites, and those of its other calls still waiting, show old pages until it goes out.', ['hosts' => $hosts]);
                report(EdgePurgeRefused::noTurn($hosts));
            }

            return;
        }

        match ($edge->purgeHosts($hosts)) {
            EdgePurgeAnswer::Done => $line->accepted(),
            EdgePurgeAnswer::NotNow => $this->retryLater($edge, $line, $hosts),
            EdgePurgeAnswer::Refused => $line->refused([], count($hosts))['every'] ? $this->retryLater($edge, $line, $hosts) : $this->handOver($line, $hosts, true),
        };
    }

    /** The job ended on a fault, or with its worker: the line takes its hosts too. */
    public function failed(?Throwable $e): void
    {
        $hosts = PurgeSiteEdgeCache::purgeable($this->hosts);
        if ($hosts !== []) {
            $this->handOver(app(EdgePurgeLine::class), $hosts, false);
        }
    }

    /** @param list<string> $hosts */
    private function retryLater(EdgeCache $edge, EdgePurgeLine $line, array $hosts): void
    {
        $edge->purgeUrls(array_map(static fn (string $host): string => 'https://'.$host.'/', $hosts));

        $attempt = $this->earlierTries + $this->attempts();
        if ($attempt < $this->tries) {
            // a little spread, so batches that failed together do not all come back in the same second
            $this->release(self::RETRY_STEP * $attempt + random_int(0, intdiv(self::RETRY_STEP, 2)));

            return;
        }

        $this->handOver($line, $hosts, false);
    }

    /** @param list<string> $hosts */
    private function handOver(EdgePurgeLine $line, array $hosts, bool $refused): void
    {
        $line->addHosts($hosts, $refused);
        PurgeEdgeLine::dispatch();
    }
}
