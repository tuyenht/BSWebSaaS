<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Each collection of money and what it was for (billing-pricing-spec §2.2 e, §13.1, §13.2, §13.4.9;
 * issue #1312): billing_checkouts and billing_checkout_lines. The database itself keeps a checkout's
 * totals equal to its lines with the tax worked out once per rate, half up; a payment applied once, by
 * one transfer, for at least the amount due; what a checkout is for frozen; its status moving only
 * forward; one open checkout per subscription; lines that never change. app_user changes only the
 * columns the Billing Actions change and can never delete either. billing_checkouts has a site_id and no
 * row-level security (the exception signed 08/12/2026 16:11): it is readable with no website context,
 * and only the Billing module names it (tests/Arch/BillingMoneyTablesChokepointTest.php).
 */

beforeEach(function (): void {
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate billing_checkouts, subscriptions, billing_discount_groups, billing_items restart identity cascade');
});

afterEach(function (): void {
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_checkouts, subscriptions, billing_discount_groups, billing_items restart identity cascade');
    $admin->table('plans')->where('key', 'like', 'co-%')->delete();
    $admin->table('users')->where('email', 'like', 'co-%@example.test')->delete();
});

/** The SQLSTATE $run fails with (at a statement or at commit), or null when it does not fail. */
function coFailure(Closure $run): ?string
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
function coMessage(Closure $run): string
{
    try {
        $run();
    } catch (PDOException $e) {
        return $e->getMessage();
    }

    return '';
}

/**
 * Two customers (the first with websites A and B, the second with website C) and a small catalog, added as
 * the app: a plan and a monthly service with a price each, an account's AI pack with a price; then, as
 * subscriptions: website A's plan (pending), website B's plan (pending) and the account's pack (pending).
 *
 * @return array<string, int>
 */
function coCatalog(): array
{
    $admin = DB::connection('pgsql_admin');
    $otherTenant = (int) $admin->table('tenants')->insertGetId([
        'ulid' => 'TENANT0000000000000000002', 'name' => 'T2', 'settings' => '{}', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $otherSite = (int) $admin->table('sites')->insertGetId([
        'ulid' => 'SITEC000000000000000000001', 'tenant_id' => $otherTenant, 'code' => 'cccccc', 'name' => 'C', 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $item = fn (array $with): int => (int) DB::table('billing_items')->insertGetId([
        'code' => 'co.'.Str::lower(Str::random(10)), 'kind' => 'service', 'recurrence' => 'monthly', 'scope' => 'site', ...$with,
    ]);
    $price = fn (int $item): int => (int) DB::table('billing_item_prices')->insertGetId([
        'item_id' => $item, 'effective_from' => now(), 'price_vnd' => 100_000,
    ]);
    $plan = $item(['kind' => 'plan', 'plan_id' => (int) $admin->table('plans')->insertGetId([
        'key' => 'co-'.Str::lower(Str::random(8)), 'name' => 'Gói thử', 'created_at' => now(), 'updated_at' => now(),
    ])]);
    $service = $item([]);
    $pack = $item(['kind' => 'ai_pack', 'book' => 'words', 'units' => 20_000, 'scope' => 'account']);
    $c = [
        'tenant' => 1, 'site' => 1, 'site_b' => 2, 'other_tenant' => $otherTenant, 'other_site' => $otherSite,
        'plan' => $plan, 'plan_price' => $price($plan), 'service' => $service, 'service_price' => $price($service),
        'pack' => $pack, 'pack_price' => $price($pack),
    ];
    $subscription = fn (array $with): int => (int) DB::table('subscriptions')->insertGetId([
        'ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'site_id' => 1, 'item_id' => $plan, 'kind' => 'plan',
        'quantity' => 1, 'cycle' => 'monthly', 'price_id' => $c['plan_price'], 'status' => 'pending', ...$with,
    ]);
    $c['sub'] = $subscription([]);
    $c['sub_b'] = $subscription(['site_id' => 2]);
    $c['pack_sub'] = $subscription(['site_id' => null, 'item_id' => $pack, 'kind' => 'ai_pack', 'price_id' => $c['pack_price']]);

    return $c;
}

/**
 * A line of a checkout: the monthly service × 1 at 100 000 ₫ before a 10 % tax unless $with says otherwise;
 * its net follows from its unit price, quantity and discount unless given.
 *
 * @param  array<string, int>  $c
 * @param  array<string, mixed>  $with
 * @return array<string, mixed>
 */
function coLine(array $c, array $with = []): array
{
    $line = [
        'item_id' => $c['service'], 'price_id' => $c['service_price'], 'label' => 'Dịch vụ tháng', 'quantity' => 1,
        'unit_price_vnd' => 100_000, 'discount_vnd' => 0, 'tax_code' => 'vat', 'vat_rate_bp' => 1000, ...$with,
    ];

    return ['net_vnd' => $line['unit_price_vnd'] * $line['quantity'] - $line['discount_vnd'], ...$line];
}

/**
 * Opens a checkout as the app, in one transaction: a one-off service of website A with one default line
 * unless $with and $lines say otherwise. Its totals are those of its lines (tax once per rate, half up)
 * unless $with gives them. Returns the checkout's id.
 *
 * @param  array<string, int>  $c
 * @param  array<string, mixed>  $with
 * @param  list<array<string, mixed>>|null  $lines
 */
function coOpen(array $c, array $with = [], ?array $lines = null): Closure
{
    return function () use ($c, $with, $lines): int {
        $lines ??= [coLine($c)];
        $rates = [];
        foreach ($lines as $line) {
            $key = $line['tax_code'].'/'.$line['vat_rate_bp'];
            $rates[$key] = [($rates[$key][0] ?? 0) + $line['net_vnd'], $line['vat_rate_bp']];
        }
        $net = array_sum(array_column($rates, 0));
        $vat = array_sum(array_map(fn (array $r): int => intdiv($r[0] * $r[1] + 5000, 10000), $rates));
        $header = [
            'ulid' => (string) Str::ulid(), 'code' => Str::upper(Str::random(10)), 'tenant_id' => $c['tenant'], 'site_id' => $c['site'],
            'purpose' => 'service', 'net_vnd' => $net, 'vat_vnd' => $vat, 'amount_vnd' => $net + $vat, 'pricing_version' => 7,
            'status' => 'open', 'gateway' => 'self', 'expires_at' => now()->addDays(3), ...$with,
        ];

        return DB::transaction(function () use ($header, $lines): int {
            $id = (int) DB::table('billing_checkouts')->insertGetId($header);
            foreach ($lines as $line) {
                DB::table('billing_checkout_lines')->insert(['checkout_id' => $id, ...$line]);
            }

            return $id;
        });
    };
}

/** The spec's conditional apply (§2.2 e, §13.2): the number of rows it applied. */
function coApply(int $id, string $ref, int $received): int
{
    return DB::update(<<<'SQL'
        update billing_checkouts
        set status = 'paid', gateway_ref = ?, received_vnd = ?, paid_at = now(), applied_at = now(), updated_at = now()
        where id = ? and status in ('open', 'expired') and applied_at is null
        SQL, [$ref, $received, $id]);
}

function coUpdate(int $id, array $values, bool $admin = false): Closure
{
    return fn () => DB::connection($admin ? 'pgsql_admin' : null)->table('billing_checkouts')->where('id', $id)->update($values);
}

/** @return array<string, mixed> what an apply writes, for a direct update */
function coPaid(int $received = 110_000, string $ref = 'FT0001'): array
{
    return ['status' => 'paid', 'gateway_ref' => $ref, 'received_vnd' => $received, 'paid_at' => now(), 'applied_at' => now()];
}

function coUser(string $name): int
{
    return (int) DB::connection('pgsql_admin')->table('users')->insertGetId([
        'ulid' => (string) Str::ulid(), 'name' => $name, 'email' => 'co-'.Str::lower(Str::random(8)).'@example.test',
        'password' => 'x', 'created_at' => now(), 'updated_at' => now(),
    ]);
}

it('keeps a checkout\'s money in whole VND', function (): void {
    $money = DB::table('information_schema.columns')->where('table_schema', 'public')
        ->whereIn('table_name', ['billing_checkouts', 'billing_checkout_lines'])->where('column_name', 'like', '%\_vnd')
        ->orderBy('table_name')->orderBy('column_name')->get(['table_name', 'column_name', 'data_type']);

    expect($money->map(fn ($r): string => "{$r->table_name}.{$r->column_name}")->all())->toBe([
        'billing_checkout_lines.discount_vnd', 'billing_checkout_lines.net_vnd', 'billing_checkout_lines.unit_price_vnd',
        'billing_checkouts.amount_vnd', 'billing_checkouts.net_vnd', 'billing_checkouts.received_vnd', 'billing_checkouts.vat_vnd',
    ])
        ->and($money->where('data_type', '!=', 'bigint')->values()->all())->toBe([]);
});

it('keeps a checkout\'s totals equal to its lines, with the tax worked out once per rate, half up', function (): void {
    $c = coCatalog();
    $line = fn (int $net, string $tax = 'vat', int $rate = 1000): array => coLine($c, ['unit_price_vnd' => $net, 'tax_code' => $tax, 'vat_rate_bp' => $rate]);
    $open = fn (array $lines, int $net, int $vat): Closure => coOpen($c, ['net_vnd' => $net, 'vat_vnd' => $vat, 'amount_vnd' => $net + $vat], $lines);

    expect(DB::scalar('select current_user'))->toBe('app_user')
        ->and(coFailure($open([$line(100_000)], 100_000, 10_000)))->toBeNull()                       // 10 %
        ->and(coFailure($open([$line(100_000)], 100_000, 10_001)))->toBe('23514')
        ->and(coFailure($open([$line(12_345, 'vat', 800)], 12_345, 988)))->toBeNull()                // 8 %: 987.6 → 988
        ->and(coFailure($open([$line(12_345, 'vat', 800)], 12_345, 987)))->toBe('23514')
        ->and(coFailure($open([$line(50_000, 'vat', 0)], 50_000, 0)))->toBeNull()                    // 0 %
        ->and(coFailure($open([$line(50_000, 'exempt', 0)], 50_000, 0)))->toBeNull()                 // exempt
        ->and(coFailure($open([$line(50_000, 'exempt', 0)], 50_000, 5_000)))->toBe('23514')
        ->and(coFailure($open([$line(5)], 5, 1)))->toBeNull()                                         // 0.5 rounds up
        ->and(coFailure($open([$line(5)], 5, 0)))->toBe('23514')
        ->and(coFailure($open([$line(5), $line(5)], 10, 1)))->toBeNull()                              // once per rate: round(1.0)
        ->and(coFailure($open([$line(5), $line(5)], 10, 2)))->toBe('23514')                           // not per line: 1 + 1
        ->and(coFailure($open([$line(15), $line(100, 'exempt', 0)], 115, 2)))->toBeNull()             // each rate on its own: 1.5 → 2, 0
        ->and(coFailure($open([$line(15), $line(100, 'exempt', 0)], 115, 12)))->toBe('23514')         // not 10 % of everything
        ->and(coFailure($open([$line(5), $line(5, 'vat', 800)], 10, 1)))->toBeNull()                  // 0.5 → 1 and 0.4 → 0
        ->and(coFailure($open([$line(100_000)], 99_000, 9_900)))->toBe('23514')                       // net ≠ the lines' net
        ->and(coFailure($open([], 0, 0)))->toBe('23514')                                              // no lines at all
        ->and(coFailure(coOpen($c, ['amount_vnd' => 110_001])))->toBe('23514')                        // amount = net + tax
        ->and(DB::table('billing_checkouts')->count())->toBe(8);

    // a line added in a later transaction breaks the frozen totals
    $id = coOpen($c)();
    expect(coFailure(fn () => DB::transaction(fn () => DB::table('billing_checkout_lines')->insert(['checkout_id' => $id, ...$line(1_000)]))))->toBe('23514')
        ->and(DB::table('billing_checkout_lines')->where('checkout_id', $id)->count())->toBe(1);
});

it('checks each line\'s net and tax', function (): void {
    $c = coCatalog();
    $one = fn (array $with): Closure => coOpen($c, [], [coLine($c, $with)]);

    expect(coFailure($one(['quantity' => 3, 'unit_price_vnd' => 50_000, 'discount_vnd' => 20_000])))->toBeNull()  // net 130 000
        ->and(coFailure($one(['net_vnd' => 99_999])))->toBe('23514')                                    // net = unit × qty − discount
        ->and(coFailure($one(['unit_price_vnd' => 10_000, 'discount_vnd' => 20_000])))->toBe('23514')   // never below zero
        ->and(coFailure($one(['unit_price_vnd' => 10_000, 'discount_vnd' => 10_000])))->toBeNull()      // an upgrade's full credit
        ->and(coFailure($one(['quantity' => 0])))->toBe('23514')
        ->and(coFailure($one(['unit_price_vnd' => -1, 'net_vnd' => -1])))->toBe('23514')
        ->and(coFailure($one(['discount_vnd' => -1])))->toBe('23514')
        ->and(coFailure($one(['tax_code' => 'none', 'vat_rate_bp' => 1000])))->toBe('23514')           // no tax code, no rate
        ->and(coFailure($one(['tax_code' => 'none', 'vat_rate_bp' => 0])))->toBeNull()
        ->and(coFailure($one(['tax_code' => 'gst'])))->toBe('23514')
        ->and(coFailure($one(['vat_rate_bp' => 2001])))->toBe('23514')
        ->and(coFailure($one(['price_id' => null])))->toBeNull()                                         // a quote-only line
        ->and(coFailure($one(['price_id' => $c['plan_price']])))->toBe('23514')                         // a price of another item
        ->and(DB::table('billing_checkouts')->count())->toBe(4);
});

it('pays a checkout only with the transfer, the times and an amount that covers it', function (): void {
    $c = coCatalog();
    $id = coOpen($c)();
    $pay = fn (array $with): Closure => coUpdate($id, [...coPaid(), ...$with]);

    expect(coFailure($pay(['received_vnd' => 109_999])))->toBe('23514')                              // an under-payment
        ->and(coFailure($pay(['received_vnd' => null])))->toBe('23514')
        ->and(coFailure($pay(['gateway_ref' => null])))->toBe('23514')
        ->and(coFailure($pay(['paid_at' => null])))->toBe('23514')
        ->and(coFailure($pay(['applied_at' => null])))->toBe('23514')
        ->and(coFailure(coUpdate($id, ['applied_at' => now()])))->toBe('23514')                     // applied means paid
        ->and(coFailure(coUpdate($id, ['received_vnd' => 110_000])))->toBe('23514')                 // received only when paid
        ->and(coFailure(coUpdate($id, ['paid_at' => now()])))->toBe('23514')
        ->and(coFailure($pay([])))->toBeNull()
        ->and(DB::table('billing_checkouts')->where('id', $id)->value('status'))->toBe('paid');
});

it('is born open and moves only forward; paid and cancelled are final', function (): void {
    $c = coCatalog();
    $paid = coOpen($c)();
    $cancelled = coOpen($c)();
    $late = coOpen($c, ['expires_at' => now()->subMinute()])();

    expect(coMessage(coOpen($c, [...coPaid(), 'expires_at' => now()->addDay()])))->toContain('is born open')   // even consistent
        ->and(coFailure(coUpdate($late, ['status' => 'expired'])))->toBeNull()
        ->and(coFailure(coUpdate($late, ['status' => 'open'])))->toBe('23514')                     // never open again
        ->and(coApply($late, 'FT0002', 110_000))->toBe(1)                                         // a late transfer is applied
        ->and(coFailure(coUpdate($paid, coPaid())))->toBeNull()
        ->and(coFailure(coUpdate($paid, ['status' => 'expired', 'received_vnd' => null, 'paid_at' => null, 'applied_at' => null])))->toBe('23514')
        ->and(coFailure(coUpdate($paid, ['status' => 'cancelled', 'received_vnd' => null, 'paid_at' => null, 'applied_at' => null])))->toBe('23514')
        ->and(coFailure(coUpdate($cancelled, ['status' => 'cancelled'])))->toBeNull()
        ->and(coFailure(coUpdate($cancelled, coPaid(ref: 'FT0003'))))->toBe('23514')              // a cancelled one is never paid
        ->and(coApply($cancelled, 'FT0003', 110_000))->toBe(0)
        ->and(coFailure(coUpdate($cancelled, ['status' => 'open'])))->toBe('23514')
        // final: nothing but the attention columns changes
        ->and(coMessage(coUpdate($paid, ['pay_url' => 'https://pay.example.test/x'])))->toContain('for good')
        ->and(coMessage(coUpdate($cancelled, ['gateway_ref' => 'FT0004'])))->toContain('for good')
        ->and(coFailure(coUpdate($cancelled, ['attention' => 'paid_cancelled', 'updated_at' => now()])))->toBeNull()
        ->and(coFailure(coUpdate($paid, ['attention' => 'overpaid'])))->toBe('23514')              // it received just the amount
        ->and(DB::table('billing_checkouts')->where('id', $paid)->value('gateway_ref'))->toBe('FT0001');
});

it('expires an open checkout only once its deadline has passed', function (): void {
    $c = coCatalog();
    $open = coOpen($c, ['expires_at' => now()->addMinute()])();
    $due = coOpen($c, ['expires_at' => now()->subSecond()])();

    expect(coMessage(coUpdate($open, ['status' => 'expired'])))->toContain('is open until')
        ->and(coFailure(coUpdate($open, ['status' => 'cancelled'])))->toBeNull()                    // staff may cancel it sooner
        ->and(coFailure(coUpdate($due, ['status' => 'expired'])))->toBeNull();
});

it('applies a payment once, and a second click with another reference changes nothing', function (): void {
    $c = coCatalog();
    $id = coOpen($c)();

    expect(coApply($id, 'FT0001', 120_000))->toBe(1)
        ->and(coApply($id, 'FT0001', 120_000))->toBe(0)                                           // the same click again
        ->and(coApply($id, 'FT9999', 120_000))->toBe(0)                                           // another reference
        ->and(coFailure(coUpdate($id, ['gateway_ref' => 'FT9999'])))->toBe('23514')               // nor by a direct write
        ->and((array) DB::table('billing_checkouts')->where('id', $id)->first(['gateway_ref', 'received_vnd']))
        ->toBe(['gateway_ref' => 'FT0001', 'received_vnd' => 120_000]);
});

it('lets one transfer pay one checkout, whatever its spelling', function (): void {
    $c = coCatalog();
    $first = coOpen($c)();
    $second = coOpen($c)();
    $other = coOpen($c, ['gateway' => 'whmcs'])();
    coApply($first, 'FT0001', 110_000);

    expect(coFailure(fn () => coApply($second, 'FT0001', 110_000)))->toBe('23505')               // the same reference
        ->and(coFailure(fn () => coApply($second, 'ft0001', 110_000)))->toBe('23514')            // stored only normalized
        ->and(coFailure(fn () => coApply($second, 'FT 0001', 110_000)))->toBe('23514')
        ->and(coFailure(fn () => coApply($second, "FT0001\t", 110_000)))->toBe('23514')
        ->and(coFailure(fn () => coApply($second, '', 110_000)))->toBe('23514')
        ->and(coFailure(fn () => coApply($other, 'FT0001', 110_000)))->toBeNull()                // another gateway's numbering
        ->and(DB::table('billing_checkouts')->where('id', $second)->value('status'))->toBe('open');
});

it('keeps a reference, an amount, the times and a pay link once set', function (): void {
    $c = coCatalog();
    $id = coOpen($c, ['gateway' => 'whmcs', 'gateway_ref' => 'INV-1'])();               // a gateway's own id, set when it opens

    expect(coFailure(coUpdate($id, ['pay_url' => 'https://pay.example.test/a'])))->toBeNull()
        ->and(coMessage(coUpdate($id, ['pay_url' => 'https://pay.example.test/b'])))->toContain('once set')
        ->and(coMessage(coUpdate($id, ['gateway_ref' => 'INV-2'])))->toContain('once set')
        ->and(coMessage(coUpdate($id, ['gateway_ref' => null])))->toContain('once set')
        ->and(coFailure(coUpdate($id, ['status' => 'cancelled'])))->toBeNull();
});

it('never changes what a checkout is for, its totals or its deadline', function (): void {
    $c = coCatalog();
    $id = coOpen($c)();
    $fixed = [
        'id' => [$id + 1000], 'ulid' => [(string) Str::ulid()], 'code' => ['ZZZZZZZZ'], 'tenant_id' => [$c['other_tenant']],
        'site_id' => [$c['site_b']], 'subscription_id' => [$c['sub']], 'purpose' => ['topup'], 'cycle' => ['monthly'],
        'net_vnd' => [100_001, 'amount_vnd' => 110_001], 'vat_vnd' => [10_001, 'amount_vnd' => 110_001],
        'pricing_version' => [8], 'composition' => ['{"seo": 1}'], 'gateway' => ['whmcs'],
        'expires_at' => [now()->addDays(9)], 'created_at' => [now()->subYear()],
    ];

    foreach ($fixed as $column => $values) {
        $update = [$column => $values[0], ...array_diff_key($values, [0 => true])];
        expect(coFailure(coUpdate($id, $update)))->toBe('42501', "app_user changes {$column}")      // not granted
            ->and(str_contains(coMessage(coUpdate($id, $update, admin: true)), 'keeps what it is for'))->toBeTrue("any writer changes {$column}"); // and the guard
    }

    expect(coFailure(coUpdate($id, ['updated_at' => now(), 'pay_url' => 'https://pay.example.test/a'])))->toBeNull();
});

it('keeps who opened a checkout, unless that account is gone', function (): void {
    $staff = coUser('Nhân viên A');
    $other = coUser('Nhân viên B');
    $c = coCatalog();
    $id = coOpen($c, ['created_by' => $staff])();
    coApply($id, 'FT0001', 120_000);
    DB::table('billing_checkouts')->where('id', $id)->update(['attention' => 'overpaid', 'attention_resolved_at' => now(), 'attention_resolved_by' => $other]);
    $admin = DB::connection('pgsql_admin');

    expect(coFailure(coUpdate($id, ['created_by' => $other])))->toBe('42501')
        ->and(coMessage(coUpdate($id, ['created_by' => $other], admin: true)))->toContain('keeps who opened it')
        ->and(coMessage(coUpdate($id, ['created_by' => null], admin: true)))->toContain('keeps who opened it');

    $admin->table('users')->whereIn('id', [$staff, $other])->delete();                   // the foreign keys' SET NULL, on a paid checkout
    expect((array) DB::table('billing_checkouts')->where('id', $id)->first(['created_by', 'attention_resolved_by', 'attention']))
        ->toBe(['created_by' => null, 'attention_resolved_by' => null, 'attention' => 'overpaid']);
});

it('keeps one open checkout per subscription, for that subscription\'s customer and website', function (): void {
    $c = coCatalog();
    $renew = fn (array $with = []): Closure => coOpen($c, ['purpose' => 'renew', 'subscription_id' => $c['sub'], 'cycle' => 'monthly', ...$with]);
    $first = $renew()();

    expect(coFailure($renew()))->toBe('23505')                                                       // a double click
        ->and(coFailure($renew(['purpose' => 'upgrade'])))->toBe('23505')
        ->and(coFailure($renew(['site_id' => $c['site_b'], 'subscription_id' => $c['sub_b']])))->toBeNull();  // another subscription

    coUpdate($first, ['status' => 'cancelled'])();
    expect(coFailure($renew()))->toBeNull()                                                          // staff cancelled the open one
        ->and(coFailure($renew(['subscription_id' => null])))->toBe('23514')                        // a renewal names its subscription
        ->and(coFailure(coOpen($c, ['purpose' => 'topup', 'site_id' => null, 'subscription_id' => $c['pack_sub']])))->toBe('23514') // a top-up names none
        ->and(coFailure(coOpen($c, ['purpose' => 'topup', 'site_id' => null])))->toBeNull()
        ->and(coFailure($renew(['subscription_id' => $c['sub_b']])))->toBe('23514')                 // the subscription of website B
        ->and(coFailure($renew(['subscription_id' => $c['pack_sub']])))->toBe('23514')              // the account's pack, named for website A
        ->and(coFailure($renew(['subscription_id' => $c['pack_sub'], 'site_id' => null])))->toBeNull()
        ->and(coFailure($renew(['tenant_id' => $c['other_tenant'], 'site_id' => $c['other_site']])))->toBe('23514') // another customer's subscription
        ->and(coFailure(coOpen($c, ['site_id' => $c['other_site']])))->toBe('23514')               // another customer's website
        ->and(coFailure(coOpen($c, ['tenant_id' => $c['other_tenant'], 'site_id' => $c['other_site']])))->toBeNull();
});

it('checks the reference columns of a checkout', function (): void {
    $c = coCatalog();

    expect(coFailure(coOpen($c, ['code' => 'ab12cd34'])))->toBe('23514')                            // upper case
        ->and(coFailure(coOpen($c, ['code' => 'AB12C'])))->toBe('23514')                            // 6 to 16
        ->and(coFailure(coOpen($c, ['code' => 'AB-12CD34'])))->toBe('23514')
        ->and(coFailure(coOpen($c, ['code' => 'ABCDEF'])))->toBeNull()
        ->and(coFailure(coOpen($c, ['code' => 'ABCDEF'])))->toBe('23505')
        ->and(coFailure(coOpen($c, ['purpose' => 'gift'])))->toBe('23514')
        ->and(coFailure(coOpen($c, ['cycle' => 'weekly'])))->toBe('23514')
        ->and(coFailure(coOpen($c, ['gateway' => 'stripe'])))->toBe('23514')
        ->and(coFailure(coOpen($c, ['pricing_version' => null])))->toBe('23502')                   // the catalog version is written
        ->and(coFailure(coOpen($c, ['pricing_version' => -1])))->toBe('23514')
        ->and(coFailure(coOpen($c, ['composition' => '{"seo": 1, "pages": 20}'])))->toBeNull()
        ->and(coFailure(coOpen($c, ['composition' => '[1, 2]'])))->toBe('23514')                    // an object
        ->and(coFailure(coOpen($c, ['composition' => json_encode(['x' => str_repeat('a', 16_400)])])))->toBe('23514') // ≤ 16 KB
        ->and(coFailure(coOpen($c, ['pay_url' => 'http://pay.example.test/x'])))->toBe('23514');
});

it('queues money to handle by hand, and finds what is left to do', function (): void {
    $c = coCatalog();
    $over = coOpen($c)();
    coApply($over, 'FT0001', 120_000);
    $exact = coOpen($c)();
    coApply($exact, 'FT0002', 110_000);
    $cancelled = coOpen($c)();
    coUpdate($cancelled, ['status' => 'cancelled'])();
    $open = coOpen($c)();
    $staff = coUser('Kế toán');

    expect(coFailure(coUpdate($over, ['attention' => 'overpaid'])))->toBeNull()
        ->and(coFailure(coUpdate($exact, ['attention' => 'overpaid'])))->toBe('23514')            // nothing paid over
        ->and(coFailure(coUpdate($exact, ['attention' => 'paid_cancelled'])))->toBe('23514')      // not cancelled
        ->and(coFailure(coUpdate($open, ['attention' => 'paid_cancelled'])))->toBe('23514')
        ->and(coFailure(coUpdate($cancelled, ['attention' => 'overpaid'])))->toBe('23514')
        ->and(coFailure(coUpdate($cancelled, ['attention' => 'paid_cancelled'])))->toBeNull()
        ->and(coFailure(coUpdate($cancelled, ['attention' => 'refund'])))->toBe('23514')
        ->and(coFailure(coUpdate($exact, ['attention_resolved_at' => now()])))->toBe('23514')      // nothing to resolve
        ->and(coFailure(coUpdate($over, ['attention_resolved_by' => $staff])))->toBe('23514')      // a resolver needs a time
        ->and(DB::table('billing_checkouts')->whereNotNull('attention')->whereNull('attention_resolved_at')->orderBy('created_at')->orderBy('id')->pluck('id')->all())
        ->toBe([$over, $cancelled])
        ->and(coFailure(coUpdate($over, ['attention_resolved_at' => now(), 'attention_resolved_by' => $staff])))->toBeNull()
        ->and(DB::connection('pgsql_admin')->scalar("select indexdef from pg_indexes where indexname = 'billing_checkouts_attention_index'"))
        ->toBe('CREATE INDEX billing_checkouts_attention_index ON public.billing_checkouts USING btree (created_at, id) WHERE ((attention IS NOT NULL) AND (attention_resolved_at IS NULL))')
        ->and(DB::connection('pgsql_admin')->scalar("select indexdef from pg_indexes where indexname = 'billing_checkouts_expiry_index'"))
        ->toBe("CREATE INDEX billing_checkouts_expiry_index ON public.billing_checkouts USING btree (expires_at, id) WHERE ((status)::text = 'open'::text)");
});

it('adds lines only to an open checkout, and never changes or removes one', function (): void {
    $c = coCatalog();
    $id = coOpen($c)();
    coApply($id, 'FT0001', 110_000);
    $admin = DB::connection('pgsql_admin');
    $zero = coLine($c, ['unit_price_vnd' => 0]);                                         // would leave the totals as they are

    expect(coMessage(fn () => DB::transaction(fn () => DB::table('billing_checkout_lines')->insert(['checkout_id' => $id, ...$zero]))))
        ->toContain('is not open')
        ->and(coFailure(fn () => DB::table('billing_checkout_lines')->where('checkout_id', $id)->update(['label' => 'Khác'])))->toBe('42501')
        ->and(coFailure(fn () => DB::table('billing_checkout_lines')->where('checkout_id', $id)->delete()))->toBe('42501')
        ->and(coMessage(fn () => $admin->table('billing_checkout_lines')->where('checkout_id', $id)->update(['discount_vnd' => 100_000, 'net_vnd' => 0])))
        ->toContain('never changed')
        ->and(coMessage(fn () => $admin->table('billing_checkout_lines')->where('checkout_id', $id)->delete()))->toContain('stays with checkout')
        ->and((int) DB::table('billing_checkout_lines')->where('checkout_id', $id)->sum('net_vnd'))->toBe(100_000);

    $admin->table('billing_checkouts')->where('id', $id)->delete();                       // they go with it
    expect(DB::table('billing_checkout_lines')->count())->toBe(0);
});

it('locks the checkout a new line relies on', function (): void {
    $c = coCatalog();
    $id = coOpen($c)();
    $admin = DB::connection('pgsql_admin');

    // a line being added to an open checkout: a cancellation (or an expiry) waits for it, never slips
    // past it. A payment waits anyway: it writes the reference, a column of a unique key, which the
    // foreign key's own lock already holds off; a change of status alone needs the guard's lock.
    DB::beginTransaction();
    try {
        DB::table('billing_checkout_lines')->insert(['checkout_id' => $id, ...coLine($c, ['unit_price_vnd' => 0])]);
        $waited = coFailure(fn () => $admin->transaction(function () use ($admin, $id): void {
            $admin->statement("SET LOCAL lock_timeout = '300ms'");
            $admin->table('billing_checkouts')->where('id', $id)->update(['status' => 'cancelled']);
        }));
    } finally {
        DB::rollBack();
    }

    expect($waited)->toBe('55P03')
        ->and(coFailure(coUpdate($id, ['status' => 'cancelled'])))->toBeNull();
});

it('keeps a customer, website, subscription and item while a checkout holds them', function (): void {
    $c = coCatalog();
    $bare = (int) DB::table('billing_items')->insertGetId(['code' => 'co.bare', 'kind' => 'service', 'recurrence' => 'once', 'scope' => 'site']);
    $id = coOpen($c, ['purpose' => 'renew', 'subscription_id' => $c['sub']], [
        coLine($c), coLine($c, ['item_id' => $c['plan'], 'price_id' => $c['plan_price']]), coLine($c, ['item_id' => $bare, 'price_id' => null]),
    ])();
    $admin = DB::connection('pgsql_admin');

    $actions = collect($admin->select(<<<'SQL'
        select c.relname || '.' || a.attname || ' -> ' || p.relname as fk, con.confdeltype as action
        from pg_constraint con
        join pg_class c on c.oid = con.conrelid
        join pg_class p on p.oid = con.confrelid
        join pg_attribute a on a.attrelid = con.conrelid and a.attnum = con.conkey[1]
        where con.contype = 'f' and c.relname in ('billing_checkouts', 'billing_checkout_lines')
        order by 1
        SQL))->pluck('action', 'fk')->all();

    expect($actions)->toBe([                                                                        // r = RESTRICT, c = CASCADE, n = SET NULL
        'billing_checkout_lines.checkout_id -> billing_checkouts' => 'c',
        'billing_checkout_lines.item_id -> billing_items' => 'r',
        'billing_checkout_lines.price_id -> billing_item_prices' => 'r',
        'billing_checkouts.attention_resolved_by -> users' => 'n',
        'billing_checkouts.created_by -> users' => 'n',
        'billing_checkouts.site_id -> sites' => 'r',
        'billing_checkouts.subscription_id -> subscriptions' => 'r',
        'billing_checkouts.tenant_id -> tenants' => 'r',
    ])
        ->and(coFailure(fn () => $admin->table('subscriptions')->where('id', $c['sub'])->delete()))->toBe('23503')
        ->and(coFailure(fn () => $admin->table('billing_items')->where('id', $bare)->delete()))->toBe('23503')  // no price holds it: the line does
        ->and(DB::table('billing_checkout_lines')->where('checkout_id', $id)->count())->toBe(3);
});

it('is readable with no website context: no row-level security on these tables', function (): void {
    $c = coCatalog();
    coOpen($c)();
    coOpen($c, ['purpose' => 'topup', 'site_id' => null])();

    expect(DB::scalar("select coalesce(current_setting('app.current_site_id', true), '')"))->toBe('')
        ->and(DB::scalar('select current_user'))->toBe('app_user')
        ->and(DB::table('billing_checkouts')->count())->toBe(2)
        ->and(DB::table('billing_checkout_lines')->count())->toBe(2)
        ->and(DB::table('pg_class')->whereIn('relname', ['billing_checkouts', 'billing_checkout_lines'])->where('relrowsecurity', true)->count())->toBe(0);
});

it('lets the app add checkouts and lines and change a checkout\'s payment columns, never delete', function (): void {
    $c = coCatalog();
    $id = coOpen($c)();

    expect(coFailure(fn () => DB::table('billing_checkouts')->where('id', $id)->delete()))->toBe('42501')
        ->and(collect(DB::connection('pgsql_admin')->select(<<<'SQL'
            select column_name from information_schema.column_privileges
            where grantee = 'app_user' and table_name = 'billing_checkouts' and privilege_type = 'UPDATE' order by column_name
            SQL))->pluck('column_name')->all())->toBe([
            'applied_at', 'attention', 'attention_resolved_at', 'attention_resolved_by', 'gateway_ref', 'paid_at', 'pay_url',
            'received_vnd', 'status', 'updated_at',
        ])
        ->and(collect(DB::connection('pgsql_admin')->select(<<<'SQL'
            select table_name || ' ' || privilege_type as p from information_schema.table_privileges
            where grantee = 'app_user' and table_name in ('billing_checkouts', 'billing_checkout_lines') order by 1
            SQL))->pluck('p')->all())->toBe([
            'billing_checkout_lines INSERT', 'billing_checkout_lines SELECT', 'billing_checkouts INSERT', 'billing_checkouts SELECT',
        ]);
});

it('pins the guards to the system catalog', function (): void {
    $config = DB::connection('pgsql_admin')->table('pg_proc')
        ->whereIn('proname', ['billing_checkout_guard', 'billing_checkout_line_guard', 'billing_checkout_totals_guard'])
        ->orderBy('proname')->pluck('proconfig', 'proname')->all();

    expect($config)->toBe([
        'billing_checkout_guard' => '{"search_path=pg_catalog, pg_temp"}',
        'billing_checkout_line_guard' => '{"search_path=pg_catalog, pg_temp"}',
        'billing_checkout_totals_guard' => '{"search_path=pg_catalog, pg_temp"}',
    ])
        ->and(DB::connection('pgsql_admin')->table('pg_trigger')
            ->whereIn('tgname', ['billing_checkouts_totals_guard', 'billing_checkout_lines_totals_guard'])
            ->where('tgdeferrable', true)->where('tginitdeferred', true)->count())->toBe(2);
});

it('rolls back and builds again', function (): void {
    $migration = require database_path('migrations/2122_01_01_000000_create_billing_checkouts.php');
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
        (int) $admin->scalar("select count(*) from pg_tables where schemaname = 'public' and tablename in ('billing_checkouts', 'billing_checkout_lines')"),
        (int) $admin->scalar("select count(*) from pg_proc where proname in ('billing_checkout_guard', 'billing_checkout_line_guard', 'billing_checkout_totals_guard')"),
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

    $c = coCatalog();
    expect($objects())->toBe([2, 3])
        ->and(coFailure(coOpen($c, [], [])))->toBe('23514')                                          // the totals guard is back
        ->and(coFailure(coOpen($c, ['status' => 'cancelled'])))->toBe('23514')                      // and the row guard
        ->and(coFailure(fn () => DB::table('billing_checkouts')->delete()))->toBe('42501');          // and the grants
});
