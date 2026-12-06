<?php

use App\Modules\Admin\Support\Ai\AiSpendCeiling;

/*
 * The one margin rule (owner 06/12/2026, issue #1260): price − non-AI cost − AI cost ≥ price × floor.
 * Integer VND and basis points in, micro-USD out; every rounding goes against spending.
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
]);
