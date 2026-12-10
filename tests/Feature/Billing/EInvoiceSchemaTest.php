<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * The e-invoices of paid checkouts and, in phase 1, the staff queue of invoices to issue by hand on Bkav
 * (billing-pricing-spec §2.2 e, §13.3 «hàng đợi hóa đơn»; issue #1312). The database itself keeps one
 * original per paid checkout and none for a checkout not paid; a replacement or an adjustment pointing
 * to an issued invoice of the same checkout; a typed number never entered twice nor typed again over an
 * issued invoice; what an invoice is for, its buyer data and its amounts frozen. app_user changes only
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
            'created_at' => $past ? now()->subDays(4) : now(), 'expires_at' => $past ? now()->subDay() : now()->addDays(3),
        ]);
        DB::table('billing_checkout_lines')->insert([
            'checkout_id' => $id, 'item_id' => $item, 'label' => 'Dịch vụ', 'quantity' => 1, 'unit_price_vnd' => 100_000,
            'net_vnd' => 100_000, 'tax_code' => 'vat', 'vat_rate_bp' => 1000,
        ]);

        return $id;
    });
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
 * Requests an invoice of $checkout, as the app unless $admin: an original for the buyer's invoice data
 * unless $with says otherwise. Returns its id.
 *
 * @param  array<string, mixed>  $with
 */
function eiRequest(int $checkout, array $with = [], bool $admin = false): Closure
{
    return fn (): int => (int) DB::connection($admin ? 'pgsql_admin' : null)->table('einvoices')->insertGetId([
        'ulid' => (string) Str::ulid(), 'checkout_id' => $checkout, 'kind' => 'original', 'provider' => 'bkav', 'status' => 'requested',
        'buyer_snapshot' => json_encode(['name' => 'Công ty TNHH An Vinh', 'tax_code' => '0101234567', 'address' => 'Hà Nội', 'email' => 'ketoan@example.test']),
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

    $adjustment = eiRequest($a, eiAdjustment($original))();
    $replacement = eiRequest($a, ['kind' => 'replacement', 'replaces_id' => $original])();
    eiUpdate($replacement, eiIssued(3))();

    expect(eiFailure(eiRequest($a, ['kind' => 'replacement', 'replaces_id' => $original])))->toBe('23505')  // replaced once
        ->and(eiMessage(eiRequest($a, ['kind' => 'replacement', 'replaces_id' => $original])))->toContain('einvoices_one_replacement')
        ->and(eiMessage(eiRequest($a, eiAdjustment($original))))->toContain('has been replaced')            // adjust the replacement
        ->and(eiFailure(eiRequest($a, eiAdjustment($replacement))))->toBeNull()
        ->and(eiMessage(eiRequest($a, eiAdjustment($adjustment))))->toContain('only an issued invoice')
        ->and(DB::table('einvoices')->where('checkout_id', $a)->count())->toBe(4);
});

it('issues an invoice with its series, number and time, and never takes a number again once issued', function (): void {
    $id = eiRequest(eiCheckout())();
    $staff = eiUser('Kế toán');

    expect(eiMessage(eiUpdate($id, eiIssued(7, ['series' => null]))))->toContain('einvoices_issued_check')
        ->and(eiMessage(eiUpdate($id, eiIssued(7, ['number' => null]))))->toContain('einvoices_issued_check')
        ->and(eiMessage(eiUpdate($id, eiIssued(7, ['issued_at' => null]))))->toContain('einvoices_issued_at_check')
        ->and(eiMessage(eiUpdate($id, ['issued_at' => now()])))->toContain('einvoices_issued_at_check')        // a time only when issued
        ->and(eiMessage(eiUpdate($id, ['issued_by' => $staff])))->toContain('einvoices_issued_at_check')       // who, only with the time
        ->and(eiFailure(eiUpdate($id, eiIssued(7, ['issued_by' => $staff]))))->toBeNull();

    foreach ([
        'number' => 8, 'series' => '1C26TBB', 'lookup_code' => 'ZZ99', 'lookup_url' => 'https://other.example.test/',
        'issued_at' => now()->subDay(), 'provider_ref' => 'BKAV-1',
    ] as $column => $value) {
        expect(str_contains(eiMessage(eiUpdate($id, [$column => $value])), 'issued for good'))->toBeTrue("{$column} typed again");
    }

    expect(eiMessage(eiUpdate($id, ['status' => 'failed'])))->toContain('cannot move from issued to failed')
        ->and(eiMessage(eiUpdate($id, ['status' => 'requested'])))->toContain('cannot move from issued to requested')
        ->and(eiFailure(eiUpdate($id, ['xml_key' => 'einvoices/2026/1C26TAA-7.xml', 'updated_at' => now()])))->toBeNull()  // the XML, later
        ->and(eiMessage(eiUpdate($id, ['xml_key' => 'einvoices/other.xml'])))->toContain('its XML once set')
        ->and(eiMessage(eiUpdate($id, ['xml_key' => null])))->toContain('its XML once set')
        ->and((array) DB::table('einvoices')->where('id', $id)->first(['number', 'series', 'status']))
        ->toBe(['number' => 7, 'series' => '1C26TAA', 'status' => 'issued']);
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
        ->and(eiFailure(eiRequest($paid, eiAdjustment($original, ['adjust_net_vnd' => 0, 'adjust_vat_vnd' => 0]))))->toBeNull(); // the buyer's details only
});

it('keeps the buyer\'s invoice data as a small object', function (): void {
    $paid = eiCheckout();

    expect(eiMessage(eiRequest($paid, ['buyer_snapshot' => '[]'])))->toContain('einvoices_buyer_snapshot_check')
        ->and(eiMessage(eiRequest($paid, ['buyer_snapshot' => '"Công ty"'])))->toContain('einvoices_buyer_snapshot_check')
        ->and(eiMessage(eiRequest($paid, ['buyer_snapshot' => json_encode(['name' => str_repeat('a', 4100)])])))->toContain('einvoices_buyer_snapshot_check')
        ->and(eiFailure(eiRequest($paid, ['buyer_snapshot' => json_encode(['name' => str_repeat('a', 4000)])])))->toBeNull();
});

it('never changes what an invoice is for, its buyer or its amounts', function (): void {
    $paid = eiCheckout();
    $original = eiRequest($paid)();
    eiUpdate($original, eiIssued(1))();
    $id = eiRequest($paid, eiAdjustment($original))();
    $otherPaid = eiCheckout();
    $fixed = [
        'id' => 999_999, 'ulid' => (string) Str::ulid(), 'checkout_id' => $otherPaid, 'kind' => 'replacement', 'replaces_id' => $id,
        'provider' => 'viettel', 'buyer_snapshot' => json_encode(['name' => 'Công ty khác']), 'adjust_net_vnd' => -20_000,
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
});

it('lists the invoices to issue, oldest first', function (): void {
    $issued = eiRequest(eiCheckout())();
    eiUpdate($issued, eiIssued(1))();
    $requested = eiRequest(eiCheckout())();
    $failed = eiRequest(eiCheckout())();
    eiUpdate($failed, ['status' => 'failed'])();
    $admin = DB::connection('pgsql_admin');

    expect(DB::table('einvoices')->whereIn('status', ['requested', 'failed'])->orderBy('created_at')->orderBy('id')->pluck('id')->all())
        ->toBe([$requested, $failed])
        ->and($admin->table('pg_indexes')->where('tablename', 'einvoices')->orderBy('indexname')->pluck('indexdef', 'indexname')->all())->toBe([
            'einvoices_checkout_index' => 'CREATE INDEX einvoices_checkout_index ON public.einvoices USING btree (checkout_id, id)',
            'einvoices_number_unique' => 'CREATE UNIQUE INDEX einvoices_number_unique ON public.einvoices USING btree (provider, series, number)',
            'einvoices_one_original' => "CREATE UNIQUE INDEX einvoices_one_original ON public.einvoices USING btree (checkout_id) WHERE ((kind)::text = 'original'::text)",
            'einvoices_one_replacement' => "CREATE UNIQUE INDEX einvoices_one_replacement ON public.einvoices USING btree (replaces_id) WHERE ((kind)::text = 'replacement'::text)",
            'einvoices_pkey' => 'CREATE UNIQUE INDEX einvoices_pkey ON public.einvoices USING btree (id)',
            'einvoices_provider_ref_unique' => 'CREATE UNIQUE INDEX einvoices_provider_ref_unique ON public.einvoices USING btree (provider, provider_ref)',
            'einvoices_queue_index' => "CREATE INDEX einvoices_queue_index ON public.einvoices USING btree (status, created_at, id) WHERE ((status)::text = ANY ((ARRAY['requested'::character varying, 'failed'::character varying])::text[]))",
            'einvoices_replaces_index' => 'CREATE INDEX einvoices_replaces_index ON public.einvoices USING btree (replaces_id) WHERE (replaces_id IS NOT NULL)',
            'einvoices_ulid_unique' => 'CREATE UNIQUE INDEX einvoices_ulid_unique ON public.einvoices USING btree (ulid)',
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
        'issued_by -> users' => 'n',
        'replaces_id -> einvoices' => 'r',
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
            'issued_at', 'issued_by', 'lookup_code', 'lookup_url', 'number', 'provider_ref', 'series', 'status', 'updated_at', 'xml_key',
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
    }

    $paid = eiCheckout();
    expect($objects())->toBe([1, 1])
        ->and(eiMessage(eiRequest(eiCheckout('open'))))->toContain('is not paid')                            // the guard is back
        ->and(eiFailure(eiRequest($paid)))->toBeNull()
        ->and(eiFailure(fn () => DB::table('einvoices')->delete()))->toBe('42501');                            // and the grants
});
