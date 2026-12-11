<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Exceptions\QuoteRefused;
use App\Modules\Billing\Support\Catalog;
use App\Modules\Billing\Support\Quote;
use App\Modules\Billing\Support\QuoteCatalog;
use App\Modules\Billing\Support\QuoteLine;
use App\Modules\Billing\Support\SiteCatalog;
use App\Modules\Shared\Billing\CheckoutLine;
use App\Modules\Shared\Billing\TaxCode;
use Carbon\CarbonImmutable;

/**
 * The price of a website's plan, worked out by the server from the catalog (billing-pricing-spec §12.8,
 * §13.4.8): never a figure from the browser. Reads only; writes nothing and checks no permission (the
 * Action that opens the checkout does both).
 *
 * A ready plan (plan()) is its price in force, monthly, or yearly at yearly_months × the monthly price.
 *
 * A custom plan (composition(): features × quantity) follows the canvas's PRICING.quote (ai-quota.js:370-394):
 *  - the number of tasks n is the quantity of the features that count as a task (counts_as_task); the
 *    custom_pack group's steps give the discount for n (task_count), the commitment and its cap;
 *  - a composition that is exactly an open plan's components is that plan, at the plan's price;
 *  - otherwise the best price is the lowest of the retail total less the discount for n, and, for each
 *    open plan whose components it holds, that plan's price plus the features left over less the discount
 *    for their own tasks; each rounded DOWN to a number ending in 9 000 ₫;
 *  - the AI it includes is the larger of 5 000 words + 1 000 per task and 5 images + 1 per task (the
 *    ai_costing setting) and the AI of each of those plans;
 *  - the floor is the features' marginal cost (those every plan includes too, as the plans' own floor
 *    counts them) + that AI's cost × 1.5 (§12.2), rounded UP to a number ending in 9 000 ₫; the price is
 *    the best price raised to that floor, never above the retail total rounded down;
 *  - refused when that price is still under the floor (§12.2), or its gross margin is under 60 %: cost =
 *    the features' marginal cost + the AI's cost (fees included, without the × 1.5).
 * The bill has one line per feature at its retail price, the discount shared out over the lines in
 * proportion to their amounts (largest remainder), so the lines add up to the price exactly.
 *
 * Every price, discount step and cost is the one in force at one instant: now (clock_timestamp()), or for a
 * renewal the end of the running period, reading only the rows meant for renewals. A catalog write landing
 * while it reads makes it read again (QuoteCatalog::consistent()).
 */
final class QuoteSiteComposition
{
    /** The most of one feature a composition holds (billing_plan_items.qty). */
    public const int MAX_QTY = 20;

    /** The longest commitment, in months. */
    public const int MAX_COMMITMENT_MONTHS = 36;

    /**
     * The most a retail total, its marginal cost or a plan's price may be (3 billion VND a month): every
     * product below, the discount × a line's amount included, stays within 64 bits.
     */
    private const int MAX_RETAIL_VND = 3_000_000_000;

    public function plan(string $planCode, string $cycle = 'monthly', string $locale = 'vi', ?CarbonImmutable $renewalAt = null): Quote
    {
        self::cycle($cycle);
        [$catalog, $version] = QuoteCatalog::consistent(fn (): SiteCatalog => SiteCatalog::at($renewalAt ?? Catalog::now(), $renewalAt !== null));

        $plan = $catalog->plans[mb_strtolower($planCode)] ?? throw new QuoteRefused(QuoteRefused::UNKNOWN_ITEM, ['items' => [$planCode]]);
        if ($plan['free']) {
            throw new QuoteRefused(QuoteRefused::FREE_PLAN, ['items' => [$plan['code']]]);
        }
        if (! $plan['on_sale']) {
            throw new QuoteRefused(QuoteRefused::NOT_ON_SALE, ['items' => [$plan['code']]]);
        }

        return new Quote([$this->planLine($plan, $cycle, $locale)], $version, $catalog->at, null);
    }

    /**
     * @param  array<array-key, mixed>  $features  feature item code → quantity
     */
    public function composition(array $features, ?int $commitmentMonths = null, string $cycle = 'monthly', string $locale = 'vi', ?CarbonImmutable $renewalAt = null): Quote
    {
        self::cycle($cycle);
        [$catalog, $version] = QuoteCatalog::consistent(fn (): SiteCatalog => SiteCatalog::at($renewalAt ?? Catalog::now(), $renewalAt !== null));
        $price = $this->price($catalog, $features, $commitmentMonths);
        $want = self::wanted($features);

        $line = null;
        if ($price['exact'] !== null) {
            $line = $this->planLine($catalog->plans[mb_strtolower($price['exact'])], $cycle, $locale);
        } elseif ($cycle === 'yearly') {
            // paying a year ahead is a ready plan's offer (yearly_months on its price), not a custom plan's
            throw new QuoteRefused(QuoteRefused::YEARLY_NOT_OFFERED);
        }

        $snapshot = QuoteCatalog::bounded([
            'kind' => 'custom',
            'features' => $want,
            'commitment_months' => $commitmentMonths,
            'cycle' => $cycle,
            'tasks' => $price['tasks'],
            'discount_bp' => $price['tier_bp'],
            'priced_as' => $price['exact'] ?? $price['via'],
            'ai' => ['words' => $price['words'], 'images' => $price['images']],
            'renewal' => $catalog->renewal,
        ]);

        return new Quote($line !== null ? [$line] : $this->featureLines($catalog, $want, $price['price'], $locale), $version, $catalog->at, $snapshot);
    }

    /**
     * The price of a custom composition in $catalog, with what it was worked out from (cost figures
     * included, for staff and tests: never shown to the customer nor recorded on the checkout).
     *
     * @param  array<array-key, mixed>  $features  feature item code → quantity
     * @return array{price: int, retail: int, tasks: int, tier_bp: int, exact: string|null, via: string|null, words: int, images: int, cost: int, ai_cost: int, floor: int}
     *
     * @throws QuoteRefused
     */
    public function price(SiteCatalog $catalog, array $features, ?int $commitmentMonths = null): array
    {
        $want = self::wanted($features);
        if ($commitmentMonths !== null && ($commitmentMonths < 1 || $commitmentMonths > self::MAX_COMMITMENT_MONTHS)) {
            throw new QuoteRefused(QuoteRefused::INVALID, ['field' => 'commitment_months']);
        }

        $retail = 0;
        $cost = $catalog->includedCostVnd;
        $tasks = 0;
        foreach ($want as $code => $qty) {
            $feature = self::feature($catalog, $code);
            $price = $feature['price'];
            if ($price === null) {
                throw new QuoteRefused(QuoteRefused::NOT_PRICED, ['items' => [$feature['code']]]);
            }
            $retail += $price['vnd'] * $qty;
            $cost += $feature['cost'] * $qty;
            $tasks += $feature['task'] ? $qty : 0;
            if ($retail > self::MAX_RETAIL_VND || $cost > self::MAX_RETAIL_VND) {
                throw new QuoteRefused(QuoteRefused::TOO_LARGE);
            }
        }

        foreach ($catalog->plans as $plan) {
            if (self::sellable($plan) && $plan['components'] === $want) {
                $vnd = $plan['price']['vnd'] ?? 0;

                return ['price' => $vnd, 'retail' => $retail, 'tasks' => $tasks, 'tier_bp' => 0, 'exact' => $plan['code'], 'via' => null,
                    'words' => $plan['words'], 'images' => $plan['images'], 'cost' => $cost, 'ai_cost' => 0, 'floor' => 0];
            }
        }

        $ai = $catalog->ai ?? throw new QuoteRefused(QuoteRefused::AI_COSTING_MISSING);
        if ($retail < 9_000) {
            throw new QuoteRefused(QuoteRefused::BELOW_FLOOR, ['rule' => 'floor']);
        }

        $commitment = $commitmentMonths ?? 0;
        $tier = $catalog->steps->discountBp(SiteCatalog::GROUP, ['task_count' => $tasks, 'commitment_months' => $commitment]);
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
                $extraRetail += ($feature['price']['vnd'] ?? 0) * $extra;
                $extraTasks += $feature['task'] ? $extra : 0;
            }
            $extraTier = $catalog->steps->discountBp(SiteCatalog::GROUP, ['task_count' => $extraTasks, 'commitment_months' => $commitment]);
            $candidate = self::end9(($plan['price']['vnd'] ?? 0) * 10_000 + $extraRetail * (10_000 - $extraTier), 10_000);
            if ($candidate < $best) {
                $best = $candidate;
                $via = $plan['code'];
            }
            $words = max($words, $plan['words']);
            $images = max($images, $plan['images']);
        }

        $aiCost = $ai->costVnd($words, $images);
        // twice the floor (§12.2: cost + AI × 1.5), so it stays a whole number
        $floor2 = 2 * $cost + 3 * $aiCost;
        $floor = self::ceilDiv($floor2 - 18_000, 20_000) * 10_000 + 9_000;
        $price = max($best, min($floor, self::end9($retail, 1)));

        if (2 * $price < $floor2) {
            throw new QuoteRefused(QuoteRefused::BELOW_FLOOR, ['rule' => 'floor']);
        }
        // gross margin (price − cost − AI) / price ≥ 60 %
        if (($cost + $aiCost) * 10_000 > $price * 4_000) {
            throw new QuoteRefused(QuoteRefused::BELOW_FLOOR, ['rule' => 'margin']);
        }

        return ['price' => $price, 'retail' => $retail, 'tasks' => $tasks, 'tier_bp' => $tier, 'exact' => null, 'via' => $via,
            'words' => $words, 'images' => $images, 'cost' => $cost, 'ai_cost' => $aiCost, 'floor' => $floor];
    }

    /**
     * The largest number ending in 9 000 ₫ that is at most $numerator / $denominator, and 9 000 ₫ below that
     * (canvas end9, ai-quota.js:371).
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
     * The feature of $code, refused when it cannot be bought.
     *
     * @return array{id: int, code: string, on_sale: bool, included: bool, task: bool, price: array{id: int, vnd: int, yearly_months: int|null, tax_code: string, vat_rate_bp: int}|null, cost: int}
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

    /** @param  array{on_sale: bool, free: bool, price: array<string, mixed>|null}  $plan */
    private static function sellable(array $plan): bool
    {
        return $plan['on_sale'] && ! $plan['free'] && $plan['price'] !== null;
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

    /** @param  array{id: int, code: string, price: array{id: int, vnd: int, yearly_months: int|null, tax_code: string, vat_rate_bp: int}|null}  $plan */
    private function planLine(array $plan, string $cycle, string $locale): QuoteLine
    {
        $price = $plan['price'] ?? throw new QuoteRefused(QuoteRefused::NOT_PRICED, ['items' => [$plan['code']]]);
        $unit = $price['vnd'];
        if ($cycle === 'yearly') {
            $months = $price['yearly_months'] ?? throw new QuoteRefused(QuoteRefused::YEARLY_NOT_OFFERED, ['items' => [$plan['code']]]);
            $unit *= $months;
        }
        $label = QuoteCatalog::labels([$plan['id'] => $plan['code']], $locale)[$plan['id']];

        return new QuoteLine(
            new CheckoutLine($plan['code'], $label, 1, $unit, 0, $unit, TaxCode::from($price['tax_code']), $price['vat_rate_bp']),
            $plan['id'],
            $price['id'],
        );
    }

    /**
     * One line per feature, in item id order, the discount (retail − $price) shared over the lines in
     * proportion to their amounts: each line its whole share rounded down, the VND left over one each to
     * the lines with the largest remainders (the earlier line on a tie). No line's discount passes its
     * amount, and the lines add up to $price.
     *
     * @param  array<string, int>  $want
     * @return list<QuoteLine>
     */
    private function featureLines(SiteCatalog $catalog, array $want, int $price, string $locale): array
    {
        $rows = [];
        foreach ($want as $code => $qty) {
            $feature = $catalog->features[$code];
            $rows[$feature['id']] = [$feature, $qty];
        }
        ksort($rows);

        $retail = 0;
        foreach ($rows as [$feature, $qty]) {
            $retail += ($feature['price']['vnd'] ?? 0) * $qty;
        }
        $discount = $retail - $price;

        $shares = [];
        $remainders = [];
        $given = 0;
        foreach ($rows as $id => [$feature, $qty]) {
            $amount = ($feature['price']['vnd'] ?? 0) * $qty;
            $shares[$id] = intdiv($discount * $amount, $retail);
            $remainders[$id] = ($discount * $amount) % $retail;
            $given += $shares[$id];
        }
        $order = array_keys($remainders);
        usort($order, static fn (int $a, int $b): int => [$remainders[$b], $a] <=> [$remainders[$a], $b]);
        foreach (array_slice($order, 0, $discount - $given) as $id) {
            $shares[$id]++;
        }

        $labels = QuoteCatalog::labels(array_map(static fn (array $row): string => $row[0]['code'], $rows), $locale);
        $lines = [];
        foreach ($rows as $id => [$feature, $qty]) {
            $priceRow = $feature['price'] ?? throw new QuoteRefused(QuoteRefused::NOT_PRICED, ['items' => [$feature['code']]]);
            $amount = $priceRow['vnd'] * $qty;
            $lines[] = new QuoteLine(
                new CheckoutLine($feature['code'], $labels[$id], $qty, $priceRow['vnd'], $shares[$id], $amount - $shares[$id],
                    TaxCode::from($priceRow['tax_code']), $priceRow['vat_rate_bp']),
                $id,
                $priceRow['id'],
            );
        }

        return $lines;
    }
}
