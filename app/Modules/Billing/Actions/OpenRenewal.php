<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Billing\Exceptions\NoYearlyFigure;
use App\Modules\Billing\Exceptions\RenewalHeldBack;
use App\Modules\Billing\Exceptions\RenewalSkipped;
use App\Modules\Billing\Support\BillingLocks;
use App\Modules\Billing\Support\CatalogSettings;
use App\Modules\Billing\Support\CheckoutCancellation;
use App\Modules\Billing\Support\HeldPeriod;
use App\Modules\Billing\Support\OpenedCheckout;
use App\Modules\Billing\Support\Quote;
use App\Modules\Billing\Support\QuoteLine;
use App\Modules\Billing\Support\RenewalCheckouts;
use App\Modules\Shared\Support\Cast;
use Illuminate\Support\Facades\DB;
use LogicException;
use stdClass;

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
 * Paying it changes nothing now: the running plan, its price and its period stay as they are, and the
 * period end applies what was paid (the renewal half of the price rule: price_id moves at the period end).
 *
 * Re-run safe. Read first with no lock, then, in one transaction along OpenCheckout's path, the items it
 * names locked, priced again, the subscription locked and read again, priced once more, then its checkouts
 * still waiting: the same renewal already waiting (open, or expired and payable late) → nothing; a plan
 * change open for payment → nothing (it is looked at again on the next pass); any other one (a renewal
 * priced on what no longer holds: the waiting change or a renewal price moved since; an expired plan
 * change) is cancelled, and the renewal opened. Whatever changed between the reads → nothing, next pass.
 *
 * Held back for staff (RenewalHeldBack), nothing written: a yearly ready plan whose price row in force when
 * the period ends has no yearly figure; a custom plan whose commitment ends by the period end while its
 * lines carry a discount beyond their tiers (HeldPeriod keeps that discount, and the commitment's share of
 * it cannot be told apart); a subscription the renewal cannot be priced from.
 */
final readonly class OpenRenewal
{
    /** How many days before a period ends its renewal order is opened. */
    public const int DAYS_AHEAD = 7;

    public function __construct(private OpenCheckout $checkouts) {}

    /**
     * @return OpenedCheckout|null null when nothing was opened on this pass
     *
     * @throws RenewalHeldBack
     * @throws CheckoutRefused zero_total · account_missing · transfer_account_missing · amount_too_large ·
     *                         open_exists · gateway_not_supported
     */
    public function handle(int $subscriptionId, string $locale = 'vi'): ?OpenedCheckout
    {
        $seen = self::due($subscriptionId);
        if ($seen === null || RenewalCheckouts::nextPaid($subscriptionId)) {
            return null;
        }
        $first = self::period($subscriptionId, $seen, $locale);
        $items = [Cast::int($seen['item_id']), ...array_map(static fn (QuoteLine $l): int => $l->itemId, $first->lines)];
        if ($seen['next_item_id'] !== null) {
            $items[] = Cast::int($seen['next_item_id']);
        }
        $codes = array_values(array_map(static fn (mixed $code): string => Cast::string($code),
            DB::table('billing_items')->whereIn('id', array_values(array_unique($items)))->orderBy('id')->pluck('code')->all()));

        try {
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
        } catch (RenewalSkipped) {
            return null;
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
        $replaced = [];
        foreach ($waiting as $checkout) {
            CheckoutCancellation::cancel($locks, null, $checkout, null, 'billing.checkout.replaced');
            $replaced[] = Cast::string($checkout->ulid);
        }

        return ['purpose' => 'renew', 'subscription' => $subscriptionId, 'cycle' => $period->cycle, 'replaced' => $replaced, 'set' => null];
    }

    /**
     * Subscription $subscriptionId as the renewal reads it, when its renewal is due; null otherwise.
     *
     * @return array<string, mixed>|null
     */
    private static function due(int $subscriptionId): ?array
    {
        $row = DB::selectOne(<<<'SQL'
            select s.tenant_id, s.site_id, s.item_id, s.price_id, s.cycle, s.next_item_id, s.next_cycle, s.current_period_end,
                (s.commitment_ends_at is not null and s.commitment_ends_at <= s.current_period_end) as commitment_over
            from subscriptions s
            where s.id = ? and s.kind = 'plan' and s.status = 'active' and not s.cancel_at_period_end and s.site_id is not null
                and s.current_period_end <= now() + make_interval(days => ?)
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
