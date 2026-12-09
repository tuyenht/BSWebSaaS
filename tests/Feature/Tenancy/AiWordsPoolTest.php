<?php

use App\Modules\Admin\Support\Ai\AiWordQuota;
use App\Modules\Billing\Support\PlanComposition;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Registry\FeatureRegistry;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * The monthly AI words a customer's websites share (`ai.words_monthly`, pooled):
 *  - every active website on a plan built from the sales catalog (composed) adds its plan's words;
 *  - a plan from before the catalog (uncomposed), a website with no plan, or a customer on such a plan
 *    or on none gives what the customer had before the pool, once: its own plan's words, else the
 *    default;
 *  - the trial plan counts once, however many trial websites;
 *  - a suspended, archived, provisioning or trashed website adds nothing.
 * A customer whose websites are all on old plans keeps exactly the number it had.
 */

beforeEach(function (): void {
    seedTenancy(); // customer 1 with active websites A (1) and B (2)
    deleteAllPlans();
    resetAiLedger();
    Cache::flush();
    config(['bs-ai.words_monthly' => 1500]);
});

/**
 * A plan granting $words AI words a month (none: no grant row). $composed: 'components' (a feature item
 * as its component), 'grant' (a grant of its own), 'item' (a sales item with neither: a plan from before
 * the catalog, as the catalog's first release gave every plan) or null (no sales item). Returns
 * [plan id, its sales item id or null].
 *
 * @return array{0: int, 1: int|null}
 */
function apPlan(?int $words, ?string $composed = null, bool $free = false): array
{
    $admin = DB::connection('pgsql_admin');
    $plan = (int) $admin->table('plans')->insertGetId([
        'key' => 'ap-'.strtolower((string) Str::ulid()), 'name' => 'AP', 'is_active' => true, 'is_free' => $free,
        'sort_order' => 0, 'created_at' => now(), 'updated_at' => now(),
    ]);
    if ($words !== null) {
        $admin->table('plan_features')->insert(['plan_id' => $plan, 'feature_key' => 'ai.words_monthly', 'value' => (string) $words]);
    }
    if ($composed === null) {
        return [$plan, null];
    }
    $item = (int) $admin->table('billing_items')->insertGetId([
        'code' => 'plan.ap'.strtolower((string) Str::ulid()), 'kind' => 'plan', 'plan_id' => $plan, 'recurrence' => 'monthly', 'scope' => 'site',
    ]);
    if ($composed === 'components') {
        $feature = (int) $admin->table('billing_items')->insertGetId([
            'code' => 'feature.ap'.strtolower((string) Str::ulid()), 'kind' => 'feature', 'recurrence' => 'monthly', 'scope' => 'site',
        ]);
        $admin->table('billing_plan_items')->insert(['plan_item_id' => $item, 'feature_item_id' => $feature, 'qty' => 1]);
    } elseif ($composed === 'grant') {
        $admin->table('billing_item_grants')->insert(['item_id' => $item, 'feature_key' => 'users.max', 'value' => '2']);
    }

    return [$plan, $item];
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

it('declares the AI words a pooled limit of the whole customer', function (): void {
    expect(FeatureRegistry::pooled(AiWordQuota::FEATURE))->toBeTrue()
        ->and(FeatureRegistry::all()[AiWordQuota::FEATURE]['scope'])->toBe('tenant')
        ->and(FeatureRegistry::all()[AiWordQuota::FEATURE]['kind'])->toBe('limit')
        ->and(FeatureRegistry::pooled('sites.max'))->toBeFalse()
        ->and(FeatureRegistry::pooled('users.max'))->toBeFalse();
    // a pooled feature is always a limit of the whole customer
    foreach (FeatureRegistry::all() as $key => $feature) {
        if (FeatureRegistry::pooled($key)) {
            expect([$key, $feature['kind'], $feature['scope']])->toBe([$key, 'limit', 'tenant']);
        }
    }
});

it('gives a customer whose websites are all on old plans exactly the number it had', function (Closure $arrange, int $today): void {
    $arrange();

    expect(apPool(1))->toBe($today)
        ->and(apPool(2))->toBe($today);
})->with([
    // what the customer's plan gives, read as before the pool: its grant, else the default (1500)
    'both on the customer\'s old plan' => [function (): void {
        [$plan] = apPlan(5000);
        apPlans($plan, [1 => $plan, 2 => $plan]);
    }, 5000],
    'an old plan the catalog gave a sales item with no parts' => [function (): void {
        [$plan] = apPlan(5000, 'item');
        apPlans($plan, [1 => $plan, 2 => $plan]);
    }, 5000],
    'three more active websites on it' => [function (): void {
        [$plan] = apPlan(5000);
        apPlans($plan, [1 => $plan, 2 => $plan]);
        apSite($plan);
        apSite($plan);
        apSite($plan);
    }, 5000],
    'the websites on another old plan' => [function (): void {
        [$customer] = apPlan(5000);
        [$other] = apPlan(9000);
        apPlans($customer, [1 => $other, 2 => null]);
    }, 5000],
    'an old plan with no AI grant' => [function (): void {
        [$plan] = apPlan(null);
        apPlans($plan, [1 => $plan, 2 => $plan]);
    }, 1500],
    'no plan anywhere' => [function (): void {
        apPlans(null, [1 => null, 2 => null]);
    }, 1500],
    'its other websites suspended or trashed' => [function (): void {
        [$plan] = apPlan(5000);
        apPlans($plan, [1 => $plan, 2 => $plan]);
        DB::connection('pgsql_admin')->table('sites')->where('id', 2)->update(['status' => 'suspended']);
        apSite($plan, trashed: true);
    }, 5000],
]);

it('keeps an old-plan customer\'s number even while no website of it is active', function (): void {
    [$plan] = apPlan(5000);
    apPlans($plan, [1 => $plan, 2 => $plan]);
    DB::connection('pgsql_admin')->table('sites')->update(['status' => 'suspended']);

    expect(apPool(1))->toBe(5000);
});

it('adds up the plans of every active website on a plan built from the catalog', function (): void {
    [$biz, $bizItem] = apPlan(3000, 'components');
    [$pro, $proItem] = apPlan(4000, 'grant');
    apPlans($biz, [1 => $biz, 2 => $biz]);
    $third = apSite($pro);

    // the rule that tells a catalog plan from an old one is the catalog's own
    expect([PlanComposition::isComposed((int) $bizItem), PlanComposition::isComposed((int) $proItem)])->toBe([true, true])
        ->and(apPool(1))->toBe(10_000)
        ->and(apPool(2))->toBe(10_000)
        ->and(apPool($third))->toBe(10_000);
});

it('counts a catalog plan with no AI grant at the default, per website', function (): void {
    [$plan] = apPlan(null, 'components');
    apPlans($plan, [1 => $plan, 2 => $plan]);

    expect(apPool(1))->toBe(3000);
});

it('adds the old plan once beside the catalog plans', function (): void {
    [$old, $oldItem] = apPlan(5000, 'item');
    [$biz] = apPlan(3000, 'components');
    apPlans($old, [1 => $old, 2 => $biz]);
    apSite($old);
    apSite($biz);

    expect(PlanComposition::isComposed((int) $oldItem))->toBeFalse()
        ->and(apPool(1))->toBe(5000 + 3000 + 3000);
});

it('adds what the customer had once for websites that carry no plan yet', function (): void {
    [$biz] = apPlan(3000, 'components');
    apPlans($biz, [1 => $biz, 2 => null]);
    apSite(null);

    // website A's plan, and the customer's plan once for the two websites on none
    expect(apPool(1))->toBe(3000 + 3000)
        ->and(apPool(2))->toBe(6000);
});

it('counts the trial once, however many trial websites the customer has', function (): void {
    [$trial] = apPlan(2000, 'grant', free: true);
    [$smallTrial] = apPlan(1000, 'grant', free: true);
    [$biz] = apPlan(3000, 'components');
    apPlans($trial, [1 => $trial, 2 => $trial]);
    apSite($trial);
    apSite($smallTrial);

    $trialsOnly = apPool(1);
    $paid = apSite($biz);

    expect($trialsOnly)->toBe(2000)
        ->and(apPool($paid))->toBe(2000 + 3000);
});

it('adds nothing for a website that is suspended, archived, being made or in the trash', function (): void {
    [$biz] = apPlan(3000, 'components');
    apPlans($biz, [1 => $biz, 2 => $biz]);
    DB::connection('pgsql_admin')->table('sites')->where('id', 2)->update(['status' => 'suspended']);
    apSite($biz, 'archived');
    apSite($biz, 'provisioning');
    apSite($biz, trashed: true);

    // read from the active website and from the suspended one: the customer's pool either way
    expect(apPool(1))->toBe(3000)
        ->and(apPool(2))->toBe(3000);
});

it('moves the pool as soon as a website changes plan or status', function (): void {
    [$biz] = apPlan(3000, 'components');
    [$pro] = apPlan(4000, 'grant');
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

    expect($steps)->toBe(['start' => 6000, 'B on Pro' => 7000, 'B suspended' => 3000, 'B back' => 7000, 'all on Pro' => 8000]);
});

it('never counts another customer\'s websites', function (): void {
    [$biz] = apPlan(3000, 'components');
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
    [$biz] = apPlan(3000, 'components');
    [$old] = apPlan(5000, 'item');
    [$trial] = apPlan(2000, 'grant', free: true);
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
