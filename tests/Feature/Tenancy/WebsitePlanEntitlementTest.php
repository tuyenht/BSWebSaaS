<?php

use App\Modules\Admin\Support\Ai\AiWordQuota;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Models\Plan;
use App\Modules\Tenancy\Models\PlanFeature;
use App\Modules\Tenancy\Models\SiteFeature;
use App\Modules\Tenancy\Registry\FeatureRegistry;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * What a website may do is read from the plan it carries (sites.plan_id), else, while it carries none
 * yet, from its customer's (tenants.plan_id). A feature of the whole customer (the AI words, how many
 * websites) stays on the customer's plan. A website's own value still wins over either plan. While
 * every website carries its customer's plan, every answer is what it was before.
 */

beforeEach(function (): void {
    seedTenancy(); // customer T1 (id 1) with websites A (1) and B (2)
    deleteAllPlans();
    resetAiLedger();
    Cache::flush();
});

/** @param array<string, bool|int> $grants */
function wspPlan(string $name, array $grants): int
{
    $plan = Plan::query()->create(['key' => 'wsp-'.strtolower((string) Str::ulid()), 'name' => $name, 'is_active' => true, 'sort_order' => 1]);
    foreach ($grants as $key => $value) {
        PlanFeature::query()->create(['plan_id' => $plan->id, 'feature_key' => $key, 'value' => $value]);
    }

    return $plan->id;
}

/**
 * Customer 1 on $customer and each website on its plan (null = none yet), written as raw rows: the
 * websites may disagree with their customer on purpose.
 *
 * @param  array<int, int|null>  $websites
 */
function wspPlans(?int $customer, array $websites): void
{
    $admin = DB::connection('pgsql_admin');
    $admin->table('tenants')->where('id', 1)->update(['plan_id' => $customer]);
    foreach ($websites as $site => $plan) {
        $admin->table('sites')->where('id', $site)->update(['plan_id' => $plan]);
    }
}

/** featureValueExpression() for $key, run in SQL as its callers run it, read back through valueFrom(). */
function wspInSql(string $key): bool|int
{
    $entitlement = app(Entitlement::class);
    [$sql, $bindings] = $entitlement->featureValueExpression($key);

    return $entitlement->valueFrom(DB::selectOne("select {$sql} as v", $bindings)->v, $key);
}

it('reads what one website holds from the plan it carries, and what the whole customer holds from the customer\'s', function (): void {
    $customer = wspPlan('Khách', ['locales.max' => 2, 'rbac.custom_roles' => false, 'users.max' => 5, 'ai.words_monthly' => 1000, 'sites.max' => 3]);
    $own = wspPlan('Riêng', ['locales.max' => 4, 'rbac.custom_roles' => true, 'users.max' => 7, 'ai.words_monthly' => 9000, 'sites.max' => 8]);
    // website A carries a plan its customer is not on; website B carries none yet
    wspPlans($customer, [1 => $own, 2 => null]);

    $answers = fn (int $site): array => app(Tenancy::class)->enter($site, fn (): array => [
        'locales.max' => app(Entitlement::class)->featureValue('locales.max'),
        'localeLimit' => app(Entitlement::class)->localeLimit(),
        'custom roles' => app(Entitlement::class)->featureEnabled('rbac.custom_roles'),
        'users.max in SQL' => wspInSql('users.max'),
        'ai words' => app(Entitlement::class)->featureValue('ai.words_monthly'),
        'ai words in SQL' => wspInSql('ai.words_monthly'),
        'ai quota' => app(AiWordQuota::class)->state()['limit'],
        'sites.max' => app(Entitlement::class)->tenantFeatureValue(1, 'sites.max'),
    ]);

    // the AI words are the customer's pool from either website: its plan once (through website B, which
    // carries none), and the other plan website A carries once
    expect($answers(1))->toBe([
        'locales.max' => 4, 'localeLimit' => 4, 'custom roles' => true, 'users.max in SQL' => 7,
        'ai words' => 10_000, 'ai words in SQL' => 10_000, 'ai quota' => 10_000, 'sites.max' => 3,
    ])->and($answers(2))->toBe([
        'locales.max' => 2, 'localeLimit' => 2, 'custom roles' => false, 'users.max in SQL' => 5,
        'ai words' => 10_000, 'ai words in SQL' => 10_000, 'ai quota' => 10_000, 'sites.max' => 3,
    ]);
});

it('falls back to the customer\'s plan for a website that carries none, and to the defaults when neither has one', function (): void {
    $customer = wspPlan('Khách', ['locales.max' => 3, 'users.max' => 6]);
    $answers = fn (): array => app(Tenancy::class)->enter(1, fn (): array => [
        app(Entitlement::class)->featureValue('locales.max'),
        app(Entitlement::class)->localeLimit(),
        wspInSql('users.max'),
    ]);

    wspPlans($customer, [1 => null]);
    $fallback = $answers();
    wspPlans(null, [1 => null]);
    $none = $answers();

    expect($fallback)->toBe([3, 3, 6])
        ->and($none)->toBe([FeatureRegistry::default('locales.max'), 1, FeatureRegistry::default('users.max')]);
});

it('lets a website\'s own value win over the plan it carries, and never reads a plan for a feature no plan carries', function (): void {
    $customer = wspPlan('Khách', ['locales.max' => 2]);
    // a stray grant of a switch no plan carries: never read
    $own = wspPlan('Riêng', ['locales.max' => 4, 'redirects.external' => true]);
    wspPlans($customer, [1 => $own]);
    app(Tenancy::class)->enter(1, fn () => SiteFeature::query()->create(['feature_key' => 'locales.max', 'value' => 6]));

    expect(app(Tenancy::class)->enter(1, fn (): array => [
        app(Entitlement::class)->featureValue('locales.max'),
        wspInSql('locales.max'),
        app(Entitlement::class)->featureEnabled('redirects.external'),
        wspInSql('redirects.external'),
    ]))->toBe([6, 6, false, false]);
});

it('answers every feature the same whether a website carries its customer\'s plan or none yet', function (): void {
    // a plan that grants every feature a plan may carry, each away from its default (below a default at the widest limit)
    $grants = [];
    foreach (FeatureRegistry::onPlans() as $key => $feature) {
        $limit = (int) $feature['default'];
        $grants[$key] = $feature['kind'] === 'limit' ? ($limit + 3 <= FeatureRegistry::LIMIT_MAX ? $limit + 3 : $limit - 3) : ! $feature['default'];
    }
    $plan = wspPlan('Đủ', $grants);
    // and a stray grant of each feature no plan carries (the catalog's internal values are not staff's to grant)
    foreach (array_filter(FeatureRegistry::all(), fn (array $feature, string $key): bool => FeatureRegistry::siteOnly($key), ARRAY_FILTER_USE_BOTH) as $key => $feature) {
        PlanFeature::query()->create(['plan_id' => $plan, 'feature_key' => $key, 'value' => $feature['kind'] === 'limit' ? 9 : ! $feature['default']]);
    }
    wspPlans($plan, [1 => null, 2 => null]);
    // website A's own values: one a website may hold, and a stray one of the whole customer (never read)
    app(Tenancy::class)->enter(1, function (): void {
        SiteFeature::query()->create(['feature_key' => 'users.max', 'value' => 42]);
        SiteFeature::query()->create(['feature_key' => 'ai.words_monthly', 'value' => 5]);
    });

    $answers = fn (): array => array_map(fn (int $site): array => app(Tenancy::class)->enter($site, function (): array {
        $entitlement = app(Entitlement::class);
        $out = [];
        foreach (array_keys(FeatureRegistry::all()) as $key) {
            $out[$key] = [$entitlement->featureValue($key), wspInSql($key)];
        }
        $out['localeLimit'] = $entitlement->localeLimit();
        $out['modules'] = $entitlement->entitledModuleKeys();
        $out['ai quota'] = app(AiWordQuota::class)->state()['limit'];
        $out['customer sites.max'] = $entitlement->tenantFeatureValue(1, 'sites.max');

        return $out;
    }), [1, 2]);

    $none = $answers();
    $this->artisan('tenancy:backfill-site-plans')->assertSuccessful();
    Cache::flush();
    $carried = $answers();

    // what the customer's plan gives, worked out here from the grants, not by Entitlement
    $expected = function (int $site) use ($grants): array {
        $out = [];
        foreach (FeatureRegistry::all() as $key => $feature) {
            $value = match (true) {
                $site === 1 && $key === 'users.max' => 42,
                FeatureRegistry::siteOnly($key), FeatureRegistry::internal($key) => $feature['default'],
                default => $grants[$key],
            };
            $out[$key] = [$value, $value];
        }

        return $out;
    };

    expect(DB::connection('pgsql_admin')->table('sites')->orderBy('id')->pluck('plan_id')->all())->toBe([$plan, $plan])
        ->and($carried)->toBe($none)
        ->and(array_intersect_key($none[0], FeatureRegistry::all()))->toBe($expected(1))
        ->and(array_intersect_key($none[1], FeatureRegistry::all()))->toBe($expected(2))
        ->and([$none[0]['localeLimit'], $none[0]['ai quota'], $none[0]['customer sites.max']])
        ->toBe([$grants['locales.max'], $grants['ai.words_monthly'], $grants['sites.max']]);
});

it('reads the plan a website carries with no query more than its customer\'s', function (): void {
    $customer = wspPlan('Khách', ['locales.max' => 2, 'users.max' => 5]);
    $own = wspPlan('Riêng', ['locales.max' => 4, 'users.max' => 7]);
    $count = fn (): array => app(Tenancy::class)->enter(1, fn (): array => [
        countQueries(fn () => app(Entitlement::class)->featureValue('locales.max')),
        countQueries(fn () => app(Entitlement::class)->localeLimit()),
        countQueries(fn () => wspInSql('users.max')),
        countQueries(fn () => app(Entitlement::class)->featureValue('ai.words_monthly')),
    ]);

    wspPlans($customer, [1 => null]);
    $fallback = $count();
    wspPlans($customer, [1 => $own]);
    $carried = $count();

    // the website's own value, the plan id, the plan's grant; the SQL form is one statement, and so is
    // the AI words' pool over the customer's websites
    expect($carried)->toBe($fallback)
        ->and($fallback)->toBe([3, 3, 1, 1]);
});
