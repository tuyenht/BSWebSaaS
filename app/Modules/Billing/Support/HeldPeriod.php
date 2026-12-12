<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Billing\Exceptions\NoYearlyFigure;
use App\Modules\Shared\Billing\CheckoutLine;
use App\Modules\Shared\Billing\TaxCode;
use App\Modules\Shared\Billing\VatLine;
use App\Modules\Shared\Billing\VatMath;
use App\Modules\Shared\Support\Cast;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use LogicException;
use stdClass;

/**
 * What a running plan subscription pays for its next period, read from what it holds (billing-pricing-spec
 * §5; the room rule on renewals): the one reader the renewal run prices from. Never a quote: no task
 * step, AI costing, `new_only` row or today's catalog price reaches a customer who renews.
 *
 *  - On the custom plan, the lines of the set the next period holds: the next set when a downgrade waits
 *    (next_item_id is the custom plan), else the set in force. Each line keeps its price row, unit price,
 *    discount (with the part its row's tiers take off, tier_saving_vnd) and tax, unless a newer row of its
 *    feature meant for renewals (apply_to `renewal`, after the held row by (effective_from, id), not
 *    cancelled) is in force at current_period_end: then its unit price, tiers and tax are that row's, the
 *    tiers' part is worked out again from them (PriceTiers), and the rest of the discount is kept, capped
 *    at the new tiered amount. A rise only ever comes through such a row, which went through
 *    SchedulePrice's notice rule; it adds the new row's tiered amount for the quantity less the held
 *    row's, nothing else. The set's AI allowance comes with it.
 *  - On a ready plan staying on it: its held price row, or a newer `renewal` row in force at
 *    current_period_end. Moving to another ready plan at the next period (next_item_id): that plan's
 *    price in force at current_period_end, as the renewal run switches price_id to it. Yearly: the
 *    monthly price × the row's yearly_months.
 *
 * Reads only, with no lock: the renewal run reads it, locks the items and the subscription, and reads it
 * again before it writes (the database refuses a line that is not what is held or a newer renewal row).
 */
final readonly class HeldPeriod
{
    /** @var list<VatLine> */
    public array $vat;

    /** @var array{net: int, vat: int, amount: int} */
    public array $totals;

    /**
     * @param  int  $itemId  the plan item the next period is on (the custom plan, or a ready plan)
     * @param  int|null  $setId  the set the lines come from; null for a ready plan
     * @param  list<QuoteLine>  $lines  in ascending item id
     * @param  list<int>  $repriced  the items whose line moves to a newer renewal row
     */
    public function __construct(
        public int $subscriptionId,
        public int $itemId,
        public string $cycle,
        public ?int $setId,
        public array $lines,
        public array $repriced,
        public int $aiWords,
        public int $aiImages,
        public CarbonImmutable $from,
    ) {
        $checkout = array_map(static fn (QuoteLine $line): CheckoutLine => $line->line, $lines);
        $this->vat = VatMath::vatLines($checkout);
        $this->totals = VatMath::totals($checkout);
    }

    /**
     * The next period of the running (active or past due) plan subscription $subscriptionId, labelled in
     * $locale.
     *
     * @throws NoYearlyFigure a yearly ready plan whose price row in force when the period ends has no
     *                        yearly figure
     * @throws LogicException for a subscription that is not a running plan with a period, or holds what
     *                        the database never lets it hold
     */
    public static function forNextPeriod(int $subscriptionId, string $locale = 'vi'): self
    {
        $sub = DB::selectOne(<<<'SQL'
            select s.id, s.item_id, s.price_id, s.cycle, s.next_item_id, s.next_cycle, s.status, s.current_period_end
            from subscriptions s where s.id = ? and s.kind = 'plan'
            SQL, [$subscriptionId]);
        if (! $sub instanceof stdClass || ! in_array($sub->status, ['active', 'past_due'], true) || $sub->current_period_end === null) {
            throw new LogicException("Subscription {$subscriptionId} is not a running plan subscription with a period.");
        }
        $at = CarbonImmutable::parse(Cast::string($sub->current_period_end))->utc();
        $moves = $sub->next_item_id !== null;
        $itemId = Cast::int($moves ? $sub->next_item_id : $sub->item_id);
        $cycle = Cast::string($sub->next_cycle ?? $sub->cycle);
        $item = DB::table('billing_items')->where('id', $itemId)
            ->first(['id', 'code', 'is_composition', 'ai_words_monthly', 'ai_images_monthly']);
        if (! $item instanceof stdClass) {
            throw new LogicException("Item {$itemId} does not exist.");
        }

        if (Cast::bool($item->is_composition)) {
            return self::fromSet($subscriptionId, $itemId, $moves ? 'next' : 'current', $at, $locale);
        }

        return self::fromPrice($subscriptionId, $item, $cycle, $moves && $itemId !== Cast::int($sub->item_id) ? null : Cast::int($sub->price_id), $at, $locale);
    }

    private static function fromSet(int $subscriptionId, int $itemId, string $state, CarbonImmutable $at, string $locale): self
    {
        $set = DB::table('subscription_item_sets')->where('subscription_id', $subscriptionId)->where('state', $state)
            ->first(['id', 'ai_words', 'ai_images']);
        if (! $set instanceof stdClass) {
            throw new LogicException("Subscription {$subscriptionId} holds no {$state} set.");
        }
        $setId = Cast::int($set->id);

        $rows = DB::select(<<<'SQL'
            select l.feature_item_id, i.code, l.qty, l.price_id, l.unit_price_vnd, l.discount_vnd, l.tier_saving_vnd, l.tax_code, l.vat_rate_bp,
                   r.id as renewal_id, r.price_vnd as renewal_vnd, r.tax_code as renewal_tax, r.vat_rate_bp as renewal_rate
            from subscription_items l
            join billing_items i on i.id = l.feature_item_id
            join billing_item_prices h on h.id = l.price_id
            left join lateral (
                select p.id, p.price_vnd, p.tax_code, p.vat_rate_bp
                from billing_item_prices p
                where p.item_id = l.feature_item_id and p.apply_to = 'renewal' and p.cancelled_at is null
                    and p.effective_from <= ?::timestamptz and (p.effective_from, p.id) > (h.effective_from, h.id)
                order by p.effective_from desc, p.id desc
                limit 1
            ) r on true
            where l.set_id = ?
            order by l.feature_item_id
            SQL, [Catalog::at($at), $setId]);
        $rows = array_values(array_filter($rows, static fn (mixed $row): bool => $row instanceof stdClass));
        if ($rows === []) {
            throw new LogicException("Set {$setId} holds no feature.");
        }

        $codes = [];
        foreach ($rows as $row) {
            $codes[Cast::int($row->feature_item_id)] = Cast::string($row->code);
        }
        $labels = QuoteCatalog::labels($codes, $locale);
        $tiers = PriceTiers::of(array_values(array_map(static fn (stdClass $row): int => Cast::int($row->renewal_id),
            array_filter($rows, static fn (stdClass $row): bool => $row->renewal_id !== null))));

        $lines = [];
        $repriced = [];
        foreach ($rows as $row) {
            $feature = Cast::int($row->feature_item_id);
            $qty = Cast::int($row->qty);
            $discount = Cast::int($row->discount_vnd);
            $saving = Cast::int($row->tier_saving_vnd);
            if ($row->renewal_id !== null) {
                $repriced[] = $feature;
                $priceId = Cast::int($row->renewal_id);
                $unit = Cast::int($row->renewal_vnd);
                $tiered = PriceTiers::amount($unit, $tiers[$priceId] ?? [], $qty)
                    ?? throw new LogicException("Price {$priceId} is quoted by hand at {$qty} units.");
                $discount = min($discount - $saving, $tiered) + $unit * $qty - $tiered;
                $saving = $unit * $qty - $tiered;
                $tax = Cast::string($row->renewal_tax);
                $rate = Cast::int($row->renewal_rate);
            } else {
                $priceId = Cast::int($row->price_id);
                $unit = Cast::int($row->unit_price_vnd);
                $tax = Cast::string($row->tax_code);
                $rate = Cast::int($row->vat_rate_bp);
            }
            $lines[] = new QuoteLine(
                new CheckoutLine($codes[$feature], $labels[$feature], $qty, $unit, $discount, $unit * $qty - $discount, TaxCode::from($tax), $rate),
                $feature,
                $priceId,
                $saving,
            );
        }

        return new self($subscriptionId, $itemId, 'monthly', $setId, $lines, $repriced, Cast::int($set->ai_words), Cast::int($set->ai_images), $at);
    }

    /** A ready plan: $heldPriceId kept unless a newer renewal row is in force at $at; null = the price in force at $at. */
    private static function fromPrice(int $subscriptionId, stdClass $item, string $cycle, ?int $heldPriceId, CarbonImmutable $at, string $locale): self
    {
        $itemId = Cast::int($item->id);
        $price = self::readyPrice($itemId, $heldPriceId, $at);
        $repriced = $heldPriceId !== null && Cast::int($price->id) !== $heldPriceId ? [$itemId] : [];

        $unit = Cast::int($price->price_vnd);
        if ($cycle === 'yearly') {
            $months = $price->yearly_months ?? throw new NoYearlyFigure(Cast::int($price->id));
            $unit *= Cast::int($months);
        }
        $code = Cast::string($item->code);
        $label = QuoteCatalog::labels([$itemId => $code], $locale)[$itemId];
        $line = new QuoteLine(
            new CheckoutLine($code, $label, 1, $unit, 0, $unit, TaxCode::from(Cast::string($price->tax_code)), Cast::int($price->vat_rate_bp)),
            $itemId,
            Cast::int($price->id),
        );

        return new self($subscriptionId, $itemId, $cycle, null, [$line], $repriced,
            Cast::int($item->ai_words_monthly), Cast::int($item->ai_images_monthly), $at);
    }

    /**
     * The price row a ready plan $itemId's next period is priced at (id, price_vnd, yearly_months, tax_code,
     * vat_rate_bp): staying on it, its held row $heldPriceId unless a newer row meant for renewals is in force
     * at $at (the period's end); moving to it ($heldPriceId null), its row in force at $at.
     *
     * @throws LogicException when it has none
     */
    public static function readyPrice(int $itemId, ?int $heldPriceId, CarbonImmutable $at): stdClass
    {
        $query = DB::table('billing_item_prices as p')->where('p.item_id', $itemId)->whereNull('p.cancelled_at')
            ->where('p.effective_from', '<=', Catalog::at($at));
        if ($heldPriceId !== null) {
            $held = DB::table('billing_item_prices')->where('id', $heldPriceId)->first(['id', 'effective_from']);
            if (! $held instanceof stdClass) {
                throw new LogicException("Price {$heldPriceId} does not exist.");
            }
            $query->where('p.apply_to', 'renewal')
                ->whereRaw('(p.effective_from, p.id) > (?::timestamptz, ?)', [Cast::string($held->effective_from), $heldPriceId]);
        }
        $price = $query->orderByDesc('p.effective_from')->orderByDesc('p.id')
            ->first(['p.id', 'p.price_vnd', 'p.yearly_months', 'p.tax_code', 'p.vat_rate_bp']);
        if (! $price instanceof stdClass && $heldPriceId !== null) {
            $price = DB::table('billing_item_prices')->where('id', $heldPriceId)->first(['id', 'price_vnd', 'yearly_months', 'tax_code', 'vat_rate_bp']);
        }

        return $price instanceof stdClass ? $price
            : throw new LogicException("Item {$itemId} has no price in force at {$at->toIso8601String()}.");
    }
}
