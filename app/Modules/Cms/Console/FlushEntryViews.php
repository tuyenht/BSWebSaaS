<?php

namespace App\Modules\Cms\Console;

use App\Modules\Cms\Support\EntryViewCounter;
use App\Modules\Shared\Support\EdgeCachePause;
use App\Modules\Tenancy\Context\SitesFailed;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Drains each site's Valkey-buffered page views (EntryViewCounter) into entries.view_count.
 * Per-site inside Tenancy::enter so the UPDATE is RLS-scoped to that site. view_count is bumped
 * with a raw `view_count + n` so updated_at is NOT touched (a view must not look like an edit).
 * Scheduled every few minutes — the buffer smooths the write rate off the storefront hot path.
 * A site whose write fails, or never begins, gets its views back in the buffer for the next run and never
 * stops the others. Views whose transaction failed at its end are not put back: the COMMIT may have gone
 * through, and they would count twice. A step just before the COMMIT that fails is not told apart from it:
 * those views are lost.
 * The tally changes nothing a visitor sees, so it runs inside EdgeCachePause: no edge-cache purge.
 */
class FlushEntryViews extends Command
{
    #[\Override]
    protected $signature = 'entries:flush-views';

    #[\Override]
    protected $description = 'Flush Valkey-buffered page views into entries.view_count';

    public function handle(Tenancy $tenancy, EntryViewCounter $counter, EdgeCachePause $pause): int
    {
        $flushed = 0;
        $failure = null;
        /** @var array<int, array<int, int>> $waiting views taken out whose write has not begun: site id => entry id => count */
        $waiting = [];

        $putBack = static function () use ($counter, &$waiting): void {
            foreach ($waiting as $siteId => $counts) {
                $counter->putBack($siteId, $counts);
            }
            $waiting = [];
        };

        // Draining needs no tenant context, and most sites have no buffered views — only the ones
        // that do pay for a transaction. The ids are read lazily: a site is drained right before its
        // turn, so views still waiting then are those of a turn that failed before its write.
        $viewed = $tenancy->siteIds()->filter(static function (int $siteId) use ($counter, $putBack, &$waiting): bool {
            $putBack();
            $counts = $counter->drain($siteId);
            if ($counts === []) {
                return false;
            }
            $waiting[$siteId] = $counts;

            return true;
        });

        $write = static function (int $siteId) use ($counter, &$waiting): int {
            $counts = $waiting[$siteId] ?? [];
            $waiting = [];

            try {
                foreach ($counts as $entryId => $increment) {
                    // Raw bump so updated_at stays put (a view must not look like an edit); RLS
                    // still scopes the UPDATE to this site's own row.
                    DB::update('update entries set view_count = view_count + ? where id = ?', [$increment, $entryId]);
                }
            } catch (Throwable $e) {
                $counter->putBack($siteId, $counts);

                throw $e;
            }

            return array_sum($counts);
        };

        $kept = static function (int $views) use (&$flushed): void {
            $flushed += $views;
        };

        try {
            $pause->during(static fn (): int => $tenancy->eachSite($write, kept: $kept, siteIds: $viewed));
        } catch (SitesFailed $failure) {
            // told below, after what was written
        } finally {
            $putBack();
        }

        $this->info("Flushed {$flushed} view(s).");
        if ($failure !== null) {
            $this->error($failure->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
