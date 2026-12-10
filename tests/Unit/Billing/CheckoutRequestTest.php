<?php

use App\Modules\Shared\Billing\CheckoutLine;
use App\Modules\Shared\Billing\CheckoutRequest;
use App\Modules\Shared\Billing\CheckoutSession;
use App\Modules\Shared\Billing\TaxCode;
use App\Modules\Shared\Billing\TransferInstructions;
use App\Modules\Shared\Billing\VatLine;
use App\Modules\Shared\Billing\VatMath;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Tests\Fixtures\BillingMoney;

/*
 * What a payment gateway is told and answers (billing-pricing-spec §6, §13.1): the values refuse what the
 * database would refuse for a checkout and its lines (migration 2122) — money below zero, a line's net that
 * is not unit × quantity − discount, totals that are not VatMath's for the lines.
 */

/**
 * A request for $lines with these totals and tax lines (VatMath's unless given).
 *
 * @param  list<CheckoutLine>  $lines
 * @param  array<string, mixed>  $with
 */
function crRequest(array $lines, array $with = []): CheckoutRequest
{
    $totals = VatMath::totals($lines);
    $args = [
        'checkoutUlid' => (string) Str::ulid(), 'code' => 'AB12CD34', 'clientRef' => 'fake-T1', 'lines' => $lines,
        'vat' => VatMath::vatLines($lines), 'netVnd' => $totals['net'], 'vatVnd' => $totals['vat'], 'amountVnd' => $totals['amount'],
        'expiresAt' => CarbonImmutable::now(), 'returnUrl' => 'https://console.example.test/', 'locale' => 'vi', ...$with,
    ];

    return new CheckoutRequest(...$args);
}

/** @param  array<string, mixed>  $with */
function crLine(array $with = []): CheckoutLine
{
    $args = [
        'itemCode' => 'test.service', 'label' => 'Dịch vụ tháng', 'quantity' => 1, 'unitPriceVnd' => 100_000, 'discountVnd' => 0,
        'netVnd' => 100_000, 'taxCode' => TaxCode::Vat, 'vatRateBp' => 1000, ...$with,
    ];

    return new CheckoutLine(...$args);
}

it('takes a line whose net is unit × quantity − discount, never below zero', function (): void {
    expect(crLine(['quantity' => 3, 'unitPriceVnd' => 50_000, 'discountVnd' => 20_000, 'netVnd' => 130_000])->netVnd)->toBe(130_000)
        ->and(crLine(['unitPriceVnd' => 10_000, 'discountVnd' => 10_000, 'netVnd' => 0])->netVnd)->toBe(0)    // an upgrade's full credit
        ->and(crLine(['taxCode' => TaxCode::Exempt, 'vatRateBp' => 0])->taxCode)->toBe(TaxCode::Exempt)
        ->and(crLine(['vatRateBp' => 2000])->vatRateBp)->toBe(2000)
        ->and(crLine(['quantity' => 2_147_483_647, 'unitPriceVnd' => 1, 'netVnd' => 2_147_483_647])->quantity)->toBe(2_147_483_647);    // the integer column's largest
});

it('refuses a line the database refuses', function (array $with, string $message): void {
    expect(fn () => crLine($with))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'net ≠ unit × qty − discount' => [['netVnd' => 99_999], 'is not the unit price'],
    'discount above the price' => [['discountVnd' => 100_001, 'netVnd' => -1], 'below zero'],
    'negative unit price' => [['unitPriceVnd' => -1, 'netVnd' => -1], 'below zero'],
    'negative discount' => [['discountVnd' => -1, 'netVnd' => 100_001], 'below zero'],
    'quantity 0' => [['quantity' => 0, 'netVnd' => 0], 'quantity of at least 1'],
    'exempt with a rate' => [['taxCode' => TaxCode::Exempt, 'vatRateBp' => 1000], 'cannot carry a rate'],
    'outside tax with a rate' => [['taxCode' => TaxCode::None, 'vatRateBp' => 500], 'cannot carry a rate'],
    'rate above 20 %' => [['vatRateBp' => 2001], 'cannot carry a rate'],
    'rate below zero' => [['vatRateBp' => -1], 'cannot carry a rate'],
    'blank text' => [['label' => "  \u{00A0}"], 'cannot be blank'],
    'text longer than its column' => [['label' => str_repeat('à', 201)], 'longer than 200'],
    'blank item code' => [['itemCode' => ''], 'cannot be blank'],
    'unit × quantity too large' => [['quantity' => 2, 'unitPriceVnd' => intdiv(PHP_INT_MAX, 2) + 1, 'netVnd' => 0], 'too large'],
    'quantity above the integer column' => [['quantity' => 2_147_483_648, 'unitPriceVnd' => 0, 'netVnd' => 0], 'at most 2 147 483 647'],
    'a line break in the text' => [['label' => "Dịch vụ\ntháng"], 'control character'],
    'a NUL in the item code' => [['itemCode' => "test.service\u{0000}"], 'control character'],
]);

it('refuses a tax line whose tax is not VatMath\'s', function (): void {
    expect(new VatLine(TaxCode::Vat, 1000, 15, 2))->toBeInstanceOf(VatLine::class)
        ->and(fn () => new VatLine(TaxCode::Vat, 1000, 15, 1))->toThrow(InvalidArgumentException::class, 'is not 1')
        ->and(fn () => new VatLine(TaxCode::Exempt, 1000, 15, 2))->toThrow(InvalidArgumentException::class, 'cannot carry a rate')
        ->and(fn () => new VatLine(TaxCode::Vat, 1000, -10, -1))->toThrow(InvalidArgumentException::class, 'below zero');
});

it('takes a request whose totals are VatMath\'s, its tax lines in any order', function (): void {
    $lines = BillingMoney::lines([[5, 1, 0, 'vat', 1000], [5, 1, 0, 'vat', 800], [100, 1, 0, 'exempt', 0]]);

    $request = crRequest($lines, ['vat' => array_reverse(VatMath::vatLines($lines))]);

    expect([$request->netVnd, $request->vatVnd, $request->amountVnd])->toBe([110, 1, 111]);
});

// net 115, tax 2 (1.5 → 2: once per rate, half up), amount 117
$crLines = BillingMoney::lines([[15, 1, 0, 'vat', 1000], [100, 1, 0, 'exempt', 0]]);
$crVat = VatMath::vatLines($crLines);

it('refuses a request whose totals are not VatMath\'s for its lines', function (array $with, string $message) use ($crLines): void {
    expect(fn () => crRequest($crLines, $with))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'tax one more' => [['vatVnd' => 3, 'amountVnd' => 118], 'are not those of the lines'],
    'tax one less' => [['vatVnd' => 1, 'amountVnd' => 116], 'are not those of the lines'],
    '10 % of everything' => [['vatVnd' => 12, 'amountVnd' => 127], 'are not those of the lines'],
    'net not the lines\' net' => [['netVnd' => 114, 'amountVnd' => 116], 'are not those of the lines'],
    'amount ≠ net + tax' => [['amountVnd' => 118], 'are not those of the lines'],
    'negative amount' => [['amountVnd' => -1], 'below zero'],
    'negative tax' => [['vatVnd' => -2, 'amountVnd' => 113], 'below zero'],
    'a tax line missing' => [['vat' => [$crVat[0]]], 'not the tax of the lines'],
    'a tax line too many' => [['vat' => [...$crVat, new VatLine(TaxCode::Vat, 800, 10, 1)]], 'not the tax of the lines'],
    'a tax line twice' => [['vat' => [...$crVat, $crVat[0]]], 'twice'],
    'one tax line for two rates' => [['vat' => [new VatLine(TaxCode::Vat, 1000, 115, 12)]], 'not the tax of the lines'],
]);

it('refuses a request with no line', function (): void {
    expect(fn () => crRequest([], ['vat' => []]))->toThrow(InvalidArgumentException::class, 'at least one line');
});

it('refuses a request whose references cannot be stored', function (array $with, string $message): void {
    expect(fn () => crRequest([BillingMoney::line()], $with))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'a lower-case ulid' => [['checkoutUlid' => strtolower((string) Str::ulid())], 'not a ulid'],
    'a short ulid' => [['checkoutUlid' => 'ABC'], 'not a ulid'],
    'an order code in lower case' => [['code' => 'ab12cd34'], '6 to 16 capital letters'],
    'an order code too short' => [['code' => 'AB12'], '6 to 16 capital letters'],
    'an order code with a dash' => [['code' => 'AB-12CD34'], '6 to 16 capital letters'],
    'a blank client reference' => [['clientRef' => ' '], 'cannot be blank'],
    'a client reference too long' => [['clientRef' => str_repeat('x', 65)], 'longer than 64'],
    'no language' => [['locale' => ''], 'cannot be blank'],
]);

it('answers with a reference and a link only in the form they are stored', function (): void {
    $at = CarbonImmutable::now();

    expect(new CheckoutSession('FT26345ABC', 'https://pay.example.test/x', null, $at))->toBeInstanceOf(CheckoutSession::class)
        ->and(new CheckoutSession(null, null, new TransferInstructions('970436', '0123456789', 'CONG TY', 110_000, 'AB12CD34'), $at)->transfer?->amountVnd)->toBe(110_000)
        ->and(fn () => new CheckoutSession('ft26345abc', null, null, $at))->toThrow(InvalidArgumentException::class, 'capitals')
        ->and(fn () => new CheckoutSession('FT 26345', null, null, $at))->toThrow(InvalidArgumentException::class, 'printable ASCII')
        ->and(fn () => new CheckoutSession("FT\u{00A0}26345", null, null, $at))->toThrow(InvalidArgumentException::class, 'printable ASCII')
        ->and(fn () => new CheckoutSession(str_repeat('A', 81), null, null, $at))->toThrow(InvalidArgumentException::class, 'printable ASCII')
        ->and(fn () => new CheckoutSession(null, 'http://pay.example.test/x', null, $at))->toThrow(InvalidArgumentException::class, 'https');
});

it('asks for a transfer of at least 1 VND to a 6-digit bank BIN', function (): void {
    expect(fn () => new TransferInstructions('970436', '0123456789', 'CONG TY', 0, 'AB12CD34'))->toThrow(InvalidArgumentException::class, 'at least 1 VND')
        ->and(fn () => new TransferInstructions('970436', '0123456789', 'CONG TY', -5, 'AB12CD34'))->toThrow(InvalidArgumentException::class, 'at least 1 VND')
        ->and(fn () => new TransferInstructions('97043', '0123456789', 'CONG TY', 1, 'AB12CD34'))->toThrow(InvalidArgumentException::class, 'BIN')
        ->and(fn () => new TransferInstructions('970436', '', 'CONG TY', 1, 'AB12CD34'))->toThrow(InvalidArgumentException::class, 'blank')
        ->and(fn () => new TransferInstructions('970436', '0123456789', 'CONG TY', 1, ''))->toThrow(InvalidArgumentException::class, 'blank');
});
