<?php

declare(strict_types=1);

namespace App\Modules\Billing\Console;

use App\Modules\Billing\Support\TrialClaims;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Read-only check of the trial claim keys (Billing\Support\TrialClaims): prints how many claims are
 * stored under each key version, and fails when the keys are refused or when claims are stored under a
 * version that is neither the current nor the previous key. Those claims no longer count (a row cannot
 * be re-keyed: the value is not stored), so each of those people could start another trial; put that
 * key back as TRIAL_CLAIM_PREVIOUS_KEY before going on.
 *
 * A release that changes the keys runs it before and after.
 */
final class CheckTrialClaimKeys extends Command
{
    #[\Override]
    protected $signature = 'billing:trial-claim-keys';

    #[\Override]
    protected $description = 'Count the trial claims per key version and fail when claims are under a key that is no longer set (read-only)';

    public function handle(TrialClaims $claims): int
    {
        try {
            ['live' => $live, 'counts' => $counts] = $claims->keyVersionCounts();
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->line('Live key versions: '.implode(', ', $live));
        $this->table(['Key version', 'Claims', 'Live'], array_map(
            static fn (int $version, int $count): array => [$version, $count, in_array($version, $live, true) ? 'yes' : 'NO'],
            array_keys($counts),
            $counts,
        ));

        $stranded = array_diff_key($counts, array_flip($live));
        if ($stranded !== []) {
            foreach ($stranded as $version => $count) {
                $this->error("{$count} claim(s) are under key version {$version}, which is neither TRIAL_CLAIM_KEY nor TRIAL_CLAIM_PREVIOUS_KEY: they no longer count. Set that key back as TRIAL_CLAIM_PREVIOUS_KEY.");
            }

            return self::FAILURE;
        }

        $this->info('Every claim is under a live key.');

        return self::SUCCESS;
    }
}
