<?php

use App\Modules\Admin\Support\Pricing\MoneyInput;

/*
 * A money field of the price board reads what staff type the Vietnamese way: digits with «.» (or a space)
 * between thousands. A comma, a decimal part or any other shape is refused, never read as another number.
 */

it('reads whole amounts typed the Vietnamese way', function (string $typed, int $vnd): void {
    expect(MoneyInput::parse($typed))->toBe($vnd)
        ->and(MoneyInput::problem($typed))->toBeNull();
})->with([
    'thousand groups' => ['1.200.000', 1200000],
    'plain digits' => ['1200000', 1200000],
    'spaces' => ['1 200 000', 1200000],
    'no-break spaces and the đồng sign' => ["1\u{00A0}200\u{00A0}000 ₫", 1200000],
    'a small amount' => ['500', 500],
    'zero' => ['0', 0],
]);

it('refuses a decimal part, a comma or a broken group instead of guessing', function (string $typed): void {
    expect(MoneyInput::parse($typed))->toBeNull()
        ->and(MoneyInput::problem($typed))->toBe('shape');
})->with(['1.200.000,00', '12,5', '490000.0', '1.20.000', '1.200 000', '-5000', '12a', '1e6', '.500']);

it('says an amount over the catalog\'s bound is too large', function (): void {
    expect(MoneyInput::problem('1.000.000.000.000'))->toBeNull()
        ->and(MoneyInput::problem('1.000.000.000.001'))->toBe('max')
        ->and(MoneyInput::problem('99999999999999999999'))->toBe('max')
        ->and(MoneyInput::parse('99999999999999999999'))->toBeNull()
        // a count becomes a feature's limit, so it stops where a limit does
        ->and(MoneyInput::problem('999.999.999', MoneyInput::MAX_COUNT))->toBeNull()
        ->and(MoneyInput::problem('1.000.000.000', MoneyInput::MAX_COUNT))->toBe('max');
});

it('treats an empty field as no amount and no error', function (): void {
    expect(MoneyInput::parse('  '))->toBeNull()
        ->and(MoneyInput::problem(''))->toBeNull()
        ->and(MoneyInput::blank(' ₫'))->toBeTrue();
});
