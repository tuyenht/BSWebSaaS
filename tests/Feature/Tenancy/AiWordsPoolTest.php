<?php

use App\Modules\Admin\Support\Ai\AiWordQuota;
use App\Modules\Tenancy\Actions\OverrideSiteFeature;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Exceptions\FeatureChangeRejectedException;
use App\Modules\Tenancy\Registry\FeatureRegistry;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * The monthly AI words a customer's websites share (`ai.words_monthly`, pooled). A website's plan is
 * the one it carries, else its customer's. Of the customer's active websites:
 *  - each on a plan whose per-website switch (FeatureRegistry::AI_PER_WEBSITE) is on adds its plan's words;
 *  - every other plan among them, and the customer's own plan, adds its words once (no plan: the default).
 * Suspended, archived, provisioning and trashed websites add nothing. A customer whose websites all carry
 * its own plan from before the catalog keeps exactly the number it had.
 */

beforeEach(function (): void {
    seedTenancy(); // customer 1 with active websites A (1) and B (2)
    deleteAllPlans();
    resetAiLedger();
    Cache::flush();
    config(['bs-ai.words_monthly' => 1500]);
});

/**
 * A plan granting $words AI words a month (null: no grant row) with its per-website switch $perWebsite
 * (null: no row, as on every plan from before the catalog). Written on the privileged connection.
 */
function apPlan(?int $words, ?bool $perWebsite = null): int
{
    $admin = DB::connection('pgsql_admin');
    $plan = (int) $admin->table('plans')->insertGetId([
        'key' => 'ap-'.strtolower((string) Str::ulid()), 'name' => 'AP', 'is_active' => true, 'sort_order' => 0,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    if ($words !== null) {
        $admin->table('plan_features')->insert(['plan_id' => $plan, 'feature_key' => 'ai.words_monthly', 'value' => (string) $words]);
    }
    if ($perWebsite !== null) {
        $admin->table('plan_features')->insert(['plan_id' => $plan, 'feature_key' => FeatureRegistry::AI_PER_WEBSITE, 'value' => $perWebsite ? 'true' : 'false']);
    }

    return $plan;
}

/** A new website of $tenant on $plan, written on the privileged connection; returns its id. */
function apSite(?int $plan, string $status = 'active', int $tenant = 1, bool $trashed = false): int
{
    return (int) DB::connection('pgsql_admin')->table('sites')->insertGetId([
        'ulid' => (string) Str::ulid(), 'tenant_id' => $tenant, 'name' => 'AP', 'status' => $status, 'plan_id' => $plan,
        'deleted_at' => $trashed ? now() : null, 'created_at' => now(), 'updated_at' => now(),
    ]);
}

/**
 * Customer $tenant on $customer and each website on its plan, written as raw rows.
 *
 * @param  array<int, int|null>  $websites
 */
function apPlans(?int $customer, array $websites, int $tenant = 1): void
{
    $admin = DB::connection('pgsql_admin');
    $admin->table('tenants')->where('id', $tenant)->update(['plan_id' => $customer]);
    foreach ($websites as $site => $plan) {
        $admin->table('sites')->where('id', $site)->update(['plan_id' => $plan]);
    }
}

/**
 * The pool as each reader gives it from website $site: featureValue(), its SQL form, the quota the
 * translator holds against, and the customer's value with no website.
 *
 * @return array{value: bool|int, sql: bool|int, quota: int, customer: bool|int}
 */
function apReaders(int $site): array
{
    $tenant = (int) DB::connection('pgsql_admin')->table('sites')->where('id', $site)->value('tenant_id');

    return app(Tenancy::class)->enter($site, function () use ($tenant): array {
        $entitlement = app(Entitlement::class);
        [$sql, $bindings] = $entitlement->featureValueExpression(AiWordQuota::FEATURE);

        return [
            'value' => $entitlement->featureValue(AiWordQuota::FEATURE),
            'sql' => $entitlement->valueFrom(DB::selectOne("select {$sql} as v", $bindings)->v, AiWordQuota::FEATURE),
            'quota' => app(AiWordQuota::class)->state()['limit'],
            'customer' => $entitlement->tenantFeatureValue($tenant, AiWordQuota::FEATURE),
        ];
    });
}

/** The pool read from website $site, after checking every reader gives the same number. */
function apPool(int $site): int
{
    $readers = apReaders($site);
    expect(array_unique(array_values($readers)))->toHaveCount(1, 'readers disagree: '.json_encode($readers));

    return $readers['quota'];
}

it('declares the AI words a pooled limit of the whole customer, under a plan switch that is off by default', function (): void {
    expect(FeatureRegistry::pooled(AiWordQuota::FEATURE))->toBe(FeatureRegistry::AI_PER_WEBSITE)
        ->and(FeatureRegistry::all()[FeatureRegistry::AI_PER_WEBSITE])->toMatchArray(['kind' => 'boolean', 'default' => false, 'scope' => 'tenant'])
        ->and(FeatureRegistry::onPlans())->toHaveKey(FeatureRegistry::AI_PER_WEBSITE)
        ->and(FeatureRegistry::pooled('sites.max'))->toBeNull()
        ->and(FeatureRegistry::pooled(FeatureRegistry::AI_PER_WEBSITE))->toBeNull();
    // a pooled feature is always a limit of the whole customer, and its switch a switch a plan carries
    foreach (FeatureRegistry::all() as $key => $feature) {
        $switch = FeatureRegistry::pooled($key);
        if ($switch !== null) {
            expect([$key, $feature['kind'], $feature['scope'], FeatureRegistry::all()[$switch]['kind'] ?? null, FeatureRegistry::siteOnly($switch)])
                ->toBe([$key, 'limit', 'tenant', 'boolean', false]);
        }
    }
    // never a website's own value
    app(Tenancy::class)->enter(1, fn () => expect(fn () => app(OverrideSiteFeature::class)->handle(FeatureRegistry::AI_PER_WEBSITE, true))
        ->toThrow(FeatureChangeRejectedException::class));
});

it('gives a customer whose websites all carry its own old plan exactly the number it had', function (Closure $arrange, int $today): void {
    $arrange();

    expect(apPool(1))->toBe($today)
        ->and(apPool(2))->toBe($today);
})->with([
    // what the customer's plan gives, read as before the pool: its grant, else the default (1500)
    'both on the customer\'s old plan' => [function (): void {
        $plan = apPlan(5000);
        apPlans($plan, [1 => $plan, 2 => $plan]);
    }, 5000],
    'the switch written off' => [function (): void {
        $plan = apPlan(5000, false);
        apPlans($plan, [1 => $plan, 2 => $plan]);
    }, 5000],
    'three more active websites on it' => [function (): void {
        $plan = apPlan(5000);
        apPlans($plan, [1 => $plan, 2 => $plan]);
        apSite($plan);
        apSite($plan);
        apSite($plan);
    }, 5000],
    'websites that carry no plan yet' => [function (): void {
        $plan = apPlan(5000);
        apPlans($plan, [1 => null, 2 => $plan]);
        apSite(null);
    }, 5000],
    'an old plan with no AI grant' => [function (): void {
        $plan = apPlan(null);
        apPlans($plan, [1 => $plan, 2 => $plan]);
    }, 1500],
    'no plan anywhere' => [function (): void {
        apPlans(null, [1 => null, 2 => null]);
    }, 1500],
    'its other websites suspended or trashed' => [function (): void {
        $plan = apPlan(5000);
        apPlans($plan, [1 => $plan, 2 => $plan]);
        DB::connection('pgsql_admin')->table('sites')->where('id', 2)->update(['status' => 'suspended']);
        apSite($plan, trashed: true);
    }, 5000],
]);

it('keeps an old-plan customer\'s number even while no website of it is active', function (): void {
    $plan = apPlan(5000);
    apPlans($plan, [1 => $plan, 2 => $plan]);
    DB::connection('pgsql_admin')->table('sites')->update(['status' => 'suspended']);

    expect(apPool(1))->toBe(5000);
});

it('adds up the plans of every active website on a per-website plan', function (): void {
    $biz = apPlan(3000, true);
    $pro = apPlan(4000, true);
    apPlans($biz, [1 => $biz, 2 => $biz]);
    $third = apSite($pro);

    expect(apPool(1))->toBe(10_000)
        ->and(apPool(2))->toBe(10_000)
        ->and(apPool($third))->toBe(10_000);
});

it('counts a per-website plan with no AI grant at the default, per website', function (): void {
    $plan = apPlan(null, true);
    apPlans($plan, [1 => $plan, 2 => $plan]);

    expect(apPool(1))->toBe(3000);
});

it('counts a website on no plan by its customer\'s plan, per website when that plan says so', function (): void {
    $biz = apPlan(3000, true);
    apPlans($biz, [1 => $biz, 2 => null]);
    apSite(null);

    expect(apPool(1))->toBe(9000);
});

it('adds each plan counted once beside the per-website plans', function (): void {
    $old = apPlan(5000);
    $other = apPlan(9000);
    $biz = apPlan(3000, true);
    apPlans($old, [1 => $old, 2 => $biz]);
    apSite($old);
    apSite($biz);
    apSite($other);
    apSite($other);

    // the customer's old plan once, the other old plan once, the per-website plan twice
    expect(apPool(1))->toBe(5000 + 9000 + 3000 * 2);
});

it('counts the customer\'s own per-website plan only through its active websites', function (): void {
    $biz = apPlan(3000, true);
    $old = apPlan(5000);
    apPlans($biz, [1 => $old, 2 => $old]);

    expect(apPool(1))->toBe(5000);
});

it('counts the trial once, however many trial websites the customer has, beside an old plan', function (): void {
    $trial = apPlan(2000, false);
    $old = apPlan(5000);
    $biz = apPlan(3000, true);
    apPlans($trial, [1 => $trial, 2 => $trial]);
    apSite($trial);

    $trialsOnly = apPool(1);
    apSite($old);
    $withOld = apPool(1);
    $paid = apSite($biz);

    expect([$trialsOnly, $withOld])->toBe([2000, 2000 + 5000])
        ->and(apPool($paid))->toBe(2000 + 5000 + 3000);
});

it('adds nothing for a website that is suspended, archived, being made or in the trash', function (): void {
    $biz = apPlan(3000, true);
    $other = apPlan(9000);
    apPlans($biz, [1 => $biz, 2 => $biz]);
    DB::connection('pgsql_admin')->table('sites')->where('id', 2)->update(['status' => 'suspended']);
    apSite($biz, 'archived');
    apSite($biz, 'provisioning');
    apSite($biz, trashed: true);
    apSite($other, 'suspended');

    // read from the active website and from the suspended one: the customer's pool either way
    expect(apPool(1))->toBe(3000)
        ->and(apPool(2))->toBe(3000);
});

it('moves the pool as soon as a website changes plan or status, or a plan its switch', function (): void {
    $biz = apPlan(3000, true);
    $pro = apPlan(4000, true);
    apPlans($biz, [1 => $biz, 2 => $biz]);
    $admin = DB::connection('pgsql_admin');

    $steps = ['start' => apPool(1)];
    $admin->table('sites')->where('id', 2)->update(['plan_id' => $pro]);
    $steps['B on Pro'] = apPool(1);
    $admin->table('sites')->where('id', 2)->update(['status' => 'suspended']);
    $steps['B suspended'] = apPool(1);
    $admin->table('sites')->where('id', 2)->update(['status' => 'active']);
    $steps['B back'] = apPool(1);
    apPlans($pro, [1 => $pro, 2 => $pro]);
    $steps['all on Pro'] = apPool(1);
    $admin->table('plan_features')->where('plan_id', $pro)->where('feature_key', FeatureRegistry::AI_PER_WEBSITE)->update(['value' => 'false']);
    $steps['Pro once'] = apPool(1);

    expect($steps)->toBe(['start' => 6000, 'B on Pro' => 7000, 'B suspended' => 3000, 'B back' => 7000, 'all on Pro' => 8000, 'Pro once' => 4000]);
});

it('counts a plan once unless its switch is exactly on', function (string $stored): void {
    $plan = apPlan(3000);
    DB::connection('pgsql_admin')->table('plan_features')->insert(['plan_id' => $plan, 'feature_key' => FeatureRegistry::AI_PER_WEBSITE, 'value' => $stored]);
    apPlans($plan, [1 => $plan, 2 => $plan]);

    expect(apPool(1))->toBe(3000);
})->with(['false' => 'false', 'a number' => '1', 'text' => '"true"', 'null' => 'null']);

it('never counts another customer\'s websites', function (): void {
    $biz = apPlan(3000, true);
    apPlans($biz, [1 => $biz, 2 => $biz]);
    $other = (int) DB::connection('pgsql_admin')->table('tenants')->insertGetId([
        'ulid' => (string) Str::ulid(), 'name' => 'T2', 'settings' => '{}', 'plan_id' => $biz, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $theirs = apSite($biz, tenant: $other);
    apSite($biz, tenant: $other);
    apSite($biz, tenant: $other);

    expect(apPool(1))->toBe(6000)
        ->and(apPool($theirs))->toBe(9000);
});

it('reads the pool in one statement, however many websites the customer has', function (): void {
    $biz = apPlan(3000, true);
    $old = apPlan(5000);
    $trial = apPlan(2000, false);
    apPlans($old, [1 => $biz, 2 => $trial]);
    $count = fn (): array => app(Tenancy::class)->enter(1, fn (): array => [
        countQueries(fn () => app(AiWordQuota::class)->state()),
        countQueries(fn () => app(Entitlement::class)->featureValue(AiWordQuota::FEATURE)),
    ]);

    $few = $count();
    foreach (range(1, 6) as $i) {
        apSite([$biz, $old, $trial][$i % 3]);
    }
    $many = $count();

    expect($few)->toBe([1, 1])
        ->and($many)->toBe($few)
        ->and(apPool(1))->toBe(5000 + 3000 * 3 + 2000);
});
