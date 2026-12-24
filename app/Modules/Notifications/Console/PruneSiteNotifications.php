<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Console;

use App\Modules\Notifications\Models\SiteNotification;
use App\Modules\Tenancy\Context\SitesFailed;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Console\Command;

/**
 * Retention: notifications are kept 90 days (owner decision 24/09), then removed — site by site,
 * inside each site's tenant context (RLS), through the (site_id, created_at) index. Scheduled
 * daily (routes/console.php).
 */
final class PruneSiteNotifications extends Command
{
    #[\Override]
    protected $signature = 'notifications:prune {--days=90 : Keep this many days of notifications}';

    #[\Override]
    protected $description = 'Remove in-app notifications older than the retention period, on every site.';

    public function handle(Tenancy $tenancy): int
    {
        $days = filter_var($this->option('days'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($days === false) {
            $this->error('--days must be a whole number, 1 or more. Nothing was removed.');

            return self::FAILURE;
        }
        $cutoff = now()->subDays($days);
        $deleted = 0;
        $sites = 0;
        $failure = null;

        try {
            $tenancy->eachSite(
                static fn (): mixed => SiteNotification::query()->where('created_at', '<', $cutoff)->delete(),
                kept: static function (mixed $removed) use (&$deleted, &$sites): void {
                    $deleted += is_int($removed) ? $removed : 0;
                    $sites++;
                },
            );
        } catch (SitesFailed $failure) {
            // told below, after what was removed
        }

        $this->info("Removed {$deleted} notifications older than {$days} days on {$sites} sites.");
        if ($failure !== null) {
            $this->error($failure->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
