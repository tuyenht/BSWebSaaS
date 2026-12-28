<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Console;

use App\Modules\Storefront\Models\PageViewDaily;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Console\Command;
use Throwable;

/**
 * Retention: a website's daily page views are kept PageViewDaily::KEEP_DAYS days, today included,
 * then removed — website by website, inside each website's tenant context (RLS), --batch rows per
 * transaction, oldest first, through the (site_id, day) unique index. The days count back from the
 * website's own today (SiteTime, the clock its days were filed under), not the UTC date. A website
 * that fails is reported and the sweep moves on. Scheduled daily (routes/console.php).
 */
final class PrunePageViews extends Command
{
    #[\Override]
    protected $signature = 'page-views:prune {--batch=1000 : Rows removed per transaction}';

    #[\Override]
    protected $description = 'Remove daily page views older than 400 days, on every site.';

    public function handle(Tenancy $tenancy, SiteTime $time): int
    {
        $batch = max(1, is_numeric($this->option('batch')) ? (int) $this->option('batch') : 1000);
        $deleted = 0;
        $sites = 0;
        $failed = 0;

        foreach ($tenancy->siteIds() as $siteId) {
            try {
                do {
                    $removed = $tenancy->enter($siteId, function () use ($time, $batch): int {
                        $time->forget(); // the memo is keyed by website: the sweep must not keep them all
                        $gone = PageViewDaily::query()
                            ->where('day', '<=', $time->now()->subDays(PageViewDaily::KEEP_DAYS)->toDateString())
                            ->orderBy('day')
                            ->limit($batch)
                            ->delete();

                        return is_int($gone) ? $gone : 0;
                    });
                    $deleted += $removed;
                } while ($removed === $batch);
                $sites++;
            } catch (Throwable $e) {
                report($e);
                $this->error("Site {$siteId}: {$e->getMessage()}");
                $failed++;
            }
        }

        $this->info("Removed {$deleted} page view row(s) older than ".PageViewDaily::KEEP_DAYS." days on {$sites} site(s), {$failed} failed.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
