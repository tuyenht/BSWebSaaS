<?php

use App\Modules\Shared\Billing\TaxCode;
use App\Modules\Shared\Billing\VatLine;
use App\Modules\Shared\Billing\VatMath;
use Tests\Fixtures\BillingMoney;

/*
 * Value added tax on a bill, as the database works it out (billing-pricing-spec §13.1, §13.4.9): per
 * (tax code, rate), half up, once per group. The same dataset runs through the database's totals guard
 * in tests/Feature/Billing/VatMathDatabaseTest.php.
 */

it('works out each bill of the shared dataset to the figures worked out by hand', function (array $lines, int $net, int $vat): void {
    expect(VatMath::totals(BillingMoney::lines($lines)))->toBe(['net' => $net, 'vat' => $vat, 'amount' => $net + $vat]);
})->with(BillingMoney::vatCases());

it('rounds half up in whole VND', function (): void {
    expect(VatMath::vatFor(5, 1000))->toBe(1)          // 0.5
        ->and(VatMath::vatFor(4, 1000))->toBe(0)       // 0.4
        ->and(VatMath::vatFor(15, 1000))->toBe(2)      // 1.5
        ->and(VatMath::vatFor(25, 1000))->toBe(3)      // 2.5: half up, not to even
        ->and(VatMath::vatFor(12_345, 800))->toBe(988)
        ->and(VatMath::vatFor(100_000, 0))->toBe(0)
        ->and(VatMath::vatFor(0, 1000))->toBe(0)
        ->and(VatMath::vatFor(1, 2000))->toBe(0)       // 0.2
        ->and(VatMath::vatFor(3, 2000))->toBe(1);      // 0.6
});

it('gives one tax line per tax code and rate, in the order each first appears', function (): void {
    $lines = BillingMoney::lines([[5, 1, 0, 'vat', 1000], [30, 1, 0, 'exempt', 0], [5, 1, 0, 'vat', 1000], [7, 1, 0, 'vat', 0], [5, 1, 0, 'vat', 800]]);

    expect(VatMath::vatLines($lines))->toEqual([
        new VatLine(TaxCode::Vat, 1000, 10, 1),
        new VatLine(TaxCode::Exempt, 0, 30, 0),
        new VatLine(TaxCode::Vat, 0, 7, 0),
        new VatLine(TaxCode::Vat, 800, 5, 0),
    ])->and(VatMath::vatLines([]))->toBe([])
        ->and(VatMath::totals([]))->toBe(['net' => 0, 'vat' => 0, 'amount' => 0]);
});

it('refuses an amount below zero, a rate out of range and a figure too large to tax', function (int $net, int $rate): void {
    expect(fn () => VatMath::vatFor($net, $rate))->toThrow(InvalidArgumentException::class);
})->with([
    'net below zero' => [-1, 1000],
    'rate below zero' => [100, -1],
    'rate above 20 %' => [100, 2001],
    'too large to tax' => [intdiv(PHP_INT_MAX, 1000), 1000],
]);

it('refuses a bill whose total does not fit a 64-bit integer', function (): void {
    $half = intdiv(PHP_INT_MAX, 2) + 1;

    expect(fn () => VatMath::totals(BillingMoney::lines([[$half, 1, 0, 'vat', 0], [$half, 1, 0, 'vat', 0]])))
        ->toThrow(InvalidArgumentException::class, 'too large');
});

it('keeps money as integers', function (): void {
    $totals = VatMath::totals(BillingMoney::lines([[99_999, 3, 1, 'vat', 800]]));

    expect($totals['net'])->toBeInt()->and($totals['vat'])->toBeInt()->and($totals['amount'])->toBeInt();
});
