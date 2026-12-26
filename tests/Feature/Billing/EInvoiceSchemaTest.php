<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * The e-invoices of paid checkouts and, in phase 1, the staff queue of invoices to issue by hand on Bkav
 * (billing-pricing-spec §2.2 e, §13.3 «hàng đợi hóa đơn»; issue #1312). The database itself keeps one
 * original per paid checkout and none for a checkout not paid; a replacement or an adjustment pointing
 * to an issued original or replacement of the same checkout, never both of one invoice at once; the
 * adjustments never taking the checkout's invoiced amount below zero; a typed number never entered
 * twice, and on an issued invoice corrected at most once, recorded by the guard; what an invoice is for
 * and its amounts frozen, its buyer data frozen once issued. app_user changes only
 * the columns the issuing Actions change and can never delete. einvoices has no site_id: platform-wide
 * (D6), readable with no website context, and only the Billing module names it
 * (tests/Arch/BillingMoneyTablesChokepointTest.php).
 */

beforeEach(function (): void {
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate billing_checkouts, billing_discount_groups, billing_items restart identity cascade');
});

afterEach(function (): void {
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_checkouts, billing_discount_groups, billing_items restart identity cascade');
    $admin->table('users')->where('email', 'like', 'ei-%@example.test')->delete();
});

/** The SQLSTATE $run fails with, or null when it does not fail. */
function eiFailure(Closure $run): ?string
{
    try {
        $run();
    } catch (PDOException $e) {
        $state = $e->errorInfo[0] ?? $e->getCode();

        return is_string($state) && $state !== '' ? $state : 'unknown';
    }

    return null;
}

/** The message $run fails with, or '' when it does not fail. */
function eiMessage(Closure $run): string
{
    try {
        $run();
    } catch (PDOException $e) {
        return $e->getMessage();
    }

    return '';
}

/**
 * A checkout of website A for a one-off service, 100 000 ₫ + 10 % tax, opened as the app and left in
 * $status: paid (by a bank transfer of the amount due), open, expired (its deadline passed) or cancelled.
 */
function eiCheckout(string $status = 'paid'): int
{
    $item = (int) DB::table('billing_items')->insertGetId([
        'code' => 'ei.'.Str::lower(Str::random(10)), 'kind' => 'service', 'recurrence' => 'once', 'scope' => 'site',
    ]);
    $past = $status === 'expired';
    $id = DB::transaction(function () use ($item, $past): int {
        $id = (int) DB::table('billing_checkouts')->insertGetId([
            'ulid' => (string) Str::ulid(), 'code' => Str::upper(Str::random(10)), 'tenant_id' => 1, 'site_id' => 1, 'purpose' => 'service',
            'net_vnd' => 100_000, 'vat_vnd' => 10_000, 'amount_vnd' => 110_000, 'pricing_version' => 1, 'status' => 'open', 'gateway' => 'self',
            // created_at is always the opening transaction's start (2124): an expired one gets a deadline 1 ms on
            'expires_at' => $past ? DB::raw("now() + interval '1 millisecond'") : now()->addDays(3),
        ]);
        DB::table('billing_checkout_lines')->insert([
            'checkout_id' => $id, 'item_id' => $item, 'label' => 'Dịch vụ', 'quantity' => 1, 'unit_price_vnd' => 100_000,
            'net_vnd' => 100_000, 'tax_code' => 'vat', 'vat_rate_bp' => 1000,
        ]);

        return $id;
    });
    for ($i = 0; $past && $i < 100 && ! DB::scalar('select expires_at < clock_timestamp() from billing_checkouts where id = ?', [$id]); $i++) {
        usleep(2_000);
    }
    match ($status) {
        'paid' => DB::update(
            "update billing_checkouts set status = 'paid', gateway_ref = ?, received_vnd = amount_vnd, paid_at = now(), applied_at = now() where id = ?",
            ['FT'.Str::upper(Str::random(10)), $id],
        ),
        'expired', 'cancelled' => DB::table('billing_checkouts')->where('id', $id)->update(['status' => $status]),
        default => null,
    };

    return $id;
}

/**
 * A company buyer's invoice data, under billing_accounts' keys, unless $with says otherwise.
 *
 * @param  array<string, mixed>  $with
 * @return array<string, mixed>
 */
function eiBuyer(array $with = []): array
{
    return [
        'buyer_kind' => 'company', 'buyer_name' => 'Công ty TNHH An Vinh', 'tax_code' => '0101234567', 'address' => 'Hà Nội',
        'invoice_email' => 'ketoan@example.test', ...$with,
    ];
}

/**
 * Requests an invoice of $checkout, as the app unless $admin: an original for the buyer's invoice data
 * unless $with says otherwise. Returns its id.
 *
 * @param  array<string, mixed>  $with
 */
function eiRequest(int $checkout, array $with = [], bool $admin = false): Closure
{
    return fn (): int => (int) DB::connection($admin ? 'pgsql_admin' : null)->table('einvoices')->insertGetId([
        'ulid' => (string) Str::ulid(), 'checkout_id' => $checkout, 'kind' => 'original', 'provider' => 'bkav', 'status' => 'requested',
        'buyer_snapshot' => json_encode(eiBuyer()),
        ...$with,
    ]);
}

/**
 * An adjustment of $invoice (a reduction of 10 000 ₫ + 1 000 ₫ tax unless $with says otherwise).
 *
 * @param  array<string, mixed>  $with
 * @return array<string, mixed>
 */
function eiAdjustment(int $invoice, array $with = []): array
{
    return ['kind' => 'adjustment', 'replaces_id' => $invoice, 'adjust_net_vnd' => -10_000, 'adjust_vat_vnd' => -1_000, ...$with];
}

/** @param array<string, mixed> $values */
function eiUpdate(int $id, array $values, bool $admin = false): Closure
{
    return fn () => DB::connection($admin ? 'pgsql_admin' : null)->table('einvoices')->where('id', $id)->update($values);
}

/**
 * What staff type when they have issued an invoice on Bkav: series, number, lookup code and time.
 *
 * @param  array<string, mixed>  $with
 * @return array<string, mixed>
 */
function eiIssued(int $number, array $with = []): array
{
    return [
        'status' => 'issued', 'series' => '1C26TAA', 'number' => $number, 'issued_at' => now(), 'lookup_code' => 'AB12CD34EF',
        'lookup_url' => 'https://tracuu.example.test/', 'updated_at' => now(), ...$with,
    ];
}

function eiUser(string $name): int
{
    return (int) DB::connection('pgsql_admin')->table('users')->insertGetId([
        'ulid' => (string) Str::ulid(), 'name' => $name, 'email' => 'ei-'.Str::lower(Str::random(8)).'@example.test',
        'password' => 'x', 'created_at' => now(), 'updated_at' => now(),
    ]);
}

it('keeps an adjustment\'s money in whole VND, and has no website column', function (): void {
    $columns = DB::table('information_schema.columns')->where('table_schema', 'public')->where('table_name', 'einvoices')
        ->orderBy('column_name')->get(['column_name', 'data_type']);

    expect($columns->filter(fn ($c): bool => str_ends_with($c->column_name, '_vnd'))->map(fn ($c): string => "{$c->column_name} {$c->data_type}")->values()->all())
        ->toBe(['adjust_net_vnd bigint', 'adjust_vat_vnd bigint'])
        ->and($columns->pluck('column_name')->all())->not->toContain('site_id')
        ->and($columns->pluck('column_name')->all())->not->toContain('tenant_id');
});

it('requests one original invoice per paid checkout, and none for a checkout not paid', function (): void {
    $paid = eiCheckout();
    $other = eiCheckout();

    expect(DB::scalar('select current_user'))->toBe('app_user')
        ->and(eiFailure(eiRequest($paid)))->toBeNull()
        ->and(eiFailure(eiRequest($paid)))->toBe('23505')                                                    // one original
        ->and(eiMessage(eiRequest($paid)))->toContain('einvoices_one_original')
        ->and(eiMessage(eiRequest(eiCheckout('open'))))->toContain('is not paid')
        ->and(eiMessage(eiRequest(eiCheckout('expired'))))->toContain('is not paid')                         // a late transfer may still pay it
        ->and(eiMessage(eiRequest(eiCheckout('cancelled'))))->toContain('is not paid')
        ->and(eiMessage(eiRequest(999_999)))->toContain('is not paid')
        ->and(eiMessage(eiRequest($other, eiIssued(1))))->toContain('born requested')                       // never typed in as issued
        ->and(eiMessage(eiRequest($other, ['status' => 'failed'])))->toContain('born requested')
        ->and(eiMessage(eiRequest($other, eiIssued(1), admin: true)))->toContain('born requested')           // for every writer
        ->and(DB::table('einvoices')->where('kind', 'original')->pluck('checkout_id')->all())->toBe([$paid]);
});

it('replaces or adjusts only an issued invoice of the same checkout, and a replaced one no more', function (): void {
    $a = eiCheckout();
    $b = eiCheckout();
    $original = eiRequest($a)();
    $otherOriginal = eiRequest($b)();
    eiUpdate($otherOriginal, eiIssued(2))();

    expect(eiMessage(eiRequest($a, ['kind' => 'replacement', 'replaces_id' => $original])))->toContain('only an issued invoice')
        ->and(eiMessage(eiRequest($a, eiAdjustment($original))))->toContain('only an issued invoice')
        ->and(eiMessage(eiRequest($a, eiAdjustment($otherOriginal))))->toContain('is not an invoice of checkout')
        ->and(eiMessage(eiRequest($a, ['kind' => 'replacement', 'replaces_id' => $otherOriginal])))->toContain('is not an invoice of checkout')
        ->and(eiMessage(eiRequest($a, ['kind' => 'replacement', 'replaces_id' => 999_999])))->toContain('is not an invoice of checkout');

    eiUpdate($original, eiIssued(1))();
    expect(eiMessage(eiRequest($b, ['replaces_id' => $otherOriginal])))->toContain('einvoices_replaces_check')   // an original replaces nothing
        ->and(eiMessage(eiRequest($a, ['kind' => 'replacement'])))->toContain('einvoices_replaces_check');      // a replacement replaces one

    $replacement = eiRequest($a, ['kind' => 'replacement', 'replaces_id' => $original])();
    eiUpdate($replacement, eiIssued(3))();

    expect(eiFailure(eiRequest($a, ['kind' => 'replacement', 'replaces_id' => $original])))->toBe('23505')  // replaced once
        ->and(eiMessage(eiRequest($a, ['kind' => 'replacement', 'replaces_id' => $original])))->toContain('einvoices_one_replacement')
        ->and(eiMessage(eiRequest($a, eiAdjustment($original))))->toContain('has been replaced')            // adjust the replacement
        ->and(eiFailure(eiRequest($a, eiAdjustment($replacement))))->toBeNull()
        ->and(eiFailure(eiRequest($a, ['kind' => 'replacement', 'replaces_id' => $replacement])))->toBe('23514')  // it has an adjustment now
        ->and(DB::table('einvoices')->where('checkout_id', $a)->count())->toBe(3);
});

it('never replaces or adjusts an adjustment: the invoice it adjusts is', function (): void {
    $paid = eiCheckout();
    $original = eiRequest($paid)();
    eiUpdate($original, eiIssued(1))();
    $adjustment = eiRequest($paid, eiAdjustment($original))();
    eiUpdate($adjustment, eiIssued(2))();

    expect(DB::scalar('select current_user'))->toBe('app_user')
        ->and(eiMessage(eiRequest($paid, ['kind' => 'replacement', 'replaces_id' => $adjustment])))->toContain('is an adjustment, adjust the invoice it adjusts')
        ->and(eiMessage(eiRequest($paid, eiAdjustment($adjustment))))->toContain('is an adjustment, adjust the invoice it adjusts')
        ->and(eiFailure(eiRequest($paid, eiAdjustment($original))))->toBeNull()                                 // a wrong adjustment: adjust again
        ->and(DB::table('einvoices')->where('kind', 'replacement')->count())->toBe(0);
});

it('never replaces and adjusts one invoice at once, in either order, a failed one counting for nothing', function (): void {
    // adjusted first: no replacement while the adjustment is requested or issued
    $a = eiCheckout();
    $original = eiRequest($a)();
    eiUpdate($original, eiIssued(1))();
    $adjustment = eiRequest($a, eiAdjustment($original))();

    expect(DB::scalar('select current_user'))->toBe('app_user')
        ->and(eiMessage(eiRequest($a, ['kind' => 'replacement', 'replaces_id' => $original])))->toContain('has an adjustment')
        ->and(eiFailure(eiUpdate($adjustment, eiIssued(2))))->toBeNull()
        ->and(eiMessage(eiRequest($a, ['kind' => 'replacement', 'replaces_id' => $original])))->toContain('has an adjustment');

    // replaced first: no adjustment while the replacement is requested or issued, and none asked again
    // or issued past it; a failed one gives way
    $b = eiCheckout();
    $other = eiRequest($b)();
    eiUpdate($other, eiIssued(3))();
    $replacement = eiRequest($b, ['kind' => 'replacement', 'replaces_id' => $other])();
    expect(eiMessage(eiRequest($b, eiAdjustment($other))))->toContain('has been replaced');

    eiUpdate($replacement, ['status' => 'failed'])();
    $late = eiRequest($b, eiAdjustment($other))();                                                          // the failed one gives way
    expect(eiMessage(eiUpdate($replacement, ['status' => 'requested'])))->toContain('has an adjustment')     // asked again
        ->and(eiMessage(eiUpdate($replacement, eiIssued(4))))->toContain('has an adjustment');              // failed → issued

    eiUpdate($late, ['status' => 'failed'])();
    expect(eiFailure(eiUpdate($replacement, ['status' => 'requested'])))->toBeNull()
        ->and(eiMessage(eiUpdate($late, ['status' => 'requested'])))->toContain('has been replaced')         // asked again
        ->and(eiMessage(eiUpdate($late, eiIssued(5))))->toContain('has been replaced')                       // never issued past it
        ->and(DB::table('einvoices')->where('id', $late)->value('status'))->toBe('failed');
});

it('lets a failed replacement give way to another, and never asks it again beside that one', function (): void {
    $paid = eiCheckout();
    $original = eiRequest($paid)();
    eiUpdate($original, eiIssued(1))();
    $first = eiRequest($paid, ['kind' => 'replacement', 'replaces_id' => $original])();
    eiUpdate($first, ['status' => 'failed'])();

    expect(DB::scalar('select current_user'))->toBe('app_user')
        ->and(eiFailure(eiRequest($paid, ['kind' => 'replacement', 'replaces_id' => $original])))->toBeNull()
        ->and(eiMessage(eiUpdate($first, ['status' => 'requested'])))->toContain('einvoices_one_replacement')
        ->and(DB::table('einvoices')->where('kind', 'replacement')->orderBy('id')->pluck('status')->all())->toBe(['failed', 'requested']);
});

it('issues an invoice with its series, number and time, and keeps them once issued', function (): void {
    $id = eiRequest(eiCheckout())();
    $staff = eiUser('Kế toán');

    expect(eiMessage(eiUpdate($id, eiIssued(7, ['issued_at' => now()->addDay()]))))->toContain('cannot be issued in the future')
        ->and(eiMessage(eiUpdate($id, eiIssued(7, ['issued_at' => now()->addMinutes(10)]))))->toContain('cannot be issued in the future')
        ->and(eiMessage(eiUpdate($id, eiIssued(7, ['series' => null]))))->toContain('einvoices_issued_check')
        ->and(eiMessage(eiUpdate($id, eiIssued(7, ['number' => null]))))->toContain('einvoices_issued_check')
        ->and(eiMessage(eiUpdate($id, eiIssued(7, ['issued_at' => null]))))->toContain('einvoices_issued_at_check')
        ->and(eiMessage(eiUpdate($id, ['issued_at' => now()])))->toContain('einvoices_issued_at_check')        // a time only when issued
        ->and(eiMessage(eiUpdate($id, ['issued_by' => $staff])))->toContain('einvoices_issued_at_check')       // who, only with the time
        ->and(eiFailure(eiUpdate($id, eiIssued(7, ['issued_by' => $staff, 'issued_at' => now()->addMinutes(4)]))))->toBeNull();  // a fast clock

    foreach ([
        'issued_at' => now()->subDay(), 'provider_ref' => 'BKAV-1', 'buyer_snapshot' => json_encode(eiBuyer(['buyer_name' => 'Công ty khác'])),
    ] as $column => $value) {
        expect(str_contains(eiMessage(eiUpdate($id, [$column => $value])), 'issued for good'))->toBeTrue("{$column} typed again");
    }
    foreach (['number' => 8, 'series' => '1C26TBB', 'lookup_code' => 'ZZ99', 'lookup_url' => 'https://other.example.test/'] as $column => $value) {  // only as a correction
        expect(str_contains(eiMessage(eiUpdate($id, [$column => $value])), 'names who made it'))->toBeTrue("{$column} typed again");
    }

    expect(eiMessage(eiUpdate($id, ['status' => 'failed'])))->toContain('cannot move from issued to failed')
        ->and(eiMessage(eiUpdate($id, ['status' => 'requested'])))->toContain('cannot move from issued to requested')
        ->and(eiFailure(eiUpdate($id, ['xml_key' => 'einvoices/2026/1C26TAA-7.xml', 'updated_at' => now()])))->toBeNull()  // the XML, later
        ->and(eiMessage(eiUpdate($id, ['xml_key' => 'einvoices/other.xml'])))->toContain('its XML once set')
        ->and(eiMessage(eiUpdate($id, ['xml_key' => null])))->toContain('its XML once set')
        ->and((array) DB::table('einvoices')->where('id', $id)->first(['number', 'series', 'status']))
        ->toBe(['number' => 7, 'series' => '1C26TAA', 'status' => 'issued']);
});

it('corrects an issued invoice\'s series, number and lookup code once, naming who did it, and records what it replaced', function (): void {
    $paid = eiCheckout();
    $id = eiRequest($paid)();
    $staff = eiUser('Kế toán');
    $other = eiUser('Kế toán B');
    eiUpdate($id, eiIssued(8, ['issued_by' => $staff]))();                                                  // typed 8, Bkav says 7
    $before = DB::scalar('select clock_timestamp()');

    expect(DB::scalar('select current_user'))->toBe('app_user')
        ->and(eiMessage(eiUpdate($id, ['number' => 7])))->toContain('names who made it')
        ->and(eiMessage(eiUpdate($id, ['number' => 7, 'issued_at' => now()->subDay(), 'corrected_by' => $staff])))->toContain('issued for good')
        ->and(eiFailure(eiUpdate($id, ['number' => 7, 'lookup_code' => 'XY98ZW', 'corrected_by' => $staff, 'updated_at' => now()])))->toBeNull();

    $row = DB::table('einvoices')->where('id', $id)->first(['series', 'number', 'lookup_code', 'corrected_by', 'corrected_from', 'corrected_at']);
    expect([$row->series, $row->number, $row->lookup_code, $row->corrected_by])->toBe(['1C26TAA', 7, 'XY98ZW', $staff])
        ->and(json_decode((string) $row->corrected_from, true))
        ->toBe(['number' => 8, 'series' => '1C26TAA', 'lookup_url' => 'https://tracuu.example.test/', 'lookup_code' => 'AB12CD34EF'])
        ->and((bool) DB::scalar('select ?::timestamptz >= ?::timestamptz', [$row->corrected_at, $before]))->toBeTrue()
        ->and(eiMessage(eiUpdate($id, ['number' => 9, 'corrected_by' => $staff])))->toContain('corrected once, it is not corrected again')
        ->and(eiMessage(eiUpdate($id, ['corrected_by' => $other])))->toContain('keeps who corrected it')
        ->and(eiMessage(eiUpdate($id, ['corrected_by' => null])))->toContain('keeps who corrected it')
        ->and(eiFailure(eiUpdate($id, ['corrected_at' => now()])))->toBe('42501')                             // the guard's to write
        ->and(eiFailure(eiUpdate($id, ['corrected_from' => '{}'])))->toBe('42501');

    $next = eiRequest(eiCheckout())();                                                                       // Bkav's real No. 8
    expect(eiFailure(eiUpdate($next, eiIssued(8))))->toBeNull();

    DB::connection('pgsql_admin')->table('users')->where('id', $staff)->delete();                             // the foreign key's SET NULL
    expect((array) DB::table('einvoices')->where('id', $id)->first(['corrected_by', 'issued_by', 'number']))
        ->toBe(['corrected_by' => null, 'issued_by' => null, 'number' => 7]);
});

it('fills in a lookup code or link left out at issue once each, as no correction, and corrects the link with the rest', function (): void {
    $staff = eiUser('Kế toán');
    $id = eiRequest(eiCheckout())();
    eiUpdate($id, eiIssued(1, ['lookup_code' => null, 'lookup_url' => null]))();
    $link = 'https://tracuu.example.test/?c=AB12CD34EF';

    expect(DB::scalar('select current_user'))->toBe('app_user')
        ->and(eiFailure(eiUpdate($id, ['lookup_code' => 'AB12CD34EF', 'updated_at' => now()])))->toBeNull()       // no one named
        ->and(eiFailure(eiUpdate($id, ['lookup_url' => $link])))->toBeNull()
        ->and((array) DB::table('einvoices')->where('id', $id)->first(['corrected_at', 'corrected_by', 'corrected_from']))
        ->toBe(['corrected_at' => null, 'corrected_by' => null, 'corrected_from' => null])                        // the correction is left
        ->and(eiMessage(eiUpdate($id, ['lookup_code' => null])))->toContain('keeps its lookup code and link once given')
        ->and(eiMessage(eiUpdate($id, ['lookup_url' => null])))->toContain('keeps its lookup code and link once given')
        ->and(eiMessage(eiUpdate($id, ['lookup_code' => 'XY98ZW'])))->toContain('names who made it')                // once given: a correction
        ->and(eiMessage(eiUpdate($id, ['lookup_url' => 'https://tracuu.example.test/?c=XY98ZW'])))->toContain('names who made it')
        ->and(eiFailure(eiUpdate($id, ['lookup_code' => 'XY98ZW', 'lookup_url' => 'https://tracuu.example.test/?c=XY98ZW', 'corrected_by' => $staff])))
        ->toBeNull()
        ->and(json_decode((string) DB::table('einvoices')->where('id', $id)->value('corrected_from'), true))
        ->toBe(['number' => 1, 'series' => '1C26TAA', 'lookup_url' => $link, 'lookup_code' => 'AB12CD34EF'])
        ->and(eiMessage(eiUpdate($id, ['lookup_url' => $link, 'corrected_by' => $staff])))->toContain('corrected once, it is not corrected again');

    // corrected first, the link filled in after: filling in never needs the correction
    $other = eiRequest(eiCheckout())();
    eiUpdate($other, eiIssued(2, ['lookup_url' => null]))();
    expect(eiFailure(eiUpdate($other, ['number' => 3, 'corrected_by' => $staff])))->toBeNull()
        ->and(eiFailure(eiUpdate($other, ['lookup_url' => 'https://tracuu.example.test/'])))->toBeNull()
        ->and(eiMessage(eiUpdate($other, ['lookup_url' => 'https://tracuu.example.test/x'])))->toContain('corrected once, it is not corrected again');

    // the link alone corrected: the correction, recorded
    $third = eiRequest(eiCheckout())();
    eiUpdate($third, eiIssued(4))();
    expect(eiFailure(eiUpdate($third, ['lookup_url' => 'https://tracuu.example.test/new', 'corrected_by' => $staff])))->toBeNull()
        ->and(json_decode((string) DB::table('einvoices')->where('id', $third)->value('corrected_from'), true)['lookup_url'])
        ->toBe('https://tracuu.example.test/');
});

it('records a correction only through the guard, for every writer', function (): void {
    $paid = eiCheckout();
    $staff = eiUser('Kế toán');
    $forged = ['corrected_from' => json_encode(['series' => 'X', 'number' => 1, 'lookup_code' => 'X']), 'corrected_at' => now()->subYear()];

    expect(eiMessage(eiRequest($paid, ['corrected_by' => $staff])))->toContain('born uncorrected')
        ->and(eiMessage(eiRequest($paid, $forged, admin: true)))->toContain('born uncorrected');

    $id = eiRequest($paid)();
    expect(eiMessage(eiUpdate($id, ['corrected_by' => $staff])))->toContain('keeps who corrected it')
        ->and(eiMessage(eiUpdate($id, $forged, admin: true)))->toContain('records a correction only when one is made')
        ->and(eiMessage(eiUpdate($id, eiIssued(1, $forged), admin: true)))->toContain('records a correction only when one is made');

    eiUpdate($id, eiIssued(1))();
    expect(eiMessage(eiUpdate($id, $forged, admin: true)))->toContain('issued for good')
        ->and(eiFailure(eiUpdate($id, ['number' => 2, 'corrected_by' => $staff, ...$forged], admin: true)))->toBeNull();

    $row = DB::table('einvoices')->where('id', $id)->first(['corrected_from', 'corrected_at']);
    expect(json_decode((string) $row->corrected_from, true))
        ->toBe(['number' => 1, 'series' => '1C26TAA', 'lookup_url' => 'https://tracuu.example.test/', 'lookup_code' => 'AB12CD34EF'])
        ->and((bool) DB::scalar("select ?::timestamptz > now() - interval '1 minute'", [$row->corrected_at]))->toBeTrue();
});

it('moves a request only forward: asked again after a failure, issued for good', function (): void {
    $paid = eiCheckout();
    $id = eiRequest($paid)();

    expect(eiFailure(eiUpdate($id, ['status' => 'failed'])))->toBeNull()
        ->and(eiFailure(eiUpdate($id, ['status' => 'requested'])))->toBeNull()
        ->and(eiFailure(eiUpdate($id, ['status' => 'failed'])))->toBeNull()
        ->and(eiFailure(eiUpdate($id, ['status' => 'cancelled'])))->toBe('23514')
        ->and(eiFailure(eiUpdate($id, eiIssued(1))))->toBeNull()                                                // failed → issued
        ->and(eiFailure(eiUpdate(eiRequest(eiCheckout())(), eiIssued(2))))->toBeNull();                         // requested → issued
});

it('never enters one invoice number twice, whatever its spelling', function (): void {
    $first = eiRequest(eiCheckout())();
    $second = eiRequest(eiCheckout())();
    eiUpdate($first, eiIssued(7))();

    expect(eiFailure(eiUpdate($second, eiIssued(7))))->toBe('23505')
        ->and(eiMessage(eiUpdate($second, eiIssued(7))))->toContain('einvoices_number_unique')
        ->and(eiMessage(eiUpdate($second, eiIssued(7, ['series' => '1c26taa']))))->toContain('einvoices_series_check')    // lower case
        ->and(eiMessage(eiUpdate($second, eiIssued(7, ['series' => '1C26 TAA']))))->toContain('einvoices_series_check')
        ->and(eiMessage(eiUpdate($second, eiIssued(7, ['series' => "1C26TAA\u{00A0}"]))))->toContain('einvoices_series_check') // no-break space
        ->and(eiMessage(eiUpdate($second, eiIssued(7, ['series' => '']))))->toContain('einvoices_series_check')
        ->and(eiMessage(eiUpdate($second, eiIssued(0))))->toContain('einvoices_number_check')
        ->and(eiMessage(eiUpdate($second, eiIssued(100_000_000))))->toContain('einvoices_number_check')
        ->and(eiFailure(eiUpdate($second, eiIssued(7, ['series' => '1C26TBB']))))->toBeNull()                  // another series
        ->and(eiFailure(eiRequest(eiCheckout())))->toBeNull();                                                  // requested rows have no number yet
});

it('asks for the amounts of an adjustment, and of nothing else', function (): void {
    $paid = eiCheckout();
    $original = eiRequest($paid)();
    eiUpdate($original, eiIssued(1))();

    expect(eiMessage(eiRequest($paid, eiAdjustment($original, ['adjust_net_vnd' => null, 'adjust_vat_vnd' => null]))))->toContain('einvoices_adjust_check')
        ->and(eiMessage(eiRequest($paid, eiAdjustment($original, ['adjust_vat_vnd' => null]))))->toContain('einvoices_adjust_check')
        ->and(eiMessage(eiRequest($paid, eiAdjustment($original, ['adjust_net_vnd' => null]))))->toContain('einvoices_adjust_check')
        ->and(eiMessage(eiRequest(eiCheckout(), ['adjust_net_vnd' => 5_000])))->toContain('einvoices_adjust_check')      // an original carries none
        ->and(eiMessage(eiRequest(eiCheckout(), ['adjust_vat_vnd' => 500])))->toContain('einvoices_adjust_check')
        ->and(eiMessage(eiRequest($paid, ['kind' => 'replacement', 'replaces_id' => $original, 'adjust_net_vnd' => 1, 'adjust_vat_vnd' => 0])))
        ->toContain('einvoices_adjust_check')
        ->and(eiFailure(eiRequest($paid, eiAdjustment($original))))->toBeNull()                                // a reduction
        ->and(eiFailure(eiRequest($paid, eiAdjustment($original, ['adjust_net_vnd' => 20_000, 'adjust_vat_vnd' => 2_000]))))->toBeNull()
        ->and(eiFailure(eiRequest($paid, eiAdjustment($original, ['adjust_net_vnd' => 0, 'adjust_vat_vnd' => 0]))))->toBeNull()   // information only
        ->and(eiFailure(eiRequest($paid, eiAdjustment($original, ['adjust_net_vnd' => 0, 'adjust_vat_vnd' => -1_000]))))->toBeNull();  // tax only
});

it('puts right an adjusted invoice\'s information by an adjustment of zero amounts, never by a replacement', function (): void {
    $paid = eiCheckout();
    $original = eiRequest($paid)();
    eiUpdate($original, eiIssued(1))();
    $money = eiRequest($paid, eiAdjustment($original))();
    eiUpdate($money, eiIssued(2))();                                                                        // 10 000 ₫ off, issued
    $taxCode = ['adjust_net_vnd' => 0, 'adjust_vat_vnd' => 0, 'buyer_snapshot' => json_encode(eiBuyer(['tax_code' => '0109876543']))];

    expect(DB::scalar('select current_user'))->toBe('app_user')
        ->and(eiMessage(eiRequest($paid, ['kind' => 'replacement', 'replaces_id' => $original])))->toContain('has an adjustment')
        ->and(eiFailure(eiRequest($paid, eiAdjustment($original, $taxCode))))->toBeNull();                   // the buyer's tax code

    $info = (int) DB::table('einvoices')->where('checkout_id', $paid)->where('adjust_net_vnd', 0)->value('id');
    expect(eiFailure(eiUpdate($info, eiIssued(3))))->toBeNull()
        ->and((array) DB::table('einvoices')->where('id', $info)->first(['kind', 'status', 'adjust_net_vnd', 'adjust_vat_vnd']))
        ->toBe(['kind' => 'adjustment', 'status' => 'issued', 'adjust_net_vnd' => 0, 'adjust_vat_vnd' => 0]);
});

it('never lets the adjustments take a checkout\'s invoiced amount below zero, before tax or of tax', function (): void {
    // 100 000 ₫ + 10 000 ₫ tax: reduced to zero at most, counting what may still be issued
    $paid = eiCheckout();
    $original = eiRequest($paid)();
    eiUpdate($original, eiIssued(1))();

    expect(DB::scalar('select current_user'))->toBe('app_user')
        ->and(eiMessage(eiRequest($paid, eiAdjustment($original, ['adjust_net_vnd' => -100_001, 'adjust_vat_vnd' => 0]))))->toContain('below zero')
        ->and(eiMessage(eiRequest($paid, eiAdjustment($original, ['adjust_net_vnd' => -1, 'adjust_vat_vnd' => -10_001]))))->toContain('below zero');

    $first = eiRequest($paid, eiAdjustment($original, ['adjust_net_vnd' => -60_000, 'adjust_vat_vnd' => -6_000]))();
    expect(eiMessage(eiRequest($paid, eiAdjustment($original, ['adjust_net_vnd' => -50_000, 'adjust_vat_vnd' => -4_000]))))->toContain('below zero')
        ->and(eiMessage(eiRequest($paid, eiAdjustment($original, ['adjust_net_vnd' => -40_000, 'adjust_vat_vnd' => -5_000]))))->toContain('below zero');

    eiUpdate($first, ['status' => 'failed'])();                                                             // a failed one counts for nothing
    $second = eiRequest($paid, eiAdjustment($original, ['adjust_net_vnd' => -50_000, 'adjust_vat_vnd' => -5_000]))();
    expect(eiMessage(eiUpdate($first, ['status' => 'requested'])))->toContain('below zero')                  // asked again
        ->and(eiMessage(eiUpdate($first, eiIssued(2))))->toContain('below zero')
        ->and(eiFailure(eiRequest($paid, eiAdjustment($original, ['adjust_net_vnd' => -50_000, 'adjust_vat_vnd' => -5_000]))))->toBeNull()  // to zero
        ->and(eiFailure(eiUpdate($second, eiIssued(3))))->toBeNull();

    // an increase that may still fail does not cover a reduction being issued: only what is issued does
    $other = eiCheckout();
    $invoice = eiRequest($other)();
    eiUpdate($invoice, eiIssued(4))();
    $increase = eiRequest($other, eiAdjustment($invoice, ['adjust_net_vnd' => 50_000, 'adjust_vat_vnd' => 5_000]))();
    $reduction = eiRequest($other, eiAdjustment($invoice, ['adjust_net_vnd' => -140_000, 'adjust_vat_vnd' => -14_000]))();
    expect(eiMessage(eiUpdate($reduction, eiIssued(5))))->toContain('issued adjustments of checkout')
        ->and(eiFailure(eiUpdate($increase, eiIssued(6))))->toBeNull()
        ->and(eiFailure(eiUpdate($reduction, eiIssued(7))))->toBeNull();
});

it('keeps the buyer\'s invoice data as a small object', function (): void {
    $paid = eiCheckout();

    expect(eiMessage(eiRequest($paid, ['buyer_snapshot' => '[]'])))->toContain('einvoices_buyer_snapshot_check')
        ->and(eiMessage(eiRequest($paid, ['buyer_snapshot' => '"Công ty"'])))->toContain('einvoices_buyer_snapshot_check')
        ->and(eiMessage(eiRequest($paid, ['buyer_snapshot' => json_encode(eiBuyer(['address' => str_repeat('a', 4000)]))])))->toContain('einvoices_buyer_snapshot_check')
        ->and(eiFailure(eiRequest($paid, ['buyer_snapshot' => json_encode(eiBuyer(['address' => str_repeat('a', 3900)]))])))->toBeNull();
});

it('asks the buyer\'s data under billing_accounts\' keys: who, by name, where the invoice goes, and a company\'s tax code and address', function (): void {
    $buyer = fn (array $with, array $without = []): array => ['buyer_snapshot' => json_encode(array_diff_key(eiBuyer($with), array_flip($without)))];
    $refused = [
        'empty' => ['buyer_snapshot' => '{}'],
        'no kind' => $buyer([], ['buyer_kind']),
        'another kind' => $buyer(['buyer_kind' => 'shop']),
        'no name' => $buyer([], ['buyer_name']),
        'a blank name' => $buyer(['buyer_name' => " \t "]),
        'a name not text' => $buyer(['buyer_name' => 5]),
        'no e-mail' => $buyer([], ['invoice_email']),
        'a blank e-mail' => $buyer(['invoice_email' => '']),
        'an e-mail not text' => $buyer(['invoice_email' => ['a@example.test']]),
        'a company with no tax code' => $buyer([], ['tax_code']),
        'a company with a blank tax code' => $buyer(['tax_code' => ' ']),
        'a company with no address' => $buyer([], ['address']),
        'a company with an address not text' => $buyer(['address' => true]),
    ];

    expect(DB::scalar('select current_user'))->toBe('app_user');
    foreach ($refused as $case => $with) {
        expect(str_contains(eiMessage(eiRequest(eiCheckout(), $with)), 'einvoices_buyer_snapshot_keys_check'))->toBeTrue($case);
    }
    expect(eiFailure(eiRequest(eiCheckout(), $buyer(['buyer_kind' => 'person', 'buyer_name' => 'Nguyễn Văn A'], ['tax_code', 'address']))))->toBeNull()
        ->and(eiFailure(eiRequest(eiCheckout())))->toBeNull();
});

it('lets the buyer\'s data be put right until the invoice is issued, never after', function (): void {
    $id = eiRequest(eiCheckout())();
    $fixed = fn (string $name): array => ['buyer_snapshot' => json_encode(eiBuyer(['buyer_name' => $name])), 'updated_at' => now()];

    expect(DB::scalar('select current_user'))->toBe('app_user')
        ->and(eiFailure(eiUpdate($id, $fixed('Công ty TNHH An Vinh Hà Nội'))))->toBeNull()                    // requested
        ->and(eiMessage(eiUpdate($id, ['buyer_snapshot' => '{}'])))->toContain('einvoices_buyer_snapshot_keys_check');

    eiUpdate($id, ['status' => 'failed'])();
    expect(eiFailure(eiUpdate($id, $fixed('Công ty TNHH An Vinh'))))->toBeNull();                            // failed: fixed, asked again

    eiUpdate($id, eiIssued(1))();
    expect(eiMessage(eiUpdate($id, $fixed('Công ty khác'))))->toContain('issued for good')
        ->and(json_decode((string) DB::table('einvoices')->where('id', $id)->value('buyer_snapshot'), true)['buyer_name'])->toBe('Công ty TNHH An Vinh');
});

it('never changes what an invoice is for or its amounts', function (): void {
    $paid = eiCheckout();
    $original = eiRequest($paid)();
    eiUpdate($original, eiIssued(1))();
    $id = eiRequest($paid, eiAdjustment($original))();
    $otherPaid = eiCheckout();
    $fixed = [
        'id' => 999_999, 'ulid' => (string) Str::ulid(), 'checkout_id' => $otherPaid, 'kind' => 'replacement', 'replaces_id' => $id,
        'provider' => 'viettel', 'adjust_net_vnd' => -20_000,
        'adjust_vat_vnd' => -2_000, 'created_at' => now()->subYear(),
    ];

    foreach ($fixed as $column => $value) {
        expect(eiFailure(eiUpdate($id, [$column => $value])))->toBe('42501', "app_user changes {$column}")            // not granted
            ->and(str_contains(eiMessage(eiUpdate($id, [$column => $value], admin: true)), 'keeps what it is for'))->toBeTrue("any writer changes {$column}");
    }

    expect(eiFailure(eiUpdate($id, ['updated_at' => now()])))->toBeNull();
});

it('keeps the provider\'s reference once given, one per provider, and checks the lookup columns', function (): void {
    $id = eiRequest(eiCheckout())();
    $other = eiRequest(eiCheckout())();

    expect(eiFailure(eiUpdate($id, ['provider_ref' => 'BKAV-0001'])))->toBeNull()
        ->and(eiMessage(eiUpdate($id, ['provider_ref' => 'BKAV-0002'])))->toContain('provider reference')
        ->and(eiMessage(eiUpdate($id, ['provider_ref' => null])))->toContain('provider reference')
        ->and(eiFailure(eiUpdate($other, ['provider_ref' => 'BKAV-0001'])))->toBe('23505')
        ->and(eiMessage(eiUpdate($other, ['provider_ref' => 'BKAV 0003'])))->toContain('einvoices_provider_ref_check')
        ->and(eiMessage(eiUpdate($other, ['provider_ref' => ''])))->toContain('einvoices_provider_ref_check')
        ->and(eiMessage(eiUpdate($other, eiIssued(5, ['lookup_code' => 'AB 12']))))->toContain('einvoices_lookup_code_check')
        ->and(eiMessage(eiUpdate($other, eiIssued(5, ['lookup_url' => 'http://tracuu.example.test/']))))->toContain('einvoices_lookup_url_check')
        ->and(eiMessage(eiRequest(eiCheckout(), ['provider' => 'viettel'])))->toContain('einvoices_provider_check')
        ->and(eiMessage(eiRequest(eiCheckout(), ['kind' => 'credit'])))->toContain('einvoices_kind_check');
});

it('keeps who issued an invoice, unless that account is gone', function (): void {
    $staff = eiUser('Kế toán A');
    $other = eiUser('Kế toán B');
    $id = eiRequest(eiCheckout())();
    eiUpdate($id, eiIssued(1, ['issued_by' => $staff]))();
    $byApi = eiRequest(eiCheckout())();
    eiUpdate($byApi, eiIssued(2))();

    expect(eiMessage(eiUpdate($id, ['issued_by' => $other])))->toContain('keeps who issued it')
        ->and(eiMessage(eiUpdate($id, ['issued_by' => null])))->toContain('keeps who issued it')
        ->and(eiMessage(eiUpdate($byApi, ['issued_by' => $staff])))->toContain('keeps who issued it');       // nobody claims it later

    DB::connection('pgsql_admin')->table('users')->where('id', $staff)->delete();                             // the foreign key's SET NULL
    expect((array) DB::table('einvoices')->where('id', $id)->first(['issued_by', 'status', 'number']))
        ->toBe(['issued_by' => null, 'status' => 'issued', 'number' => 1]);
});

it('records who withdrew a replacement or an adjustment, why and, by its own clock, when, and keeps the three', function (): void {
    $staff = eiUser('Kế toán A');
    $other = eiUser('Kế toán B');
    $paid = eiCheckout();
    $original = eiRequest($paid)();
    eiUpdate($original, eiIssued(1))();
    $id = eiRequest($paid, eiAdjustment($original))();
    $withdraw = ['status' => 'failed', 'withdrawn_by' => $staff, 'withdrawn_reason' => 'Nhập nhầm'];

    // with the person and the reason, in the move to failed, and never the app's own time
    expect(eiMessage(eiUpdate($id, ['status' => 'failed', 'withdrawn_reason' => 'Nhập nhầm'])))->toContain('names who made it')
        ->and(eiMessage(eiUpdate($id, ['status' => 'failed', 'withdrawn_by' => $staff])))->toContain('einvoices_withdrawn_check')
        ->and(eiMessage(eiUpdate($id, [...$withdraw, 'withdrawn_reason' => " \n"])))->toContain('einvoices_withdrawn_reason_check')
        ->and(eiFailure(eiUpdate($id, [...$withdraw, 'withdrawn_reason' => str_repeat('a', 501)])))->toBe('22001')
        ->and(eiMessage(eiUpdate($id, ['withdrawn_by' => $staff, 'withdrawn_reason' => 'Nhập nhầm'])))->toContain('only when one is made')
        ->and(eiMessage(eiUpdate($id, ['withdrawn_by' => $staff])))->toContain('keeps who withdrew it')
        ->and(eiMessage(eiUpdate($id, ['status' => 'failed', 'withdrawn_at' => now()], admin: true)))->toContain('only when one is made')
        ->and(eiFailure(eiUpdate($id, [...$withdraw, 'withdrawn_at' => now()])))->toBe('42501');
    eiUpdate($id, [...$withdraw, 'withdrawn_at' => '2020-01-01 00:00:00+00'], admin: true)();
    expect((array) DB::table('einvoices')->where('id', $id)->first(['status', 'withdrawn_by', 'withdrawn_reason']))->toBe($withdraw)
        ->and(DB::scalar("select withdrawn_at between now() - interval '1 minute' and clock_timestamp() from einvoices where id = ?", [$id]))->toBeTrue();

    // never changed after, by any writer, nor asked for again
    $kept = function () use ($id, $other): void {
        foreach ([['withdrawn_reason' => 'Khác'], ['withdrawn_reason' => null, 'withdrawn_at' => null], ['withdrawn_at' => now()]] as $change) {
            expect(eiMessage(eiUpdate($id, $change, admin: true)))->toContain('only when one is made');
        }
        foreach ([$other, null] as $by) {
            expect(eiMessage(eiUpdate($id, ['withdrawn_by' => $by])))->toContain('keeps who withdrew it');
        }
    };
    $kept();
    expect(eiMessage(eiUpdate($id, ['status' => 'requested'])))->toContain('was withdrawn, it is not asked for again');

    // recorded as issued after all, it still says so; the person is cleared only once that account is gone
    eiUpdate($id, eiIssued(2, ['issued_by' => $other]))();
    $kept();
    DB::connection('pgsql_admin')->table('users')->where('id', $staff)->delete();
    expect((array) DB::table('einvoices')->where('id', $id)->first(['status', 'withdrawn_by', 'withdrawn_reason', 'issued_by']))
        ->toBe(['status' => 'issued', 'withdrawn_by' => null, 'withdrawn_reason' => 'Nhập nhầm', 'issued_by' => $other]);
});

it('has no withdrawn original, none born withdrawn, and tells a withdrawal from an issuer\'s failure', function (): void {
    $staff = eiUser('Kế toán A');
    $paid = eiCheckout();
    $original = eiRequest($paid)();
    $said = ['withdrawn_by' => $staff, 'withdrawn_reason' => 'Nhập nhầm'];
    expect(eiMessage(eiUpdate($original, ['status' => 'failed', ...$said])))->toContain('only when one is made')
        ->and(eiMessage(eiRequest(eiCheckout(), $said)))->toContain('born not withdrawn')
        ->and(eiMessage(eiRequest(eiCheckout(), ['withdrawn_at' => now()])))->toContain('born not withdrawn');
    // the CHECK holds where the guard is switched off
    $planted = fn () => DB::connection('pgsql_admin')->transaction(function ($admin) use ($original, $said): void {
        $admin->statement('set local session_replication_role = replica');
        $admin->table('einvoices')->where('id', $original)->update(['withdrawn_at' => now(), ...$said]);
    });
    expect(eiMessage($planted))->toContain('einvoices_withdrawn_original_check');

    eiUpdate($original, eiIssued(1))();
    $id = eiRequest($paid, eiAdjustment($original))();
    eiUpdate($id, ['status' => 'failed'])();
    expect(DB::table('einvoices')->where('id', $id)->value('withdrawn_at'))->toBeNull()
        ->and(eiMessage(eiUpdate($id, $said)))->toContain('only when one is made')                              // not claimed later
        ->and(eiFailure(eiUpdate($id, ['status' => 'requested'])))->toBeNull();
});

/** Runs $method of the two migrations of the withdrawal, in their order (the other way round for down). */
function eiWithdrawalMigrations(string $method): void
{
    $files = ['2144_01_01_000000_add_withdrawal_to_einvoices', '2144_01_01_000100_index_issued_and_withdrawn_einvoices'];
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');
    try {
        foreach ($method === 'down' ? array_reverse($files) : $files as $file) {
            $migration = require database_path("migrations/{$file}.php");
            $migration->withinTransaction ? DB::transaction(fn () => $migration->{$method}()) : $migration->{$method}();
        }
    } finally {
        DB::setDefaultConnection($default);
    }
}

it('takes the withdrawal back and adds it again over requests that failed before it', function (): void {
    $staff = eiUser('Kế toán A');
    $guard = fn (): string => (string) DB::connection('pgsql_admin')->scalar("select prosrc from pg_proc where proname = 'billing_einvoice_guard'");
    $now = $guard();
    $paid = eiCheckout();
    $original = eiRequest($paid)();
    eiUpdate($original, eiIssued(1))();
    try {
        eiWithdrawalMigrations('down');
        // the body its own migration wrote, but for the indent of the file
        $words = fn (string $text): string => (string) preg_replace('/\s+/', ' ', $text);
        expect($words((string) file_get_contents(database_path('migrations/2123_01_01_000000_create_einvoices.php'))))->toContain($words($guard()))
            ->and(DB::connection('pgsql_admin')->table('information_schema.columns')->where('table_name', 'einvoices')->where('column_name', 'like', 'withdrawn%')->count())->toBe(0);
        $before = eiRequest($paid, eiAdjustment($original))();
        eiUpdate($before, ['status' => 'failed'])();
    } finally {
        eiWithdrawalMigrations('up');
    }
    $id = eiRequest($paid, eiAdjustment($original))();
    eiUpdate($id, ['status' => 'failed', 'withdrawn_by' => $staff, 'withdrawn_reason' => 'Nhập nhầm'])();
    expect($guard())->toBe($now)
        ->and(DB::table('einvoices')->whereNotNull('withdrawn_at')->pluck('id')->all())->toBe([$id])
        ->and((int) DB::connection('pgsql_admin')->scalar("select count(*) from pg_constraint where conrelid = 'einvoices'::regclass and not convalidated"))->toBe(0);
});

it('adds the invoices of one checkout one after the other', function (): void {
    $paid = eiCheckout();
    $original = eiRequest($paid)();
    eiUpdate($original, eiIssued(1))();
    $admin = DB::connection('pgsql_admin');

    // an adjustment being requested: a replacement of the same invoice waits for it (then sees it), never
    // slips past it. Neither the foreign keys nor the partial UNIQUEs make it wait: only the guard's lock.
    DB::beginTransaction();
    try {
        eiRequest($paid, eiAdjustment($original))();
        $waited = eiFailure(fn () => $admin->transaction(function () use ($admin, $paid, $original): void {
            $admin->statement("SET LOCAL lock_timeout = '300ms'");
            eiRequest($paid, ['kind' => 'replacement', 'replaces_id' => $original], admin: true)();
        }));
    } finally {
        DB::rollBack();
    }

    expect($waited)->toBe('55P03')
        ->and(eiFailure(eiRequest($paid, ['kind' => 'replacement', 'replaces_id' => $original])))->toBeNull();

    // a replacement being requested: a failed adjustment of the same invoice asked again waits for it
    // (then sees it), even though it locked its own row first
    $other = eiCheckout();
    $invoice = eiRequest($other)();
    eiUpdate($invoice, eiIssued(2))();
    $adjustment = eiRequest($other, eiAdjustment($invoice))();
    eiUpdate($adjustment, ['status' => 'failed'])();
    DB::beginTransaction();
    try {
        eiRequest($other, ['kind' => 'replacement', 'replaces_id' => $invoice])();
        $waitedAgain = eiFailure(fn () => $admin->transaction(function () use ($admin, $adjustment): void {
            $admin->statement("SET LOCAL lock_timeout = '300ms'");
            eiUpdate($adjustment, ['status' => 'requested'], admin: true)();
        }));
    } finally {
        DB::rollBack();
    }

    expect($waitedAgain)->toBe('55P03')
        ->and(eiFailure(eiUpdate($adjustment, ['status' => 'requested'])))->toBeNull();

    // an adjustment being issued: another adjustment of the checkout being issued waits for it (then
    // counts it among the issued ones), even though it locked its own row first
    $third = eiCheckout();
    $base = eiRequest($third)();
    eiUpdate($base, eiIssued(3))();
    $first = eiRequest($third, eiAdjustment($base))();
    $second = eiRequest($third, eiAdjustment($base))();
    DB::beginTransaction();
    try {
        eiUpdate($first, eiIssued(4))();
        $waitedToIssue = eiFailure(fn () => $admin->transaction(function () use ($admin, $second): void {
            $admin->statement("SET LOCAL lock_timeout = '300ms'");
            eiUpdate($second, eiIssued(5), admin: true)();
        }));
    } finally {
        DB::rollBack();
    }

    expect($waitedToIssue)->toBe('55P03')
        ->and(eiFailure(eiUpdate($second, eiIssued(5))))->toBeNull();
});

it('lists the invoices to issue, requested then failed, oldest first, in index order', function (): void {
    $issued = eiRequest(eiCheckout())();
    eiUpdate($issued, eiIssued(1))();
    $failed = eiRequest(eiCheckout())();
    eiUpdate($failed, ['status' => 'failed'])();
    $requested = eiRequest(eiCheckout())();
    $newer = eiRequest(eiCheckout())();
    $admin = DB::connection('pgsql_admin');
    $queue = "select id from einvoices where status in ('requested', 'failed') order by status desc, created_at, id";
    $plan = DB::transaction(function () use ($queue): string {
        DB::statement('SET LOCAL enable_seqscan = off');
        DB::statement('SET LOCAL enable_bitmapscan = off');

        return collect(DB::select("explain (costs off) {$queue}"))->pluck('QUERY PLAN')->implode("\n");
    });

    expect(collect(DB::select($queue))->pluck('id')->all())->toBe([$requested, $newer, $failed])
        ->and($plan)->toContain('einvoices_queue_index')
        ->and($plan)->not->toContain('Sort')                                                              // read in index order
        ->and($admin->table('pg_indexes')->where('tablename', 'einvoices')->orderBy('indexname')->pluck('indexdef', 'indexname')->all())->toBe([
            'einvoices_checkout_index' => 'CREATE INDEX einvoices_checkout_index ON public.einvoices USING btree (checkout_id, id)',
            'einvoices_issued_index' => "CREATE INDEX einvoices_issued_index ON public.einvoices USING btree (issued_at DESC, id DESC) WHERE ((status)::text = 'issued'::text)",
            'einvoices_issued_number_index' => "CREATE INDEX einvoices_issued_number_index ON public.einvoices USING btree (number) WHERE ((status)::text = 'issued'::text)",
            'einvoices_number_unique' => 'CREATE UNIQUE INDEX einvoices_number_unique ON public.einvoices USING btree (provider, series, number)',
            'einvoices_one_original' => "CREATE UNIQUE INDEX einvoices_one_original ON public.einvoices USING btree (checkout_id) WHERE ((kind)::text = 'original'::text)",
            'einvoices_one_replacement' => "CREATE UNIQUE INDEX einvoices_one_replacement ON public.einvoices USING btree (replaces_id) WHERE (((kind)::text = 'replacement'::text) AND ((status)::text <> 'failed'::text))",
            'einvoices_pkey' => 'CREATE UNIQUE INDEX einvoices_pkey ON public.einvoices USING btree (id)',
            'einvoices_provider_ref_unique' => 'CREATE UNIQUE INDEX einvoices_provider_ref_unique ON public.einvoices USING btree (provider, provider_ref)',
            'einvoices_queue_index' => "CREATE INDEX einvoices_queue_index ON public.einvoices USING btree (status DESC, created_at, id) WHERE ((status)::text = ANY ((ARRAY['requested'::character varying, 'failed'::character varying])::text[]))",
            'einvoices_replaces_index' => 'CREATE INDEX einvoices_replaces_index ON public.einvoices USING btree (replaces_id) WHERE (replaces_id IS NOT NULL)',
            'einvoices_ulid_unique' => 'CREATE UNIQUE INDEX einvoices_ulid_unique ON public.einvoices USING btree (ulid)',
            'einvoices_withdrawn_index' => "CREATE INDEX einvoices_withdrawn_index ON public.einvoices USING btree (withdrawn_at DESC, id DESC) WHERE (((status)::text = 'failed'::text) AND (withdrawn_at IS NOT NULL))",
        ]);
});

it('keeps a checkout while it has an invoice, and an invoice while another replaces it', function (): void {
    $paid = eiCheckout();
    $original = eiRequest($paid)();
    eiUpdate($original, eiIssued(1))();
    $replacement = eiRequest($paid, ['kind' => 'replacement', 'replaces_id' => $original])();
    $admin = DB::connection('pgsql_admin');

    $actions = collect($admin->select(<<<'SQL'
        select a.attname || ' -> ' || p.relname as fk, con.confdeltype as action
        from pg_constraint con
        join pg_class c on c.oid = con.conrelid
        join pg_class p on p.oid = con.confrelid
        join pg_attribute a on a.attrelid = con.conrelid and a.attnum = con.conkey[1]
        where con.contype = 'f' and c.relname = 'einvoices'
        order by 1
        SQL))->pluck('action', 'fk')->all();

    expect($actions)->toBe([                                                                         // r = RESTRICT, n = SET NULL
        'checkout_id -> billing_checkouts' => 'r',
        'corrected_by -> users' => 'n',
        'issued_by -> users' => 'n',
        'replaces_id -> einvoices' => 'r',
        'withdrawn_by -> users' => 'n',
    ])
        ->and(eiFailure(fn () => $admin->table('billing_checkouts')->where('id', $paid)->delete()))->toBe('23503')
        ->and(eiFailure(fn () => $admin->table('einvoices')->where('id', $original)->delete()))->toBe('23503')
        ->and(DB::table('einvoices')->whereIn('id', [$original, $replacement])->count())->toBe(2);
});

it('is readable with no website context: no row-level security on this table', function (): void {
    eiRequest(eiCheckout())();

    expect(DB::scalar("select coalesce(current_setting('app.current_site_id', true), '')"))->toBe('')
        ->and(DB::scalar('select current_user'))->toBe('app_user')
        ->and(DB::table('einvoices')->count())->toBe(1)
        ->and(DB::table('pg_class')->where('relname', 'einvoices')->value('relrowsecurity'))->toBeFalse();
});

it('lets the app request and issue invoices, never delete one', function (): void {
    $id = eiRequest(eiCheckout())();
    $admin = DB::connection('pgsql_admin');

    expect(eiFailure(fn () => DB::table('einvoices')->where('id', $id)->delete()))->toBe('42501')
        ->and(collect($admin->select(<<<'SQL'
            select column_name from information_schema.column_privileges
            where grantee = 'app_user' and table_name = 'einvoices' and privilege_type = 'UPDATE' order by column_name
            SQL))->pluck('column_name')->all())->toBe([
            'buyer_snapshot', 'corrected_by', 'issued_at', 'issued_by', 'lookup_code', 'lookup_url', 'number', 'provider_ref', 'series',
            'status', 'updated_at', 'withdrawn_by', 'withdrawn_reason', 'xml_key',
        ])
        ->and(collect($admin->select(<<<'SQL'
            select privilege_type from information_schema.table_privileges
            where grantee = 'app_user' and table_name = 'einvoices' order by 1
            SQL))->pluck('privilege_type')->all())->toBe(['INSERT', 'SELECT'])
        ->and((int) $admin->scalar("select count(*) from information_schema.table_privileges where grantee = 'PUBLIC' and table_name = 'einvoices'"))->toBe(0);
});

it('pins the guard to the system catalog and runs it as the writer', function (): void {
    $guard = DB::connection('pgsql_admin')->table('pg_proc')->where('proname', 'billing_einvoice_guard')->first(['proconfig', 'prosecdef']);

    expect($guard->proconfig)->toBe('{"search_path=pg_catalog, pg_temp"}')
        ->and($guard->prosecdef)->toBeFalse();
});

it('rolls back and builds again', function (): void {
    $migration = require database_path('migrations/2123_01_01_000000_create_einvoices.php');
    $run = function (string $method) use ($migration): void {
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection('pgsql_admin');
        try {
            DB::transaction(fn () => $migration->{$method}());
        } finally {
            DB::setDefaultConnection($default);
        }
    };
    $admin = DB::connection('pgsql_admin');
    $objects = fn (): array => [
        (int) $admin->scalar("select count(*) from pg_tables where schemaname = 'public' and tablename = 'einvoices'"),
        (int) $admin->scalar("select count(*) from pg_proc where proname = 'billing_einvoice_guard'"),
    ];

    // down() waits at most 5 s for its locks (dropping takes the foreign keys' parents): read inside its
    // transaction, which is then rolled back
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');
    $admin->beginTransaction();
    try {
        $migration->down();
        $timeout = $admin->scalar("select current_setting('lock_timeout')");
    } finally {
        $admin->rollBack();
        DB::setDefaultConnection($default);
    }
    expect($timeout)->toBe('5s');

    try {
        $run('down');
        expect($objects())->toBe([0, 0]);
    } finally {
        $run('up');
        eiWithdrawalMigrations('up');
    }

    $paid = eiCheckout();
    expect($objects())->toBe([1, 1])
        ->and(eiMessage(eiRequest(eiCheckout('open'))))->toContain('is not paid')                            // the guard is back
        ->and(eiFailure(eiRequest($paid)))->toBeNull()
        ->and(eiFailure(fn () => DB::table('einvoices')->delete()))->toBe('42501');                            // and the grants
});
