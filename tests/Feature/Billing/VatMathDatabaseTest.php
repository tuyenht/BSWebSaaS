<?php

use App\Modules\Shared\Billing\BillingCustomer;
use App\Modules\Shared\Billing\BuyerKind;
use App\Modules\Shared\Billing\CheckoutLine;
use App\Modules\Shared\Billing\EInvoiceKind;
use App\Modules\Shared\Billing\EInvoiceRequest;
use App\Modules\Shared\Billing\VatMath;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Fixtures\BillingMoney;

/*
 * The app's billing values and the database agree (billing-pricing-spec §13.1, §13.3): each bill of the
 * shared dataset (tests/Fixtures/BillingMoney.php), totalled by VatMath, is written as a checkout with its
 * lines and passes the database's own totals guard at commit (migration 2122), and one VND more tax does
 * not; a buyer as BillingCustomer keeps it is a buyer an invoice can be made out to (migration 2123), one
 * it refuses the table refuses too, every snapshot the table keeps loads into one, and its 4 096-byte limit
 * is the table's to the byte; an adjustment the table takes, counting the checkout's other adjustments, an
 * EInvoiceRequest carries; and a buyer BillingCustomer::forEntry() takes, billing_accounts keeps (migration
 * 2121), one it refuses for that table's shapes and lengths the table refuses.
 */

beforeEach(function (): void {
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate billing_checkouts, subscriptions, billing_accounts, billing_discount_groups, billing_items restart identity cascade');
});

afterEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate billing_checkouts, subscriptions, billing_accounts, billing_discount_groups, billing_items restart identity cascade');
});

/** The SQLSTATE $run fails with (at a statement or at commit), or null when it does not fail. */
function vmFailure(Closure $run): ?string
{
    try {
        $run();
    } catch (PDOException $e) {
        $state = $e->errorInfo[0] ?? $e->getCode();

        return is_string($state) && $state !== '' ? $state : 'unknown';
    }

    return null;
}

/**
 * Opens, as the app and in one transaction, a one-off service checkout of website A with $lines as
 * quote-only lines (no price: any rate may be carried) of one item, its tax $vat; returns its id.
 *
 * @param  list<CheckoutLine>  $lines
 */
function vmOpen(array $lines, int $net, int $vat): int
{
    $item = DB::table('billing_items')->value('id') ?? DB::table('billing_items')->insertGetId([
        'code' => 'vm.'.Str::lower(Str::random(10)), 'kind' => 'service', 'recurrence' => 'monthly', 'scope' => 'site',
    ]);

    return DB::transaction(function () use ($lines, $net, $vat, $item): int {
        $id = (int) DB::table('billing_checkouts')->insertGetId([
            'ulid' => (string) Str::ulid(), 'code' => Str::upper(Str::random(10)), 'tenant_id' => 1, 'site_id' => 1, 'purpose' => 'service',
            'net_vnd' => $net, 'vat_vnd' => $vat, 'amount_vnd' => $net + $vat, 'pricing_version' => 1, 'status' => 'open', 'gateway' => 'self',
            'expires_at' => now()->addDays(3),
        ]);
        foreach ($lines as $line) {
            DB::table('billing_checkout_lines')->insert([
                'checkout_id' => $id, 'item_id' => $item, 'price_id' => null, 'label' => $line->label, 'quantity' => $line->quantity,
                'unit_price_vnd' => $line->unitPriceVnd, 'discount_vnd' => $line->discountVnd, 'net_vnd' => $line->netVnd,
                'tax_code' => $line->taxCode->value, 'vat_rate_bp' => $line->vatRateBp,
            ]);
        }

        return $id;
    });
}

it('totals every bill of the shared dataset exactly as the database\'s totals guard does', function (array $lines, int $net, int $vat): void {
    $checkoutLines = BillingMoney::lines($lines);
    $totals = VatMath::totals($checkoutLines);

    expect(DB::scalar('select current_user'))->toBe('app_user')
        ->and($totals)->toBe(['net' => $net, 'vat' => $vat, 'amount' => $net + $vat])
        ->and(vmFailure(fn () => vmOpen($checkoutLines, $totals['net'], $totals['vat'])))->toBeNull()
        ->and(vmFailure(fn () => vmOpen($checkoutLines, $totals['net'], $totals['vat'] + 1)))->toBe('23514');
    if ($totals['vat'] > 0) {
        expect(vmFailure(fn () => vmOpen($checkoutLines, $totals['net'], $totals['vat'] - 1)))->toBe('23514');
    }

    // what the guard let through is VatMath's figure, as stored
    expect(DB::table('billing_checkouts')->get(['net_vnd', 'vat_vnd', 'amount_vnd'])->map(fn ($r): array => (array) $r)->all())
        ->toBe([['net_vnd' => $net, 'vat_vnd' => $vat, 'amount_vnd' => $net + $vat]]);
})->with(BillingMoney::vatCases());

it('keeps a buyer an invoice can be made out to, and the table refuses what BillingCustomer refuses', function (): void {
    $id = vmOpen([BillingMoney::line()], 100_000, 10_000);
    DB::table('billing_checkouts')->where('id', $id)->update([
        'status' => 'paid', 'gateway_ref' => 'FT0001', 'received_vnd' => 110_000, 'paid_at' => now(), 'applied_at' => now(),
    ]);
    $invoice = fn (array $snapshot, string $kind = 'original', ?int $replaces = null, ?int $net = null, ?int $vat = null): Closure => fn () => DB::table('einvoices')->insertGetId([
        'ulid' => (string) Str::ulid(), 'checkout_id' => $id, 'kind' => $kind, 'replaces_id' => $replaces, 'provider' => 'bkav',
        'status' => 'requested', 'buyer_snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR), 'adjust_net_vnd' => $net, 'adjust_vat_vnd' => $vat,
    ]);
    $company = BillingMoney::customer()->toSnapshot();
    $person = BillingMoney::customer(BuyerKind::Person)->toSnapshot();

    expect(vmFailure($invoice($company)))->toBeNull()
        ->and(vmFailure($invoice($person)))->toBe('23505');    // one original per checkout: the snapshot itself passed

    $original = (int) DB::table('einvoices')->value('id');
    DB::table('einvoices')->where('id', $original)->update(['status' => 'issued', 'series' => 'C26TAB', 'number' => 1, 'issued_at' => now()]);
    expect(vmFailure($invoice($person, 'adjustment', $original, 0, 0)))->toBeNull()    // information only, a person's data
        ->and(BillingCustomer::fromSnapshot('T1', (array) json_decode((string) DB::table('einvoices')->where('id', $original)->value('buyer_snapshot'), true)))
        ->toEqual(new BillingCustomer('T1', BuyerKind::Company, $company['buyer_name'], $company['tax_code'], $company['address'], $company['invoice_email']));

    foreach ([['tax_code' => null], ['address' => null], ['buyer_name' => ' '], ['invoice_email' => ''], ['buyer_kind' => 'shop']] as $wrong) {
        $snapshot = [...$company, ...$wrong];
        expect(fn () => BillingCustomer::fromSnapshot('T1', $snapshot))->toThrow(InvalidArgumentException::class)
            ->and(vmFailure($invoice($snapshot, 'adjustment', $original, 0, 0)))->toBe('23514');
    }
});

/**
 * A paid checkout of 100 000 ₫ + 10 % with its original invoice issued.
 *
 * @return array{0: int, 1: int} [checkout id, original id]
 */
function vmPaidAndIssued(): array
{
    $id = vmOpen([BillingMoney::line()], 100_000, 10_000);
    DB::table('billing_checkouts')->where('id', $id)->update([
        'status' => 'paid', 'gateway_ref' => 'FT0001', 'received_vnd' => 110_000, 'paid_at' => now(), 'applied_at' => now(),
    ]);
    $original = (int) DB::table('einvoices')->insertGetId([
        'ulid' => (string) Str::ulid(), 'checkout_id' => $id, 'kind' => 'original', 'provider' => 'bkav', 'status' => 'requested',
        'buyer_snapshot' => json_encode(BillingMoney::customer()->toSnapshot(), JSON_THROW_ON_ERROR),
    ]);
    DB::table('einvoices')->where('id', $original)->update(['status' => 'issued', 'series' => 'C26TAB', 'number' => 1, 'issued_at' => now()]);

    return [$id, $original];
}

/**
 * Adds, as the app, an adjustment of $original by ($net, $vat) carrying $snapshot; the SQLSTATE it fails
 * with, or null.
 *
 * @param  array<array-key, mixed>|null  $snapshot
 */
function vmAdjust(int $checkout, int $original, int $net, int $vat, ?array $snapshot = null): ?string
{
    return vmFailure(fn () => DB::table('einvoices')->insert([
        'ulid' => (string) Str::ulid(), 'checkout_id' => $checkout, 'kind' => 'adjustment', 'replaces_id' => $original, 'provider' => 'bkav',
        'status' => 'requested', 'adjust_net_vnd' => $net, 'adjust_vat_vnd' => $vat,
        'buyer_snapshot' => json_encode($snapshot ?? BillingMoney::customer()->toSnapshot(), JSON_THROW_ON_ERROR),
    ]));
}

it('takes an adjustment below the checkout\'s own totals once others raised them, as the request does', function (): void {
    [$checkout, $original] = vmPaidAndIssued();

    expect(vmAdjust($checkout, $original, 50_000, 5_000))->toBeNull();
    DB::table('einvoices')->where('kind', 'adjustment')->update(['status' => 'issued', 'series' => 'C26TAB', 'number' => 2, 'issued_at' => now()]);

    // 100 000 + 50 000 − 120 000 = 30 000 ≥ 0: the request carries what the table takes; the table alone refuses one VND more
    $request = new EInvoiceRequest(
        (string) Str::ulid(), 'AB12CD34', EInvoiceKind::Adjustment, 'C26TAB', 1, BillingMoney::customer(), [BillingMoney::line()],
        VatMath::vatLines([BillingMoney::line()]), 110_000, CarbonImmutable::now(), -120_000, -12_000,
    );
    expect(vmAdjust($checkout, $original, (int) $request->adjustNetVnd, (int) $request->adjustVatVnd))->toBeNull()
        ->and(vmAdjust($checkout, $original, -30_001, 0))->toBe('23514');
});

it('loads every buyer snapshot the table keeps, and holds its 4 096 bytes to the byte', function (): void {
    [$checkout, $original] = vmPaidAndIssued();

    $kept = [
        ['buyer_kind' => 'company', 'buyer_name' => 'A', 'tax_code' => '0101234567 ', 'address' => 'x', 'invoice_email' => 'a@b'],
        ['buyer_kind' => 'company', 'buyer_name' => str_repeat('ơ', 300), 'tax_code' => 'MST?', 'address' => "Phố\u{0001}Huế", 'invoice_email' => 'a@b'],
        ['buyer_kind' => 'person', 'buyer_name' => "An\nBình", 'tax_code' => 123, 'address' => '', 'invoice_email' => 'a@b', 'note' => [1]],
        ['buyer_kind' => 'person', 'buyer_name' => 'An', 'invoice_email' => 'a@b'],
    ];
    foreach ($kept as $snapshot) {
        expect(vmAdjust($checkout, $original, 0, 0, $snapshot))->toBeNull()
            ->and(vmAdjust($checkout, $original, 0, 0, BillingCustomer::fromSnapshot('T1', $snapshot)->toSnapshot()))->toBeNull();
    }

    // escaped and multi-byte characters in the name, then 'A' up to exactly 4 096 bytes of jsonb text
    $fill = fn (int $bytes): BillingCustomer => new BillingCustomer('T1', BuyerKind::Person, '"\\/ơ'."\u{2028}".'x'.str_repeat('A', $bytes), null, null, 'a@b');
    $base = (int) DB::scalar('select octet_length(?::jsonb::text)', [json_encode($fill(0)->toSnapshot(), JSON_THROW_ON_ERROR)]);
    $fits = $fill(4096 - $base);

    expect(DB::scalar('select octet_length(?::jsonb::text)', [json_encode($fits->toSnapshot(), JSON_THROW_ON_ERROR)]))->toBe(4096)
        ->and(vmAdjust($checkout, $original, 0, 0, $fits->toSnapshot()))->toBeNull()
        ->and(fn () => $fill(4096 - $base + 1))->toThrow(InvalidArgumentException::class, 'more than the 4096')
        ->and(vmAdjust($checkout, $original, 0, 0, [...$fits->toSnapshot(), 'buyer_name' => $fits->buyerName.'A']))->toBe('23514');
});

it('keeps every buyer forEntry takes in billing_accounts, which refuses each one forEntry refuses', function (string $kind, string $name, ?string $taxCode, ?string $address, string $email, ?string $state, ?string $message): void {
    $row = fn (string $name, ?string $taxCode, ?string $address, string $email): array => [
        'tenant_id' => 1, 'gateway' => 'self', 'gateway_client_ref' => 'self-T1', 'buyer_kind' => $kind,
        'buyer_name' => $name, 'tax_code' => $taxCode, 'address' => $address, 'invoice_email' => $email,
    ];

    DB::beginTransaction();    // rolled back: one account per tenant and gateway, and app_user may not delete one
    try {
        expect(DB::scalar('select current_user'))->toBe('app_user');
        if ($message !== null) {
            expect(fn () => BillingCustomer::forEntry('T1', BuyerKind::from($kind), $name, $taxCode, $address, $email))->toThrow(InvalidArgumentException::class, $message)
                ->and(vmFailure(fn () => DB::table('billing_accounts')->insert($row($name, $taxCode, $address, $email))))->toBe($state);
        } else {
            $entry = BillingCustomer::forEntry('T1', BuyerKind::from($kind), $name, $taxCode, $address, $email);
            expect($state)->toBeNull()
                ->and(vmFailure(fn () => DB::table('billing_accounts')->insert($row($entry->buyerName, $entry->taxCode, $entry->address, $entry->invoiceEmail))))->toBeNull();

            // and the stored row loads back as the same buyer
            $stored = DB::table('billing_accounts')->first(['buyer_kind', 'buyer_name', 'tax_code', 'address', 'invoice_email']);
            expect(new BillingCustomer('T1', BuyerKind::from((string) $stored?->buyer_kind), (string) $stored?->buyer_name, $stored?->tax_code, $stored?->address, (string) $stored?->invoice_email))
                ->toEqual($entry);
        }
    } finally {
        DB::rollBack();
    }
})->with(BillingMoney::accountCases());
