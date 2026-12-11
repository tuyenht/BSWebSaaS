<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * What a customer pays for, month after month (billing-pricing-spec §2.2, §12.7, §12.8, §13.4; issue
 * #1312): billing_accounts, subscriptions, subscription_items. The database itself keeps one running plan
 * per website, a subscription's item, price, website and customer consistent, what it is fixed and its
 * status moving only forward; a price a running subscription holds is never cancelled; app_user changes only
 * the columns the Billing Actions change and can never delete a subscription or an account. subscriptions has
 * a site_id and no row-level security (the exception signed 08/12/2026 16:11): it is readable with no
 * website context, and only the Billing module names it (tests/Arch/BillingMoneyTablesChokepointTest.php).
 */

beforeEach(function (): void {
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate billing_discount_groups, billing_items restart identity cascade');
});

afterEach(function (): void {
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_accounts, subscriptions, billing_discount_groups, billing_items restart identity cascade');
    $admin->table('plans')->where('key', 'like', 'ss-%')->delete();
});

/** The SQLSTATE $run fails with, or null when it does not fail. */
function ssFailure(Closure $run): ?string
{
    try {
        $run();
    } catch (QueryException $e) {
        return is_string($e->errorInfo[0] ?? null) ? $e->errorInfo[0] : 'unknown';
    }

    return null;
}

/** Like ssFailure, inside a transaction that is always rolled back (the row is never kept). */
function ssRolledBack(Closure $run): ?string
{
    DB::beginTransaction();
    try {
        return ssFailure($run);
    } finally {
        DB::rollBack();
    }
}

/**
 * Two customers (the first with websites A and B, the second with website C) and a small catalog, added as
 * the app: two plans (only the second priced by the year too), two website features, a monthly service
 * per website and one per account, an account's monthly AI pack, a one-off service, an account feature
 * and a one-off website feature, each with a price; the first plan also has a cancelled price.
 *
 * @return array<string, int>
 */
function ssCatalog(): array
{
    $admin = DB::connection('pgsql_admin');
    $otherTenant = (int) $admin->table('tenants')->insertGetId([
        'ulid' => 'TENANT0000000000000000002', 'name' => 'T2', 'settings' => '{}', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $otherSite = (int) $admin->table('sites')->insertGetId([
        'ulid' => 'SITEC000000000000000000001', 'tenant_id' => $otherTenant, 'code' => 'cccccc', 'name' => 'C', 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $item = fn (array $with): int => (int) DB::table('billing_items')->insertGetId([
        'code' => 'ss.'.Str::lower(Str::random(10)), 'kind' => 'feature', 'recurrence' => 'monthly', 'scope' => 'site', ...$with,
    ]);
    $plan = fn (): int => $item(['kind' => 'plan', 'plan_id' => (int) $admin->table('plans')->insertGetId([
        'key' => 'ss-'.Str::lower(Str::random(8)), 'name' => 'Gói thử', 'created_at' => now(), 'updated_at' => now(),
    ])]);
    $price = fn (int $item, int $days = 0, ?int $yearlyMonths = null): int => (int) DB::table('billing_item_prices')->insertGetId([
        'item_id' => $item, 'effective_from' => now()->addDays($days), 'price_vnd' => 100_000, 'yearly_months' => $yearlyMonths,
    ]);

    $c = [
        'tenant' => 1, 'site' => 1, 'site_b' => 2, 'other_tenant' => $otherTenant, 'other_site' => $otherSite,
        'plan' => $plan(), 'plan2' => $plan(),
        'feature' => $item([]), 'feature2' => $item([]),
        'service' => $item(['kind' => 'service']),
        'account_service' => $item(['kind' => 'service', 'scope' => 'account']),
        'pack' => $item(['kind' => 'ai_pack', 'book' => 'words', 'units' => 20_000, 'scope' => 'account']),
        'once' => $item(['kind' => 'service', 'recurrence' => 'once']),
        'account_feature' => $item(['scope' => 'account']),
        'once_feature' => $item(['recurrence' => 'once']),
    ];
    foreach (['plan', 'feature', 'service', 'account_service', 'pack', 'once'] as $key) {
        $c[$key.'_price'] = $price($c[$key]);
    }
    $c['plan2_price'] = $price($c['plan2'], 0, 10);
    $c['plan_cancelled_price'] = $price($c['plan'], 3);
    DB::table('billing_item_prices')->where('id', $c['plan_cancelled_price'])->update(['cancelled_at' => now()]);

    return $c;
}

/**
 * Adds a subscription as the app: a pending plan of website A unless $with says otherwise.
 *
 * @param  array<string, int>  $c
 * @param  array<string, mixed>  $with
 */
function ssSubscription(array $c, array $with = []): Closure
{
    return fn (): int => (int) DB::table('subscriptions')->insertGetId([
        'ulid' => (string) Str::ulid(), 'tenant_id' => $c['tenant'], 'site_id' => $c['site'], 'item_id' => $c['plan'], 'kind' => 'plan',
        'quantity' => 1, 'cycle' => 'monthly', 'price_id' => $c['plan_price'], 'status' => 'pending', ...$with,
    ]);
}

/**
 * A subscription of $kind, for website A unless it is the account's pack.
 *
 * @param  array<string, int>  $c
 * @return array<string, mixed>
 */
function ssOf(array $c, string $kind): array
{
    $key = ['plan' => 'plan', 'feature' => 'feature', 'service' => 'service', 'ai_pack' => 'pack'][$kind];   // a feature is refused

    return ['item_id' => $c[$key], 'kind' => $kind, 'price_id' => $c[$key.'_price'], 'site_id' => $kind === 'ai_pack' ? null : $c['site']];
}

/** @return array{current_period_start: Carbon, current_period_end: Carbon} */
function ssPeriod(): array
{
    return ['current_period_start' => now(), 'current_period_end' => now()->addMonth()];
}

function ssUpdate(int $id, array $values): Closure
{
    return fn () => DB::table('subscriptions')->where('id', $id)->update($values);
}

it('keeps money in whole VND', function (): void {
    $money = DB::table('information_schema.columns')->where('table_schema', 'public')->where('column_name', 'like', '%\_vnd')
        ->get(['table_name', 'column_name', 'data_type']);

    expect($money->count())->toBeGreaterThan(3)
        ->and($money->where('data_type', '!=', 'bigint')->values()->all())->toBe([]);
});

it('keeps one running plan per website', function (): void {
    $c = ssCatalog();
    $first = ssSubscription($c)();

    expect(ssFailure(ssSubscription($c)))->toBe('23505')                                         // a second pending plan
        ->and(ssFailure(ssSubscription($c, ['site_id' => $c['site_b']])))->toBeNull()                // another website
        ->and(ssFailure(ssSubscription($c, ssOf($c, 'service'))))->toBeNull()                       // a service beside the plan
        ->and(ssFailure(ssSubscription($c, ssOf($c, 'ai_pack'))))->toBeNull();

    ssUpdate($first, ['status' => 'active', ...ssPeriod()])();
    expect(ssFailure(ssSubscription($c)))->toBe('23505');
    ssUpdate($first, ['status' => 'past_due'])();
    expect(ssFailure(ssSubscription($c)))->toBe('23505');
    ssUpdate($first, ['status' => 'cancelled'])();
    $second = 0;
    expect(ssFailure(function () use ($c, &$second): void {
        $second = ssSubscription($c)();
    }))->toBeNull();                                                                                // a cancelled plan does not block
    ssUpdate($second, ['status' => 'expired'])();
    expect(ssFailure(ssSubscription($c)))->toBeNull();                                            // nor an expired one
});

it('checks cycle, quantity, period and commitment', function (): void {
    $c = ssCatalog();
    $ended = ['status' => 'cancelled', ...ssPeriod()];                                              // never takes the website's plan slot
    $sub = fn (array $with): Closure => ssSubscription($c, [...$ended, ...$with]);

    expect(ssFailure($sub(['item_id' => $c['plan2'], 'price_id' => $c['plan2_price'], 'cycle' => 'yearly'])))->toBeNull()
        ->and(ssFailure($sub([...ssOf($c, 'service'), 'cycle' => 'yearly'])))->toBe('23514')       // yearly is a plan's only
        ->and(ssFailure($sub([...ssOf($c, 'ai_pack'), 'cycle' => 'yearly'])))->toBe('23514')
        ->and(ssFailure($sub(['cycle' => 'weekly'])))->toBe('23514')
        ->and(ssFailure($sub(['next_cycle' => 'yearly'])))->toBeNull()
        ->and(ssFailure($sub([...ssOf($c, 'service'), 'next_cycle' => 'yearly'])))->toBe('23514')
        ->and(ssFailure($sub(['next_cycle' => 'weekly'])))->toBe('23514')
        ->and(ssFailure($sub(['quantity' => 2])))->toBe('23514')                                    // one plan, one unit
        ->and(ssFailure($sub([...ssOf($c, 'service'), 'quantity' => 3])))->toBeNull()
        ->and(ssFailure($sub([...ssOf($c, 'service'), 'quantity' => 0])))->toBe('23514')
        ->and(ssFailure($sub(['status' => 'paused'])))->toBe('23514')
        ->and(ssFailure($sub(['kind' => 'bundle'])))->toBe('23514')
        ->and(ssFailure($sub(['status' => 'active', 'current_period_start' => null, 'current_period_end' => null])))->toBe('23514')
        ->and(ssFailure($sub(['status' => 'past_due', 'current_period_start' => null, 'current_period_end' => null])))->toBe('23514')
        ->and(ssFailure($sub(['current_period_start' => null, 'current_period_end' => null])))->toBeNull()   // cancelled before it started
        ->and(ssFailure($sub(['current_period_end' => now()->subDay()])))->toBe('23514')            // ends before it starts
        ->and(ssFailure($sub(['current_period_end' => null])))->toBe('23514')                       // both or neither
        ->and(ssFailure(ssSubscription($c, ['site_id' => $c['site_b'], ...ssPeriod()])))->toBeNull() // pending may know its period
        ->and(ssFailure(ssSubscription($c, ['site_id' => $c['site_b'], 'current_period_start' => now()])))->toBe('23514')
        ->and(ssFailure($sub(['commitment_months' => 36, 'commitment_ends_at' => now()->addYears(3)])))->toBeNull()
        ->and(ssFailure($sub(['commitment_months' => 0])))->toBe('23514')
        ->and(ssFailure($sub(['commitment_months' => 37])))->toBe('23514')
        ->and(ssFailure($sub(['commitment_ends_at' => now()->addYear()])))->toBe('23514');         // an end needs a term
});

it('keeps a subscription\'s item, price, website and customer consistent', function (): void {
    $c = ssCatalog();
    $sub = fn (array $with): Closure => ssSubscription($c, ['status' => 'cancelled', ...ssPeriod(), ...$with]);

    expect(ssFailure($sub([])))->toBeNull()
        ->and(ssFailure($sub(['kind' => 'service'])))->toBe('23514')                                // kind ≠ the item's kind
        ->and(ssFailure($sub(['item_id' => $c['once'], 'kind' => 'service', 'price_id' => $c['once_price']])))->toBe('23514') // a one-off item
        ->and(ssFailure($sub(['price_id' => $c['plan2_price']])))->toBe('23514')                    // a price of another item
        ->and(ssFailure($sub(['price_id' => $c['plan_cancelled_price']])))->toBe('23514')           // a cancelled price
        ->and(ssFailure($sub(['site_id' => $c['other_site']])))->toBe('23514')                      // another customer's website
        ->and(ssFailure($sub(['tenant_id' => $c['other_tenant'], 'site_id' => $c['other_site']])))->toBeNull()
        ->and(ssFailure($sub([...ssOf($c, 'ai_pack'), 'site_id' => $c['site']])))->toBe('23514')   // an account's pack names no website
        ->and(ssFailure($sub(ssOf($c, 'ai_pack'))))->toBeNull()
        ->and(ssFailure($sub([...ssOf($c, 'service'), 'site_id' => null])))->toBe('23514')         // a website item names its website
        ->and(ssFailure($sub(['item_id' => $c['account_service'], 'kind' => 'service', 'price_id' => $c['account_service_price'], 'site_id' => null])))->toBeNull()
        ->and(ssFailure($sub(['site_id' => null])))->toBe('23514')
        ->and(ssFailure($sub(['next_item_id' => $c['plan2']])))->toBeNull()
        ->and(ssFailure($sub(['next_item_id' => $c['feature']])))->toBe('23514')                   // next period: same kind
        ->and(ssFailure($sub([...ssOf($c, 'service'), 'next_item_id' => $c['account_service']])))->toBe('23514') // and same scope
        ->and(ssFailure($sub([...ssOf($c, 'service'), 'next_item_id' => $c['once']])))->toBe('23514') // and monthly
        ->and(ssFailure($sub(['item_id' => 999_999])))->toBe('23514');                             // no such item
});

it('upgrades a plan in place, and checks the new item and price', function (): void {
    $c = ssCatalog();
    $id = ssSubscription($c, ['status' => 'active', ...ssPeriod()])();

    expect(ssFailure(ssUpdate($id, ['item_id' => $c['plan2']])))->toBe('23514')                   // the old plan's price
        ->and(ssFailure(ssUpdate($id, ['price_id' => $c['plan_cancelled_price']])))->toBe('23514')
        ->and(ssFailure(ssUpdate($id, ['item_id' => $c['service'], 'price_id' => $c['service_price']])))->toBe('23514')
        ->and(ssFailure(ssUpdate($id, ['next_item_id' => $c['service']])))->toBe('23514')
        ->and(ssFailure(ssUpdate($id, ['next_item_id' => $c['plan2'], 'next_cycle' => 'yearly', 'cancel_at_period_end' => true])))->toBeNull()
        ->and(ssFailure(ssUpdate($id, ['item_id' => $c['plan2'], 'price_id' => $c['plan2_price'], 'next_item_id' => null, ...ssPeriod()])))->toBeNull()
        ->and((int) DB::table('subscriptions')->where('id', $id)->value('item_id'))->toBe($c['plan2']);
});

it('never changes what a subscription is, nor clears its period', function (): void {
    $c = ssCatalog();
    $id = ssSubscription($c, ssPeriod())();
    $admin = fn (array $values): Closure => fn () => DB::connection('pgsql_admin')->table('subscriptions')->where('id', $id)->update($values);
    $fixed = [
        'id' => $id + 1000, 'ulid' => (string) Str::ulid(), 'tenant_id' => $c['other_tenant'], 'site_id' => $c['site_b'],
        'kind' => 'service', 'created_at' => now()->subYear(),
    ];

    foreach ($fixed as $column => $value) {
        expect(ssFailure(ssUpdate($id, [$column => $value])))->toBe('42501', "app_user changes {$column}")   // not granted
            ->and(ssFailure($admin([$column => $value])))->toBe('23514', "any writer changes {$column}");       // and the guard
    }

    expect(ssFailure(ssUpdate($id, ['current_period_start' => null, 'current_period_end' => null])))->toBe('23514') // a pending period stays
        ->and(ssFailure(ssUpdate($id, ['updated_at' => now(), 'cancel_at_period_end' => true])))->toBeNull()
        ->and(ssFailure(ssUpdate($id, ['status' => 'active'])))->toBeNull()
        ->and(ssFailure(ssUpdate($id, ['status' => 'cancelled', 'current_period_start' => null, 'current_period_end' => null])))->toBe('23514')
        ->and(ssFailure(ssUpdate($id, ['status' => 'cancelled'])))->toBeNull()
        ->and((int) DB::table('subscriptions')->where('id', $id)->whereNotNull('current_period_start')->count())->toBe(1);
});

it('moves status only forward, and an ended subscription is final', function (): void {
    $c = ssCatalog();
    $id = ssSubscription($c)();
    $other = ssSubscription($c, ['site_id' => $c['site_b']])();

    expect(ssFailure(ssUpdate($id, ['status' => 'past_due', ...ssPeriod()])))->toBe('23514')        // pending → past due
        ->and(ssFailure(ssUpdate($id, ['status' => 'active', ...ssPeriod()])))->toBeNull()
        ->and(ssFailure(ssUpdate($id, ['status' => 'pending'])))->toBe('23514')                      // never back to pending
        ->and(ssFailure(ssUpdate($id, ['status' => 'past_due'])))->toBeNull()
        ->and(ssFailure(ssUpdate($id, ['status' => 'active'])))->toBeNull()
        ->and(ssFailure(ssUpdate($id, ['status' => 'active', 'current_period_end' => now()->addMonths(2)])))->toBeNull()
        ->and(ssFailure(ssUpdate($id, ['status' => 'past_due'])))->toBeNull()
        ->and(ssFailure(ssUpdate($id, ['status' => 'expired'])))->toBeNull()
        ->and(ssFailure(ssUpdate($id, ['status' => 'active'])))->toBe('23514')                       // expired is final
        ->and(ssFailure(ssUpdate($id, ['cancel_at_period_end' => true])))->toBe('23514')
        ->and(ssFailure(ssUpdate($id, ['updated_at' => now()->addMinute()])))->toBeNull()            // only the stamp moves
        ->and(ssFailure(ssUpdate($other, ['status' => 'cancelled'])))->toBeNull()                    // pending → cancelled, never started: no period
        ->and(ssFailure(ssUpdate($other, ['status' => 'expired'])))->toBe('23514')
        ->and(ssFailure(ssUpdate($other, ['next_item_id' => $c['plan2']])))->toBe('23514');
});

it('keeps a subscription\'s items to website features under a running plan', function (): void {
    $c = ssCatalog();
    $plan = ssSubscription($c, ['status' => 'active', ...ssPeriod()])();
    $service = ssSubscription($c, ssOf($c, 'service'))();
    $ended = ssSubscription($c, ['site_id' => $c['site_b'], 'status' => 'cancelled', ...ssPeriod()])();
    $item = fn (int $sub, int $feature, int $qty = 1): Closure => fn () => DB::table('subscription_items')->insertGetId([
        'subscription_id' => $sub, 'feature_item_id' => $feature, 'qty' => $qty,
    ]);

    expect(ssFailure($item($plan, $c['feature'], 20)))->toBeNull()
        ->and(ssFailure($item($plan, $c['feature'])))->toBe('23505')                                 // one row per feature
        ->and(ssFailure($item($plan, $c['feature2'], 0)))->toBe('23514')
        ->and(ssFailure($item($plan, $c['feature2'], 21)))->toBe('23514')
        ->and(ssFailure($item($plan, $c['service'])))->toBe('23514')                                 // not a feature
        ->and(ssFailure($item($plan, $c['account_feature'])))->toBe('23514')                         // not a website's
        ->and(ssFailure($item($plan, $c['once_feature'])))->toBe('23514')                            // not a monthly one
        ->and(ssFailure($item($service, $c['feature2'])))->toBe('23514')                             // the parent is not a plan
        ->and(ssFailure($item($ended, $c['feature2'])))->toBe('23514')                               // the plan has ended
        ->and(ssFailure(fn () => DB::table('subscription_items')->where('subscription_id', $plan)->update(['qty' => 3, 'updated_at' => now()])))->toBeNull();

    // an item stays under its subscription and its feature, for every writer
    $other = ssSubscription($c, ['site_id' => $c['site_b'], 'item_id' => $c['plan2'], 'price_id' => $c['plan2_price'], 'status' => 'active', ...ssPeriod()])();
    $move = fn (array $values): Closure => fn () => DB::connection('pgsql_admin')->table('subscription_items')->where('subscription_id', $plan)->update($values);
    expect(ssFailure($move(['subscription_id' => $other])))->toBe('23514')
        ->and(ssFailure($move(['feature_item_id' => $c['feature2']])))->toBe('23514');

    ssUpdate($plan, ['status' => 'cancelled'])();
    expect(ssFailure($move(['subscription_id' => $other])))->toBe('23514')                          // nor leaves an ended plan
        ->and(DB::table('subscription_items')->where('subscription_id', $other)->count())->toBe(0)
        ->and(ssFailure(fn () => DB::table('subscription_items')->where('subscription_id', $plan)->update(['qty' => 4])))->toBe('23514')
        ->and(ssFailure(fn () => DB::table('subscription_items')->where('subscription_id', $plan)->delete()))->toBe('23514') // an ended plan keeps its items
        ->and(DB::table('subscription_items')->where('subscription_id', $plan)->count())->toBe(1);

    DB::connection('pgsql_admin')->table('subscriptions')->where('id', $plan)->delete();                  // they go with it
    expect(DB::table('subscription_items')->where('subscription_id', $plan)->count())->toBe(0);
});

it('keeps an item, a website and a customer while a subscription holds them, and removes items with their subscription', function (): void {
    $c = ssCatalog();
    $plan = ssSubscription($c, ['next_item_id' => $c['plan2']])();
    DB::table('subscription_items')->insert(['subscription_id' => $plan, 'feature_item_id' => $c['feature2'], 'qty' => 2]);
    $admin = DB::connection('pgsql_admin');

    $actions = collect($admin->select(<<<'SQL'
        select c.relname || '.' || a.attname || ' -> ' || p.relname as fk, con.confdeltype as action
        from pg_constraint con
        join pg_class c on c.oid = con.conrelid
        join pg_class p on p.oid = con.confrelid
        join pg_attribute a on a.attrelid = con.conrelid and a.attnum = con.conkey[1]
        where con.contype = 'f' and c.relname in ('billing_accounts', 'subscriptions', 'subscription_items')
        order by 1
        SQL))->pluck('action', 'fk')->all();

    expect($actions)->toBe([                                                                        // r = RESTRICT, c = CASCADE
        'billing_accounts.tenant_id -> tenants' => 'r',
        'subscription_items.feature_item_id -> billing_items' => 'r',
        'subscription_items.subscription_id -> subscriptions' => 'c',
        'subscriptions.item_id -> billing_items' => 'r',
        'subscriptions.next_item_id -> billing_items' => 'r',
        'subscriptions.price_id -> billing_item_prices' => 'r',
        'subscriptions.site_id -> sites' => 'r',
        'subscriptions.tenant_id -> tenants' => 'r',
    ])
        ->and(ssFailure(fn () => $admin->table('billing_items')->where('id', $c['feature2'])->delete()))->toBe('23503'); // no price holds it: the subscription item does

    $admin->table('subscriptions')->where('id', $plan)->delete();
    expect(DB::table('subscription_items')->count())->toBe(0);
});

it('is readable with no website context: no row-level security on these tables', function (): void {
    $c = ssCatalog();
    $plan = ssSubscription($c, ['status' => 'active', ...ssPeriod()])();
    ssSubscription($c, ssOf($c, 'ai_pack'))();
    DB::table('subscription_items')->insert(['subscription_id' => $plan, 'feature_item_id' => $c['feature'], 'qty' => 1]);

    expect(DB::scalar("select coalesce(current_setting('app.current_site_id', true), '')"))->toBe('')
        ->and(DB::scalar('select current_user'))->toBe('app_user')
        ->and(DB::table('subscriptions')->count())->toBe(2)
        ->and(DB::table('subscription_items')->count())->toBe(1)
        ->and(DB::table('pg_class')->whereIn('relname', ['billing_accounts', 'subscriptions', 'subscription_items'])->where('relrowsecurity', true)->count())->toBe(0);
});

it('lets the app add and change, never delete, subscriptions and accounts', function (): void {
    $c = ssCatalog();
    $plan = ssSubscription($c)();
    DB::table('subscription_items')->insert(['subscription_id' => $plan, 'feature_item_id' => $c['feature'], 'qty' => 1]);
    $account = (int) DB::table('billing_accounts')->insertGetId([
        'tenant_id' => $c['tenant'], 'gateway' => 'self', 'gateway_client_ref' => 'TENANT0000000000000000001',
        'buyer_kind' => 'person', 'buyer_name' => 'Nguyễn Văn A', 'invoice_email' => 'a@example.test',
    ]);
    $accounts = fn () => DB::table('billing_accounts')->where('id', $account);

    expect(ssFailure(fn () => DB::table('subscriptions')->where('id', $plan)->delete()))->toBe('42501')
        ->and(collect(DB::connection('pgsql_admin')->select(<<<'SQL'
            select column_name from information_schema.column_privileges
            where grantee = 'app_user' and table_name = 'subscriptions' and privilege_type = 'UPDATE' order by column_name
            SQL))->pluck('column_name')->all())->toBe([
            'cancel_at_period_end', 'commitment_ends_at', 'commitment_months', 'current_period_end', 'current_period_start', 'cycle',
            'item_id', 'next_cycle', 'next_item_id', 'price_id', 'quantity', 'status', 'updated_at',
        ])
        ->and(ssFailure(fn () => $accounts()->delete()))->toBe('42501')
        ->and(ssFailure(fn () => $accounts()->update(['tenant_id' => $c['other_tenant']])))->toBe('42501')
        ->and(ssFailure(fn () => $accounts()->update(['gateway' => 'whmcs'])))->toBe('42501')
        ->and(ssFailure(fn () => $accounts()->update(['gateway_client_ref' => 'X'])))->toBe('42501')
        ->and(ssFailure(fn () => $accounts()->update(['buyer_kind' => 'company', 'buyer_name' => 'Công ty B', 'tax_code' => '0101234567', 'address' => 'Hà Nội', 'invoice_email' => 'b@example.test', 'updated_at' => now()])))->toBeNull()
        ->and(ssFailure(fn () => DB::table('subscription_items')->update(['subscription_id' => $plan, 'feature_item_id' => $c['feature2']])))->toBe('42501')
        ->and(ssFailure(fn () => DB::table('subscription_items')->where('subscription_id', $plan)->delete()))->toBeNull()
        ->and(DB::table('subscriptions')->count())->toBe(1);
});

it('keeps one account per customer and gateway, and a company buyer complete', function (): void {
    $c = ssCatalog();
    $account = fn (array $with = []): Closure => fn () => DB::table('billing_accounts')->insert([
        'tenant_id' => $c['tenant'], 'gateway' => 'self', 'gateway_client_ref' => 'TENANT0000000000000000001',
        'buyer_kind' => 'person', 'buyer_name' => 'Nguyễn Văn A', 'invoice_email' => 'a@example.test', ...$with,
    ]);
    $company = ['buyer_kind' => 'company', 'buyer_name' => 'Công ty B', 'address' => 'Hà Nội'];

    expect(ssFailure($account()))->toBeNull()
        ->and(ssFailure($account(['gateway_client_ref' => 'OTHER'])))->toBe('23505')                         // one per customer and gateway
        ->and(ssFailure($account(['tenant_id' => $c['other_tenant']])))->toBe('23505')                      // one customer per gateway reference
        ->and(ssRolledBack($account(['gateway' => 'whmcs'])))->toBeNull()
        ->and(ssRolledBack($account(['tenant_id' => $c['other_tenant'], 'gateway_client_ref' => 'TENANT0000000000000000002'])))->toBeNull()
        ->and(ssRolledBack($account(['gateway' => 'stripe'])))->toBe('23514')
        ->and(ssRolledBack($account(['tenant_id' => $c['other_tenant'], 'gateway_client_ref' => 'T2', 'buyer_kind' => 'robot'])))->toBe('23514')
        ->and(ssRolledBack($account(['gateway' => 'whmcs', ...$company])))->toBe('23514')                  // a company has a tax code
        ->and(ssRolledBack($account(['gateway' => 'whmcs', ...$company, 'tax_code' => '0101234567', 'address' => null])))->toBe('23514') // and an address
        ->and(ssRolledBack($account(['gateway' => 'whmcs', ...$company, 'tax_code' => '0101234567'])))->toBeNull()
        ->and(ssRolledBack($account(['gateway' => 'whmcs', ...$company, 'tax_code' => '0101234567-001'])))->toBeNull() // a branch
        ->and(ssRolledBack($account(['gateway' => 'whmcs', ...$company, 'tax_code' => '012345678901'])))->toBeNull()   // twelve digits
        ->and(ssRolledBack($account(['gateway' => 'whmcs', 'tax_code' => '01012345'])))->toBe('23514')
        ->and(ssRolledBack($account(['gateway' => 'whmcs', 'tax_code' => '0101234567-01'])))->toBe('23514')
        ->and(ssRolledBack($account(['gateway' => 'whmcs', 'tax_code' => 'AB01234567'])))->toBe('23514')
        ->and(ssRolledBack($account(['gateway' => 'whmcs', 'invoice_email' => str_repeat('a', 243).'@example.test'])))->toBe('23514')
        ->and(DB::table('billing_accounts')->count())->toBe(1);
});

it('bills a website feature only as an item of the plan, never as a subscription of its own', function (): void {
    $c = ssCatalog();
    $ended = ['status' => 'cancelled', ...ssPeriod()];

    expect(ssFailure(ssSubscription($c, [...$ended, ...ssOf($c, 'feature')])))->toBe('23514')     // a feature is the plan's item
        ->and(ssFailure(ssSubscription($c, [...$ended, ...ssOf($c, 'service')])))->toBeNull()
        ->and(ssFailure(ssSubscription($c, [...$ended, 'item_id' => $c['account_service'], 'kind' => 'service', 'price_id' => $c['account_service_price'], 'site_id' => null])))->toBeNull()
        ->and(ssFailure(ssSubscription($c, [...$ended, ...ssOf($c, 'ai_pack')])))->toBeNull()
        ->and(ssFailure(fn () => DB::connection('pgsql_admin')->table('subscriptions')->insert([    // the table holds it for every writer
            'ulid' => (string) Str::ulid(), 'tenant_id' => $c['tenant'], 'site_id' => null, 'item_id' => $c['pack'], 'kind' => 'plan',
            'quantity' => 1, 'cycle' => 'monthly', 'price_id' => $c['pack_price'], 'status' => 'cancelled',
        ])))->toBe('23514')
        ->and(DB::connection('pgsql_admin')->scalar("select pg_get_constraintdef(oid) from pg_constraint where conname = 'subscriptions_kind_check'"))
        ->toBe("CHECK (((kind)::text = ANY ((ARRAY['plan'::character varying, 'ai_pack'::character varying, 'service'::character varying])::text[])))")
        ->and(DB::connection('pgsql_admin')->scalar("select pg_get_constraintdef(oid) from pg_constraint where conname = 'subscriptions_scope_check'"))
        ->toBe("CHECK ((((kind)::text = 'service'::text) OR (((kind)::text = 'plan'::text) = (site_id IS NOT NULL))))");
});

it('never cancels a price a running subscription holds, and starts a subscription only on a price in force', function (): void {
    $c = ssCatalog();
    $soon = (int) DB::table('billing_item_prices')->insertGetId(['item_id' => $c['plan2'], 'effective_from' => now()->addDays(3), 'price_vnd' => 120_000]);
    $id = ssSubscription($c, ['site_id' => $c['site_b'], 'item_id' => $c['plan2'], 'price_id' => $soon])();
    $cancel = fn (): Closure => fn () => DB::table('billing_item_prices')->where('id', $soon)->update(['cancelled_at' => now()]);

    expect(DB::scalar('select current_user'))->toBe('app_user')
        ->and(ssFailure($cancel()))->toBe('23514')                                                    // held by a pending subscription
        ->and(DB::table('billing_item_prices')->where('id', $soon)->value('cancelled_at'))->toBeNull()
        ->and(ssFailure(ssUpdate($id, ['status' => 'active', ...ssPeriod()])))->toBe('23514')       // not in force for three days
        ->and(ssFailure(ssUpdate($id, ['price_id' => $c['plan2_price']])))->toBeNull()
        ->and(ssFailure(ssUpdate($id, ['status' => 'active', ...ssPeriod()])))->toBeNull()          // on the price in force
        ->and(ssFailure($cancel()))->toBeNull();                                                      // nobody holds it now

    $later = (int) DB::table('billing_item_prices')->insertGetId(['item_id' => $c['plan2'], 'effective_from' => now()->addDays(4), 'price_vnd' => 130_000]);
    DB::table('subscriptions')->where('id', $id)->update(['status' => 'cancelled']);
    $ended = ssSubscription($c, ['site_id' => $c['site_b'], 'item_id' => $c['plan2'], 'price_id' => $later])();
    expect(ssFailure(ssUpdate($ended, ['status' => 'cancelled'])))->toBeNull()                    // never started
        ->and(ssFailure(fn () => DB::table('billing_item_prices')->where('id', $later)->update(['cancelled_at' => now()])))->toBeNull(); // an ended one does not hold it
});

it('runs a subscription only on a price in force, born running or changing price while running', function (): void {
    $c = ssCatalog();
    $soon = (int) DB::table('billing_item_prices')->insertGetId(['item_id' => $c['plan2'], 'effective_from' => now()->addDays(3), 'price_vnd' => 120_000]);
    $id = ssSubscription($c, ['site_id' => $c['site_b'], 'item_id' => $c['plan2'], 'price_id' => $c['plan2_price'], 'status' => 'active', ...ssPeriod()])();
    $born = fn (string $status, int $price): Closure => ssSubscription($c, ['item_id' => $c['plan2'], 'price_id' => $price, 'status' => $status, ...ssPeriod()]);

    expect(ssFailure(ssUpdate($id, ['price_id' => $soon])))->toBe('23514')                        // active: the next price is read at period end
        ->and(ssFailure(ssUpdate($id, ['status' => 'past_due'])))->toBeNull()
        ->and(ssFailure(ssUpdate($id, ['price_id' => $soon])))->toBe('23514')                     // past due: the same
        ->and(DB::table('subscriptions')->where('id', $id)->value('price_id'))->toBe($c['plan2_price'])
        ->and(ssFailure($born('past_due', $soon)))->toBe('23514')                                  // born running on a scheduled price
        ->and(ssFailure($born('active', $soon)))->toBe('23514')
        ->and(ssFailure($born('expired', $soon)))->toBe('23514')
        ->and(ssFailure($born('past_due', $c['plan2_price'])))->toBeNull()                         // on the price in force
        ->and(ssFailure(ssSubscription($c, ['site_id' => $c['other_site'], 'tenant_id' => $c['other_tenant'], 'item_id' => $c['plan2'], 'price_id' => $soon])))
        ->toBeNull();                                                                               // a pending one may wait on it
});

it('bills by the year only on a price that has a yearly figure', function (): void {
    $c = ssCatalog();
    $id = ssSubscription($c, ['status' => 'active', ...ssPeriod()])();

    expect(ssFailure(ssSubscription($c, ['site_id' => $c['site_b'], 'cycle' => 'yearly'])))->toBe('23514')      // the plan's price has none
        ->and(ssFailure(ssUpdate($id, ['cycle' => 'yearly'])))->toBe('23514')
        ->and(ssFailure(ssUpdate($id, ['item_id' => $c['plan2'], 'price_id' => $c['plan2_price'], 'cycle' => 'yearly'])))->toBeNull()
        ->and(ssFailure(ssUpdate($id, ['item_id' => $c['plan'], 'price_id' => $c['plan_price']])))->toBe('23514');  // back to a price with none
});

it('locks the price and the subscription a write relies on', function (): void {
    $c = ssCatalog();
    $soon = (int) DB::table('billing_item_prices')->insertGetId(['item_id' => $c['plan2'], 'effective_from' => now()->addDays(3), 'price_vnd' => 120_000]);
    $plan = ssSubscription($c)();
    $admin = DB::connection('pgsql_admin');
    $blocked = function (Closure $first, Closure $second) use ($admin): ?string {
        DB::beginTransaction();
        try {
            $first();

            return ssFailure(function () use ($admin, $second): void {
                $admin->transaction(function () use ($admin, $second): void {
                    $admin->statement("SET LOCAL lock_timeout = '300ms'");
                    $second();
                });
            });
        } finally {
            DB::rollBack();
        }
    };

    // a subscription taking a price not yet committed: its cancellation waits for it, never slips past it
    expect($blocked(
        ssSubscription($c, ['site_id' => $c['site_b'], 'item_id' => $c['plan2'], 'price_id' => $soon]),
        fn () => $admin->table('billing_item_prices')->where('id', $soon)->update(['cancelled_at' => now()]),
    ))->toBe('55P03')
        // an item added to a plan not yet committed: ending the plan waits for it
        ->and($blocked(
            fn () => DB::table('subscription_items')->insert(['subscription_id' => $plan, 'feature_item_id' => $c['feature'], 'qty' => 1]),
            fn () => $admin->table('subscriptions')->where('id', $plan)->update(['status' => 'cancelled']),
        ))->toBe('55P03')
        ->and(ssFailure(fn () => $admin->table('billing_item_prices')->where('id', $soon)->update(['cancelled_at' => now()])))->toBeNull();
});

it('locks an item before its price, the order a price cancellation takes them', function (): void {
    $c = ssCatalog();
    $admin = DB::connection('pgsql_admin');

    // a price cancellation holds the item (CancelScheduledPrice locks it FOR UPDATE) and is about to
    // change the price: a subscription write must wait on the item, never hold the price meanwhile
    DB::beginTransaction();
    try {
        DB::table('billing_items')->where('id', $c['plan2'])->lockForUpdate()->first();
        DB::table('billing_item_prices')->where('id', $c['plan2_price'])->lockForUpdate()->first();
        $waitedOn = null;
        try {
            $admin->transaction(function () use ($admin, $c): void {
                $admin->statement("SET LOCAL lock_timeout = '300ms'");
                $admin->table('subscriptions')->insert([
                    'ulid' => (string) Str::ulid(), 'tenant_id' => $c['tenant'], 'site_id' => $c['site_b'], 'item_id' => $c['plan2'],
                    'kind' => 'plan', 'quantity' => 1, 'cycle' => 'monthly', 'price_id' => $c['plan2_price'], 'status' => 'pending',
                ]);
            });
        } catch (QueryException $e) {
            $waitedOn = $e->getMessage();
        }
    } finally {
        DB::rollBack();
    }

    expect($waitedOn)->toContain('lock timeout')
        ->and($waitedOn)->toContain('in relation "billing_items"')
        ->and($waitedOn)->not->toContain('in relation "billing_item_prices"');
});

it('serves the renewal scan by period end', function (): void {
    expect(DB::connection('pgsql_admin')->scalar("select indexdef from pg_indexes where indexname = 'subscriptions_renewal_index'"))
        ->toBe("CREATE INDEX subscriptions_renewal_index ON public.subscriptions USING btree (current_period_end, id) WHERE ((status)::text = ANY ((ARRAY['active'::character varying, 'past_due'::character varying])::text[]))");
});

it('pins the guards to the system catalog', function (): void {
    $config = DB::connection('pgsql_admin')->table('pg_proc')
        ->whereIn('proname', ['billing_held_price_guard', 'billing_subscription_guard', 'billing_subscription_item_guard'])
        ->orderBy('proname')->pluck('proconfig', 'proname')->all();

    expect($config)->toBe([
        'billing_held_price_guard' => '{"search_path=pg_catalog, pg_temp"}',
        'billing_subscription_guard' => '{"search_path=pg_catalog, pg_temp"}',
        'billing_subscription_item_guard' => '{"search_path=pg_catalog, pg_temp"}',
    ]);
});

it('rolls back and builds again', function (): void {
    $migration = require database_path('migrations/2121_01_01_000000_create_billing_accounts_and_subscriptions.php');
    // the checkouts (and their invoices and attention items) hold subscriptions, and 2124 replaces the subscription guard and
    // adds CHECKs to billing_accounts: they go first and come back last
    $checkouts = require database_path('migrations/2122_01_01_000000_create_billing_checkouts.php');
    $invoices = require database_path('migrations/2123_01_01_000000_create_einvoices.php');
    $hardening = require database_path('migrations/2124_01_01_000000_harden_billing_guards.php');
    $attention = require database_path('migrations/2125_01_01_000000_create_billing_attention_items.php');
    $run = function (string $method) use ($migration, $checkouts, $invoices, $hardening, $attention): void {
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection('pgsql_admin');
        try {
            DB::transaction(function () use ($method, $migration, $checkouts, $invoices, $hardening, $attention): void {
                if ($method === 'down') {
                    $attention->down();
                    $hardening->down();
                    $invoices->down();
                    $checkouts->down();
                    $migration->down();
                } else {
                    $migration->up();
                    $checkouts->up();
                    $invoices->up();
                    $hardening->up();
                    $attention->up();
                }
            });
        } finally {
            DB::setDefaultConnection($default);
        }
    };
    $admin = DB::connection('pgsql_admin');
    $objects = fn (): array => [
        (int) $admin->scalar("select count(*) from pg_tables where schemaname = 'public' and tablename in ('billing_accounts', 'subscriptions', 'subscription_items')"),
        (int) $admin->scalar("select count(*) from pg_proc where proname in ('billing_held_price_guard', 'billing_subscription_guard', 'billing_subscription_item_guard')"),
        (int) $admin->scalar("select count(*) from pg_trigger where tgname = 'billing_item_prices_held_guard'"),
    ];

    // down() waits at most 5 s for its locks (it drops a trigger on billing_item_prices): read inside its
    // transaction, which is then rolled back
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');
    $admin->beginTransaction();
    try {
        $attention->down();
        $hardening->down();
        $invoices->down();
        $checkouts->down();
        $migration->down();
        $timeout = $admin->scalar("select current_setting('lock_timeout')");
    } finally {
        $admin->rollBack();
        DB::setDefaultConnection($default);
    }
    expect($timeout)->toBe('5s');

    try {
        $run('down');
        expect($objects())->toBe([0, 0, 0]);
    } finally {
        $run('up');
    }

    $c = ssCatalog();
    expect($objects())->toBe([3, 3, 1])
        ->and(ssFailure(ssSubscription($c, ['price_id' => $c['plan2_price']])))->toBe('23514')       // the guard is back
        ->and(ssFailure(fn () => DB::table('subscriptions')->delete()))->toBe('42501');               // and the grants
});
