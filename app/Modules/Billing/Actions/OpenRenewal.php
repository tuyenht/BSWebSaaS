<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Billing\Exceptions\NoYearlyFigure;
use App\Modules\Billing\Exceptions\RenewalHeldBack;
use App\Modules\Billing\Exceptions\RenewalSkipped;
use App\Modules\Billing\Support\BillingLocks;
use App\Modules\Billing\Support\Catalog;
use App\Modules\Billing\Support\CatalogSettings;
use App\Modules\Billing\Support\CheckoutCancellation;
use App\Modules\Billing\Support\HeldPeriod;
use App\Modules\Billing\Support\OpenedCheckout;
use App\Modules\Billing\Support\OwedRenewal;
use App\Modules\Billing\Support\Quote;
use App\Modules\Billing\Support\QuoteLine;
use App\Modules\Billing\Support\RenewalCheckouts;
use App\Modules\Shared\Contracts\BillingGateway;
use App\Modules\Shared\Support\Cast;
use Illuminate\Database\LostConnectionException;
use Illuminate\Support\Facades\DB;
use LogicException;
use stdClass;
use Throwable;

/**
 * The renewal order of a website's running plan for its next period (billing:renew), opened by the
 * platform from DAYS_AHEAD days before the period ends: an active plan subscription not ending with its
 * period (cancel_at_period_end) whose next period is not paid yet. It is priced by HeldPeriod, the one
 * reader of what a running plan renews at: its held price, or a newer price for renewals in force when the
 * period ends (a `new_only` price never reaches it; a price scheduled to start by then is named on the line,
 * which the database allows an early renewal only); what waits for the next period (a smaller plan, another
 * custom set, the other cycle) is what it prices. Its composition records the next period it pays for
 * (`renewal`: from = current_period_end, item, cycle, set) and the AI it includes.
 *
 * A past due plan (its period ended unpaid: RollPeriod) is due too: its owed period, from its
 * current_period_end (in the past), is opened and priced as any renewal, at what is in force at that end
 * (a renewal order still waiting for it, open or expired, stays as it is). An active plan whose period is
 * already over opens nothing: the roll moves it past due first.
 *
 * Paying it records the payment for that period only (ConfirmPayment, while it still fits what the
 * subscription waits for: RenewalCheckouts::stillFits()); the period roll (RollPeriod) applies it once the
 * period ends, from the old end, so a plan paid more than a period late is past due again for the next
 * period it owes, one period at a time.
 *
 * Re-run safe. Read first with no lock: a renewal already waiting that prices the same next period → nothing,
 * and no lock is taken. Then, in one transaction along OpenCheckout's path (refused while checkout is
 * switched off, as the customers are), the items it names locked, priced again, the subscription locked and
 * read again, priced once more, then its checkouts still waiting: the same renewal already waiting (open, or
 * expired) → nothing; a plan change open for payment → nothing (it is looked at again on the next pass);
 * a plan change whose time to pay ended within ExpireBilling's days of grace (ExpireBilling::inGrace) is
 * left waiting, moved to expired when still open, and the renewal opened beside it: whichever is paid first
 * wins (a change paid in time cancels this renewal, ApplyPaidCheckout; a renewal paid first sends the
 * change's money to staff, ConfirmPayment), and ExpireBilling cancels the change at the end of its grace;
 * any other one (a renewal priced on what no longer holds: the waiting change or a renewal price moved
 * since; a plan change past its grace) is cancelled, and the renewal opened. Whatever changed between the
 * reads → nothing, next pass.
 *
 * Held back for staff (RenewalHeldBack), no order opened: a yearly ready plan whose price row in force when
 * the period ends has no yearly figure; a custom plan whose commitment ends by the period end while its
 * lines carry a discount beyond their tiers (HeldPeriod keeps that discount, and the commitment's share of
 * it cannot be told apart); a subscription the renewal cannot be priced from. Held back, or refused by the
 * checkout's own checks (zero_total, account_missing, checkout_off, …), the renewal orders still waiting are
 * cancelled in a transaction of their own (the subscription, then its checkouts, locked), the gateway told
 * after the commit: none of them is what the next period costs now, and a renewal at an old price never
 * stays waiting.
 */
final readonly class OpenRenewal
{
    /** How many days before a period ends its renewal order is opened. */
    public const int DAYS_AHEAD = 7;

    public function __construct(private OpenCheckout $checkouts, private BillingGateway $gateway) {}

    /**
     * @return OpenedCheckout|null null when nothing was opened on this pass
     *
     * @throws RenewalHeldBack
     * @throws CheckoutRefused checkout_off · zero_total · account_missing · transfer_account_missing ·
     *                         amount_too_large · open_exists · gateway_not_supported
     */
    public function handle(int $subscriptionId, string $locale = 'vi'): ?OpenedCheckout
    {
        $seen = self::due($subscriptionId);
        if ($seen === null || RenewalCheckouts::nextPaid($subscriptionId)) {
            return null;
        }

        try {
            return $this->open($subscriptionId, $seen, $locale);
        } catch (RenewalSkipped) {
            return null;
        } catch (RenewalHeldBack|CheckoutRefused $e) {
            $this->dropWaiting($subscriptionId, $seen);

            throw $e;
        }
    }

    /**
     * @param  array<string, mixed>  $seen
     *
     * @throws RenewalHeldBack
     * @throws RenewalSkipped
     * @throws CheckoutRefused
     */
    private function open(int $subscriptionId, array $seen, string $locale): ?OpenedCheckout
    {
        $first = self::period($subscriptionId, $seen, $locale);
        if (self::waiting($subscriptionId, self::quote($first))) {
            return null;
        }
        $items = [Cast::int($seen['item_id']), ...array_map(static fn (QuoteLine $l): int => $l->itemId, $first->lines)];
        if ($seen['next_item_id'] !== null) {
            $items[] = Cast::int($seen['next_item_id']);
        }
        $codes = array_values(array_map(static fn (mixed $code): string => Cast::string($code),
            DB::table('billing_items')->whereIn('id', array_values(array_unique($items)))->orderBy('id')->pluck('code')->all()));

        return $this->checkouts->forPlatform(
            ['id' => Cast::int($seen['site_id']), 'tenant' => Cast::int($seen['tenant_id'])],
            $codes,
            static function (array $locked) use ($subscriptionId, $seen, $locale): Quote {
                $quote = self::quote(self::period($subscriptionId, $seen, $locale));
                foreach ($quote->lines as $line) {
                    if (! in_array($line->itemId, $locked, true)) {
                        throw new RenewalSkipped;
                    }
                }

                return $quote;
            },
            static fn (BillingLocks $locks, Quote $quote): array => self::hold($locks, $quote, $subscriptionId, $seen, $locale),
            $locale,
        );
    }

    /**
     * Read with no lock: whether a renewal order of subscription $subscriptionId waiting (open, or expired)
     * prices the same next period as $quote. hold() reads it again under the locks.
     */
    private static function waiting(int $subscriptionId, Quote $quote): bool
    {
        $ids = DB::table('billing_checkouts')->where('subscription_id', $subscriptionId)->where('purpose', 'renew')
            ->whereIn('status', ['open', 'expired'])->orderBy('id')->pluck('id')->all();
        foreach ($ids as $id) {
            if (self::waitsAlready(Cast::int($id), $quote)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The renewal could not be opened at what it costs now (held back, or refused): the renewal orders of
     * subscription $subscriptionId still waiting are cancelled, the subscription and then its checkouts
     * locked, while it is still the one read first ($seen) and its next period is not paid; the gateway is
     * told after the commit. With none waiting (read with no lock), nothing is locked.
     *
     * @param  array<string, mixed>  $seen
     */
    private function dropWaiting(int $subscriptionId, array $seen): void
    {
        if (! DB::table('billing_checkouts')->where('subscription_id', $subscriptionId)->where('purpose', 'renew')
            ->whereIn('status', ['open', 'expired'])->exists()) {
            return;
        }
        /** @var list<string> $dropped */
        $dropped = BillingLocks::run(static function (BillingLocks $locks) use ($subscriptionId, $seen): array {
            if ($locks->subscription($subscriptionId) === null || self::due($subscriptionId) !== $seen || RenewalCheckouts::nextPaid($subscriptionId)) {
                return [];
            }
            $locks->counted($subscriptionId);

            return RenewalCheckouts::drop($locks, null, $subscriptionId, 'billing.checkout.cancelled');
        });
        foreach ($dropped as $ulid) {
            try {
                $this->gateway->cancelCheckout($ulid);
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    /**
     * Under the item locks: the subscription locked and read again, then its waiting checkouts.
     *
     * @param  array<string, mixed>  $seen
     * @return array{purpose: string, subscription: int, cycle: string, replaced: list<string>, set: null}
     */
    private static function hold(BillingLocks $locks, Quote $quote, int $subscriptionId, array $seen, string $locale): array
    {
        if ($locks->subscription($subscriptionId) === null || self::due($subscriptionId) !== $seen) {
            throw new RenewalSkipped;
        }
        $period = self::period($subscriptionId, $seen, $locale);
        if (self::lines(self::quote($period)->lines) !== self::lines($quote->lines) || RenewalCheckouts::nextPaid($subscriptionId)) {
            throw new RenewalSkipped;
        }

        $locks->counted($subscriptionId);
        $waiting = $locks->waitingCheckoutsOf($subscriptionId);
        $live = $waiting === [] ? [] : array_map(static fn (mixed $id): int => Cast::int($id), DB::table('billing_checkouts')
            ->whereIn('id', array_map(static fn (stdClass $c): int => Cast::int($c->id), $waiting))
            ->where('status', 'open')->whereRaw('expires_at > now()')->pluck('id')->all());
        foreach ($waiting as $checkout) {
            $renewal = $checkout->purpose === 'renew';
            if (($renewal && self::waitsAlready(Cast::int($checkout->id), $quote)) || (! $renewal && in_array(Cast::int($checkout->id), $live, true))) {
                throw new RenewalSkipped;
            }
        }
        // a change in its days of grace stays payable beside the renewal (expired, so the renewal can be the
        // one open checkout); ExpireBilling cancels it when its grace ends
        $graced = ExpireBilling::inGrace($waiting);
        $replaced = [];
        foreach ($waiting as $checkout) {
            if (in_array(Cast::int($checkout->id), $graced, true)) {
                ExpireBilling::expire($checkout);

                continue;
            }
            CheckoutCancellation::cancel($locks, null, $checkout, null, 'billing.checkout.replaced');
            $replaced[] = Cast::string($checkout->ulid);
        }
        self::takeBackDay($subscriptionId);

        return ['purpose' => 'renew', 'subscription' => $subscriptionId, 'cycle' => $period->cycle, 'replaced' => $replaced, 'set' => null];
    }

    /**
     * Under the subscription's lock: a past due plan's customer was told a day together with the order to pay by
     * then; with that order gone and another one opened, the day is taken back, and the period roll promises one
     * again by a mail that names the new order (RollPeriod).
     */
    private static function takeBackDay(int $subscriptionId): void
    {
        $told = DB::selectOne(<<<'SQL'
            update subscriptions s set ends_unpaid_at = null, ending_reminded_at = null, updated_at = now()
            from (select id, ends_unpaid_at from subscriptions where id = ?) was
            where s.id = was.id and s.status = 'past_due' and s.ends_unpaid_at is not null
            returning s.ulid, s.site_id, was.ends_unpaid_at as promised
            SQL, [$subscriptionId]);
        if ($told instanceof stdClass) {
            Catalog::audit(null, 'billing.subscription.end_withdrawn', [
                'subscription' => Cast::string($told->ulid), 'site' => Cast::int($told->site_id),
                'promised' => Cast::string($told->promised), 'reason' => OwedRenewal::ORDER_REPLACED,
            ]);
        }
    }

    /**
     * Subscription $subscriptionId as the renewal reads it, when its renewal is due; null otherwise. Due: an
     * active plan whose period ends within DAYS_AHEAD days and has not ended (one already over is the
     * roll's, which moves it past due), or a past due plan, whose owed period (from its current_period_end,
     * in the past) is renewed as any other; never one set to stop at its period end.
     *
     * @return array<string, mixed>|null
     */
    private static function due(int $subscriptionId): ?array
    {
        $row = DB::selectOne(<<<'SQL'
            select s.tenant_id, s.site_id, s.item_id, s.price_id, s.cycle, s.next_item_id, s.next_cycle, s.status, s.current_period_end,
                (s.commitment_ends_at is not null and s.commitment_ends_at <= s.current_period_end) as commitment_over
            from subscriptions s
            where s.id = ? and s.kind = 'plan' and not s.cancel_at_period_end and s.site_id is not null
                and ((s.status = 'active' and s.current_period_end > now() and s.current_period_end <= now() + make_interval(days => ?))
                    or (s.status = 'past_due' and s.current_period_end <= now()))
            SQL, [$subscriptionId, self::DAYS_AHEAD]);

        if (! $row instanceof stdClass) {
            return null;
        }
        $seen = [];
        foreach (get_object_vars($row) as $column => $value) {
            $seen[(string) $column] = $value;
        }

        return $seen;
    }

    /**
     * What the next period of the running plan subscription $subscriptionId costs, as its renewal order would
     * charge it: what the period roll reads of a plan unpaid (OwedRenewal). Reads only.
     *
     * @throws RenewalHeldBack staff must price it by hand
     */
    public static function nextPeriod(int $subscriptionId): HeldPeriod
    {
        $over = DB::scalar(<<<'SQL'
            select (commitment_ends_at is not null and commitment_ends_at <= current_period_end) from subscriptions where id = ?
            SQL, [$subscriptionId]);

        return self::period($subscriptionId, ['commitment_over' => $over], 'vi');
    }

    /**
     * What the next period costs (HeldPeriod), or why staff must price it.
     *
     * @param  array<string, mixed>  $seen
     *
     * @throws RenewalHeldBack
     */
    private static function period(int $subscriptionId, array $seen, string $locale): HeldPeriod
    {
        try {
            $period = HeldPeriod::forNextPeriod($subscriptionId, $locale);
        } catch (NoYearlyFigure $e) {
            throw new RenewalHeldBack(RenewalHeldBack::NO_YEARLY_FIGURE, $e);
        } catch (LostConnectionException $e) {
            throw $e;   // a LogicException too, but it says nothing about the period
        } catch (LogicException $e) {
            throw new RenewalHeldBack(RenewalHeldBack::UNREADABLE, $e);
        }
        if (Cast::bool($seen['commitment_over']) && $period->setId !== null) {
            foreach ($period->lines as $line) {
                if ($line->line->discountVnd > $line->tierSavingVnd) {
                    throw new RenewalHeldBack(RenewalHeldBack::COMMITMENT_ENDED);
                }
            }
        }

        return $period;
    }

    private static function quote(HeldPeriod $period): Quote
    {
        return new Quote($period->lines, CatalogSettings::version(), $period->from, [
            'renewal' => ['from' => $period->from->format('Y-m-d\TH:i:s.u\Z'), 'item' => $period->itemId, 'cycle' => $period->cycle, 'set' => $period->setId],
            'ai' => ['words' => $period->aiWords, 'images' => $period->aiImages],
        ]);
    }

    /**
     * Whether renewal checkout $checkoutId (waiting) prices the same next period as $quote, line for line.
     */
    private static function waitsAlready(int $checkoutId, Quote $quote): bool
    {
        $renewal = json_decode(Cast::string(DB::scalar("select coalesce(composition->'renewal', 'null')::text from billing_checkouts where id = ?", [$checkoutId])), true);
        $lines = DB::table('billing_checkout_lines')->where('checkout_id', $checkoutId)->orderBy('item_id')
            ->get(['item_id', 'price_id', 'quantity', 'unit_price_vnd', 'discount_vnd', 'tier_saving_vnd', 'net_vnd', 'tax_code', 'vat_rate_bp'])
            ->map(static fn (object $l): array => [Cast::int($l->item_id), $l->price_id === null ? null : Cast::int($l->price_id), Cast::int($l->quantity),
                Cast::int($l->unit_price_vnd), Cast::int($l->discount_vnd), Cast::int($l->tier_saving_vnd), Cast::int($l->net_vnd),
                Cast::string($l->tax_code), Cast::int($l->vat_rate_bp)])
            ->all();

        $priced = $quote->composition['renewal'] ?? null;
        // jsonb keeps the keys in an order of its own
        if (is_array($renewal)) {
            ksort($renewal);
        }
        if (is_array($priced)) {
            ksort($priced);
        }

        return $renewal === $priced && $lines === self::lines($quote->lines);
    }

    /**
     * @param  list<QuoteLine>  $lines
     * @return list<array{0: int, 1: int|null, 2: int, 3: int, 4: int, 5: int, 6: int, 7: string, 8: int}>
     */
    private static function lines(array $lines): array
    {
        usort($lines, static fn (QuoteLine $a, QuoteLine $b): int => $a->itemId <=> $b->itemId);

        return array_map(static fn (QuoteLine $l): array => [$l->itemId, $l->priceId, $l->line->quantity, $l->line->unitPriceVnd,
            $l->line->discountVnd, $l->tierSavingVnd, $l->line->netVnd, $l->line->taxCode->value, $l->line->vatRateBp], $lines);
    }
}
