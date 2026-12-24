<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Console;

use App\Modules\Notifications\Models\PlatformNotification;
use App\Modules\Shared\Support\Cast;
use Illuminate\Console\Command;

/**
 * Retention: the platform console's notices are kept 90 days like a website's, then removed, through the
 * index on created_at. Scheduled daily (routes/console.php).
 */
final class PrunePlatformNotifications extends Command
{
    #[\Override]
    protected $signature = 'platform-notifications:prune {--days=90 : Keep this many days of notices}';

    #[\Override]
    protected $description = "Remove the platform console's notices older than the retention period.";

    public function handle(): int
    {
        $days = filter_var($this->option('days'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($days === false) {
            $this->error('--days must be a whole number, 1 or more. Nothing was removed.');

            return self::FAILURE;
        }
        $deleted = Cast::int(PlatformNotification::query()->where('created_at', '<', now()->subDays($days))->delete());

        $this->info("Removed {$deleted} platform notices older than {$days} days.");

        return self::SUCCESS;
    }
}
