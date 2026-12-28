<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * The migration that removes the first price list: the five plans and every record that names them go, every
 * other plan and record stays, and a plan somebody holds or that carries a price stops it with nothing changed.
 */

const RFP_KEYS = ['mien-phi', 'khoi-dau', 'co-ban', 'chuyen-nghiep', 'doanh-nghiep'];

function rfpAdmin(): Connection
{
    return DB::connection('pgsql_admin');
}

function rfpMigrate(string $method = 'up'): void
{
    $migration = require database_path('migrations/2145_01_01_000000_remove_the_first_price_list.php');
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');
    try {
        $migration->{$method}();
    } finally {
        DB::setDefaultConnection($default);
    }
}

/** @return array{plan: int, item: int} */
function rfpPlan(string $key): array
{
    $stamps = ['created_at' => now(), 'updated_at' => now()];
    $plan = (int) rfpAdmin()->table('plans')->insertGetId(['key' => $key, 'name' => "Gói {$key}", 'is_active' => false, 'sort_order' => 1] + $stamps);
    rfpAdmin()->table('plan_features')->insert(['plan_id' => $plan, 'feature_key' => 'users.max', 'value' => '2']);
    $item = (int) rfpAdmin()->table('billing_items')->insertGetId(['kind' => 'plan', 'code' => "plan.{$key}", 'plan_id' => $plan, 'recurrence' => 'monthly', 'scope' => 'site'] + $stamps);
    rfpAdmin()->table('billing_item_translations')->insert(['item_id' => $item, 'locale' => 'vi', 'name' => "Gói {$key}", 'status' => 'source']);
    rfpAdmin()->table('billing_item_counters')->insertOrIgnore(['item_id' => $item, 'active_count' => 0]);

    return ['plan' => $plan, 'item' => $item];
}

/** @param array<string, mixed> $meta */
function rfpAudit(string $action, array $meta): int
{
    return (int) rfpAdmin()->table('audit_logs')->insertGetId(['ulid' => (string) Str::ulid(), 'action' => $action, 'meta' => json_encode($meta), 'created_at' => now()]);
}

/** @return array<string, mixed>|null the row's details, or null once the row is gone */
function rfpMeta(int $id): ?array
{
    $meta = rfpAdmin()->table('audit_logs')->where('id', $id)->value('meta');

    return is_string($meta) ? json_decode($meta, true) : null;
}

beforeEach(function (): void {
    seedTenancy();
    deleteAllPlans();
    rfpAdmin()->statement('truncate tenant_history, audit_logs restart identity cascade');
    $this->old = collect(RFP_KEYS)->mapWithKeys(fn (string $key): array => [$key => rfpPlan($key)])->all();
    $this->kept = rfpPlan('ind-kept');
    $this->tenant = (int) rfpAdmin()->table('tenants')->insertGetId(['ulid' => (string) Str::ulid(), 'name' => 'Khách thử', 'settings' => '{}', 'plan_id' => $this->kept['plan']]);
});

afterEach(function (): void {
    rfpAdmin()->statement('truncate tenant_history, audit_logs restart identity cascade');
    deleteAllPlans();
    rfpAdmin()->table('platform_settings')->where(['group_name' => 'billing', 'key' => 'catalog_version'])->delete();
});

it('removes the five plans with their features, items, texts and counters, and leaves the other plan', function (): void {
    rfpMigrate();
    rfpMigrate();   // nothing left to do

    $plans = array_column($this->old, 'plan');
    $items = array_column($this->old, 'item');
    expect(rfpAdmin()->table('plans')->whereIn('id', $plans)->count())->toBe(0)
        ->and(rfpAdmin()->table('plan_features')->whereIn('plan_id', $plans)->count())->toBe(0)
        ->and(rfpAdmin()->table('billing_items')->whereIn('id', $items)->count())->toBe(0)
        ->and(rfpAdmin()->table('billing_item_translations')->whereIn('item_id', $items)->count())->toBe(0)
        ->and(rfpAdmin()->table('billing_item_counters')->whereIn('item_id', $items)->count())->toBe(0)
        ->and(rfpAdmin()->table('plans')->where('id', $this->kept['plan'])->value('key'))->toBe('ind-kept')
        ->and(rfpAdmin()->table('plan_features')->where('plan_id', $this->kept['plan'])->count())->toBe(1)
        ->and(rfpAdmin()->table('billing_items')->where('id', $this->kept['item'])->count())->toBe(1)
        ->and(rfpAdmin()->table('tenants')->where('id', $this->tenant)->value('plan_id'))->toBe($this->kept['plan']);
});

it('leaves a customer\'s history as if the old plans had never been there', function (): void {
    $kept = $this->kept['plan'];
    $row = fn (string $kind, ?int $from, ?int $to, ?string $reason): int => (int) rfpAdmin()->table('tenant_history')->insertGetId([
        'tenant_id' => $this->tenant, 'kind' => $kind, 'from_plan_id' => $from, 'to_plan_id' => $to, 'reason' => $reason,
    ]);
    $created = $row('customer_created', null, $this->old['doanh-nghiep']['plan'], null);
    $row('plan_changed', null, $this->old['chuyen-nghiep']['plan'], 'cũ');
    $row('plan_changed', $this->old['co-ban']['plan'], $this->old['chuyen-nghiep']['plan'], 'cũ');
    $row('plan_changed', $this->old['mien-phi']['plan'], null, 'bỏ gói');
    $toKept = $row('plan_changed', $this->old['chuyen-nghiep']['plan'], $kept, 'ngừng gói cũ');
    $other = $row('plan_changed', $kept, $kept, 'gia hạn');

    rfpMigrate();

    $left = rfpAdmin()->table('tenant_history')->where('tenant_id', $this->tenant)->orderBy('id')
        ->get(['id', 'kind', 'from_plan_id', 'to_plan_id', 'reason'])->map(fn (object $r): array => array_values((array) $r))->all();
    expect($left)->toBe([
        [$created, 'customer_created', null, null, null],
        [$toKept, 'plan_changed', null, $kept, null],
        [$other, 'plan_changed', $kept, $kept, 'gia hạn'],
    ]);
});

it('removes the audit rows about the old plans and keeps every other one', function (): void {
    $gone = [
        rfpAudit('provisioning.plan.created', ['plan' => 'co-ban', 'name' => 'Cơ bản']),
        rfpAudit('provisioning.plan.updated', ['plan' => 'mien-phi', 'sold' => false]),
        rfpAudit('provisioning.plan.features_changed', ['plan' => 'khoi-dau', 'feature' => 'users.max']),
        rfpAudit('provisioning.customer.plan_changed', ['to' => 'chuyen-nghiep', 'customer' => 'A', 'reason' => 'cũ']),
        rfpAudit('tenancy.plan.updated', ['plan' => 'doanh-nghiep', 'sold' => false]),
        rfpAudit('tenancy.plan.duplicated', ['plan' => 'co-ban', 'from' => 'ind-kept']),
        rfpAudit('tenancy.customer.plan_changed', ['from' => 'ind-kept', 'to' => 'co-ban']),
        rfpAudit('tenancy.customer.plan_changed', ['from' => 'co-ban', 'reason' => 'bỏ gói']),
        rfpAudit('billing.item.updated', ['item' => 'plan.co-ban', 'set' => ['sort_order' => 2]]),
        rfpAudit('billing.plan.composition_saved', ['plan' => 'plan.mien-phi']),
    ];
    $copy = rfpAudit('tenancy.plan.duplicated', ['plan' => 'ind-kept', 'from' => 'co-ban']);
    $moved = rfpAudit('provisioning.customer.plan_changed', ['from' => 'chuyen-nghiep', 'to' => 'ind-kept', 'customer' => 'A', 'reason' => 'ngừng gói cũ']);
    $same = [
        rfpAudit('provisioning.plan.updated', ['plan' => 'ind-kept', 'sold' => true]),
        rfpAudit('provisioning.customer.plan_changed', ['from' => 'ind-kept', 'to' => 'free', 'reason' => 'khác']),
        rfpAudit('tenancy.plan.updated', ['plan' => 'goi-co-ban', 'sold' => true]),
        rfpAudit('billing.item.updated', ['item' => 'plan.ind-kept', 'set' => ['sort_order' => 2]]),
        rfpAudit('cms.entry.updated', ['plan' => 'co-ban', 'slug' => 'co-ban']),
    ];
    $before = array_map(rfpMeta(...), $same);

    rfpMigrate();

    expect(array_map(rfpMeta(...), $gone))->each->toBeNull()
        ->and(rfpMeta($copy))->toBe(['plan' => 'ind-kept'])
        ->and(rfpMeta($moved))->toEqual(['to' => 'ind-kept', 'customer' => 'A'])
        ->and(array_map(rfpMeta(...), $same))->toBe($before);
});

it('changes nothing while a customer or a website, trashed or not, still holds one of them', function (string $table, bool $trashed): void {
    $id = rfpAdmin()->table($table)->orderBy('id')->value('id');
    rfpAdmin()->table($table)->where('id', $id)->update(['plan_id' => $this->old['co-ban']['plan']] + ($trashed ? ['deleted_at' => now()] : []));
    $audit = rfpAudit('provisioning.plan.created', ['plan' => 'co-ban']);

    expect(fn () => rfpMigrate())->toThrow(RuntimeException::class, "rows of {$table} still hold a plan")
        ->and(rfpAdmin()->table('plans')->whereIn('key', RFP_KEYS)->count())->toBe(5)
        ->and(rfpMeta($audit))->toBe(['plan' => 'co-ban']);
})->with([['tenants', false], ['tenants', true], ['sites', false], ['sites', true]]);

it('changes nothing when one of them carries a price', function (): void {
    rfpAdmin()->table('billing_item_prices')->insert(['item_id' => $this->old['co-ban']['item'], 'effective_from' => now()->subDay(), 'price_vnd' => 100_000]);
    $audit = rfpAudit('provisioning.plan.created', ['plan' => 'mien-phi']);

    expect(fn () => rfpMigrate())->toThrow(QueryException::class, 'billing_item_prices')
        ->and(rfpAdmin()->table('plans')->whereIn('key', RFP_KEYS)->count())->toBe(5)
        ->and(rfpMeta($audit))->toBe(['plan' => 'mien-phi']);
});

it('raises the catalog version once, touches nothing in a database without these plans, and has no way back', function (): void {
    $where = ['group_name' => 'billing', 'key' => 'catalog_version'];
    $version = fn (): int => (int) json_decode((string) rfpAdmin()->table('platform_settings')->where($where)->value('value'), true)['version'];
    rfpAdmin()->table('platform_settings')->updateOrInsert($where, ['value' => '{"version": 7}', 'created_at' => now(), 'updated_at' => now()]);

    rfpMigrate();
    expect($version())->toBe(8);

    $audit = rfpAudit('provisioning.plan.created', ['plan' => 'co-ban']);
    rfpMigrate();
    rfpMigrate('down');
    expect($version())->toBe(8)
        ->and(rfpMeta($audit))->toBe(['plan' => 'co-ban'])
        ->and(rfpAdmin()->table('plans')->whereIn('key', RFP_KEYS)->count())->toBe(0);
});
