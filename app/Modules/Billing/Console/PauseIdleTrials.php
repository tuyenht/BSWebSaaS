<?php

declare(strict_types=1);

namespace App\Modules\Billing\Console;

use App\Modules\Billing\Actions\PauseIdleTrialSites;
use Illuminate\Console\Command;

/**
 * The daily pass (scheduled) that pauses free-trial websites no member has opened in their admin for
 * `trial.idle_pause_days` days (PauseIdleTrialSites); each pause is audited. Their owner or an admin
 * signing in opens them again. Safe to re-run.
 *
 * Does nothing while TRIAL_IDLE_PAUSE_ENABLED is off (the default). `--dry-run` changes nothing and says
 * how many websites a run would pause now, whether the switch is on or not: the check before it is ever
 * turned on.
 */
final class PauseIdleTrials extends Command
{
    #[\Override]
    protected $signature = 'billing:pause-idle-trials {--dry-run : Only count the websites a run would pause now; change nothing}';

    #[\Override]
    protected $description = 'Pause free-trial websites left idle past trial.idle_pause_days (safe to re-run; off unless TRIAL_IDLE_PAUSE_ENABLED)';

    public function handle(PauseIdleTrialSites $pause): int
    {
        if ($this->option('dry-run') === true) {
            $this->line(sprintf('Dry run: %d idle trial website(s) would be paused now (pausing is %s).',
                $pause->count(), PauseIdleTrialSites::enabled() ? 'on' : 'off'));

            return self::SUCCESS;
        }
        if (! PauseIdleTrialSites::enabled()) {
            $this->line('Pausing idle trial websites is off (TRIAL_IDLE_PAUSE_ENABLED): nothing paused.');

            return self::SUCCESS;
        }

        $this->line(sprintf('Paused %d idle trial website(s).', $pause->handle()));

        return self::SUCCESS;
    }
}
