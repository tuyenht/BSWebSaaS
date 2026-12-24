<?php

declare(strict_types=1);

namespace App\Modules\Billing\Console;

use App\Modules\Billing\Actions\OpenRenewal;
use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Billing\Exceptions\RenewalHeldBack;
use App\Modules\Billing\Support\CheckoutSwitch;
use App\Modules\Billing\Support\OwedRenewal;
use App\Modules\Billing\Support\RenewalCheckouts;
use App\Modules\Shared\Support\Cast;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use stdClass;
use Throwable;

/**
 * The renewal pass (scheduled): opens the renewal order of every active plan whose period ends within
 * OpenRenewal::DAYS_AHEAD days and has not ended, and of every past due plan for the period it owes
 * (OpenRenewal decides, under its locks, which are due), read in pages along the renewal index
 * (subscriptions: status, current_period_end, id, running only). It refuses to run
 * while checkout is switched off (CheckoutSwitch), saying so: customers could not pay what it opens. Safe to re-run: an order already
 * waiting at the same price is left as it is, one priced on what changed since is cancelled and opened
 * again.
 *
 * A renewal held back for staff (RenewalHeldBack) or refused by the checkout's own checks (no invoice
 * details, no bank account, …) is logged as a warning and named in the output, every pass until it is
 * settled; so is a past due plan with no day promised to end whose customer cannot pay or be told
 * (OwedRenewal). A free plan (nothing to pay) opens nothing. One subscription failing never stops the others: the
 * failure is reported and the pass ends with a failure status.
 */
final class RenewSubscriptions extends Command
{
    /** How many subscriptions are read at a time, unless --page says otherwise. */
    public const int PAGE = 200;

    #[\Override]
    protected $signature = 'billing:renew {--page='.self::PAGE.' : How many subscriptions are read at a time}';

    #[\Override]
    protected $description = 'Open the renewal order of every running plan whose period ends within 7 days, and of every past due plan for the period it owes (safe to re-run)';

    public function handle(OpenRenewal $renewals): int
    {
        $page = filter_var($this->option('page'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($page === false) {
            $this->error('--page must be a whole number of 1 or more.');

            return self::INVALID;
        }

        if (! CheckoutSwitch::enabled()) {
            $this->warn('Checkout is switched off (checkout_off): no renewal order is opened while customers cannot pay. Switch checkout on to open them; the period roll (billing:roll) runs either way.');

            return self::SUCCESS;
        }

        $opened = $held = $failed = 0;
        // one walk per status along the renewal index (status, current_period_end, id): a past due plan for
        // the period it owes (over already), then an active plan for a period ending within DAYS_AHEAD days
        // and not over (one over is the roll's first: it moves it past due)
        foreach (['past_due', 'active'] as $status) {
            $after = ['1970-01-01 00:00:00+00', 0];
            do {
                $rows = DB::select(<<<'SQL'
                    select id, ulid, current_period_end,
                        (status = 'past_due' and ends_unpaid_at is null and not cancel_at_period_end and site_id is not null) as undated
                    from subscriptions
                    where status = ? and kind = 'plan' and current_period_end <= now() + make_interval(days => ?)
                        and (status = 'past_due' or current_period_end > now())
                        and (current_period_end, id) > (?::timestamptz, ?)
                    order by current_period_end, id
                    limit ?
                    SQL, [$status, OpenRenewal::DAYS_AHEAD, ...$after, $page]);
                foreach ($rows as $row) {
                    if (! $row instanceof stdClass) {
                        continue;
                    }
                    $after = [Cast::string($row->current_period_end), Cast::int($row->id)];
                    $ulid = Cast::string($row->ulid);
                    try {
                        try {
                            $checkout = $renewals->handle(Cast::int($row->id));
                        } catch (CheckoutRefused $e) {
                            // nothing to pay: no order, as for a plan whose renewal is not due
                            $checkout = $e->reason === CheckoutRefused::ZERO_TOTAL ? null : throw $e;
                        }
                        if ($checkout !== null) {
                            $opened++;
                            $this->line("Opened renewal order {$checkout->code} of subscription {$ulid}: {$checkout->amountVnd} VND.");
                        } elseif (Cast::bool($row->undated)) {
                            $held += $this->undated(Cast::int($row->id), $ulid);
                        }
                    } catch (RenewalHeldBack $e) {
                        $held++;
                        $this->heldBack($ulid, $e->reason, $e->text(), $e->getPrevious());
                    } catch (CheckoutRefused $e) {
                        $held++;
                        $this->heldBack($ulid, $e->reason, $e->text(), null);
                    } catch (Throwable $e) {
                        $failed++;
                        report($e);
                        $this->error("Subscription {$ulid}: the renewal failed (".$e::class.'); the next pass tries again.');
                    }
                }
            } while (count($rows) === $page);
        }

        $this->info("Opened {$opened} renewal order(s); {$held} held back for staff; {$failed} failed.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * A past due plan with no day promised to end: named on every pass while its customer cannot pay or be told,
     * as it runs unpaid until staff act. 1 when named. A paid renewal that no longer fits is the roll's to name.
     */
    private function undated(int $subscriptionId, string $ulid): int
    {
        $why = RenewalCheckouts::nextPaid($subscriptionId) ? null : OwedRenewal::of($subscriptionId)->why;
        if ($why === null) {
            return 0;
        }
        Log::warning('billing: a plan runs past due with no day to end, until staff act', ['subscription' => $ulid, 'reason' => $why]);
        $this->warn("Subscription {$ulid}: past due with no day promised ({$why}): ".OwedRenewal::text($why));

        return 1;
    }

    private function heldBack(string $ulid, string $reason, string $text, ?Throwable $cause): void
    {
        Log::warning('billing: a renewal order was held back for staff', [
            'subscription' => $ulid, 'reason' => $reason,
            'cause' => $cause === null ? null : $cause::class.': '.Str::before($cause->getMessage(), "\n"),
        ]);
        $this->warn("Subscription {$ulid}: renewal held back ({$reason}): {$text}");
    }
}
