<?php

declare(strict_types=1);

namespace App\Modules\Shared\Support;

use Closure;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One flush run of a SiteTallyBuffer. Only the websites marked dirty are visited, a batch at a
 * time, and at most as many as were marked when the run began (a website counted meanwhile waits
 * for the next run). Each website's buffer is renamed away in one step, claimed, and handed to the
 * tally's own write; the claimed key is deleted only after the write returned.
 *
 * Each run first sweeps what an earlier run left behind (SiteTallyBuffer explains the keys): a
 * website whose counts wait in a live hash or a taken key is marked dirty again, so they drain;
 * counts that were being written when that run stopped are dropped, because their write may have
 * committed. A run that finds its taken counts claimed by another run counts the site as failed and
 * writes nothing: they are written once, by the run that claimed them.
 *
 * A website whose rows cannot be written gets its taken counts back in its working key and is
 * marked dirty again after the run, so the next run tries again and nothing is lost, unless Valkey fails
 * as it hands over or takes back the counts; one failing website never stops the others. A failed write
 * is read as not committed; a connection lost during the commit is the exception: the rows may be there
 * all the same, and its counts are then written twice. A website that no longer exists has its counts
 * dropped, once. A tally changes nothing a visitor sees: the write runs inside EdgeCachePause.
 */
final class SiteTallyFlush
{
    /** SQLSTATE of a foreign key violation: the website's row is gone. */
    private const string FOREIGN_KEY_VIOLATION = '23503';

    public function __construct(private readonly EdgeCachePause $pause) {}

    /**
     * @param  Command  $console  where the lines about one website or the buffer itself go
     * @param  string  $label  the tally's name at the start of its log lines
     * @param  Closure(int, array<string, int>): int  $write  adds one website's counts (field →
     *                                                        count) to its rows, in its own tenant
     *                                                        context; returns the rows written
     * @return array{rows: int, sites: int, failed: int, gone: int}
     */
    public function run(SiteTallyBuffer $buffer, int $batch, Command $console, string $label, Closure $write): array
    {
        $rows = 0;
        $sites = 0;
        $failed = 0;
        $gone = 0;
        /** @var array<int, true> $again websites to mark dirty once this run is over */
        $again = [];

        try {
            $this->sweep($buffer, $label);

            $budget = $buffer->dirtyCount();
            while ($budget > 0) {
                $popped = $buffer->popDirty(min($batch, $budget));
                if ($popped === []) {
                    break;
                }
                $budget -= count($popped);

                foreach ($popped as $siteId) {
                    $claimed = false;
                    try {
                        $taken = $buffer->take($siteId);
                        if ($taken['more']) {
                            $again[$siteId] = true;
                        }
                        if ($taken['counts'] === []) {
                            continue;
                        }

                        $buffer->claim($siteId);
                        $claimed = true;
                        $rows += $this->pause->during(fn (): int => $write($siteId, $taken['counts']));
                        $sites++;
                    } catch (Throwable $e) {
                        if ($claimed && $e instanceof QueryException && $e->getCode() === self::FOREIGN_KEY_VIOLATION) {
                            // The website's row is gone: its counts have nowhere to go, ever. Dropped below, logged once.
                            Log::warning("{$label}: dropped the counts of a website that no longer exists", ['site_id' => $siteId]);
                            $gone++;
                        } else {
                            // Read as not committed (the write rolled back, or never started): the counts go
                            // back to the working key, and the next run takes them first. A connection lost
                            // during the commit is the exception: those counts may be written twice.
                            report($e);
                            $console->error("Site {$siteId}: {$e->getMessage()}");
                            $failed++;
                            $again[$siteId] = true;
                            if ($claimed) {
                                $this->release($buffer, $siteId);
                            }

                            continue;
                        }
                    }

                    $this->finish($buffer, $siteId, $console);
                }
            }
        } catch (Throwable $e) {
            report($e);
            $console->error("The buffer could not be read: {$e->getMessage()}");
            $failed++;
        }

        if ($again !== []) {
            try {
                $buffer->markDirty(...array_keys($again));
            } catch (Throwable $e) {
                report($e);
                $failed++;
            }
        }

        return ['rows' => $rows, 'sites' => $sites, 'failed' => $failed, 'gone' => $gone];
    }

    /**
     * What an earlier run left: counts in a live hash or a working key drain again (marked dirty: a
     * run killed mid-batch had already taken its websites off the dirty set); counts whose write may
     * have committed are dropped, never written twice.
     */
    private function sweep(SiteTallyBuffer $buffer, string $label): void
    {
        $left = $buffer->leftovers();
        $waiting = array_values(array_unique([...$left['live'], ...$left['taken']]));
        if ($waiting !== []) {
            $buffer->markDirty(...$waiting);
        }

        if ($left['applying'] !== []) {
            $buffer->dropClaims($left['applying']);
            Log::warning("{$label}: dropped counts whose write may already have committed", ['sites' => count($left['applying'])]);
        }
    }

    /** Put a failed write's counts back in the working key for the next run. */
    private function release(SiteTallyBuffer $buffer, int $siteId): void
    {
        try {
            $buffer->release($siteId);
        } catch (Throwable $e) {
            // The counts stay in the applying key, which the next run drops: lost, never counted twice.
            report($e);
        }
    }

    /**
     * The claimed counts are written (or dropped): delete them. If Valkey fails here the write has
     * already committed, so the website is NOT marked dirty again: the applying key left behind is
     * dropped by the next run's sweep, never written a second time.
     */
    private function finish(SiteTallyBuffer $buffer, int $siteId, Command $console): void
    {
        try {
            $buffer->done($siteId);
        } catch (Throwable $e) {
            report($e);
            $console->warn("Site {$siteId}: the written counts could not be cleared; the next run drops them.");
        }
    }
}
