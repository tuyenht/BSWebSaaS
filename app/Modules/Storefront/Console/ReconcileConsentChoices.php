<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Console;

use App\Modules\Shared\Support\Cast;
use App\Modules\Storefront\Tracking\Consent\ConsentChoiceTally;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Console\Command;
use Throwable;

/**
 * Rebuilds the daily consent choice tallies (consent_choice_daily) from the consent records: for
 * each website, the last --days website days are set to what its records say, with the same
 * classification the live count uses (ConsentChoiceTally), and the window's days no counted record
 * is left for are removed. Prints every day that differed; --dry-run only compares and changes
 * nothing. Website by website, as the app's role inside each website's tenant context (RLS); a
 * website that fails is reported and the run moves on.
 *
 * Not scheduled: the only writer is POST /_consent, in the record's own transaction, so a tally
 * drifts only through a bug. Run once to fill the tally for the choices stored before it existed
 * (preview with --dry-run; after the real run the preview reports 0 days), and after an incident.
 *
 * A real run holds each website's window rows locked while it reads that website's records, so the
 * website's consent saves wait for it: run it at a quiet hour. A day that has no tally row yet
 * (today, on the first fill) has nothing to lock, so every save stored on it while its website's
 * rebuild counts is lost from the tally; the preview after the run shows that day, and a second
 * run puts it right.
 */
final class ReconcileConsentChoices extends Command
{
    #[\Override]
    protected $signature = 'consent:reconcile-choices
        {--site=* : Only these site ids (default: every site)}
        {--days=90 : Website days rebuilt, today included}
        {--dry-run : Compare and print, change nothing}';

    #[\Override]
    protected $description = 'Rebuild the daily consent choice tallies of the last days from the consent records.';

    public function handle(Tenancy $tenancy, ConsentChoiceTally $tally): int
    {
        $days = max(1, is_numeric($this->option('days')) ? (int) $this->option('days') : ConsentChoiceTally::KEEP_DAYS);
        $dryRun = (bool) $this->option('dry-run');
        $named = array_values(array_unique(array_map(fn (mixed $id): int => Cast::int($id), (array) $this->option('site'))));
        $siteIds = $named !== [] ? $named : $tenancy->siteIds();
        $differed = 0;
        $sites = 0;
        $failed = 0;

        foreach ($siteIds as $siteId) {
            try {
                $diffs = $tenancy->enter($siteId, fn (): array => $tally->rebuild($days, $dryRun));
                foreach ($diffs as $diff) {
                    $this->line("Site {$siteId} {$diff['day']}: stored ".implode('/', $diff['stored']).', records '.implode('/', $diff['records']));
                }
                $differed += count($diffs);
                $sites++;
            } catch (Throwable $e) {
                report($e);
                $this->error("Site {$siteId}: {$e->getMessage()}");
                $failed++;
            }
        }

        $this->info("Checked {$sites} site(s): {$differed} day(s) differed, {$failed} failed; ".($dryRun ? 'nothing changed (dry run).' : 'rebuilt.').' Counts are accepted/rejected/customized/withdrawn.');

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
