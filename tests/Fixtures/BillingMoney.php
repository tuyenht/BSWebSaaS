<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use App\Modules\Shared\Billing\BillingCustomer;
use App\Modules\Shared\Billing\BuyerKind;
use App\Modules\Shared\Billing\CheckoutLine;
use App\Modules\Shared\Billing\CheckoutRequest;
use App\Modules\Shared\Billing\EInvoiceKind;
use App\Modules\Shared\Billing\EInvoiceRequest;
use App\Modules\Shared\Billing\TaxCode;
use App\Modules\Shared\Billing\VatMath;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Bills for the billing contract tests: one dataset of lines with the totals worked out by hand, run
 * through VatMath (tests/Unit/Billing/VatMathTest.php) and through the database's totals guard
 * (tests/Feature/Billing/VatMathDatabaseTest.php), so the app and the database are held to the same
 * figures; and builders for the values a gateway and an issuer are given.
 */
final class BillingMoney
{
    /**
     * Each case: its lines as [unit price, quantity, discount, tax code, rate in basis points], and the
     * bill's amount before tax and tax worked out by hand.
     *
     * @return array<string, array{lines: list<array{0: int, 1: int, 2: int, 3: string, 4: int}>, net: int, vat: int}>
     */
    public static function vatCases(): array
    {
        return [
            '10 %' => ['lines' => [[100_000, 1, 0, 'vat', 1000]], 'net' => 100_000, 'vat' => 10_000],
            '8 %, 987.6 rounds up' => ['lines' => [[12_345, 1, 0, 'vat', 800]], 'net' => 12_345, 'vat' => 988],
            '8 %, 987.44 rounds down' => ['lines' => [[12_343, 1, 0, 'vat', 800]], 'net' => 12_343, 'vat' => 987],
            '0 %' => ['lines' => [[50_000, 1, 0, 'vat', 0]], 'net' => 50_000, 'vat' => 0],
            'exempt' => ['lines' => [[50_000, 1, 0, 'exempt', 0]], 'net' => 50_000, 'vat' => 0],
            'outside tax' => ['lines' => [[50_000, 1, 0, 'none', 0]], 'net' => 50_000, 'vat' => 0],
            'half rounds up: 0.5 → 1' => ['lines' => [[5, 1, 0, 'vat', 1000]], 'net' => 5, 'vat' => 1],
            'half rounds up, not to even: 2.5 → 3' => ['lines' => [[25, 1, 0, 'vat', 1000]], 'net' => 25, 'vat' => 3],
            'once per rate, not per line: 3 × 0.5 → 1.5 → 2' => [
                'lines' => [[5, 1, 0, 'vat', 1000], [5, 1, 0, 'vat', 1000], [5, 1, 0, 'vat', 1000]], 'net' => 15, 'vat' => 2,
            ],
            'each rate on its own, not 10 % of all' => ['lines' => [[15, 1, 0, 'vat', 1000], [100, 1, 0, 'exempt', 0]], 'net' => 115, 'vat' => 2],
            'two rates, each rounded: 0.5 → 1, 0.4 → 0' => ['lines' => [[5, 1, 0, 'vat', 1000], [5, 1, 0, 'vat', 800]], 'net' => 10, 'vat' => 1],
            '0 % and exempt kept apart' => [
                'lines' => [[50_000, 1, 0, 'vat', 0], [30_000, 1, 0, 'exempt', 0], [1_000, 1, 0, 'vat', 1000]], 'net' => 81_000, 'vat' => 100,
            ],
            'quantity and discount' => ['lines' => [[99_000, 3, 10_000, 'vat', 1000]], 'net' => 287_000, 'vat' => 28_700],
            'a year taxed once on the year, not per month' => ['lines' => [[333_330, 1, 0, 'vat', 800]], 'net' => 333_330, 'vat' => 26_666],
            'many lines, two rates' => [
                'lines' => [[1_234_567, 1, 0, 'vat', 1000], [7_654_321, 1, 0, 'vat', 800], [99_999, 1, 0, 'vat', 1000]],
                'net' => 8_988_887, 'vat' => 745_803,
            ],
            'fully discounted' => ['lines' => [[100_000, 1, 100_000, 'vat', 1000]], 'net' => 0, 'vat' => 0],
            // the edges: a large amount at the highest rate, odd rates, and a .5 at each rate that has one
            // (8 % and 20 % have none: net × 800 or × 2000 never ends in 5000)
            '20 %, near 9 × 10¹²: …998.2 → …998' => [
                'lines' => [[999_999_999_999, 9, 0, 'vat', 2000]], 'net' => 8_999_999_999_991, 'vat' => 1_799_999_999_998,
            ],
            '10 %, near 9 × 10¹², half rounds up: …999.5 → 900 000 000 000' => [
                'lines' => [[1_799_999_999_999, 5, 0, 'vat', 1000]], 'net' => 8_999_999_999_995, 'vat' => 900_000_000_000,
            ],
            '5 %, half rounds up: 0.5 → 1' => ['lines' => [[10, 1, 0, 'vat', 500]], 'net' => 10, 'vat' => 1],
            '5.25 %, half rounds up: 10.5 → 11' => ['lines' => [[200, 1, 0, 'vat', 525]], 'net' => 200, 'vat' => 11],
            '0.01 %, half rounds up: 0.5 → 1' => ['lines' => [[5_000, 1, 0, 'vat', 1]], 'net' => 5_000, 'vat' => 1],
            '19.99 %, half rounds up: 999.5 → 1000' => ['lines' => [[5_000, 1, 0, 'vat', 1999]], 'net' => 5_000, 'vat' => 1_000],
            'the largest quantity the column holds' => ['lines' => [[1, 2_147_483_647, 0, 'none', 0]], 'net' => 2_147_483_647, 'vat' => 0],
        ];
    }

    /**
     * Buyers as a person types them, each with what billing_accounts (migration 2121) does with the row as
     * typed — the SQLSTATE it refuses it with, or null when it keeps it — and the reason
     * BillingCustomer::forEntry() gives for refusing it (null: it takes it). Run through forEntry()
     * (tests/Unit/Billing/EInvoiceRequestTest.php) and through the table (tests/Feature/Billing/VatMathDatabaseTest.php).
     *
     * @return array<string, array{kind: string, name: string, taxCode: ?string, address: ?string, email: string, state: ?string, message: ?string}>
     */
    public static function accountCases(): array
    {
        $company = fn (array $with): array => [
            'kind' => 'company', 'name' => 'Công ty TNHH An Bình', 'taxCode' => '0101234567', 'address' => '12 Lê Lợi, Hà Nội',
            'email' => 'ketoan@example.test', 'state' => null, 'message' => null, ...$with,
        ];
        $badTaxCode = 'The tax code must be';

        return [
            'a company, each column at its length' => $company([
                'name' => str_repeat('ơ', 255), 'taxCode' => '0101234567-001', 'address' => str_repeat('ơ', 400), 'email' => str_repeat('a', 243).'@example.vn',
            ]),
            'a 10-digit tax code' => $company([]),
            'a 12-digit tax code' => $company(['taxCode' => '001234567890']),
            'a person with no tax code or address' => $company(['kind' => 'person', 'taxCode' => null, 'address' => null]),
            'a tax code of 9 digits' => $company(['taxCode' => '010123456', 'state' => '23514', 'message' => $badTaxCode]),
            'a tax code of 11 digits' => $company(['taxCode' => '01012345678', 'state' => '23514', 'message' => $badTaxCode]),
            'a tax code of 13 digits' => $company(['taxCode' => '0012345678901', 'state' => '23514', 'message' => $badTaxCode]),
            'a branch of 2 digits' => $company(['taxCode' => '0101234567-01', 'state' => '23514', 'message' => $badTaxCode]),
            'a tax code with letters' => $company(['taxCode' => 'MST0101234', 'state' => '23514', 'message' => $badTaxCode]),
            'a tax code with a space inside' => $company(['taxCode' => '0101 234567', 'state' => '23514', 'message' => $badTaxCode]),
            'a tax code longer than the column' => $company(['taxCode' => '0101234567-0012', 'state' => '22001', 'message' => $badTaxCode]),
            'a person\'s tax code that is not one' => $company(['kind' => 'person', 'taxCode' => 'abc', 'address' => null, 'state' => '23514', 'message' => $badTaxCode]),
            'a name of 256 characters' => $company(['name' => str_repeat('ơ', 256), 'state' => '22001', 'message' => 'longer than 255']),
            'an address of 401 characters' => $company(['address' => str_repeat('ơ', 401), 'state' => '22001', 'message' => 'longer than 400']),
            'an e-mail of 255 characters' => $company(['email' => str_repeat('a', 244).'@example.vn', 'state' => '23514', 'message' => 'longer than 254']),
            'a company without a tax code' => $company(['taxCode' => null, 'state' => '23514', 'message' => 'tax code and an address']),
            'a company without an address' => $company(['address' => null, 'state' => '23514', 'message' => 'tax code and an address']),
        ];
    }

    /**
     * The checkout lines of a case (or any [unit, quantity, discount, tax code, rate] list).
     *
     * @param  list<array{0: int, 1: int, 2: int, 3: string, 4: int}>  $lines
     * @return list<CheckoutLine>
     */
    public static function lines(array $lines): array
    {
        return array_map(fn (array $l, int $i): CheckoutLine => new CheckoutLine(
            "test.item-{$i}", "Mặt hàng {$i}", $l[1], $l[0], $l[2], $l[0] * $l[1] - $l[2], TaxCode::from($l[3]), $l[4],
        ), $lines, array_keys($lines));
    }

    /** One monthly service line: 100 000 ₫ × $quantity before a 10 % tax. */
    public static function line(int $quantity = 1, int $unitPriceVnd = 100_000): CheckoutLine
    {
        return new CheckoutLine('test.service', 'Dịch vụ tháng', $quantity, $unitPriceVnd, 0, $unitPriceVnd * $quantity, TaxCode::Vat, 1000);
    }

    public static function customer(BuyerKind $kind = BuyerKind::Company): BillingCustomer
    {
        return $kind === BuyerKind::Company
            ? new BillingCustomer('TENANT0000000000000000001', $kind, 'Công ty TNHH An Bình', '0101234567', '12 Lê Lợi, Hà Nội', 'ketoan@example.test')
            : new BillingCustomer('TENANT0000000000000000001', $kind, 'Nguyễn Văn An', null, null, 'an@example.test');
    }

    /**
     * A checkout request for $lines (one 100 000 ₫ line by default), its totals worked out by VatMath.
     *
     * @param  list<CheckoutLine>|null  $lines
     */
    public static function checkoutRequest(?string $ulid = null, ?array $lines = null, string $code = 'AB12CD34'): CheckoutRequest
    {
        $lines ??= [self::line()];
        $totals = VatMath::totals($lines);

        return new CheckoutRequest(
            $ulid ?? (string) Str::ulid(), $code, 'fake-TENANT0000000000000000001', $lines, VatMath::vatLines($lines),
            $totals['net'], $totals['vat'], $totals['amount'], CarbonImmutable::parse('2026-12-14 10:00:00', 'UTC'),
            'https://console.example.test/thanh-toan', 'vi',
        );
    }

    /**
     * An invoice request for a checkout of $lines (one 100 000 ₫ line by default): an original unless
     * $kind says otherwise (a replacement or adjustment of invoice C26TAB 42; an adjustment of 0 ₫).
     *
     * @param  list<CheckoutLine>|null  $lines
     */
    public static function invoiceRequest(
        ?string $ulid = null, EInvoiceKind $kind = EInvoiceKind::Original, ?array $lines = null, string $code = 'AB12CD34',
    ): EInvoiceRequest {
        $lines ??= [self::line()];
        $original = $kind === EInvoiceKind::Original;
        $adjustment = $kind === EInvoiceKind::Adjustment;

        return new EInvoiceRequest(
            $ulid ?? (string) Str::ulid(), $code, $kind, $original ? null : 'C26TAB', $original ? null : 42,
            self::customer(), $lines, VatMath::vatLines($lines), VatMath::totals($lines)['amount'],
            CarbonImmutable::parse('2026-12-11 09:30:00', 'UTC'), $adjustment ? 0 : null, $adjustment ? 0 : null,
        );
    }
}
