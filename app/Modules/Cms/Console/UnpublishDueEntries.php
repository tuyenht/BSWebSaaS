<?php

declare(strict_types=1);

namespace App\Modules\Cms\Console;

use App\Modules\Cms\Actions\UnpublishExpiredEntry;
use App\Modules\Cms\Models\Entry;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\ConcurrencyError;
use App\Modules\Tenancy\Context\DueSites;
use App\Modules\Tenancy\Context\SitesFailed;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Takes off the website the live posts and pages whose end time («Gỡ khỏi website lúc», expires_at)
 * has come, through UnpublishExpiredEntry. The counterpart of entries:publish-due, in the same shape:
 * only the websites that have one (DueSites), per site through Tenancy::eachSite (RLS and the model scope pick each site's own rows), every minute, so
 * an item leaves within a minute of its time (its detail page already answers 404 from that moment,
 * RouteResolver). The due rows are found by a partial index on (site_id, expires_at).
 *
 * The due rows are taken in keyset batches, each in its own short transaction. One entry that fails is
 * reported and stays due for the next run; a lock conflict, or a lock not free within LOCK_TIMEOUT, is no
 * fault of that entry, so it rolls back the batch and the site's rest is swept again the next minute, which the
 * output and the log say with the site's id; a lock that was only not free in time is not reported as a fault. Any other fault outside one entry's
 * work does the same, but is reported with the site's id and ends the run with a failure code, after the
 * sites that follow.
 */
final class UnpublishDueEntries extends Command
{
    /**
     * How long a batch waits for a lock before the run puts the website off. A long change of one website may hold
     * one for minutes; what is due on the websites after it comes down on time all the same.
     */
    private const string LOCK_TIMEOUT = '3s';

    #[\Override]
    protected $signature = 'entries:unpublish-due {--batch=200 : Due rows per batch}';

    #[\Override]
    protected $description = 'Take off the website the posts and pages whose end time has come';

    public function handle(Tenancy $tenancy, DueSites $dueSites, UnpublishExpiredEntry $unpublisher): int
    {
        // due rows per batch: each batch is its own short tenant transaction, so its row locks are brief
        $size = max(1, Cast::int($this->option('batch'), 200));
        $counts = [UnpublishExpiredEntry::UNPUBLISHED => 0, UnpublishExpiredEntry::FORCED => 0, UnpublishExpiredEntry::HELD => 0, 'failed' => 0];
        $deferred = 0;
        $failure = null;

        /** @var array<int, int> $after site id => the last due row its batches have read */
        $after = [];

        $sweep = function (int $siteId) use ($unpublisher, $size, &$after): array {
            return $this->sweepBatch($unpublisher, $after[$siteId] ?? 0, $size);
        };

        // a lock conflict is momentary: told, and the site stays due for the next run
        $putOff = function (Throwable $e, int $siteId) use (&$deferred): bool {
            if (! self::isMomentary($e)) {
                return false;
            }

            // a lock that was only not free in time is ordinary work of a colleague, not a fault
            if (! ConcurrencyError::lockNotFree($e)) {
                report($e);
            }
            // which website waits is told every time; the schedule keeps no output, so the log has it too
            $this->line("Website {$siteId} is left for the next run after a lock conflict.");
            Log::info('entries:unpublish-due left a website for the next run after a lock conflict.', ['site_id' => $siteId]);
            $deferred++;

            return true;
        };

        try {
            // one short transaction per batch, its counts added once it commits: a batch rolled back took
            // nothing down, and the site's rest waits for the next run
            $tenancy->eachSite($sweep, kept: static function (array $done, int $siteId) use (&$counts, &$after): bool {
                [$batch, $after[$siteId], $more] = $done;
                foreach ($batch as $outcome => $n) {
                    $counts[$outcome] += $n;
                }

                return $more;
            }, siteIds: $dueSites->ids(DueSites::ENTRIES_UNPUBLISH, now()), putOff: $putOff);
        } catch (SitesFailed $failure) {
            // told below, after what was taken down
        }

        $this->info("Took {$counts[UnpublishExpiredEntry::UNPUBLISHED]} entr(y/ies) off the website at their end time, {$counts[UnpublishExpiredEntry::FORCED]} more forced off under an approval workflow with no move for it, {$counts[UnpublishExpiredEntry::HELD]} held (the Home page), {$counts['failed']} failed, {$deferred} site(s) left for the next run after a lock conflict.");

        if ($failure !== null) {
            $this->error($failure->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * The next batch of the site's due rows after id $after (keyset, oldest first), only their keys
     * read: the action locks and re-reads each one.
     *
     * @return array{0: array<string, int>, 1: int, 2: bool} the outcomes, the last id read, whether a full batch was read
     */
    private function sweepBatch(UnpublishExpiredEntry $unpublisher, int $after, int $size): array
    {
        $counts = [UnpublishExpiredEntry::UNPUBLISHED => 0, UnpublishExpiredEntry::FORCED => 0, UnpublishExpiredEntry::HELD => 0, 'failed' => 0];

        DB::statement("set local lock_timeout = '".self::LOCK_TIMEOUT."'");   // until this batch's transaction ends

        $due = Entry::query()
            ->select(['id', 'site_id'])
            ->where('status', 'published')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->where('id', '>', $after)
            ->orderBy('id')
            ->limit($size)
            ->get();

        foreach ($due as $entry) {
            try {
                $outcome = $unpublisher->handle($entry);
                if ($outcome !== UnpublishExpiredEntry::NOT_DUE) {
                    $counts[$outcome]++;
                }
            } catch (Throwable $e) {
                // a lock conflict: roll the site's batch back as one (caught per site above)
                if (self::isMomentary($e)) {
                    throw $e;
                }

                // one entry never takes the sweep down with it, nor undoes the ones already taken down
                report($e);
                $counts['failed']++;
            }
        }

        return [$counts, (int) ($due->last()->id ?? $after), $due->count() === $size];
    }

    /** A lock conflict, or a lock that was not free within LOCK_TIMEOUT. */
    private static function isMomentary(Throwable $e): bool
    {
        return ConcurrencyError::is($e) || ConcurrencyError::lockNotFree($e);
    }
}
