<?php

use App\Modules\Billing\Support\Proration;

/*
 * What a plan change paid mid-period costs: the days left (the day under way counted) over the period's
 * whole days, and the bill line's unit, credit and net, each rounded down in the customer's favour.
 */

it('counts the day under way as left and rounds the period to whole days', function (): void {
    $day = Proration::DAY_SECONDS;

    expect(Proration::days(15 * $day, 30 * $day))->toBe(['left' => 15, 'total' => 30])
        ->and(Proration::days(15 * $day - 1, 30 * $day))->toBe(['left' => 15, 'total' => 30])
        ->and(Proration::days(1, 31 * $day))->toBe(['left' => 1, 'total' => 31])
        ->and(Proration::days(366 * $day, 365 * $day + 3_600))->toBe(['left' => 365, 'total' => 365])
        ->and(Proration::days(0, 30 * $day))->toBeNull()
        ->and(Proration::days(-5, 30 * $day))->toBeNull();
});

it('bills the difference for the days left as the new plan less what is left of the old, never below zero', function (): void {
    expect(Proration::of(499_000, 299_000, 15, 30))->toBe(['unit' => 249_500, 'credit' => 149_500, 'net' => 100_000])
        ->and(Proration::of(499_000, 299_000, 1, 30))->toBe(['unit' => 16_633, 'credit' => 9_967, 'net' => 6_666])
        ->and(Proration::of(4_990_000, 2_990_000, 265, 365))->toBe(['unit' => 3_622_876, 'credit' => 2_170_822, 'net' => 1_452_054])
        ->and(Proration::of(300_000, 0, 30, 30))->toBe(['unit' => 300_000, 'credit' => 0, 'net' => 300_000]);

    foreach ([[1, 1, 29], [7, 3, 31], [1_000_001, 999_999, 17]] as [$new, $old, $left]) {
        $bill = Proration::of($new, $old, $left, 31);
        expect($bill['credit'])->toBeGreaterThanOrEqual(0)
            ->and($bill['unit'] - $bill['credit'])->toBe($bill['net']);
    }
});

it('refuses a change that costs less, or days outside the period', function (array $args): void {
    expect(fn () => Proration::of(...$args))->toThrow(InvalidArgumentException::class);
})->with([
    'cheaper' => [[299_000, 499_000, 15, 30]],
    'no day left' => [[499_000, 299_000, 0, 30]],
    'more days than the period' => [[499_000, 299_000, 31, 30]],
]);
