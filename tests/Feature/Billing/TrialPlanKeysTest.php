<?php

use App\Modules\Admin\Support\Customers\PlanChangePreview;
use App\Modules\Billing\Console\KeepExistingFeatures;
use App\Modules\Billing\Support\PlanComposition;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Registry\FeatureRegistry;
use Database\Seeders\BillingCatalogSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/*
 * The keys the free trial («Dùng thử») holds back — `seo.indexable` and the `trial.*` limits and switches
 * (billing-pricing-spec §12.9, §12.12) — are declared so the trial plan can be composed from the sales
 * catalog. Only the trial grants them, so every other website keeps today's answer with nothing written:
 * found by search engines, no cap, no ad, no notice, nothing read-only. A website on the trial plan is hidden
 * from search engines (TrialRules → SiteSeo): noindex on its pages, robots.txt closed, no sitemap; its caps
 * are TrialLimitsTest's.
 */

beforeEach(function (): void {
    seedTenancy();
    deleteAllPlans();
    DB::connection('pgsql_admin')->statement('truncate billing_discount_groups restart identity cascade');
    seedHomepage(1, 'Trang chủ A');
    seedHomepage(2, 'Trang chủ B');
    Cache::flush();
});

afterEach(function (): void {
    // a plan change's history row holds its plans (ON DELETE RESTRICT)
    DB::connection('pgsql_admin')->statement('delete from tenant_history where from_plan_id is not null or to_plan_id is not null');
    deleteAllPlans();
    DB::connection('pgsql_admin')->statement('truncate billing_discount_groups restart identity cascade');
});

/**
 * Each key the trial holds back and what every website has today.
 *
 * @return array<string, bool|int>
 */
function tkToday(): array
{
    return [
        'seo.indexable' => true,
        'trial.ads_after_days' => FeatureRegistry::LIMIT_MAX,
        'trial.entries_max' => FeatureRegistry::LIMIT_MAX,
        'trial.footer_notice' => false,
        'trial.form_submissions_monthly' => FeatureRegistry::LIMIT_MAX,
        'trial.products_max' => FeatureRegistry::LIMIT_MAX,
        'trial.readonly' => false,
    ];
}

/**
 * What the catalog gives the trial for them (billing-catalog.json `trial_overrides`).
 *
 * @return array<string, bool|int>
 */
function tkOnTrial(): array
{
    return [
        'seo.indexable' => false,
        'trial.ads_after_days' => 15,
        'trial.entries_max' => 30,
        'trial.footer_notice' => true,
        'trial.form_submissions_monthly' => 50,
        'trial.products_max' => 30,
        'trial.readonly' => true,
    ];
}

/** Puts the customer and website $site on plan $planId (null: no plan), on the privileged connection. */
function tkOnPlan(int $site, ?int $planId): void
{
    $admin = DB::connection('pgsql_admin');
    $admin->table('tenants')->where('id', 1)->update(['plan_id' => $planId]);
    $admin->table('sites')->where('id', $site)->update(['plan_id' => $planId]);
    Cache::flush();
}

/**
 * What Entitlement answers website $site for the trial's keys.
 *
 * @return array<string, bool|int>
 */
function tkAnswers(int $site): array
{
    return app(Tenancy::class)->enter($site, fn (): array => array_map(
        fn (string $key): bool|int => app(Entitlement::class)->featureValue($key),
        array_combine(array_keys(tkToday()), array_keys(tkToday())),
    ));
}

/** What search engines are told for $host: the home page's meta robots and header, robots.txt, the sitemap. */
function tkSearchOutput(string $host): array
{
    $home = test()->get("http://{$host}/")->assertOk();

    return [
        'meta' => preg_match('~<meta name="robots" content="([^"]*)">~', (string) $home->getContent(), $found) === 1 ? $found[1] : null,
        'header' => $home->headers->get('X-Robots-Tag'),
        'robots' => test()->get("http://{$host}/robots.txt")->assertOk()->getContent(),
        'sitemap' => test()->get("http://{$host}/sitemap.xml")->status(),
    ];
}

function tkIndexable(string $host): array
{
    return ['meta' => 'max-image-preview:large', 'header' => null, 'robots' => "User-agent: *\nDisallow:\nSitemap: http://{$host}/sitemap.xml", 'sitemap' => 200];
}

function tkItem(string $code): object
{
    $item = DB::table('billing_items')->where('code', $code)->first(['id', 'plan_id']);
    assert($item !== null);

    return $item;
}

it('declares the trial\'s keys, each defaulting to what every website has today, so no customer needs a kept value', function (): void {
    foreach (tkToday() as $key => $today) {
        expect(FeatureRegistry::all()[$key] ?? null)->toMatchArray(['kind' => is_bool($today) ? 'boolean' : 'limit', 'default' => $today, 'scope' => 'site'])
            ->and(FeatureRegistry::onPlans())->toHaveKey($key)
            ->and(FeatureRegistry::refusal($key, tkOnTrial()[$key]))->toBeNull()
            ->and(KeepExistingFeatures::KEPT)->not->toHaveKey($key);
    }
    // the catalog grants each one, and nothing else it grants is new here
    expect(array_intersect_key(BillingCatalogSeeder::data()['trial_overrides'], tkOnTrial()))->toEqualCanonicalizing(tkOnTrial());
});

it('keeps every existing website found by search engines and unlimited, whatever plan it is on', function (): void {
    $this->seed(BillingCatalogSeeder::class);
    $admin = DB::connection('pgsql_admin');
    // a plan staff set by hand before the catalog, and one with a sales item the catalog did not compose
    $handMade = (int) $admin->table('plans')->insertGetId(['key' => 'old', 'name' => 'Gói cũ', 'is_active' => true, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]);
    $admin->table('plan_features')->insert([['plan_id' => $handMade, 'feature_key' => 'users.max', 'value' => '5'], ['plan_id' => $handMade, 'feature_key' => 'workflow.editorial', 'value' => 'true']]);
    $uncomposed = (int) $admin->table('plans')->insertGetId(['key' => 'old-item', 'name' => 'Gói cũ có mặt hàng', 'is_active' => true, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]);
    $admin->table('billing_items')->insert(['code' => 'plan.old-item', 'kind' => 'plan', 'plan_id' => $uncomposed, 'recurrence' => 'monthly', 'scope' => 'site', 'is_sold' => false, 'sort_order' => 0]);
    // the composed plans are derived as the release step derives them
    Artisan::call('billing:rederive-plans');
    $biz = (int) tkItem('plan.biz')->plan_id;
    expect(PlanComposition::stored($biz))->not->toBeEmpty()
        ->and(array_intersect_key(PlanComposition::stored($biz), tkToday()))->toBe([])
        ->and(PlanComposition::stored($handMade))->toBe(['users.max' => 5, 'workflow.editorial' => true])
        ->and(PlanComposition::stored($uncomposed))->toBe([]);

    foreach (['none' => null, 'hand-made' => $handMade, 'uncomposed' => $uncomposed, 'composed' => $biz] as $shape => $planId) {
        tkOnPlan(1, $planId);

        expect(tkAnswers(1))->toBe(tkToday(), $shape)
            ->and(tkSearchOutput('a.test'))->toBe(tkIndexable('a.test'), $shape);
    }
});

it('composes the trial plan from the catalog, and the release step derives it once', function (): void {
    $this->seed(BillingCatalogSeeder::class);
    $free = tkItem('plan.free');

    expect(PlanComposition::derive((int) $free->id))->toMatchArray([
        ...tkOnTrial(), 'media.storage_mb' => 300, 'users.max' => 2, 'custom_domains.max' => 0, FeatureRegistry::AI_PER_WEBSITE => false,
    ]);

    Artisan::call('billing:rederive-plans', ['--dry-run' => true]);
    expect(Artisan::output())->toContain('plan.free')->not->toContain('plan.free: cannot be derived yet');

    Artisan::call('billing:rederive-plans');
    expect(PlanComposition::inStep((int) $free->id, (int) $free->plan_id))->toBeTrue();
});

it('tells a website on the trial plan its limits, and hides it from search engines', function (): void {
    $this->seed(BillingCatalogSeeder::class);
    Artisan::call('billing:rederive-plans');
    $free = (int) tkItem('plan.free')->plan_id;
    $biz = (int) tkItem('plan.biz')->plan_id;

    tkOnPlan(1, $free);
    // the customer's other website is on a paid plan of its own
    DB::connection('pgsql_admin')->table('sites')->where('id', 2)->update(['plan_id' => $biz]);
    Cache::flush();

    expect(tkAnswers(1))->toBe(tkOnTrial())
        // the website's own «Cho Google tìm thấy website» is on, the plan says no: hidden
        ->and(tkSearchOutput('a.test'))->toBe(['meta' => 'noindex, nofollow', 'header' => null, 'robots' => "User-agent: *\nDisallow: /", 'sitemap' => 404])
        ->and(tkAnswers(2))->toBe(tkToday())
        ->and(tkSearchOutput('b.test'))->toBe(tkIndexable('b.test'));

    // moving a customer from a paid plan down to the trial is a loss on each key
    expect(PlanComposition::lost(PlanComposition::stored($biz), PlanComposition::stored($free)))
        ->toContain('seo.indexable', 'trial.ads_after_days', 'trial.entries_max', 'trial.form_submissions_monthly', 'trial.products_max');
});

it('counts turning the trial\'s read-only mode or footer line on as the loss, and turning it off as given back', function (): void {
    $this->seed(BillingCatalogSeeder::class);
    Artisan::call('billing:rederive-plans');
    $freePlan = (int) tkItem('plan.free')->plan_id;
    $bizPlan = (int) tkItem('plan.biz')->plan_id;
    $free = PlanComposition::stored($freePlan);
    $biz = PlanComposition::stored($bizPlan);
    $switches = ['trial.footer_notice', 'trial.readonly'];

    foreach ($switches as $key) {
        expect(FeatureRegistry::restricts($key))->toBeTrue()
            ->and(PlanComposition::lost([$key => false], [$key => true]))->toBe([$key])
            ->and(PlanComposition::lost([], [$key => true]))->toBe([$key])
            ->and(PlanComposition::lost([$key => true], [$key => false]))->toBe([])
            ->and(PlanComposition::lost([$key => true], []))->toBe([]);
    }
    // every other switch keeps its direction: on is more
    expect(FeatureRegistry::restricts('seo.indexable'))->toBeFalse()
        ->and(PlanComposition::lost(['seo.indexable' => true], ['seo.indexable' => false]))->toBe(['seo.indexable'])
        ->and(PlanComposition::lost(['workflow.editorial' => false], ['workflow.editorial' => true]))->toBe([]);

    // down to the trial loses both; up from it loses neither
    expect(PlanComposition::lost($biz, $free))->toContain(...$switches)
        ->and(PlanComposition::lost($free, $biz))->not->toContain(...$switches);

    // the plan-change preview says the same with its own tags: the trial's restrictions are «lose» going down, «add» going up
    $preview = app(PlanChangePreview::class);
    $values = $preview->values([$freePlan, $bizPlan]);
    $shown = array_flip([...$switches, 'seo.indexable']);
    $change = fn (int $from, int $to): array => array_intersect_key(array_column($preview->diff($values[$from], $values[$to]), 'change', 'key'), $shown);
    expect($change($freePlan, $bizPlan))->toEqualCanonicalizing(['seo.indexable' => 'add', 'trial.footer_notice' => 'add', 'trial.readonly' => 'add'])
        ->and($change($bizPlan, $freePlan))->toEqualCanonicalizing(['seo.indexable' => 'lose', 'trial.footer_notice' => 'lose', 'trial.readonly' => 'lose']);
});

it('lets the trial be relaxed while customers are on it, and refuses putting its restriction on a plan customers are on', function (string $key): void {
    $this->seed(BillingCatalogSeeder::class);
    Artisan::call('billing:rederive-plans');
    $free = tkItem('plan.free');
    $biz = tkItem('plan.biz');
    $admin = DB::connection('pgsql_admin');

    // a customer with a live website on the trial: dropping the trial's grant gives the switch back to its default, off
    tkOnPlan(1, (int) $free->plan_id);
    $admin->table('billing_item_grants')->where('item_id', $free->id)->where('feature_key', $key)->delete();
    Artisan::call('billing:rederive-plans');
    expect(Artisan::output())->not->toContain('left as it is')
        ->and(PlanComposition::stored((int) $free->plan_id))->not->toHaveKey($key)
        ->and(PlanComposition::inStep((int) $free->id, (int) $free->plan_id))->toBeTrue();

    // the same customer on the paid plan: granting the restriction there would take from them, so it is left as it is
    tkOnPlan(1, (int) $biz->plan_id);
    $admin->table('billing_item_grants')->insert(['item_id' => $biz->id, 'feature_key' => $key, 'value' => 'true']);
    Artisan::call('billing:rederive-plans');
    expect(Artisan::output())->toContain("plan.biz: left as it is, its customers would lose {$key}.")
        ->and(PlanComposition::stored((int) $biz->plan_id))->not->toHaveKey($key);
})->with(['trial.footer_notice', 'trial.readonly']);
