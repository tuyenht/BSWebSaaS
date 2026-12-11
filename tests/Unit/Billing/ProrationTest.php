<?php

use App\Modules\Billing\Support\Proration;

/*
 * What a plan change paid mid-period costs: the whole days from the checkout's expiry to the period's end
 * (rounded down, in the customer's favour) over the period's whole days, and the bill line's unit, credit
 * and net, money rounded half up.
 */

it('counts the whole days left after the expiry, rounded down, over the period rounded to whole days', function (): void {
    $day = Proration::DAY_SECONDS;

    expect(Proration::days(15 * $day, 30 * $day))->toBe(['left' => 15, 'total' => 30])
        ->and(Proration::days(15 * $day - 1, 30 * $day))->toBe(['left' => 14, 'total' => 30])
        ->and(Proration::days(15 * $day + $day - 1, 30 * $day))->toBe(['left' => 15, 'total' => 30])
        ->and(Proration::days($day, 31 * $day))->toBe(['left' => 1, 'total' => 31])
        ->and(Proration::days(366 * $day, 365 * $day + 3_600))->toBe(['left' => 365, 'total' => 365])
        ->and(Proration::days($day - 1, 30 * $day))->toBeNull()
        ->and(Proration::days(0, 30 * $day))->toBeNull()
        ->and(Proration::days(-5, 30 * $day))->toBeNull();
});

it('bills the difference for the days left as the new plan less what is left of the old, rounded half up, never below zero', function (): void {
    expect(Proration::of(499_000, 299_000, 15, 30))->toBe(['unit' => 249_500, 'credit' => 149_500, 'net' => 100_000])
        // 6 666.67 and 16 633.33
        ->and(Proration::of(499_000, 299_000, 1, 30))->toBe(['unit' => 16_633, 'credit' => 9_966, 'net' => 6_667])
        // 3 622 876.71 and 1 452 054.79
        ->and(Proration::of(4_990_000, 2_990_000, 265, 365))->toBe(['unit' => 3_622_877, 'credit' => 2_170_822, 'net' => 1_452_055])
        // exactly half a đồng goes up
        ->and(Proration::of(3, 2, 1, 2))->toBe(['unit' => 2, 'credit' => 1, 'net' => 1])
        ->and(Proration::of(300_000, 0, 30, 30))->toBe(['unit' => 300_000, 'credit' => 0, 'net' => 300_000]);

    foreach ([[1, 1, 29], [7, 3, 31], [1_000_001, 999_999, 17], [5, 4, 15]] as [$new, $old, $left]) {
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
