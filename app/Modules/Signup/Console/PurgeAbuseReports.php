<?php

declare(strict_types=1);

namespace App\Modules\Signup\Console;

use App\Modules\Signup\Models\AbuseReport;
use Illuminate\Console\Command;

/**
 * Deletes the abuse reports older than 12 months (they may name the person who sent them), oldest first,
 * a batch per statement so no run holds many rows at once.
 */
final class PurgeAbuseReports extends Command
{
    public const int KEEP_MONTHS = 12;

    #[\Override]
    protected $signature = 'abuse-reports:purge {--batch=1000 : Reports deleted per statement}';

    #[\Override]
    protected $description = 'Delete the abuse reports about websites older than 12 months.';

    public function handle(): int
    {
        $batch = max(1, is_numeric($this->option('batch')) ? (int) $this->option('batch') : 1000);
        $before = now()->subMonthsNoOverflow(self::KEEP_MONTHS);
        $total = 0;

        do {
            $gone = AbuseReport::query()
                ->whereIn('id', AbuseReport::query()->select('id')->where('created_at', '<', $before)->orderBy('created_at')->limit($batch))
                ->toBase()
                ->delete();
            $total += $gone;
        } while ($gone === $batch);

        $this->info("Deleted {$total} abuse report(s) older than ".self::KEEP_MONTHS.' months.');

        return self::SUCCESS;
    }
}
