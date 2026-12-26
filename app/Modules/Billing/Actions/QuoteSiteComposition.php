<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Exceptions\QuoteRefused;
use App\Modules\Billing\Support\Catalog;
use App\Modules\Billing\Support\LargestRemainder;
use App\Modules\Billing\Support\PriceTiers;
use App\Modules\Billing\Support\Quote;
use App\Modules\Billing\Support\QuoteCatalog;
use App\Modules\Billing\Support\QuoteLine;
use App\Modules\Billing\Support\SiteCatalog;
use App\Modules\Shared\Billing\CheckoutLine;
use App\Modules\Shared\Billing\TaxCode;

/**
 * The price of a website's plan, worked out by the server from the catalog (billing-pricing-spec §12.8,
 * §13.4.8): never a figure from the browser. Reads only; writes nothing and checks no permission (the
 * Action that opens the checkout does both).
 *
 * A ready plan (plan()) is its price in force, monthly, or yearly at yearly_months × the monthly price.
 *
 * A custom plan (composition(): features × quantity) follows the canvas's PRICING.quote (ai-quota.js:362-397):
 *  - a feature's retail amount for a quantity is its price row's tiered amount (PriceTiers; the canvas's
 *    featPrice): 3 extra languages at 199 000 ₫ with a tier from the 2nd at 149 000 ₫ are 497 000 ₫;
 *  - it holds exactly one website base, one unit of one feature whose composition_role is `base` (the
 *    canvas's «Nền website · chọn một»); none, two or two of one are refused;
 *  - the number of tasks n is the quantity of the features whose composition_role is `task`; the
 *    custom_pack group's steps give the discount for n (task_count), for the commitment when one is
 *    asked (commitment_months: a commitment is one the group offers a step for) and its cap;
 *  - a composition that is exactly an open plan's components is that plan, at the plan's price, with no
 *    commitment (the snapshot records none: the plan's price takes no commitment step);
 *  - a commitment is recorded only when it lowers the price: one whose discount the floor or the cap took
 *    away binds nobody, so the snapshot records none (and the subscription opened from it none);
 *  - a plan sold by quote only is ordered in no way here: neither as that plan (a composition that is exactly
 *    it is refused, telling so), nor as the plan another one is priced through;
 *  - otherwise the best price is the lowest of the retail total less the discount for n, and, for each
 *    open plan whose components it holds, that plan's price plus the features left over (their tiered
 *    amount counted from their first unit again) less the discount for their own tasks; each rounded
 *    DOWN to a number ending in 9 000 ₫; the snapshot records the
 *    discount step of the path that gave it (0 through a plan whose extras reach no step), and
 *    floor_raised when the floor below raised that price;
 *  - the AI it includes is the larger of 5 000 words + 1 000 per task and 5 images + 1 per task (the
 *    ai_costing setting) and the AI of each of those plans;
 *  - the floor is the features' marginal cost (those every plan includes too, as the plans' own floor
 *    counts them) + that AI's cost × 1.5 (§12.2), rounded UP to a number ending in 9 000 ₫; the price is
 *    the best price raised to that floor, never above the retail total rounded down;
 *  - refused when that price is still under the floor (§12.2), or its gross margin is under 60 %: cost =
 *    the features' marginal cost + the AI's cost (fees included, without the × 1.5); sold() is the one
 *    quote that is not (what a website holds already: the floor guards a new sale).
 * The bill has one line per feature at its price row's unit price × quantity; each line's discount is what
 * its tiers take off (its tier saving) plus its share of the rest (the tiered retail total less the price),
 * shared out over the lines in proportion to their tiered amounts (largest remainder), so the lines add
 * up to the price exactly.
 *
 * Every price, discount step and cost is the one a new buyer gets at one instant, now (clock_timestamp()).
 * A catalog write landing while it reads makes it read again (QuoteCatalog::consistent()).
 *
 * For a new sale or a plan change only. A renewal is not quoted here: it prices from the rows the
 * subscription holds (billing-pricing-spec §5), which these new-sale rules would raise without notice.
 */
final class QuoteSiteComposition
{
    /** The most of one feature a composition holds (billing_plan_items.qty). */
    public const int MAX_QTY = 20;

    /** The most of a price its cost may be: what is left is the gross margin a new sale keeps. */
    public const int MAX_COST_BP = 4_000;

    /** The longest commitment, in months. */
    public const int MAX_COMMITMENT_MONTHS = 36;

    /**
     * The most a retail total, its marginal cost or a plan's price may be (3 billion VND a month): every
     * product below, the discount × a line's amount included, stays within 64 bits.
     */
    private const int MAX_RETAIL_VND = 3_000_000_000;

    public function plan(string $planCode, string $cycle = 'monthly', string $locale = 'vi'): Quote
    {
        self::cycle($cycle);
        [$catalog, $version] = QuoteCatalog::consistent(fn (): SiteCatalog => SiteCatalog::at(Catalog::now()));

        $plan = $catalog->plans[mb_strtolower($planCode)] ?? throw new QuoteRefused(QuoteRefused::UNKNOWN_ITEM, ['items' => [$planCode]]);
        if ($plan['free']) {
            throw new QuoteRefused(QuoteRefused::FREE_PLAN, ['items' => [$plan['code']]]);
        }
        if (! $plan['on_sale'] || $plan['quote_only']) {
            throw new QuoteRefused(QuoteRefused::NOT_ON_SALE, ['items' => [$plan['code']]]);
        }

        return new Quote([$this->planLine($plan, $cycle, $locale)], $version, $catalog->at, null);
    }

    /**
     * @param  array<array-key, mixed>  $features  feature item code → quantity
     */
    public function composition(array $features, ?int $commitmentMonths = null, string $cycle = 'monthly', string $locale = 'vi'): Quote
    {
        self::cycle($cycle);
        [$catalog, $version] = QuoteCatalog::consistent(fn (): SiteCatalog => SiteCatalog::at(Catalog::now()));

        return $this->compose($catalog, $version, $features, $commitmentMonths, $cycle, $locale, true);
    }

    /**
     * The custom plan of $features a website holds already, as composition() quotes it today, but never
     * refused under the floor or the 60 % margin: those guard a new sale, and what it holds is sold (a cost
     * risen since must not keep it from taking more). Nor is it raised to the floor: the price is the best
     * the discount steps and the ready plans give, which no cost moves, so a cost risen on what is held
     * never makes what an add-on adds cheaper. Only to price what an add-on adds (ChangeSitePlan: today's
     * quote of the new composition, which keeps the raise and both checks, less this one); never a price the
     * customer pays as it stands.
     *
     * @param  array<array-key, mixed>  $features  feature item code → quantity
     */
    public function sold(array $features, ?int $commitmentMonths = null, string $cycle = 'monthly', string $locale = 'vi'): Quote
    {
        self::cycle($cycle);
        [$catalog, $version] = QuoteCatalog::consistent(fn (): SiteCatalog => SiteCatalog::at(Catalog::now()));

        return $this->compose($catalog, $version, $features, $commitmentMonths, $cycle, $locale, false);
    }

    /**
     * The custom plan of $features as a website holding some of them has it from its next period (fewer
     * features, SchedulePlanChange), monthly: a feature in $held keeps the price row its line holds (unit,
     * tiers, tax), whatever row is in force today and even off sale; everything else is as composition()
     * works it out now, the task-count step of the new number of tasks, the plans it may go through and the
     * floor included. $commitmentMonths is the commitment still running when that period starts; one the
     * catalog no longer offers a step for gives no discount (it is still held, never refused).
     *
     * @param  array<array-key, mixed>  $features  feature item code → quantity
     * @param  array<string, array{id: int, vnd: int, yearly_months: int|null, tax_code: string, vat_rate_bp: int, tiers: list<array{from: int, vnd: int|null}>}>  $held  lower-case code → the held price row
     */
    public function held(array $features, array $held, ?int $commitmentMonths, string $locale = 'vi'): Quote
    {
        [$catalog, $version] = QuoteCatalog::consistent(fn (): SiteCatalog => SiteCatalog::at(Catalog::now()));
        $priced = $catalog->features;
        foreach ($held as $code => $row) {
            if (isset($priced[$code])) {
                $priced[$code]['price'] = $row;
                $priced[$code]['on_sale'] = true;
            }
        }
        $catalog = new SiteCatalog($priced, $catalog->plans, $catalog->includedCostVnd, $catalog->steps, $catalog->ai, $catalog->at);
        if ($commitmentMonths !== null && ! in_array($commitmentMonths, $catalog->steps->commitments([SiteCatalog::GROUP]), true)) {
            $commitmentMonths = null;
        }

        return $this->compose($catalog, $version, $features, $commitmentMonths, 'monthly', $locale, true);
    }

    /**
     * @param  array<array-key, mixed>  $features  feature item code → quantity
     */
    private function compose(SiteCatalog $catalog, int $version, array $features, ?int $commitmentMonths, string $cycle, string $locale, bool $floorChecked): Quote
    {
        $price = $this->price($catalog, $features, $commitmentMonths, $floorChecked);
        $want = self::wanted($features);

        $line = null;
        if ($price['exact'] !== null) {
            $line = $this->planLine($catalog->plans[mb_strtolower($price['exact'])], $cycle, $locale);
        } elseif ($cycle === 'yearly') {
            // paying a year ahead is a ready plan's offer (yearly_months on its price), not a custom plan's
            throw new QuoteRefused(QuoteRefused::YEARLY_NOT_OFFERED);
        }

        // a ready plan's price takes no commitment step: the composition that is exactly one binds nobody; nor
        // does a commitment that lowers nothing (the floor or the cap took its discount away)
        $binds = $commitmentMonths !== null && $commitmentMonths !== 0 && $price['exact'] === null
            && $price['price'] < $this->price($catalog, $features, null, $floorChecked)['price'];

        $snapshot = QuoteCatalog::bounded([
            'kind' => 'custom',
            'features' => $want,
            'commitment_months' => $binds ? $commitmentMonths : null,
            'cycle' => $cycle,
            'tasks' => $price['tasks'],
            'discount_bp' => $price['tier_bp'],
            'priced_as' => $price['exact'] ?? $price['via'],
            'floor_raised' => $price['floor_raised'],
            'ai' => ['words' => $price['words'], 'images' => $price['images']],
        ]);

        return new Quote($line !== null ? [$line] : $this->featureLines($catalog, $want, $price['price'], $locale), $version, $catalog->at, $snapshot);
    }

    /**
     * The price of a custom composition in $catalog, with what it was worked out from (cost figures
     * included, for staff and tests: never shown to the customer nor recorded on the checkout). tier_bp is
     * the discount step of the path the price came through; floor_raised whether the price was raised to
     * the floor above it (the bill then shows the final amount, never a percent worked back from tier_bp).
     * A commitment of 0 or null is none. With $floorChecked false (sold() only) a price under the floor or the
     * 60 % margin is returned, not refused, and is never raised to the floor (floor_raised is then false).
     *
     * @param  array<array-key, mixed>  $features  feature item code → quantity
     * @return array{price: int, retail: int, tasks: int, tier_bp: int, exact: string|null, via: string|null, words: int, images: int, cost: int, ai_cost: int, floor: int, floor_raised: bool}
     *
     * @throws QuoteRefused
     */
    public function price(SiteCatalog $catalog, array $features, ?int $commitmentMonths = null, bool $floorChecked = true): array
    {
        $want = self::wanted($features);
        $commitment = $commitmentMonths ?? 0;
        if ($commitment !== 0 && ($commitment < 1 || $commitment > self::MAX_COMMITMENT_MONTHS
            || ! in_array($commitment, $catalog->steps->commitments([SiteCatalog::GROUP]), true))) {
            throw new QuoteRefused(QuoteRefused::INVALID, ['field' => 'commitment_months']);
        }

        $retail = 0;
        $cost = $catalog->includedCostVnd;
        $tasks = 0;
        $bases = 0;
        foreach ($want as $code => $qty) {
            $feature = self::feature($catalog, $code);
            $price = $feature['price'];
            if ($price === null) {
                throw new QuoteRefused(QuoteRefused::NOT_PRICED, ['items' => [$feature['code']]]);
            }
            $retail += self::amount($feature, $qty);
            $cost += $feature['cost'] * $qty;
            $tasks += $feature['role'] === 'task' ? $qty : 0;
            $bases += $feature['role'] === 'base' ? $qty : 0;
            if ($retail > self::MAX_RETAIL_VND || $cost > self::MAX_RETAIL_VND) {
                throw new QuoteRefused(QuoteRefused::TOO_LARGE);
            }
        }
        if ($bases !== 1) {
            throw new QuoteRefused(QuoteRefused::ONE_BASE);
        }

        foreach ($catalog->plans as $plan) {
            if ($floorChecked && $plan['on_sale'] && ! $plan['free'] && $plan['quote_only'] && $plan['components'] === $want) {
                // what a website holds already is only priced, never sold again: it is no refusal there
                throw new QuoteRefused(QuoteRefused::QUOTE_ONLY, ['items' => [$plan['code']]]);
            }
            if (self::sellable($plan) && $plan['components'] === $want) {
                $vnd = $plan['price']['vnd'] ?? 0;

                return ['price' => $vnd, 'retail' => $retail, 'tasks' => $tasks, 'tier_bp' => 0, 'exact' => $plan['code'], 'via' => null,
                    'words' => $plan['words'], 'images' => $plan['images'], 'cost' => $cost, 'ai_cost' => 0, 'floor' => 0, 'floor_raised' => false];
            }
        }

        $ai = $catalog->ai ?? throw new QuoteRefused(QuoteRefused::AI_COSTING_MISSING);
        if ($retail < 9_000) {
            throw new QuoteRefused(QuoteRefused::BELOW_FLOOR, ['rule' => 'floor']);
        }

        $reached = static fn (int $n): array => $commitment === 0 ? ['task_count' => $n] : ['task_count' => $n, 'commitment_months' => $commitment];
        $tier = $catalog->steps->discountBp(SiteCatalog::GROUP, $reached($tasks));
        $best = self::end9($retail * (10_000 - $tier), 10_000);
        $via = null;
        ['words' => $words, 'images' => $images] = $ai->allowance($tasks);

        foreach ($catalog->plans as $plan) {
            if (! self::sellable($plan) || $plan['components'] === [] || ($plan['price']['vnd'] ?? 0) > self::MAX_RETAIL_VND
                || ! self::holds($want, $plan['components'])) {
                // a plan priced above the bound costs more than the retail total already does
                continue;
            }
            $extraRetail = 0;
            $extraTasks = 0;
            foreach ($want as $code => $qty) {
                $extra = $qty - ($plan['components'][$code] ?? 0);
                $feature = $catalog->features[$code];
                $extraRetail += self::amount($feature, $extra);
                $extraTasks += $feature['role'] === 'task' ? $extra : 0;
            }
            $extraTier = $catalog->steps->discountBp(SiteCatalog::GROUP, $reached($extraTasks));
            $candidate = self::end9(($plan['price']['vnd'] ?? 0) * 10_000 + $extraRetail * (10_000 - $extraTier), 10_000);
            if ($candidate < $best) {
                $best = $candidate;
                $via = $plan['code'];
                $tier = $extraTier;
            }
            $words = max($words, $plan['words']);
            $images = max($images, $plan['images']);
        }

        $aiCost = $ai->costVnd($words, $images);
        // twice the floor (§12.2: cost + AI × 1.5), so it stays a whole number
        $floor2 = 2 * $cost + 3 * $aiCost;
        $floor = self::ceilDiv($floor2 - 18_000, 20_000) * 10_000 + 9_000;
        // the raise is part of the floor check: sold() takes the price as it stands, so a cost risen on what
        // is held never lifts the held quote an add-on subtracts (the add-on would come out cheaper)
        $price = $floorChecked ? max($best, min($floor, self::end9($retail, 1))) : $best;

        if ($floorChecked && 2 * $price < $floor2) {
            throw new QuoteRefused(QuoteRefused::BELOW_FLOOR, ['rule' => 'floor']);
        }
        // gross margin (price − cost − AI) / price ≥ 60 %
        if ($floorChecked && ($cost + $aiCost) * 10_000 > $price * self::MAX_COST_BP) {
            throw new QuoteRefused(QuoteRefused::BELOW_FLOOR, ['rule' => 'margin']);
        }

        return ['price' => $price, 'retail' => $retail, 'tasks' => $tasks, 'tier_bp' => $tier, 'exact' => null, 'via' => $via,
            'words' => $words, 'images' => $images, 'cost' => $cost, 'ai_cost' => $aiCost, 'floor' => $floor, 'floor_raised' => $price > $best];
    }

    /**
     * What a month of $features is with tax, as composition() quotes it, from $price, what price() gave for them
     * in the same $catalog. Reads nothing.
     *
     * @param  array<array-key, mixed>  $features  feature item code → quantity
     * @param  array{price: int, exact: string|null, ...}  $price
     */
    public function totalVnd(SiteCatalog $catalog, array $features, array $price): int
    {
        $lines = $price['exact'] !== null
            ? [$this->planLine($catalog->plans[mb_strtolower($price['exact'])], 'monthly', null)]
            : $this->featureLines($catalog, self::wanted($features), $price['price'], null);

        return (new Quote($lines, 0, $catalog->at, null))->totals['amount'];
    }

    /**
     * The largest number ending in 9 000 ₫ that is at most $numerator / $denominator, and 9 000 ₫ below that
     * (canvas end9, ai-quota.js:372).
     */
    public static function end9(int $numerator, int $denominator): int
    {
        if ($numerator < 9_000 * $denominator) {
            return 9_000;
        }

        return intdiv($numerator - 9_000 * $denominator, 10_000 * $denominator) * 10_000 + 9_000;
    }

    /** ⌈$a / $b⌉ for $b > 0. */
    private static function ceilDiv(int $a, int $b): int
    {
        return $a >= 0 ? intdiv($a + $b - 1, $b) : -intdiv(-$a, $b);
    }

    /**
     * The composition asked for: lower-case code → quantity, sorted by code, each quantity 1..MAX_QTY.
     *
     * @param  array<array-key, mixed>  $features
     * @return array<string, int>
     */
    private static function wanted(array $features): array
    {
        if ($features === []) {
            throw new QuoteRefused(QuoteRefused::EMPTY);
        }
        $want = [];
        foreach ($features as $code => $qty) {
            $key = mb_strtolower((string) $code);
            if (! is_int($qty) || $qty < 1 || $qty > self::MAX_QTY || isset($want[$key])) {
                throw new QuoteRefused(QuoteRefused::INVALID, ['items' => [(string) $code]]);
            }
            $want[$key] = $qty;
        }
        ksort($want, SORT_STRING);

        return $want;
    }

    /**
     * What $qty units of $feature cost at its price row's tiers (0 with no price row: refused before
     * anything is sold at it); refused when the quantity reaches a tier quoted by hand (only a service has
     * one: the database refuses it on a feature).
     *
     * @param  array{code: string, price: array{vnd: int, tiers: list<array{from: int, vnd: int|null}>}|null}  $feature
     */
    private static function amount(array $feature, int $qty): int
    {
        if ($feature['price'] === null) {
            return 0;
        }

        return PriceTiers::amount($feature['price']['vnd'], $feature['price']['tiers'], $qty)
            ?? throw new QuoteRefused(QuoteRefused::NOT_ON_SALE, ['items' => [$feature['code']]]);
    }

    /**
     * The feature of $code, refused when it cannot be bought.
     *
     * @return array{id: int, code: string, on_sale: bool, included: bool, role: 'base'|'task'|'other', price: array{id: int, vnd: int, yearly_months: int|null, tax_code: string, vat_rate_bp: int, tiers: list<array{from: int, vnd: int|null}>}|null, cost: int}
     */
    private static function feature(SiteCatalog $catalog, string $code): array
    {
        $feature = $catalog->features[$code] ?? throw new QuoteRefused(QuoteRefused::UNKNOWN_ITEM, ['items' => [$code]]);
        if ($feature['included']) {
            throw new QuoteRefused(QuoteRefused::INCLUDED_EVERYWHERE, ['items' => [$feature['code']]]);
        }
        if (! $feature['on_sale']) {
            throw new QuoteRefused(QuoteRefused::NOT_ON_SALE, ['items' => [$feature['code']]]);
        }

        return $feature;
    }

    /**
     * Whether a ready plan is sold at its price, to whoever orders it.
     *
     * @param  array{on_sale: bool, quote_only: bool, free: bool, price: array<string, mixed>|null, ...}  $plan
     */
    public static function sellable(array $plan): bool
    {
        return $plan['on_sale'] && ! $plan['quote_only'] && ! $plan['free'] && $plan['price'] !== null;
    }

    /**
     * @param  array<string, int>  $want
     * @param  array<string, int>  $components
     */
    private static function holds(array $want, array $components): bool
    {
        foreach ($components as $code => $qty) {
            if (($want[$code] ?? 0) < $qty) {
                return false;
            }
        }

        return true;
    }

    private static function cycle(string $cycle): void
    {
        if ($cycle !== 'monthly' && $cycle !== 'yearly') {
            throw new QuoteRefused(QuoteRefused::INVALID, ['field' => 'cycle']);
        }
    }

    /** @param  array{id: int, code: string, price: array{id: int, vnd: int, yearly_months: int|null, tax_code: string, vat_rate_bp: int, tiers: list<array{from: int, vnd: int|null}>}|null}  $plan */
    private function planLine(array $plan, string $cycle, ?string $locale): QuoteLine
    {
        $price = $plan['price'] ?? throw new QuoteRefused(QuoteRefused::NOT_PRICED, ['items' => [$plan['code']]]);
        $unit = $price['vnd'];
        if ($cycle === 'yearly') {
            $months = $price['yearly_months'] ?? throw new QuoteRefused(QuoteRefused::YEARLY_NOT_OFFERED, ['items' => [$plan['code']]]);
            $unit *= $months;
        }
        $label = $locale === null ? $plan['code'] : QuoteCatalog::labels([$plan['id'] => $plan['code']], $locale)[$plan['id']];

        return new QuoteLine(
            new CheckoutLine($plan['code'], $label, 1, $unit, 0, $unit, TaxCode::from($price['tax_code']), $price['vat_rate_bp']),
            $plan['id'],
            $price['id'],
        );
    }

    /**
     * One line per feature, in item id order, at its price row's unit price × quantity. Its discount is its
     * tier saving (unit × quantity less the tiered amount) plus its share of the rest, the tiered retail
     * total less $price, shared over the lines in proportion to their tiered amounts: each line its whole
     * share rounded down, the VND left over one each to the lines with the largest remainders (the earlier
     * line on a tie). No line's discount passes its amount, and the lines add up to $price.
     *
     * @param  array<string, int>  $want
     * @param  string|null  $locale  null: each line is named by its code, and nothing is read
     * @return list<QuoteLine>
     */
    private function featureLines(SiteCatalog $catalog, array $want, int $price, ?string $locale): array
    {
        $rows = [];
        foreach ($want as $code => $qty) {
            $feature = $catalog->features[$code];
            $rows[$feature['id']] = [$feature, $qty];
        }
        ksort($rows);

        $retail = 0;
        $tiered = [];
        foreach ($rows as $id => [$feature, $qty]) {
            $tiered[$id] = self::amount($feature, $qty);
            $retail += $tiered[$id];
        }
        $shares = LargestRemainder::share($retail - $price, $tiered);

        $codes = array_map(static fn (array $row): string => $row[0]['code'], $rows);
        $labels = $locale === null ? $codes : QuoteCatalog::labels($codes, $locale);
        $lines = [];
        foreach ($rows as $id => [$feature, $qty]) {
            $priceRow = $feature['price'] ?? throw new QuoteRefused(QuoteRefused::NOT_PRICED, ['items' => [$feature['code']]]);
            $amount = $priceRow['vnd'] * $qty;
            $saving = $amount - $tiered[$id];
            $lines[] = new QuoteLine(
                new CheckoutLine($feature['code'], $labels[$id], $qty, $priceRow['vnd'], $saving + $shares[$id], $tiered[$id] - $shares[$id],
                    TaxCode::from($priceRow['tax_code']), $priceRow['vat_rate_bp']),
                $id,
                $priceRow['id'],
                $saving,
            );
        }

        return $lines;
    }
}
