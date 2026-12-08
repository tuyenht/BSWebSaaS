<?php

use App\Modules\Admin\Support\Ai\AiSpendCeiling;

/*
 * The one margin rule (owner 06/12/2026, issue #1260): net revenue − non-AI cost − AI cost × (1 +
 * surcharge) ≥ net revenue × floor, net revenue = price ÷ (1 + VAT). Integer VND and basis points in,
 * VND or micro-USD out; revenue rounds down, costs up, the ceiling down. Expected values computed by hand.
 */

it('gives AI what is left of the price after the floor and the non-AI cost', function (int $price, int $other, int $floor, int $budget): void {
    expect(AiSpendCeiling::budgetVnd($price, $other, $floor))->toBe($budget);
})->with([
    // owner's provisional non-AI cost = 20% of the price (06/12/2026)
    'Cơ bản 490k' => [490_000, 98_000, 3000, 245_000],
    'Chuyên nghiệp 990k' => [990_000, 198_000, 3000, 495_000],
    'Doanh nghiệp 2.69M' => [2_690_000, 538_000, 3000, 1_345_000],
    'no floor, no cost' => [100_000, 0, 0, 100_000],
    'cost above what the floor leaves: nothing for AI' => [100_000, 80_000, 3000, 0],
    'rounds down' => [99_999, 0, 3333, 66_669],
]);

it('takes the VAT out of the price and loads AI costs with the surcharge', function (int $price, int $other, int $vat, int $surcharge, int $net, int $budget): void {
    expect(AiSpendCeiling::netRevenueVnd($price, $vat))->toBe($net)
        ->and(AiSpendCeiling::budgetVnd($price, $other, 3000, $vat, $surcharge))->toBe($budget);
})->with([
    // net = ⌊price × 10000 / (10000 + vat)⌋; budget = ⌊(⌊net × 0.7⌋ − other) × 10000 / (10000 + surcharge)⌋
    '490k, no VAT, no surcharge' => [490_000, 98_000, 0, 0, 490_000, 245_000],
    '490k, no VAT, 10% surcharge: 245000 / 1.1' => [490_000, 98_000, 0, 1000, 490_000, 222_727],
    '490k, 10% VAT: 4.9e9 / 11000 = 445454; 311817 − 98000' => [490_000, 98_000, 1000, 0, 445_454, 213_817],
    '490k, 10% VAT, 10% surcharge: 2138170000 / 11000' => [490_000, 98_000, 1000, 1000, 445_454, 194_379],
    '990k, no VAT, 10% surcharge: 4950000000 / 11000' => [990_000, 198_000, 0, 1000, 990_000, 450_000],
    '990k, 10% VAT: 900000 × 0.7 − 198000' => [990_000, 198_000, 1000, 0, 900_000, 432_000],
    '990k, 10% VAT, 10% surcharge: 4320000000 / 11000' => [990_000, 198_000, 1000, 1000, 900_000, 392_727],
]);

it('rounds a loaded cost up', function (): void {
    expect(AiSpendCeiling::loadedCostVnd(194_379, 1000))->toBe(213_817)   // 213816.9
        ->and(AiSpendCeiling::loadedCostVnd(100, 1000))->toBe(110)
        ->and(AiSpendCeiling::loadedCostVnd(1, 1))->toBe(2)                 // 1.0001
        ->and(AiSpendCeiling::loadedCostVnd(0, 5000))->toBe(0)
        ->and(AiSpendCeiling::loadedCostVnd(77, 0))->toBe(77);
});

it('holds the margin at the VAT and surcharge ceiling and breaks it one dong above', function (int $vat, int $surcharge): void {
    $budget = AiSpendCeiling::budgetVnd(490_000, 98_000, 3000, $vat, $surcharge);

    expect(AiSpendCeiling::marginHolds(490_000, 98_000, $budget, 3000, $vat, $surcharge))->toBeTrue()
        ->and(AiSpendCeiling::marginHolds(490_000, 98_000, $budget + 1, 3000, $vat, $surcharge))->toBeFalse();
})->with([
    'vat 0, surcharge 0' => [0, 0],
    'vat 0, surcharge 1000' => [0, 1000],
    'vat 1000, surcharge 0' => [1000, 0],
    // net 445454, loaded ⌈194379 × 1.1⌉ = 213817: (445454 − 98000 − 213817) × 10000 = 1336370000 ≥ 1336362000;
    // one dong more, ⌈213818⌉: 1336360000 < 1336362000
    'vat 1000, surcharge 1000' => [1000, 1000],
]);

it('converts the VAT and surcharge ceiling to micro-USD', function (): void {
    // 194379 × 1e6 / 26000 = 7476115.38…
    expect(AiSpendCeiling::ceilingMicroUsd(490_000, 98_000, 3000, 26_000, 1000, 1000))->toBe(7_476_115);
});

it('converts the budget to micro-USD, rounding down', function (): void {
    expect(AiSpendCeiling::ceilingMicroUsd(490_000, 98_000, 3000, 26_000))->toBe(9_423_076)
        ->and(AiSpendCeiling::ceilingMicroUsd(26_000, 0, 0, 26_000))->toBe(1_000_000);
});

it('converts a cost to VND rounding up, so a cost is never understated', function (): void {
    expect(AiSpendCeiling::microUsdToVnd(1, 26_000))->toBe(1)
        ->and(AiSpendCeiling::microUsdToVnd(1_000_000, 26_000))->toBe(26_000)
        ->and(AiSpendCeiling::microUsdToVnd(0, 26_000))->toBe(0);
});

it('holds the margin exactly at the ceiling and breaks it one dong above', function (): void {
    $budget = AiSpendCeiling::budgetVnd(490_000, 98_000, 3000);

    expect(AiSpendCeiling::marginHolds(490_000, 98_000, $budget, 3000))->toBeTrue()
        ->and(AiSpendCeiling::marginHolds(490_000, 98_000, $budget + 1, 3000))->toBeFalse();
});

it('refuses impossible inputs', function (Closure $run): void {
    expect($run)->toThrow(InvalidArgumentException::class);
})->with([
    'negative price' => [fn () => AiSpendCeiling::budgetVnd(-1, 0, 3000)],
    'floor of 100%' => [fn () => AiSpendCeiling::budgetVnd(1, 0, 10_000)],
    'no rate' => [fn () => AiSpendCeiling::ceilingMicroUsd(1, 0, 0, 0)],
    'negative cost' => [fn () => AiSpendCeiling::microUsdToVnd(-1, 26_000)],
    'VAT above 20%' => [fn () => AiSpendCeiling::netRevenueVnd(1, 2001)],
    'negative VAT' => [fn () => AiSpendCeiling::budgetVnd(1, 0, 3000, -1)],
    'surcharge above 50%' => [fn () => AiSpendCeiling::budgetVnd(1, 0, 3000, 0, 5001)],
    'negative surcharge' => [fn () => AiSpendCeiling::loadedCostVnd(1, -1)],
    // a negative other cost would make any margin look safe
    'negative non-AI cost in the margin check' => [fn () => AiSpendCeiling::marginHolds(490_000, -1, 0, 3000)],
]);
