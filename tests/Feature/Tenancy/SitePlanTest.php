<?php

use App\Modules\Admin\Support\Ai\AiWordQuota;
use App\Modules\Provisioning\Actions\ProvisionSite;
use App\Modules\Provisioning\Data\ProvisionSiteData;
use App\Modules\Tenancy\Actions\ChangeCustomerPlan;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Models\Plan;
use App\Modules\Tenancy\Models\PlanFeature;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Models\TenantHistory;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

/*
 * A website carries a copy of its customer's plan, sites.plan_id (the expand step: nothing reads it
 * yet). The customer's plan (tenants.plan_id) stays the source: ChangeCustomerPlan writes both in one
 * transaction, ProvisionSite gives a new website its customer's plan, and tenancy:backfill-site-plans
 * fills the websites made before the column. Deleting a plan a website is on is refused (RESTRICT).
 * What a website may do (Entitlement, the AI word quota) is read from the customer's plan as before.
 */

const SP_ADD = 'migrations/2115_01_01_000000_add_plan_id_to_sites.php';

const SP_INDEX = 'migrations/2115_01_01_000100_index_and_validate_sites_plan_id.php';

beforeEach(function (): void {
    seedTenancy(); // customer T1 (id 1) with websites A (1) and B (2)
    DB::connection('pgsql_admin')->statement('truncate tenant_history, tenant_users, users restart identity cascade');
    deleteAllPlans();
    truncateRbac();
    Cache::flush();
});

function spPlan(string $name, array $grants = []): Plan
{
    $plan = Plan::query()->create(['key' => 'sp-'.strtolower((string) Str::ulid()), 'name' => $name, 'is_active' => true, 'sort_order' => 1]);
    foreach ($grants as $key => $value) {
        PlanFeature::query()->create(['plan_id' => $plan->id, 'feature_key' => $key, 'value' => $value]);
    }

    return $plan;
}

/** A second customer with one website, written on the privileged connection; returns [tenant id, site id]. */
function spOtherCustomer(?int $planId = null): array
{
    $admin = DB::connection('pgsql_admin');
    $tenant = (int) $admin->table('tenants')->insertGetId([
        'ulid' => (string) Str::ulid(), 'name' => 'T2', 'settings' => '{}', 'plan_id' => $planId, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $site = (int) $admin->table('sites')->insertGetId([
        'ulid' => (string) Str::ulid(), 'tenant_id' => $tenant, 'name' => 'C', 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
    ]);

    return [$tenant, $site];
}

/** @return array<int, int|null> site id => its plan, every website (trashed ones too) */
function spSitePlans(): array
{
    return DB::connection('pgsql_admin')->table('sites')->orderBy('id')->pluck('plan_id', 'id')
        ->map(fn (mixed $plan): ?int => $plan === null ? null : (int) $plan)->all();
}

/** Websites whose plan is not their customer's. */
function spDrift(): int
{
    return (int) DB::connection('pgsql_admin')->scalar(
        'select count(*) from sites s join tenants t on t.id = s.tenant_id where s.plan_id is distinct from t.plan_id',
    );
}

/** Runs $work with the privileged connection as the default (CONCURRENTLY and ALTER need it, outside a transaction). */
function spAsAdmin(Closure $work): void
{
    $original = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');
    try {
        $work();
    } finally {
        DB::setDefaultConnection($original);
    }
}

/** @return array{column: array<string, mixed>|null, key: array<string, mixed>|null, index: array<string, mixed>|null} */
function spSchema(): array
{
    $admin = DB::connection('pgsql_admin');
    $column = $admin->selectOne("select data_type, is_nullable, column_default from information_schema.columns where table_schema = current_schema() and table_name = 'sites' and column_name = 'plan_id'");
    $key = $admin->selectOne(
        "select confrelid::regclass::text as refers_to, confdeltype, convalidated, pg_get_constraintdef(oid) as def
         from pg_constraint where conrelid = 'sites'::regclass and conname = 'sites_plan_id_foreign'",
    );
    $index = $admin->selectOne("select pg_get_indexdef(i.indexrelid) as def, i.indisvalid from pg_index i where i.indexrelid = to_regclass('sites_plan_id_index')");

    return [
        'column' => $column === null ? null : (array) $column,
        'key' => $key === null ? null : (array) $key,
        'index' => $index === null ? null : (array) $index,
    ];
}

const SP_SCHEMA = [
    'column' => ['data_type' => 'bigint', 'is_nullable' => 'YES', 'column_default' => null],
    'key' => ['refers_to' => 'plans', 'confdeltype' => 'r', 'convalidated' => true, 'def' => 'FOREIGN KEY (plan_id) REFERENCES plans(id) ON DELETE RESTRICT'],
    'index' => ['def' => 'CREATE INDEX sites_plan_id_index ON public.sites USING btree (plan_id) WHERE (plan_id IS NOT NULL)', 'indisvalid' => true],
];

it('adds a nullable plan to every website, a validated RESTRICT key to plans and a partial index for the delete lookup', function (): void {
    expect(spSchema())->toBe(SP_SCHEMA);

    // the lookup a plan delete runs (ri_restrict) can take the index
    $plan = DB::connection('pgsql_admin')->transaction(function (): string {
        DB::connection('pgsql_admin')->statement('SET LOCAL enable_seqscan = off');

        return implode("\n", array_map(fn (object $row): string => (string) $row->{'QUERY PLAN'},
            DB::connection('pgsql_admin')->select('EXPLAIN SELECT 1 FROM ONLY sites x WHERE plan_id = 1 FOR KEY SHARE OF x')));
    });
    expect($plan)->toContain('sites_plan_id_index')->not->toContain('Seq Scan');
});

it('goes down and up again cleanly, each twice, and waits for a lock only briefly, retrying before it stops', function (): void {
    /** @var Migration $add */
    $add = require database_path(SP_ADD);
    /** @var Migration $index */
    $index = require database_path(SP_INDEX);
    $admin = DB::connection('pgsql_admin');
    $sessionWait = $admin->scalar('SHOW lock_timeout');
    $holderConfig = config('database.connections.pgsql_admin');

    try {
        spAsAdmin(function () use ($add, $index): void {
            $index->down();
            $index->down();
            $add->down();
            $add->down();
        });
        expect(spSchema())->toBe(['column' => null, 'key' => null, 'index' => null]);

        // another session reads sites in an open transaction for longer than every try waits: the run stops, nothing changed
        $add->lockWait = '200ms';
        $add->attempts = 2;
        $add->pause = 50_000;
        $app = DB::connection();
        $app->beginTransaction();
        try {
            $app->statement('LOCK TABLE sites IN ACCESS SHARE MODE');
            spAsAdmin(fn () => expect(fn () => $add->up())->toThrow(RuntimeException::class, 'lock timeout (55P03) while adding sites.plan_id, 2 time(s) in a row'));
        } finally {
            $app->rollBack();
        }
        expect(spSchema()['column'])->toBeNull();

        // a lock released while the migration retries: a later try gets through
        config(['database.connections.sp_holder' => $holderConfig]);
        $holder = DB::connection('sp_holder');
        $holder->statement("SET idle_in_transaction_session_timeout = '700ms'");
        $holder->beginTransaction();
        $holder->statement('LOCK TABLE sites IN ACCESS SHARE MODE');
        $add->attempts = 10;
        $add->pause = 200_000;
        spAsAdmin(function () use ($add, $index): void {
            $add->up();
            $add->up();
            $index->up();
            $index->up();
        });
        expect(spSchema())->toBe(SP_SCHEMA);
    } finally {
        DB::purge('sp_holder');
        $add->lockWait = '3s';
        spAsAdmin(function () use ($add, $index): void {
            $add->up();
            $index->up();
        });
    }

    // the lock wait was the steps' own: the session's is as it was
    expect($admin->scalar('SHOW lock_timeout'))->toBe($sessionWait);
})->skip(getenv('CI') !== 'true', 'drops and re-adds a column of sites: runs on CI\'s own database only');

it('puts every website of the customer, trashed ones too, on the plan in the same transaction, and no other customer\'s', function (): void {
    $plan = spPlan('Pro');
    DB::connection('pgsql_admin')->table('sites')->where('id', 2)->update(['deleted_at' => now()]);
    [, $other] = spOtherCustomer();
    $touched = DB::connection('pgsql_admin')->table('sites')->orderBy('id')->pluck('updated_at', 'id')->all();

    app(ChangeCustomerPlan::class)->handle(Tenant::query()->findOrFail(1), $plan, 'Ký hợp đồng');
    expect(spSitePlans())->toBe([1 => $plan->id, 2 => $plan->id, $other => null])
        ->and(spDrift())->toBe(0)
        // the websites' own last change is not moved by their customer's plan
        ->and(DB::connection('pgsql_admin')->table('sites')->orderBy('id')->pluck('updated_at', 'id')->all())->toBe($touched);

    app(ChangeCustomerPlan::class)->handle(Tenant::query()->findOrFail(1), null, 'Hết hợp đồng');
    expect(spSitePlans())->toBe([1 => null, 2 => null, $other => null])
        ->and(spDrift())->toBe(0);
});

it('rolls the websites\' plan back with the customer\'s when the change fails', function (): void {
    $before = spPlan('Cũ');
    $after = spPlan('Mới');
    app(ChangeCustomerPlan::class)->handle(Tenant::query()->findOrFail(1), $before, 'Ký hợp đồng');

    // a failure after the websites were written, inside the change's transaction (the history row comes next)
    Event::listen('eloquent.created: '.TenantHistory::class, fn () => throw new RuntimeException('boom'));
    expect(fn () => app(ChangeCustomerPlan::class)->handle(Tenant::query()->findOrFail(1), $after, 'Nâng cấp'))
        ->toThrow(RuntimeException::class, 'boom');

    expect(DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->value('plan_id'))->toBe($before->id)
        ->and(spSitePlans())->toBe([1 => $before->id, 2 => $before->id]);
});

function spProvision(?int $tenantId, string $host, ?string $newTenant = null): Site
{
    return app(ProvisionSite::class)->handle(new ProvisionSiteData(
        tenantName: $newTenant ?? 'T1',
        siteName: $host,
        hostname: $host,
        ownerEmail: 'owner@'.$host,
        ownerName: 'Owner',
        ownerPassword: 'a-strong-password',
        tenantId: $tenantId,
    ));
}

it('gives a new website its customer\'s plan, and none to the website of a customer on none', function (): void {
    $plan = spPlan('Pro', ['sites.max' => 5]);
    app(ChangeCustomerPlan::class)->handle(Tenant::query()->findOrFail(1), $plan, 'Ký hợp đồng');

    $onPlan = spProvision(1, 'sp1.platform.test');
    $none = spProvision(null, 'sp2.platform.test', 'Khách mới');

    expect(Site::query()->whereKey($onPlan->id)->value('plan_id'))->toBe($plan->id)
        ->and($onPlan->fresh()?->plan?->is($plan))->toBeTrue()
        ->and($none->tenant_id)->not->toBe(1)
        ->and(Site::query()->whereKey($none->id)->value('plan_id'))->toBeNull()
        ->and(spDrift())->toBe(0);
});

it('keeps every website on its customer\'s plan through every writer', function (): void {
    $basic = spPlan('Cơ bản', ['sites.max' => 5]);
    $pro = spPlan('Pro', ['sites.max' => 5]);
    $steps = [];

    // the plans screen and the console both go through ChangeCustomerPlan
    app(ChangeCustomerPlan::class)->handle(Tenant::query()->findOrFail(1), $basic, 'Ký hợp đồng');
    $steps['change'] = spDrift();
    spProvision(1, 'sp3.platform.test');
    $steps['provision'] = spDrift();
    $this->artisan('platform:plan', ['plan' => $pro->key, '--assign-to' => 'a.test', '--reason' => 'Nâng cấp'])->assertSuccessful();
    $steps['console'] = spDrift();
    spProvision(null, 'sp4.platform.test', 'Khách mới');
    $steps['new customer'] = spDrift();
    app(ChangeCustomerPlan::class)->handle(Tenant::query()->findOrFail(1), null, 'Hết hợp đồng');
    $steps['no plan'] = spDrift();
    $this->artisan('tenancy:backfill-site-plans')->assertSuccessful();
    $steps['backfill'] = spDrift();

    expect($steps)->toBe(['change' => 0, 'provision' => 0, 'console' => 0, 'new customer' => 0, 'no plan' => 0, 'backfill' => 0])
        ->and(Site::withTrashed()->where('tenant_id', 1)->count())->toBe(3);
});

it('fills the websites made before the column from their customer, batch by batch, and a second run fills none', function (): void {
    $plan = spPlan('Pro');
    $admin = DB::connection('pgsql_admin');
    // as before the column: the customer is on a plan, its websites (one trashed) carry none
    $admin->table('tenants')->where('id', 1)->update(['plan_id' => $plan->id]);
    $admin->table('sites')->where('id', 2)->update(['deleted_at' => now()]);
    // a website past the first batch of ids, and a customer on no plan
    $far = (int) $admin->table('sites')->insertGetId([
        'id' => 2500, 'ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'name' => 'Xa', 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
    ]);
    [, $other] = spOtherCustomer();

    $this->artisan('tenancy:backfill-site-plans', ['--dry-run' => true])
        ->expectsOutput('Would fill 3 website(s); already set 0; no plan 1; drift 0.')
        ->expectsOutput('3')
        ->assertSuccessful();
    expect(spSitePlans())->toBe([1 => null, 2 => null, $other => null, $far => null]);

    $this->artisan('tenancy:backfill-site-plans')
        ->expectsOutput('Filled 3 website(s); already set 0; no plan 1; drift 0.')
        ->assertSuccessful();
    expect(spSitePlans())->toBe([1 => $plan->id, 2 => $plan->id, $other => null, $far => $plan->id])
        ->and(spDrift())->toBe(0);

    $this->artisan('tenancy:backfill-site-plans')
        ->expectsOutput('Filled 0 website(s); already set 3; no plan 1; drift 0.')
        ->assertSuccessful();
    $this->artisan('tenancy:backfill-site-plans', ['--dry-run' => true])->expectsOutput('0')->assertSuccessful();
});

it('keeps a plan a website already has, and fails when it is not its customer\'s', function (): void {
    $plan = spPlan('Pro');
    $stray = spPlan('Lạc');
    $admin = DB::connection('pgsql_admin');
    $admin->table('tenants')->where('id', 1)->update(['plan_id' => $plan->id]);
    $admin->table('sites')->where('id', 1)->update(['plan_id' => $stray->id]);

    $this->artisan('tenancy:backfill-site-plans', ['--dry-run' => true])
        ->expectsOutput('Would fill 1 website(s); already set 1; no plan 0; drift 1.')
        ->assertSuccessful();
    $this->artisan('tenancy:backfill-site-plans')
        ->expectsOutput('Filled 1 website(s); already set 1; no plan 0; drift 1.')
        ->expectsOutputToContain('1 website(s) are on a plan that is not their customer\'s.')
        ->assertFailed();

    expect(spSitePlans())->toBe([1 => $stray->id, 2 => $plan->id]);
});

it('answers what a website may do from its customer\'s plan, the same before and after the websites carry it', function (): void {
    resetAiLedger();
    $plan = spPlan('Pro', ['locales.max' => 3, 'ai.words_monthly' => 7000, 'sites.max' => 4]);
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['plan_id' => $plan->id]);
    $answers = fn (): array => array_map(fn (int $site): array => app(Tenancy::class)->enter($site, fn (): array => [
        'locales.max' => app(Entitlement::class)->featureValue('locales.max'),
        'localeLimit' => app(Entitlement::class)->localeLimit(),
        'ai words' => app(AiWordQuota::class)->state()['limit'],
        'sites.max' => app(Entitlement::class)->tenantFeatureValue(1, 'sites.max'),
    ]), [1, 2]);

    $before = $answers();
    $this->artisan('tenancy:backfill-site-plans')->assertSuccessful();
    Cache::flush();
    $after = $answers();
    // a website carrying a plan its customer is not on changes nothing either: the customer's is read
    DB::connection('pgsql_admin')->table('sites')->update(['plan_id' => spPlan('Khác', ['locales.max' => 9])->id]);
    Cache::flush();
    $stray = $answers();

    expect($before)->toBe([
        ['locales.max' => 3, 'localeLimit' => 3, 'ai words' => 7000, 'sites.max' => 4],
        ['locales.max' => 3, 'localeLimit' => 3, 'ai words' => 7000, 'sites.max' => 4],
    ])->and($after)->toBe($before)
        ->and($stray)->toBe($before);
});
