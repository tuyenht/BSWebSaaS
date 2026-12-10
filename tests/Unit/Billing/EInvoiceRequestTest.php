<?php

use App\Modules\Shared\Billing\BillingCustomer;
use App\Modules\Shared\Billing\BuyerKind;
use App\Modules\Shared\Billing\EInvoiceKind;
use App\Modules\Shared\Billing\EInvoiceRequest;
use App\Modules\Shared\Billing\EInvoiceResult;
use App\Modules\Shared\Billing\EInvoiceStatus;
use App\Modules\Shared\Billing\VatMath;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Tests\Fixtures\BillingMoney;

/*
 * What an e-invoice issuer is told and answers (billing-pricing-spec §13.3): the values hold what the
 * einvoices table holds (migration 2123) — what an invoice is for, an adjustment's signed amounts (0 for
 * information only), the buyer's data under the keys of billing_accounts, an issued answer with its series,
 * number and issue time, a lookup code or link that may come later.
 */

/** @param  array<string, mixed>  $with */
function dtoInvoiceRequest(EInvoiceKind $kind, array $with = []): EInvoiceRequest
{
    $lines = [BillingMoney::line()];    // net 100 000, tax 10 000
    $args = [
        'einvoiceUlid' => (string) Str::ulid(), 'checkoutCode' => 'AB12CD34', 'kind' => $kind,
        'replacesSeries' => $kind === EInvoiceKind::Original ? null : 'C26TAB', 'replacesNumber' => $kind === EInvoiceKind::Original ? null : 42,
        'buyer' => BillingMoney::customer(), 'lines' => $lines, 'vat' => VatMath::vatLines($lines), 'amountVnd' => 110_000,
        'paidAt' => CarbonImmutable::now(), 'adjustNetVnd' => $kind === EInvoiceKind::Adjustment ? 0 : null,
        'adjustVatVnd' => $kind === EInvoiceKind::Adjustment ? 0 : null, ...$with,
    ];

    return new EInvoiceRequest(...$args);
}

it('asks for an original, a replacement or an adjustment of an issued invoice', function (): void {
    expect(dtoInvoiceRequest(EInvoiceKind::Original)->replacesSeries)->toBeNull()
        ->and(dtoInvoiceRequest(EInvoiceKind::Replacement)->replacesNumber)->toBe(42)
        ->and(dtoInvoiceRequest(EInvoiceKind::Adjustment)->adjustNetVnd)->toBe(0)                                        // information only
        ->and(dtoInvoiceRequest(EInvoiceKind::Adjustment, ['adjustNetVnd' => -100_000, 'adjustVatVnd' => -10_000])->adjustVatVnd)->toBe(-10_000)
        ->and(dtoInvoiceRequest(EInvoiceKind::Adjustment, ['adjustNetVnd' => 50_000, 'adjustVatVnd' => 5_000])->adjustNetVnd)->toBe(50_000);
});

it('leaves how far an adjustment goes down to the database, which counts the checkout\'s other adjustments', function (): void {
    // checkout 100 000 + 10 000; +50 000 / +5 000 issued; then −120 000 / −12 000 leaves 30 000 / 3 000 (2123 accepts it:
    // tests/Feature/Billing/VatMathDatabaseTest.php), so the request carries it to the issuer
    $down = dtoInvoiceRequest(EInvoiceKind::Adjustment, ['adjustNetVnd' => -120_000, 'adjustVatVnd' => -12_000]);

    expect([$down->adjustNetVnd, $down->adjustVatVnd])->toBe([-120_000, -12_000])
        ->and(dtoInvoiceRequest(EInvoiceKind::Adjustment, ['adjustNetVnd' => 0, 'adjustVatVnd' => -10_001])->adjustVatVnd)->toBe(-10_001);
});

it('refuses an invoice the table refuses', function (EInvoiceKind $kind, array $with, string $message): void {
    expect(fn () => dtoInvoiceRequest($kind, $with))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'an original naming an invoice' => [EInvoiceKind::Original, ['replacesSeries' => 'C26TAB', 'replacesNumber' => 42], 'replaces or adjusts no other'],
    'a replacement naming none' => [EInvoiceKind::Replacement, ['replacesSeries' => null, 'replacesNumber' => null], 'names the series and number'],
    'an adjustment without a number' => [EInvoiceKind::Adjustment, ['replacesNumber' => null], 'names the series and number'],
    'a series in lower case' => [EInvoiceKind::Replacement, ['replacesSeries' => 'c26tab'], 'capitals'],
    'a series too long' => [EInvoiceKind::Replacement, ['replacesSeries' => 'C26TABCDEFGHI'], 'printable ASCII'],
    'a number 0' => [EInvoiceKind::Replacement, ['replacesNumber' => 0], '1 to 99 999 999'],
    'a number too large' => [EInvoiceKind::Replacement, ['replacesNumber' => 100_000_000], '1 to 99 999 999'],
    'an adjustment without amounts' => [EInvoiceKind::Adjustment, ['adjustNetVnd' => null], 'carries its amount'],
    'an original with adjustment amounts' => [EInvoiceKind::Original, ['adjustNetVnd' => 0, 'adjustVatVnd' => 0], 'carries no adjustment amounts'],
    'a replacement with one adjustment amount' => [EInvoiceKind::Replacement, ['adjustVatVnd' => 5], 'carries no adjustment amounts'],
    'an amount that is not the lines\'' => [EInvoiceKind::Original, ['amountVnd' => 110_001], 'is not that of the lines'],
    'no line' => [EInvoiceKind::Original, ['lines' => [], 'vat' => []], 'at least one line'],
    'tax lines that are not VatMath\'s' => [EInvoiceKind::Original, ['vat' => []], 'not the tax of the lines'],
    'a lower-case ulid' => [EInvoiceKind::Original, ['einvoiceUlid' => strtolower((string) Str::ulid())], 'not a ulid'],
    'an order code in lower case' => [EInvoiceKind::Original, ['checkoutCode' => 'ab12cd34'], 'capital letters'],
]);

it('keeps the buyer under the keys of billing_accounts, and reads it back', function (): void {
    $company = BillingMoney::customer();
    $person = BillingMoney::customer(BuyerKind::Person);

    expect($company->toSnapshot())->toBe([
        'buyer_kind' => 'company', 'buyer_name' => 'Công ty TNHH An Bình', 'tax_code' => '0101234567',
        'address' => '12 Lê Lợi, Hà Nội', 'invoice_email' => 'ketoan@example.test',
    ])
        ->and($person->toSnapshot())->toBe([    // no tax code or address: left out
            'buyer_kind' => 'person', 'buyer_name' => 'Nguyễn Văn An', 'invoice_email' => 'an@example.test',
        ])
        ->and(BillingCustomer::fromSnapshot($company->tenantUlid, $company->toSnapshot()))->toEqual($company)
        ->and(BillingCustomer::fromSnapshot($person->tenantUlid, ['buyer_kind' => 'person', 'buyer_name' => 'Nguyễn Văn An', 'invoice_email' => 'an@example.test']))
        ->toEqual($person);
});

it('refuses a buyer an invoice cannot be made out to', function (array $snapshot, string $message): void {
    $base = BillingMoney::customer()->toSnapshot();

    expect(fn () => BillingCustomer::fromSnapshot('TENANT0000000000000000001', [...$base, ...$snapshot]))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'a company without a tax code' => [['tax_code' => null], 'tax code and an address'],
    'a company without an address' => [['address' => null], 'tax code and an address'],
    'a company with a blank address' => [['address' => "\u{00A0} "], 'tax code and an address'],
    'a company with a tax code that is not text' => [['tax_code' => 101234567], 'tax code and an address'],
    'a blank name' => [['buyer_name' => ' '], 'cannot be blank'],
    'a name of control characters only' => [['buyer_name' => "\u{0001}\u{0001}"], 'cannot be blank'],
    'a blank e-mail' => [['invoice_email' => ''], 'cannot be blank'],
    'more than an invoice keeps' => [['address' => str_repeat('ơ', 2000)], 'more than the 4096'],
    'no kind' => [['buyer_kind' => 'shop'], 'no buyer kind'],
    'a name that is not text' => [['buyer_name' => 42], 'not text'],
]);

it('puts the buyer in one spelling, and refuses no account or snapshot an invoice can be made out to', function (): void {
    // a person's blank address (billing_accounts keeps '') is none, not a refusal: the payment is still applied
    $person = new BillingCustomer('T1', BuyerKind::Person, ' Nguyễn Văn An ', '', '', "an@example.test\u{00A0}");
    $company = new BillingCustomer('T1', BuyerKind::Company, "Công ty\tAn Bình", ' 0101234567 ', "12 Lê Lợi\r\nHà Nội\u{0000}", 'kt@example.test');

    expect([$person->buyerName, $person->taxCode, $person->address, $person->invoiceEmail])->toBe(['Nguyễn Văn An', null, null, 'an@example.test'])
        ->and([$company->buyerName, $company->taxCode, $company->address])->toBe(['Công ty An Bình', '0101234567', '12 Lê Lợi Hà Nội'])
        ->and(BillingCustomer::fromSnapshot('T1', $company->toSnapshot()))->toEqual($company);

    // snapshots the 2123 CHECK keeps (any tax code text, any length within 4 KB, a person's tax code of any JSON type, other keys)
    $kept = [
        ['buyer_kind' => 'company', 'buyer_name' => 'A', 'tax_code' => 'MST 0101234567 ', 'address' => 'x', 'invoice_email' => 'a@b'],
        ['buyer_kind' => 'person', 'buyer_name' => str_repeat('ơ', 300), 'tax_code' => 123, 'address' => ['x'], 'invoice_email' => 'a@b', 'note' => 1],
        ['buyer_kind' => 'person', 'buyer_name' => "An\u{0001}", 'tax_code' => ' ', 'invoice_email' => "a@b\n"],
    ];
    expect(BillingCustomer::fromSnapshot('T1', $kept[0])->taxCode)->toBe('MST 0101234567')
        ->and(BillingCustomer::fromSnapshot('T1', $kept[1])->toSnapshot())->toBe(['buyer_kind' => 'person', 'buyer_name' => str_repeat('ơ', 300), 'invoice_email' => 'a@b'])
        ->and(BillingCustomer::fromSnapshot('T1', $kept[2])->toSnapshot())->toBe(['buyer_kind' => 'person', 'buyer_name' => 'An', 'invoice_email' => 'a@b']);
});

it('takes a branch and a 12-digit tax code', function (): void {
    $branch = new BillingCustomer('T1', BuyerKind::Company, 'Chi nhánh', '0101234567-001', 'Đà Nẵng', 'cn@example.test');
    $twelve = new BillingCustomer('T1', BuyerKind::Company, 'Hộ kinh doanh', '001234567890', 'Huế', 'hkd@example.test');

    expect($branch->taxCode)->toBe('0101234567-001')->and($twelve->taxCode)->toBe('001234567890');
});

it('takes a buyer typed in only as billing_accounts keeps it', function (string $kind, string $name, ?string $taxCode, ?string $address, string $email, ?string $state, ?string $message): void {
    $entry = fn (): BillingCustomer => BillingCustomer::forEntry('T1', BuyerKind::from($kind), $name, $taxCode, $address, $email);

    if ($message === null) {
        expect([$entry()->buyerName, $entry()->taxCode, $entry()->address, $entry()->invoiceEmail])->toBe([$name, $taxCode, $address, $email]);
    } else {
        expect($entry)->toThrow(InvalidArgumentException::class, $message);
    }
    if ($state !== null && $message !== 'tax code and an address') {
        // the loading way in still takes it: what is stored is never refused for a shape only billing_accounts holds
        expect(new BillingCustomer('T1', BuyerKind::from($kind), $name, $taxCode, $address, $email)->toSnapshot())
            ->toMatchArray(['buyer_name' => $name, 'invoice_email' => $email]);
    }
})->with(BillingMoney::accountCases());

it('refuses a typed-in buyer with a blank name, e-mail or company address, which billing_accounts would keep', function (): void {
    $entry = fn (string $name = 'An', string $email = 'a@b.vn', ?string $address = '12 Lê Lợi'): BillingCustomer => BillingCustomer::forEntry(
        'T1', BuyerKind::Company, $name, '0101234567', $address, $email,
    );

    expect(fn () => $entry(name: ' '))->toThrow(InvalidArgumentException::class, 'cannot be blank')
        ->and(fn () => $entry(name: "\u{00A0}\t"))->toThrow(InvalidArgumentException::class, 'cannot be blank')
        ->and(fn () => $entry(email: ''))->toThrow(InvalidArgumentException::class, 'cannot be blank')
        ->and(fn () => $entry(address: ' '))->toThrow(InvalidArgumentException::class, 'tax code and an address')
        // typed with stray spaces or a line break: held, and written, in one spelling
        ->and(BillingCustomer::forEntry('T1', BuyerKind::Person, " An\nBình ", "0101234567\n", ' ', 'a@b.vn ')->toSnapshot())
        ->toBe(['buyer_kind' => 'person', 'buyer_name' => 'An Bình', 'tax_code' => '0101234567', 'invoice_email' => 'a@b.vn']);
});

it('answers requested, issued with its series, number and time, or failed with its error', function (): void {
    $at = CarbonImmutable::now();

    expect(new EInvoiceResult(EInvoiceStatus::Requested)->status)->toBe(EInvoiceStatus::Requested)
        ->and(new EInvoiceResult(EInvoiceStatus::Issued, 'BKAV-1', 'C26TAB', 42, issuedAt: $at)->lookupCode)->toBeNull()    // filled in later
        ->and(new EInvoiceResult(EInvoiceStatus::Issued, null, 'C26TAB', 42, 'ABC123XYZ', 'https://tracuu.example.test/x', $at)->lookupUrl)
        ->toBe('https://tracuu.example.test/x')
        ->and(new EInvoiceResult(EInvoiceStatus::Failed, errorCode: 'MST_INVALID')->errorCode)->toBe('MST_INVALID');
});

it('refuses an answer the table refuses', function (EInvoiceStatus $status, array $with, string $message): void {
    $args = ['status' => $status, ...$with];

    expect(fn () => new EInvoiceResult(...$args))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'issued without a series' => [EInvoiceStatus::Issued, ['number' => 42, 'issuedAt' => CarbonImmutable::now()], 'series, number and issue time'],
    'issued without a number' => [EInvoiceStatus::Issued, ['series' => 'C26TAB', 'issuedAt' => CarbonImmutable::now()], 'series, number and issue time'],
    'issued without a time' => [EInvoiceStatus::Issued, ['series' => 'C26TAB', 'number' => 42], 'series, number and issue time'],
    'requested with an issue time' => [EInvoiceStatus::Requested, ['issuedAt' => CarbonImmutable::now()], 'has no issue time'],
    'failed with an issue time' => [EInvoiceStatus::Failed, ['issuedAt' => CarbonImmutable::now()], 'has no issue time'],
    'a series in lower case' => [EInvoiceStatus::Requested, ['series' => 'c26tab'], 'capitals'],
    'a number 0' => [EInvoiceStatus::Requested, ['number' => 0], '1 to 99 999 999'],
    'a reference with a space' => [EInvoiceStatus::Requested, ['providerRef' => 'BKAV 1'], 'printable ASCII'],
    'a lookup code with a no-break space' => [EInvoiceStatus::Requested, ['lookupCode' => "ABC\u{00A0}1"], 'printable ASCII'],
    'a lookup code too long' => [EInvoiceStatus::Requested, ['lookupCode' => str_repeat('A', 41)], 'printable ASCII'],
    'a lookup link over http' => [EInvoiceStatus::Requested, ['lookupUrl' => 'http://tracuu.example.test/x'], 'https'],
    'an error code on a requested answer' => [EInvoiceStatus::Requested, ['errorCode' => 'X'], 'Only a failed answer'],
    'a blank error code' => [EInvoiceStatus::Failed, ['errorCode' => ' '], 'cannot be blank'],
    'an error code with a line break' => [EInvoiceStatus::Failed, ['errorCode' => "MST\nINVALID"], 'control character'],
    'a lookup link with a NUL' => [EInvoiceStatus::Requested, ['lookupUrl' => "https://tracuu.example.test/\u{0000}"], 'https'],
]);

it('refuses an issue time more than 5 minutes ahead', function (int $seconds): void {
    $at = CarbonImmutable::now()->addSeconds($seconds);    // worked out when the test runs, not when the file is read

    expect(fn () => new EInvoiceResult(EInvoiceStatus::Issued, null, 'C26TAB', 42, issuedAt: $at))->toThrow(InvalidArgumentException::class, '5 minutes ahead');
})->with([
    'more than 5 minutes ahead' => [6 * 60],
    'in the wrong time zone' => [7 * 3600],
]);

it('takes an issue time up to 5 minutes ahead, for a provider\'s clock that runs fast', function (): void {
    $at = CarbonImmutable::now()->addMinutes(4);

    expect(new EInvoiceResult(EInvoiceStatus::Issued, null, 'C26TAB', 42, issuedAt: $at)->issuedAt)->toBe($at);
});
