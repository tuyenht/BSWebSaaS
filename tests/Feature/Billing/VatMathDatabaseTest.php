<?php

use App\Modules\Shared\Billing\BillingCustomer;
use App\Modules\Shared\Billing\BuyerKind;
use App\Modules\Shared\Billing\CheckoutLine;
use App\Modules\Shared\Billing\VatMath;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Fixtures\BillingMoney;

/*
 * The app's billing values and the database agree (billing-pricing-spec §13.1, §13.3): each bill of the
 * shared dataset (tests/Fixtures/BillingMoney.php), totalled by VatMath, is written as a checkout with its
 * lines and passes the database's own totals guard at commit (migration 2122), and one VND more tax does
 * not; a buyer as BillingCustomer keeps it is a buyer an invoice can be made out to (migration 2123), and
 * one it refuses the table refuses too.
 */

beforeEach(function (): void {
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate billing_checkouts, subscriptions, billing_discount_groups, billing_items restart identity cascade');
});

afterEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate billing_checkouts, subscriptions, billing_discount_groups, billing_items restart identity cascade');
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
