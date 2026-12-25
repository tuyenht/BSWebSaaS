<?php

declare(strict_types=1);

namespace App\Modules\Billing\Console;

use App\Modules\Billing\Actions\RollPeriod;
use App\Modules\Billing\Exceptions\RenewalHeldBack;
use App\Modules\Billing\Support\OwedRenewal;
use App\Modules\Shared\Support\Cast;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use stdClass;
use Throwable;

/**
 * The period roll (scheduled): every running plan whose period has ended is rolled (RollPeriod decides,
 * under its locks): renewed when its next period is paid, cancelled when it was set to stop then, past due
 * otherwise; one past due is promised the day it ends unpaid, reminded of it, and ended once the days staff
 * have to confirm a payment after it (RollPeriod::STAFF_DAYS) are over. Only plan
 * subscriptions roll: they are the only kind written so far (OpenCheckout inserts kind 'plan' only), and
 * RollPeriod reads plans only. Read in pages along the renewal index (subscriptions: current_period_end, id,
 * running only); a plan past due already is read again only when something is due for it (RollPeriod::DUE).
 * It runs whether checkout is switched on or not: a paid period must start and an unpaid one fall past due
 * either way.
 *
 * A plan moved past due is named in the output, with a warning when its renewal is held back for staff
 * (they price it by hand), its customer cannot pay or be told, or a paid renewal no longer fits it. A plan
 * whose promised day is taken back is named with the reason once, on the pass that does it; a paid renewal
 * that does not fit is named every pass until staff settle it. One subscription failing never stops the
 * others: the failure is reported and the pass ends with a failure status. Safe to re-run.
 */
final class RollPeriods extends Command
{
    /** How many subscriptions are read at a time, unless --page says otherwise. */
    public const int PAGE = 200;

    #[\Override]
    protected $signature = 'billing:roll {--page='.self::PAGE.' : How many subscriptions are read at a time}';

    #[\Override]
    protected $description = 'Roll every running plan whose period has ended: renew it when paid, end it when set to stop, else past due, and ended unpaid some days after the day its customer was told (safe to re-run)';

    public function handle(RollPeriod $roll): int
    {
        $page = filter_var($this->option('page'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($page === false) {
            $this->error('--page must be a whole number of 1 or more.');

            return self::INVALID;
        }

        $after = ['1970-01-01 00:00:00+00', 0];
        $counts = [RollPeriod::RENEWED => 0, RollPeriod::ENDED => 0, RollPeriod::PAST_DUE => 0, RollPeriod::STUCK => 0,
            RollPeriod::PROMISED => 0, RollPeriod::REMINDED => 0, RollPeriod::EXPIRED => 0, RollPeriod::KEPT => 0];
        $failed = 0;
        $untold = 0;
        do {
            $rows = DB::select(sprintf(<<<'SQL'
                select s.id, s.ulid, s.current_period_end from subscriptions s
                where s.kind = 'plan' and s.status in ('active', 'past_due') and s.current_period_end <= now()
                    and (s.current_period_end, s.id) > (?::timestamptz, ?)
                    and %s
                order by s.current_period_end, s.id
                limit ?
                SQL, RollPeriod::DUE), [...$after, $page]);
            foreach ($rows as $row) {
                if (! $row instanceof stdClass) {
                    continue;
                }
                $after = [Cast::string($row->current_period_end), Cast::int($row->id)];
                $ulid = Cast::string($row->ulid);
                try {
                    $done = $roll->handle(Cast::int($row->id));
                } catch (Throwable $e) {
                    $failed++;
                    report($e);
                    $this->error("Subscription {$ulid}: the period roll failed (".$e::class.'); the next pass tries again.');

                    continue;
                }
                if ($done === null) {
                    continue;
                }
                $counts[$done['outcome']]++;
                $untold += $done['untold'] ? 1 : 0;
                $this->tell($ulid, $done);
            }
        } while (count($rows) === $page);

        $this->info("Renewed {$counts[RollPeriod::RENEWED]} plan(s); ended {$counts[RollPeriod::ENDED]}; {$counts[RollPeriod::EXPIRED]} ended unpaid; {$counts[RollPeriod::PAST_DUE]} past due; "
            ."{$counts[RollPeriod::PROMISED]} promised a day later; {$counts[RollPeriod::REMINDED]} reminded; {$counts[RollPeriod::KEPT]} kept past their day; "
            ."{$counts[RollPeriod::STUCK]} with a paid renewal staff must settle; {$untold} mail(s) not queued; {$failed} failed.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** @param  array{outcome: string, hold: string|null, unfit: bool, why: string|null, untold: bool}  $done */
    private function tell(string $ulid, array $done): void
    {
        match ($done['outcome']) {
            RollPeriod::RENEWED => $this->line("Subscription {$ulid}: renewed for its next period."),
            RollPeriod::ENDED => $this->line("Subscription {$ulid}: ended at its period end, as asked; the website is back on its customer's plan."),
            RollPeriod::PAST_DUE => $this->line("Subscription {$ulid}: past due, its next period unpaid; the website keeps its plan."),
            RollPeriod::PROMISED => $this->line("Subscription {$ulid}: its renewal can be paid now; its customer is told the day the plan ends unpaid."),
            RollPeriod::REMINDED => $this->line("Subscription {$ulid}: reminded that the plan ends unpaid soon."),
            RollPeriod::EXPIRED => $this->line("Subscription {$ulid}: ended unpaid, ".RollPeriod::STAFF_DAYS.' days after the day its customer was told; the website is back on its customer\'s plan.'),
            default => null,
        };
        if ($done['hold'] !== null) {
            $text = (new RenewalHeldBack($done['hold']))->text();
            Log::warning('billing: a plan went past due with its renewal held back for staff', ['subscription' => $ulid, 'reason' => $done['hold']]);
            $this->warn("Subscription {$ulid}: past due with its renewal held back ({$done['hold']}): {$text}");
        }
        if ($done['why'] !== null) {
            $state = in_array($done['outcome'], [RollPeriod::KEPT, RollPeriod::STUCK], true) ? 'not ended, the day promised taken back' : 'past due with no day promised';
            Log::warning("billing: an unpaid plan is {$state}", ['subscription' => $ulid, 'reason' => $done['why']]);
            $this->warn("Subscription {$ulid}: {$state} ({$done['why']}): ".OwedRenewal::text($done['why']));
        }
        if ($done['untold']) {
            $this->warn("Subscription {$ulid}: that mail could not be queued; a later pass tells its customer the day, and the plan does not end before.");
        }
        if ($done['unfit']) {
            Log::warning('billing: a paid renewal no longer fits its plan', ['subscription' => $ulid]);
            $this->warn("Subscription {$ulid}: a renewal was paid for this period but no longer fits the plan; staff settle it by hand.");
        }
    }
}
