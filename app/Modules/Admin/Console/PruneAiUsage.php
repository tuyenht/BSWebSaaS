<?php

declare(strict_types=1);

namespace App\Modules\Admin\Console;

use App\Modules\Admin\Support\Ai\AiUsageMonths;
use App\Modules\Shared\Support\Cast;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;

/**
 * Retention of the AI usage log (13 months, owner 06/12/2026): drops the months older than the
 * running one and the 12 before it, one month per transaction. A month left locked is tried again by
 * the next run. A rerun is a no-op. Scheduled daily (routes/console.php).
 */
final class PruneAiUsage extends Command
{
    #[\Override]
    protected $signature = 'ai:usage-prune';

    #[\Override]
    protected $description = 'Remove the AI usage log months older than 13 months.';

    public function handle(AiUsageMonths $months): int
    {
        $removed = [];
        $left = [];
        foreach ($months->expired() as $month) {
            try {
                if ($months->drop($month)) {
                    $removed[] = $month;
                }
            } catch (QueryException $e) {
                $left[] = $month;
                $state = Cast::string($e->errorInfo[0] ?? null, '?');
                $this->warn("AI usage month {$month} not removed ({$state}); the next run tries again.");
            }
        }

        $this->info('Removed '.count($removed).' AI usage months ('.implode(', ', $removed).').');

        return $left === [] ? self::SUCCESS : self::FAILURE;
    }
}
