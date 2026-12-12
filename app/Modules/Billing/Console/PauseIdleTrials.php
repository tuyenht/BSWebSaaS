<?php

declare(strict_types=1);

namespace App\Modules\Billing\Console;

use App\Modules\Billing\Actions\PauseIdleTrialSites;
use Illuminate\Console\Command;

/**
 * The daily pass (scheduled) that pauses free-trial websites no member has opened in their admin for
 * `trial.idle_pause_days` days (PauseIdleTrialSites); each pause is audited. Their owner or an admin
 * signing in opens them again. Safe to re-run.
 */
final class PauseIdleTrials extends Command
{
    #[\Override]
    protected $signature = 'billing:pause-idle-trials';

    #[\Override]
    protected $description = 'Pause free-trial websites left idle past trial.idle_pause_days (safe to re-run)';

    public function handle(PauseIdleTrialSites $pause): int
    {
        $this->line(sprintf('Paused %d idle trial website(s).', $pause->handle()));

        return self::SUCCESS;
    }
}
