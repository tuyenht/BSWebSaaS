<?php

use App\Modules\Billing\Support\LargestRemainder;
use App\Modules\Billing\Support\PromotionOffer;
use App\Modules\Billing\Support\PromotionPrice;
use App\Modules\Billing\Support\PromotionPricing;
use App\Modules\Billing\Support\Quote;
use App\Modules\Billing\Support\QuoteLine;
use App\Modules\Shared\Billing\CheckoutLine;
use App\Modules\Shared\Billing\TaxCode;
use Carbon\CarbonImmutable;

/*
 * What a promotion takes off a quote (PromotionPricing), with nothing read: the benefit that reaches each
 * line, the percent and the amount, the ceiling of an amount, the floor of a plan, the shares that add up to
 * the đồng, and the tax worked out on what is left.
 */

/** A line of item $id: $qty × $unit less $off, of which the tiers took $tier. */
function ppLine(int $id, int $unit, int $qty = 1, int $off = 0, int $tier = 0, int $rate = 1000): QuoteLine
{
    return new QuoteLine(new CheckoutLine("item.{$id}", "Mục {$id}", $qty, $unit, $off, $unit * $qty - $off, TaxCode::Vat, $rate), $id, $id * 10, $tier);
}

function ppQuote(QuoteLine ...$lines): Quote
{
    return new Quote(array_values($lines), 7, CarbonImmutable::parse('2026-12-24T00:00:00Z'), ['kind' => 'order']);
}

/** @param array<int|string, array{0: string, 1: int}> $benefits item id ('' for every plan) => percent or amount */
function ppOffer(array $benefits, string $name = 'Chào hè', bool $neededApproval = true, bool $hasLegalBasis = true): PromotionOffer
{
    $list = [];
    foreach ($benefits as $item => [$kind, $n]) {
        $list[] = ['item' => $item === '' ? null : (int) $item, 'percent_bp' => $kind === 'percent' ? $n : null, 'amount_vnd' => $kind === 'amount' ? $n : null];
    }

    return new PromotionOffer(1, 2, $name, 'HE2027', '2026-12-01T00:00:00.000000+00:00', null, $neededApproval, $hasLegalBasis, $list);
}

const PP_PLAN = ['id' => 1, 'code' => 'plan.biz'];

const PP_CUSTOM = ['id' => 99, 'code' => 'plan.custom'];

/** @return list<array{0: int, 1: int, 2: int}> each line's promotion discount, whole discount and net */
function ppLines(PromotionPrice $price): array
{
    return array_map(static fn (QuoteLine $l): array => [$l->promotionDiscountVnd, $l->line->discountVnd, $l->line->netVnd], $price->quote->lines);
}

it('takes a percent off the net, rounded half up once, and works the tax out on what is left', function (int $rate): void {
    $price = PromotionPricing::apply(ppOffer(['' => ['percent', 2_000]]), ppQuote(ppLine(1, 299_003, rate: $rate)), PP_PLAN, 0, 5_000, 5_000);

    expect($price)->not->toBeNull()
        ->and(ppLines($price))->toBe([[59_801, 59_801, 239_202]])                                      // 59 800.6
        ->and($price->discountVnd)->toBe(59_801)
        ->and($price->quote->totals)->toBe(['net' => 239_202, 'vat' => $vat = intdiv(239_202 * $rate + 5_000, 10_000), 'amount' => 239_202 + $vat])
        ->and($price->quote->pricingVersion)->toBe(7)
        ->and($price->quote->composition)->toBe(['kind' => 'order'])
        ->and($price->items)->toBe([['item' => 'plan.biz', 'percent_bp' => 2_000, 'discount_vnd' => 59_801]]);
})->with([800, 1_000]);

it('comes after the quantity step of a service, and leaves the tiers part and the unit price as they are', function (): void {
    // 60 × 120 000 less 10 % = 6 480 000; then 20 %
    $price = PromotionPricing::apply(ppOffer([5 => ['percent', 2_000]]), ppQuote(ppLine(5, 120_000, 60, 720_000, 100_000)), null, 0, 5_000, 5_000);

    expect(ppLines($price))->toBe([[1_296_000, 2_016_000, 5_184_000]])
        ->and($price->quote->lines[0]->tierSavingVnd)->toBe(100_000)
        ->and($price->quote->lines[0]->line->unitPriceVnd)->toBe(120_000)
        ->and($price->quote->lines[0]->priceId)->toBe(50);
});

it('gives each service its own benefit: one free, another a fifth off, a third nothing', function (): void {
    $price = PromotionPricing::apply(ppOffer([5 => ['percent', 10_000], 6 => ['percent', 2_000]]),
        ppQuote(ppLine(5, 1_990_000), ppLine(6, 120_000, 60, 720_000), ppLine(7, 300_000)), null, 0, 5_000, 5_000);

    expect(ppLines($price))->toBe([[1_990_000, 1_990_000, 0], [1_296_000, 2_016_000, 5_184_000], [0, 0, 300_000]])
        ->and($price->discountVnd)->toBe(3_286_000)
        ->and(array_column($price->items, 'item'))->toBe(['item.5', 'item.6']);
});

it('reaches a plan by its own benefit before the one for every plan, which never reaches a service', function (): void {
    $offer = ppOffer(['' => ['percent', 1_000], 1 => ['percent', 3_000]]);

    expect(PromotionPricing::apply($offer, ppQuote(ppLine(1, 100_000)), PP_PLAN, 0, 5_000, 5_000)?->discountVnd)->toBe(30_000)
        ->and(PromotionPricing::apply($offer, ppQuote(ppLine(2, 100_000)), ['id' => 2, 'code' => 'plan.ind'], 0, 5_000, 5_000)?->discountVnd)->toBe(10_000)
        ->and(PromotionPricing::apply($offer, ppQuote(ppLine(2, 100_000)), null, 0, 5_000, 5_000))->toBeNull()
        ->and(PromotionPricing::apply(ppOffer([3 => ['percent', 3_000]]), ppQuote(ppLine(1, 100_000)), PP_PLAN, 0, 5_000, 5_000))->toBeNull();
});

it('takes an amount once whatever the quantity, and stops it at the ceiling, rounded down', function (): void {
    $off = fn (int $amount, int $ceiling, QuoteLine $line): ?int => PromotionPricing::apply(ppOffer([5 => ['amount', $amount]]), ppQuote($line), null, 0, $ceiling, 5_000)?->discountVnd;

    expect($off(100_000, 5_000, ppLine(5, 120_000, 3)))->toBe(100_000)
        ->and($off(100_000, 5_000, ppLine(5, 200_000)))->toBe(100_000)                                 // exactly half
        ->and($off(100_000, 5_000, ppLine(5, 199_999)))->toBe(99_999)                                  // half is 99 999.5
        ->and($off(1_000_000, 3_000, ppLine(5, 200_000)))->toBe(60_000)
        ->and($off(1_000_000, 10_000, ppLine(5, 200_000)))->toBe(200_000)
        ->and($off(1_000_000, 0, ppLine(5, 200_000)))->toBeNull();
});

it('holds each kind of benefit to its own numbers', function (bool $percent, bool $neededApproval, bool $hasLegalBasis, int $ceiling, int $approvalOver, int $most): void {
    expect(PromotionPricing::mostBp(ppOffer([], neededApproval: $neededApproval, hasLegalBasis: $hasLegalBasis), $percent, $ceiling, $approvalOver))->toBe($most);
})->with([
    // percent?, needed approval?, legal basis?, ceiling, approval threshold => the highest percent
    'an amount approved by a person' => [false, true, false, 8_000, 5_000, 8_000],
    'an amount with a legal basis, still held to the ceiling' => [false, true, true, 8_000, 5_000, 8_000],
    'an amount that needed no approval' => [false, false, false, 8_000, 5_000, 5_000],
    'an amount under a lower ceiling' => [false, false, false, 3_000, 5_000, 3_000],
    'a percent without a legal basis, approved' => [true, true, false, 5_000, 1_000, 5_000],
    'a percent without a legal basis, that needed no approval' => [true, false, false, 5_000, 1_000, 5_000],
    'a percent with a legal basis' => [true, true, true, 5_000, 1_000, 10_000],
    // a number missing in the config reads as 0: nothing is given
    'an amount without a ceiling' => [false, true, true, 0, 5_000, 0],
    'an amount that needed no approval, without a threshold' => [false, false, false, 8_000, 0, 0],
    'a percent without a legal basis nor a ceiling' => [true, true, false, 0, 5_000, 0],
    'a ceiling above the whole price' => [false, true, false, 20_000, 0, 10_000],
]);

it('rounds a percent without a legal basis down at the ceiling on an odd net, and one with a basis half up', function (): void {
    $off = fn (int $percent, bool $basis, bool $approved = true, int $ceiling = 5_000): ?int => PromotionPricing::apply(
        ppOffer(['' => ['percent', $percent]], neededApproval: $approved, hasLegalBasis: $basis), ppQuote(ppLine(1, 299_001)), PP_PLAN, 0, $ceiling, 1_000,
    )?->discountVnd;

    expect($off(5_000, false))->toBe(149_500)                                                          // half of 299 001 is 149 500.5
        ->and($off(5_000, false, approved: false))->toBe(149_500)
        ->and($off(5_000, true))->toBe(149_501)
        ->and($off(7_000, true))->toBe(209_301)                                                        // 209 300.7
        ->and($off(4_999, false))->toBe(149_471)                                                       // 149 470.5999 goes up, still under the ceiling
        ->and($off(5_000, false, ceiling: 3_000))->toBe(89_700)                                        // a ceiling lowered later holds at once
        ->and($off(5_000, false, ceiling: 0))->toBeNull();
});

it('shares a custom plan\'s discount over its features by their net, adding up to the đồng', function (): void {
    $price = PromotionPricing::apply(ppOffer(['' => ['amount', 100]]), ppQuote(ppLine(3, 1_000), ppLine(4, 1_000), ppLine(5, 1_000)), PP_CUSTOM, 0, 5_000, 5_000);

    expect(ppLines($price))->toBe([[34, 34, 966], [33, 33, 967], [33, 33, 967]])
        ->and($price->items)->toBe([['item' => 'plan.custom', 'amount_vnd' => 100, 'discount_vnd' => 100]]);
});

it('adds up exactly over many random orders, no line below zero, the tax on what is left', function (): void {
    mt_srand(20261224);
    for ($round = 0; $round < 500; $round++) {
        $lines = [];
        $net = 0;
        for ($i = 1, $n = mt_rand(1, 12); $i <= $n; $i++) {
            $amount = ($unit = mt_rand(0, 900_000)) * ($qty = mt_rand(1, 20));
            $lines[] = ppLine($i, $unit, $qty, $off = mt_rand(0, $amount), rate: mt_rand(0, 1) === 1 ? 800 : 1_000);
            $net += $amount - $off;
        }
        $floor = mt_rand(0, 1) === 1 ? mt_rand(0, $net) : 0;
        $percent = mt_rand(1, 10_000);
        $benefit = mt_rand(0, 1) === 1 ? ['percent', $percent] : ['amount', mt_rand(1, 5_000_000)];
        $want = min($net - $floor, $benefit[0] === 'percent' ? intdiv($net * $percent + 5_000, 10_000) : min($benefit[1], intdiv($net, 2)));
        $price = PromotionPricing::apply(ppOffer(['' => $benefit]), ppQuote(...$lines), PP_CUSTOM, $floor, 5_000, 5_000);

        if ($want === 0) {
            expect($price)->toBeNull();

            continue;
        }
        $taken = array_column(ppLines($price), 0);
        expect($price->discountVnd)->toBe($want)
            ->and(array_sum($taken))->toBe($want)
            ->and(min($taken))->toBeGreaterThanOrEqual(0)
            ->and(min(array_column(ppLines($price), 2)))->toBeGreaterThanOrEqual(0)
            ->and($price->quote->totals['net'])->toBe($net - $want)
            ->and($price->quote->totals['net'])->toBeGreaterThanOrEqual($floor);
    }
});

it('lowers the discount of a plan to its floor, and gives nothing when the price is at the floor already', function (): void {
    $at = fn (int $floor): ?PromotionPrice => PromotionPricing::apply(ppOffer(['' => ['percent', 5_000]]), ppQuote(ppLine(1, 299_000)), PP_PLAN, $floor, 5_000, 5_000);

    expect($at(0)?->discountVnd)->toBe(149_500)
        ->and($at(149_500)?->discountVnd)->toBe(149_500)
        ->and($at(200_000)?->discountVnd)->toBe(99_000)
        ->and($at(298_999)?->discountVnd)->toBe(1)
        ->and($at(299_000))->toBeNull()
        ->and($at(400_000))->toBeNull();
});

it('takes nothing off a line that costs nothing', function (): void {
    expect(PromotionPricing::apply(ppOffer([5 => ['percent', 5_000]]), ppQuote(ppLine(5, 100, 1, 100)), null, 0, 5_000, 5_000))->toBeNull();
});

it('keeps the offer as it was used within the size of its record, whatever its number of items', function (): void {
    $lines = $benefits = [];
    for ($i = 1; $i <= 50; $i++) {
        $lines[] = new QuoteLine(new CheckoutLine($code = 'service.'.str_repeat('x', 180).$i, 'Mục', 1, 1_000_000, 0, 1_000_000, TaxCode::Vat, 1_000), $i, $i);
        $benefits[$i] = ['percent', 2_000];
    }
    $all = json_decode(PromotionPricing::apply(ppOffer([5 => ['percent', 2_000]]), ppQuote(ppLine(5, 100_000)), null, 0, 5_000, 5_000)->snapshot(), true);
    $big = PromotionPricing::apply(ppOffer($benefits, str_repeat('ộ', 120)), ppQuote(...$lines), null, 0, 5_000, 5_000);
    $kept = json_decode($big->snapshot(), true);

    expect($all)->toBe(['name' => 'Chào hè', 'code' => 'HE2027', 'starts_at' => '2026-12-01T00:00:00.000000+00:00', 'ends_at' => null,
        'items' => [['item' => 'item.5', 'percent_bp' => 2_000, 'discount_vnd' => 20_000]]])
        ->and(strlen($big->snapshot()))->toBeLessThan(PromotionPrice::OFFER_MAX_BYTES)
        ->and(count($kept['items']))->toBeGreaterThan(20)
        ->and(count($kept['items']) + $kept['items_left_out'])->toBe(50);
});

it('shares a total by the largest remainders, the lower key first on a tie', function (): void {
    expect(LargestRemainder::share(100, [7 => 1, 3 => 1, 5 => 1]))->toBe([7 => 33, 3 => 34, 5 => 33])
        ->and(LargestRemainder::share(10, [1 => 0, 2 => 3, 3 => 7]))->toBe([1 => 0, 2 => 3, 3 => 7])
        ->and(LargestRemainder::share(0, [1 => 5, 2 => 5]))->toBe([1 => 0, 2 => 0])
        ->and(LargestRemainder::share(0, [1 => 0]))->toBe([1 => 0]);
});
