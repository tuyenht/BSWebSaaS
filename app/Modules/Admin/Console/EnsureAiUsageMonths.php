<?php

declare(strict_types=1);

namespace App\Modules\Admin\Console;

use App\Modules\Admin\Support\Ai\AiUsageMonths;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Creates the AI usage log's running month and the three after it where missing (a month it cannot
 * lock within 2 s is left for the next run). Fails when fewer than two months remain ahead, so the
 * scheduler's failure notice reaches the operator well before an attempt would have nowhere to go.
 * Idempotent; scheduled daily (routes/console.php).
 */
final class EnsureAiUsageMonths extends Command
{
    #[\Override]
    protected $signature = 'ai:usage-months';

    #[\Override]
    protected $description = 'Create the coming months of the AI usage log, and warn when too few are ready.';

    public function handle(AiUsageMonths $months): int
    {
        $made = $months->ensure();
        $ahead = $months->monthsAhead();

        $this->info("Created {$made} AI usage months; {$ahead} months are ready after the running one.");

        if ($ahead < AiUsageMonths::WARN_AHEAD) {
            Log::warning('ai: fewer than '.AiUsageMonths::WARN_AHEAD.' future months of the AI usage log exist', ['ahead' => $ahead]);
            $this->error("Only {$ahead} future months of the AI usage log exist: AI attempts will fail to settle once they run out.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
