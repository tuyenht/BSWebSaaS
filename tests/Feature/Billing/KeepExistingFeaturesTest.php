<?php

use App\Modules\Admin\Support\Customers\PlanChangePreview;
use App\Modules\Admin\Support\Sites\SiteFeatureRows;
use App\Modules\Billing\Console\KeepExistingFeatures;
use App\Modules\Billing\Exceptions\CatalogChangeRejected;
use App\Modules\Billing\Support\PlanComposition;
use App\Modules\Billing\Support\SiteComposition;
use App\Modules\Forms\Components\FormComponent;
use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormField;
use App\Modules\Forms\Models\FormSubmission;
use App\Modules\Forms\Models\FormSubmissionFile;
use App\Modules\Forms\Support\FormFieldTypes;
use App\Modules\Identity\Models\User;
use App\Modules\Storefront\EdgeCache\PurgePlanEdgeCache;
use App\Modules\Tenancy\Actions\AddPlanFeatures;
use App\Modules\Tenancy\Actions\ChangeCustomerPlan;
use App\Modules\Tenancy\Actions\KeepSiteFeatures;
use App\Modules\Tenancy\Actions\OverrideSiteFeature;
use App\Modules\Tenancy\Actions\SetPlanFeatures;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Events\PlanGrantsChanged;
use App\Modules\Tenancy\Exceptions\FeatureChangeRejectedException;
use App\Modules\Tenancy\Models\Plan;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Registry\FeatureRegistry;
use Database\Seeders\BillingCatalogSeeder;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/*
 * The feature keys the sales catalog sells (site.pages_max, sections.*, module.catalog, module.contacts,
 * contact.floating, tracking.integrations, ai.images_monthly) and the release step that keeps what the
 * customers from before them used freely (billing:keep-existing-features): no existing customer's
 * answer changes for any key, a value staff set is kept, a plan the catalog composed is left to its
 * components, and a second run writes nothing. Then the plans the catalog composed are derived again
 * (billing:rederive-plans), never lowering what customers on one have.
 */

beforeEach(function (): void {
    seedTenancy();
    deleteAllPlans();
    DB::connection('pgsql_admin')->statement('truncate billing_discount_groups restart identity cascade');
    Cache::flush();
});

afterEach(function (): void {
    // a plan change's history row holds its plans (ON DELETE RESTRICT)
    DB::connection('pgsql_admin')->statement('delete from tenant_history where from_plan_id is not null or to_plan_id is not null');
    deleteAllPlans();
    DB::connection('pgsql_admin')->statement('truncate billing_discount_groups restart identity cascade');
});

/**
 * A plan with the grants given (raw rows, as staff set them by hand), and its sales item unless $item is
 * false; a grant of the item's own makes the plan composed. Written on the privileged connection.
 *
 * @param  array<string, bool|int>  $grants
 * @param  array<string, bool|int>|null  $ownItemGrants
 */
function kfPlan(string $key, array $grants, bool $item = true, ?array $ownItemGrants = null): int
{
    $admin = DB::connection('pgsql_admin');
    $plan = (int) $admin->table('plans')->insertGetId(['key' => $key, 'name' => "Gói {$key}", 'is_active' => true, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]);
    foreach ($grants as $feature => $value) {
        $admin->table('plan_features')->insert(['plan_id' => $plan, 'feature_key' => $feature, 'value' => json_encode($value)]);
    }
    if ($item) {
        $itemId = (int) $admin->table('billing_items')->insertGetId([
            'code' => "plan.{$key}", 'kind' => 'plan', 'plan_id' => $plan, 'recurrence' => 'monthly', 'scope' => 'site', 'is_sold' => false, 'sort_order' => 0,
        ]);
        foreach ($ownItemGrants ?? [] as $feature => $value) {
            $admin->table('billing_item_grants')->insert(['item_id' => $itemId, 'feature_key' => $feature, 'value' => json_encode($value)]);
        }
    }

    return $plan;
}

/** A customer on $plan; returns its id. */
function kfCustomer(?int $plan): int
{
    return (int) DB::connection('pgsql_admin')->table('tenants')->insertGetId([
        'ulid' => (string) Str::ulid(), 'name' => 'KF', 'settings' => '{}', 'plan_id' => $plan, 'created_at' => now(), 'updated_at' => now(),
    ]);
}

/** A website of $tenant carrying $plan; returns its id. */
function kfSite(int $tenant, ?int $plan, string $status = 'active', bool $trashed = false): int
{
    return (int) DB::connection('pgsql_admin')->table('sites')->insertGetId([
        'ulid' => (string) Str::ulid(), 'tenant_id' => $tenant, 'name' => 'KF', 'status' => $status, 'plan_id' => $plan,
        'deleted_at' => $trashed ? now() : null, 'created_at' => now(), 'updated_at' => now(),
    ]);
}

/**
 * Every key's answer for each website (Entitlement, inside the website's context), with its language limit,
 * and every customer-wide key's answer for its customer.
 *
 * @param  list<int>  $sites
 * @return array<int, array<string, bool|int>>
 */
function kfAnswers(array $sites): array
{
    $out = [];
    foreach ($sites as $site) {
        $tenant = (int) DB::connection('pgsql_admin')->table('sites')->where('id', $site)->value('tenant_id');
        $out[$site] = app(Tenancy::class)->enter($site, function () use ($tenant): array {
            $entitlement = app(Entitlement::class);
            $answers = ['locale limit' => $entitlement->localeLimit()];
            foreach (array_keys(FeatureRegistry::all()) as $key) {
                $answers[$key] = $entitlement->featureValue($key);
                [$sql, $bindings] = $entitlement->featureValueExpression($key);
                $answers["{$key} in SQL"] = $entitlement->valueFrom(DB::selectOne("select {$sql} as v", $bindings)->v, $key);
                if ((FeatureRegistry::all()[$key]['scope']) === 'tenant') {
                    $answers["customer {$key}"] = $entitlement->tenantFeatureValue($tenant, $key);
                }
            }

            return $answers;
        });
    }

    return $out;
}

/**
 * Runs the command; returns [exit code, its output lines].
 *
 * @param  array<string, mixed>  $options
 * @return array{0: int, 1: list<string>}
 */
function kfRun(string $command, array $options = []): array
{
    $code = Artisan::call($command, $options);

    return [$code, array_values(array_filter(explode("\n", trim(Artisan::output())), fn (string $l): bool => $l !== ''))];
}

/** The last line a command printed: the bare count the release step compares. */
function kfCount(string $command, array $options = []): string
{
    [, $lines] = kfRun($command, $options);

    return (string) end($lines);
}

it('declares the catalog\'s keys: switches off, one page, no AI image, and the images pooled like the words', function (): void {
    $sections = ['sections.news', 'sections.services', 'sections.projects', 'sections.jobs', 'sections.documents'];
    foreach ([...$sections, 'module.catalog', 'module.contacts', 'contact.floating', 'tracking.integrations'] as $key) {
        expect(FeatureRegistry::all()[$key] ?? null)->toMatchArray(['kind' => 'boolean', 'default' => false, 'scope' => 'site'])
            ->and(FeatureRegistry::onPlans())->toHaveKey($key);
    }
    expect(FeatureRegistry::all()['site.pages_max'])->toMatchArray(['kind' => 'limit', 'default' => 1, 'scope' => 'site'])
        ->and(FeatureRegistry::all()['ai.images_monthly'])->toMatchArray(['kind' => 'limit', 'default' => 0, 'scope' => 'tenant', 'pooled' => FeatureRegistry::AI_PER_WEBSITE])
        ->and(FeatureRegistry::onPlans())->toHaveKeys(['site.pages_max', 'ai.images_monthly'])
        // still waiting for their own decision or step
        ->and(array_filter(['sections.legal_documents', 'forms.cv'], FeatureRegistry::has(...)))->toBe([])
        // every kept key is one a plan and a website may hold
        ->and(array_filter(array_keys(KeepExistingFeatures::KEPT), fn (string $k): bool => FeatureRegistry::refusal($k, KeepExistingFeatures::KEPT[$k]) !== null || FeatureRegistry::siteOnly($k) || FeatureRegistry::all()[$k]['scope'] !== 'site'))->toBe([]);
});

it('changes no existing customer\'s answer for any key, keeps what staff set and leaves a composed plan alone', function (): void {
    $admin = DB::connection('pgsql_admin');
    $old = kfPlan('old', ['users.max' => 5, 'workflow.editorial' => true, 'ai.words_monthly' => 7000, 'locales.max' => 2]);
    $set = kfPlan('set', ['sections.news' => false, 'site.pages_max' => 3], item: false);       // staff already decided two keys
    $empty = kfPlan('empty', []);                                                                  // nobody on it yet
    $composed = kfPlan('composed', ['users.max' => 2, FeatureRegistry::AI_PER_WEBSITE => true], ownItemGrants: ['users.max' => 2]);

    // customer 1 (seedTenancy, websites 1 and 2) on the old plan; website 2 suspended; one in the trash
    $admin->table('tenants')->where('id', 1)->update(['plan_id' => $old]);
    $admin->table('sites')->whereIn('id', [1, 2])->update(['plan_id' => $old]);
    $admin->table('sites')->where('id', 2)->update(['status' => 'suspended']);
    $trashedOnPlan = kfSite(1, $old, trashed: true);
    $inheritsPlan = kfSite(1, null);                                                              // carries none: its customer's plan answers
    $onSet = kfSite(kfCustomer($set), $set);
    $none = kfCustomer(null);
    $planless = kfSite($none, null);
    $planlessTrashed = kfSite($none, null, trashed: true);
    $planlessOwn = kfSite($none, null, 'archived');
    $onComposed = kfSite(kfCustomer($composed), $composed);
    $carriesEmpty = kfSite(kfCustomer(null), $empty);                                            // its own plan, its customer none
    // staff gave one website without a plan two values of its own
    $admin->table('site_features')->insert([
        ['site_id' => $planlessOwn, 'feature_key' => 'site.pages_max', 'value' => '5', 'created_at' => now(), 'updated_at' => now()],
        ['site_id' => $planlessOwn, 'feature_key' => 'sections.news', 'value' => 'false', 'created_at' => now(), 'updated_at' => now()],
    ]);

    $live = [1, 2, $inheritsPlan, $onSet, $planless, $planlessOwn, $onComposed, $carriesEmpty];
    $before = kfAnswers($live);
    $composedTable = PlanComposition::stored($composed);

    // 11 + 9 + 11 plan values (the composed plan none); 11 + 11 + 9 website values; no form takes files
    expect(kfCount('billing:keep-existing-features', ['--dry-run' => true]))->toBe('62');
    [$code, $lines] = kfRun('billing:keep-existing-features');
    expect($code)->toBe(0)
        ->and($lines)->toBe(['Added 31 value(s) to 3 plan(s) from before the catalog and 31 value(s) to 3 website(s) with no plan; 0 website(s) keep the file kinds their forms use.', '62'])
        ->and(kfCount('billing:keep-existing-features', ['--dry-run' => true]))->toBe('0')
        ->and(kfCount('billing:keep-existing-features'))->toBe('0');

    $after = kfAnswers($live);
    $staffSet = [$onSet => ['sections.news' => false, 'site.pages_max' => 3], $planlessOwn => ['sections.news' => false, 'site.pages_max' => 5]];
    foreach ($live as $site) {
        $expected = $before[$site];
        if ($site !== $onComposed) {
            // before the key existed nothing limited it: the website keeps that, unless staff chose a value
            foreach (KeepExistingFeatures::KEPT as $key => $value) {
                $expected[$key] = $expected["{$key} in SQL"] = $staffSet[$site][$key] ?? $value;
            }
        }
        expect($after[$site])->toBe($expected, "website {$site}");
    }

    // the plans' tables: each kept key added, nothing changed or removed; the composed plan untouched
    $oldTable = [...KeepExistingFeatures::KEPT, 'ai.words_monthly' => 7000, 'locales.max' => 2, 'users.max' => 5, 'workflow.editorial' => true];
    ksort($oldTable);
    expect(PlanComposition::stored($old))->toBe($oldTable)
        ->and(PlanComposition::stored($set)['sections.news'])->toBeFalse()
        ->and(PlanComposition::stored($set)['site.pages_max'])->toBe(3)
        ->and(array_intersect_key(PlanComposition::stored($empty), KeepExistingFeatures::KEPT))->toEqualCanonicalizing(KeepExistingFeatures::KEPT)
        ->and(PlanComposition::stored($composed))->toBe($composedTable);

    // a website in the trash answers as before once restored
    $admin->table('sites')->whereIn('id', [$trashedOnPlan, $planlessTrashed])->update(['deleted_at' => null]);
    foreach (kfAnswers([$trashedOnPlan, $planlessTrashed]) as $site => $answers) {
        expect(array_intersect_key($answers, KeepExistingFeatures::KEPT))->toEqualCanonicalizing(KeepExistingFeatures::KEPT, "website {$site}");
    }

    // each value a website was given is in its customer's history, with the reason, by no one
    $history = $admin->table('tenant_history')->where('kind', 'feature_overridden')->get(['tenant_id', 'actor_user_id', 'reason']);
    expect($history)->toHaveCount(31)
        ->and($history->pluck('tenant_id')->unique()->values()->all())->toBe([$none])
        ->and($history->pluck('reason')->unique()->values()->all())->toBe([KeepSiteFeatures::REASON])
        ->and($history->pluck('actor_user_id')->filter()->all())->toBe([]);
});

it('runs only the keys named, and refuses a key it does not keep', function (): void {
    $old = kfPlan('old', []);
    kfSite(kfCustomer(null), null);

    // the old plan and three websites with no plan (seedTenancy's two and this one), two keys each
    expect(kfCount('billing:keep-existing-features', ['--dry-run' => true, '--key' => ['sections.news', 'site.pages_max']]))->toBe('8')
        ->and(kfCount('billing:keep-existing-features', ['--key' => ['sections.news', 'site.pages_max']]))->toBe('8')
        ->and(PlanComposition::stored($old))->toBe(['sections.news' => true, 'site.pages_max' => FeatureRegistry::LIMIT_MAX])
        ->and(kfCount('billing:keep-existing-features', ['--dry-run' => true]))->toBe('36');

    [$code, $lines] = kfRun('billing:keep-existing-features', ['--key' => ['ai.images_monthly']]);
    expect($code)->toBe(1)->and($lines[0])->toStartWith('Not a kept key: ai.images_monthly.')
        ->and(kfCount('billing:keep-existing-features', ['--dry-run' => true]))->toBe('36');
});

it('adds only the features a plan lacks, refusing what a plan may not carry', function (): void {
    $plan = kfPlan('p', ['sections.news' => false]);
    Event::fake([PlanGrantsChanged::class]);

    expect(app(AddPlanFeatures::class)->handle($plan, ['sections.news' => true, 'site.pages_max' => 40]))->toBe(['site.pages_max'])
        ->and(PlanComposition::stored($plan))->toBe(['sections.news' => false, 'site.pages_max' => 40])
        ->and(app(AddPlanFeatures::class)->handle($plan, ['sections.news' => true]))->toBe([]);
    Event::assertDispatchedTimes(PlanGrantsChanged::class, 1);

    $refusal = function (array $features) use ($plan): ?string {
        try {
            app(AddPlanFeatures::class)->handle($plan, $features);
        } catch (FeatureChangeRejectedException $e) {
            return $e->reason;
        }

        return null;
    };
    expect($refusal(['sections.blog' => true]))->toBe('unknown_feature')
        ->and($refusal(['redirects.external' => true]))->toBe('unknown_feature')          // a website's own switch
        ->and($refusal([FeatureRegistry::AI_PER_WEBSITE => true]))->toBe('unknown_feature') // the catalog's alone
        ->and($refusal(['site.pages_max' => true]))->toBe('wrong_kind')
        ->and($refusal(['sections.jobs' => true, 'site.pages_max' => -1]))->toBe('wrong_kind')
        ->and(PlanComposition::stored($plan))->toBe(['sections.news' => false, 'site.pages_max' => 40]);
    expect(fn () => app(AddPlanFeatures::class)->handle(999_999, ['sections.news' => true]))->toThrow(FeatureChangeRejectedException::class);
});

it('builds the catalog plans its keys now cover, and names what the others still wait for', function (): void {
    $this->seed(BillingCatalogSeeder::class);
    $item = fn (string $code): int => (int) DB::table('billing_items')->where('code', $code)->value('id');
    $everywhere = ['contact.floating' => true, 'mail.platform_daily' => 30, 'module.contacts' => true, 'tracking.integrations' => true];
    $sorted = function (array $t): array {
        ksort($t);

        return $t;
    };

    expect(PlanComposition::derive($item('plan.lpk')))->toBe($sorted([...$everywhere, 'ai.images_monthly' => 5, FeatureRegistry::AI_PER_WEBSITE => true, 'ai.words_monthly' => 5000,
        'media.storage_mb' => 1000, 'site.pages_max' => 1, 'users.max' => 2]))
        ->and(PlanComposition::derive($item('plan.biz')))->toBe($sorted([...$everywhere, 'ai.images_monthly' => 10, FeatureRegistry::AI_PER_WEBSITE => true, 'ai.words_monthly' => 10000,
            'media.storage_mb' => 5000, 'sections.news' => true, 'sections.projects' => true, 'sections.services' => true, 'site.pages_max' => 30, 'users.max' => 10]));

    $waiting = function (string $code) use ($item): array {
        try {
            PlanComposition::derive($item($code));
        } catch (CatalogChangeRejected $e) {
            return [$e->reason, $e->details['keys'] ?? null];
        }

        return [];
    };
    // the industry plan's quote-with-files item now grants a key the registry knows
    expect($waiting('plan.ind'))->toBe([])
        ->and(PlanComposition::derive($item('plan.ind'))['forms.attachments'])->toBeTrue();
    // and so does the trial, whose own limits are registry keys too
    expect($waiting('plan.free'))->toBe([]);
});

it('derives the composed plans again in the release step, never one whose customers would lose', function (): void {
    $this->seed(BillingCatalogSeeder::class);
    $planOf = fn (string $code): int => (int) DB::table('billing_items')->where('code', $code)->value('plan_id');
    $itemOf = fn (string $code): int => (int) DB::table('billing_items')->where('code', $code)->value('id');
    // a customer on the one-page plan: deriving it would take their default 10 people down to 2 and the
    // default 20,000 AI words down to 5,000
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['plan_id' => $planOf('plan.lpk')]);
    DB::connection('pgsql_admin')->table('sites')->whereIn('id', [1, 2])->update(['plan_id' => $planOf('plan.lpk')]);

    [$code, $lines] = kfRun('billing:rederive-plans', ['--dry-run' => true]);
    expect($code)->toBe(0)
        ->and($lines)->toContain('plan.lpk: left as it is, its customers would lose ai.words_monthly, users.max.')
        ->and($lines)->toContain('Would write 3 plan(s): plan.free, plan.biz, plan.ind.')
        ->and(collect($lines)->filter(fn (string $l): bool => str_contains($l, 'cannot be derived yet'))->count())->toBe(1) // shop
        ->and(end($lines))->toBe('3')
        ->and(PlanComposition::stored($planOf('plan.biz')))->toBe([]);

    // what a written plan grants changes what its websites show: their edge-cached pages are dropped
    edgeCacheRecorder();
    Bus::fake([PurgePlanEdgeCache::class]);
    expect(kfCount('billing:rederive-plans'))->toBe('3')
        ->and(Bus::dispatched(PurgePlanEdgeCache::class)->map(fn (PurgePlanEdgeCache $job): int => $job->planId)->sort()->values()->all())
        ->toBe(collect([$planOf('plan.free'), $planOf('plan.biz'), $planOf('plan.ind')])->sort()->values()->all())
        ->and(PlanComposition::inStep($itemOf('plan.biz'), $planOf('plan.biz')))->toBeTrue()
        ->and(PlanComposition::inStep($itemOf('plan.ind'), $planOf('plan.ind')))->toBeTrue()
        ->and(PlanComposition::stored($planOf('plan.lpk')))->toBe([])
        ->and(kfCount('billing:rederive-plans', ['--dry-run' => true]))->toBe('0');

    // once nobody is on it, it is derived too
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['plan_id' => null]);
    DB::connection('pgsql_admin')->table('sites')->whereIn('id', [1, 2])->update(['plan_id' => null]);
    expect(kfCount('billing:rederive-plans'))->toBe('1')
        ->and(PlanComposition::inStep($itemOf('plan.lpk'), $planOf('plan.lpk')))->toBeTrue()
        ->and(kfCount('billing:rederive-plans', ['--dry-run' => true]))->toBe('0');
});

it('reads a stored value on the plan screens as Entitlement reads it', function (): void {
    $plan = kfPlan('wide', []);
    DB::connection('pgsql_admin')->table('plan_features')->insert([
        ['plan_id' => $plan, 'feature_key' => 'media.storage_mb', 'value' => '5e12'],
        ['plan_id' => $plan, 'feature_key' => 'users.max', 'value' => '"-4"'],
        ['plan_id' => $plan, 'feature_key' => 'custom_domains.max', 'value' => '2.9'],
    ]);
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['plan_id' => $plan]);
    DB::connection('pgsql_admin')->table('sites')->whereIn('id', [1, 2])->update(['plan_id' => $plan]);
    DB::connection('pgsql_admin')->table('site_features')->insert(['site_id' => 1, 'feature_key' => 'locales.max', 'value' => '1e15', 'created_at' => now(), 'updated_at' => now()]);

    $entitlement = app(Tenancy::class)->enter(1, fn (): array => array_map(fn (string $k): bool|int => app(Entitlement::class)->featureValue($k), [
        'media.storage_mb' => 'media.storage_mb', 'users.max' => 'users.max', 'custom_domains.max' => 'custom_domains.max', 'locales.max' => 'locales.max',
    ]));
    $preview = app(PlanChangePreview::class)->values([$plan])[$plan];
    $rows = collect(app(SiteFeatureRows::class)->rows(Site::query()->findOrFail(1), $plan, $plan))->keyBy('key');

    expect($entitlement)->toBe(['media.storage_mb' => FeatureRegistry::LIMIT_MAX, 'users.max' => 0, 'custom_domains.max' => 2, 'locales.max' => FeatureRegistry::LIMIT_MAX])
        ->and(array_intersect_key($preview, $entitlement))->toEqualCanonicalizing(array_diff_key($entitlement, ['locales.max' => 0]) + ['locales.max' => 1])
        ->and($rows['media.storage_mb']['plan'])->toBe(FeatureRegistry::LIMIT_MAX)
        ->and($rows['users.max']['plan'])->toBe(0)
        ->and($rows['locales.max']['own'])->toBe(FeatureRegistry::LIMIT_MAX)
        ->and(FeatureRegistry::read('7', 'sections.news'))->toBeTrue()
        ->and(FeatureRegistry::read(0, 'sections.news'))->toBeFalse()
        ->and(FeatureRegistry::read('abc', 'site.pages_max'))->toBe(0);
});

/**
 * The website's own values, key → value, read on the privileged connection.
 *
 * @return array<string, mixed>
 */
function kfOwn(int $site): array
{
    return DB::connection('pgsql_admin')->table('site_features')->where('site_id', $site)->orderBy('feature_key')
        ->pluck('value', 'feature_key')->map(fn (mixed $v): mixed => json_decode((string) $v, true))->all();
}

it('lets the plan decide once a customer with no plan is put on one, keeping each value set another way', function (): void {
    $admin = DB::connection('pgsql_admin');
    // a plan the catalog composed (the release leaves it alone): its table is all it grants
    $plan = kfPlan('bought', ['site.pages_max' => 30, 'sections.news' => true], ownItemGrants: ['site.pages_max' => 30]);
    $customer = kfCustomer(null);
    $a = kfSite($customer, null);
    $b = kfSite($customer, null, trashed: true);
    // before the release, staff gave website a one value by hand, the same as the release would give
    app(Tenancy::class)->enter($a, fn () => app(OverrideSiteFeature::class)->handle('module.catalog', true, null, 'Khách mua thêm Sản phẩm'));
    expect(kfCount('billing:keep-existing-features'))->toBe('43');   // 11 for each website with no plan (seedTenancy's two, a and b) but that one

    // after the release, staff set two more of website a's values by hand (one turned off, then on again),
    // and someone changed one of website b's stored values without going through the override (no history row)
    app(Tenancy::class)->enter($a, function (): void {
        app(OverrideSiteFeature::class)->handle('site.pages_max', 3, null, 'Thử');
        app(OverrideSiteFeature::class)->handle('contact.floating', false, null, 'Thử');
        app(OverrideSiteFeature::class)->handle('contact.floating', true, null, 'Thử');
    });
    $admin->table('site_features')->where('site_id', $b)->where('feature_key', 'sections.jobs')->update(['value' => 'false']);
    $staff = User::factory()->create();
    $historyBefore = $admin->table('tenant_history')->count();

    DB::transaction(function () use ($customer, $plan, $staff): void {
        app(ChangeCustomerPlan::class)->handle(Tenant::query()->findOrFail($customer), Plan::query()->findOrFail($plan), 'Khách mua gói', (int) $staff->getKey());
        // no website's context is left behind in the transaction
        expect(DB::scalar("select coalesce(current_setting('app.current_site_id', true), '')"))->toBe('');
    });

    expect(kfOwn($a))->toBe(['contact.floating' => true, 'module.catalog' => true, 'site.pages_max' => 3])
        ->and(kfOwn($b))->toBe(['sections.jobs' => false])
        // another customer with no plan keeps every value
        ->and(array_keys(kfOwn(1)))->toEqualCanonicalizing(array_keys(KeepExistingFeatures::KEPT));
    $answers = kfAnswers([$a])[$a];
    expect($answers['sections.news'])->toBeTrue()            // the plan's
        ->and($answers['sections.jobs'])->toBeFalse()        // the plan leaves it at the default
        ->and($answers['tracking.integrations'])->toBeFalse()
        ->and($answers['contact.floating'])->toBeTrue()      // staff's
        ->and($answers['module.catalog'])->toBeTrue()
        ->and($answers['site.pages_max'])->toBe(3);

    // one history row for each value taken away, by the staff member, saying why; nothing else written
    $cleared = $admin->table('tenant_history')->where('tenant_id', $customer)->where('kind', 'feature_overridden')->where('reason', KeepSiteFeatures::CLEARED_REASON)->get(['actor_user_id', 'meta']);
    expect($cleared)->toHaveCount(18)
        ->and($cleared->pluck('actor_user_id')->unique()->values()->all())->toBe([(int) $staff->getKey()])
        ->and($cleared->map(fn (object $h): mixed => json_decode((string) $h->meta, true)['value'])->unique()->values()->all())->toBe([null])
        ->and($admin->table('tenant_history')->count())->toBe($historyBefore + 19);   // 18 + the plan change

    // a later change of plan, or back to none, takes nothing more
    app(ChangeCustomerPlan::class)->handle(Tenant::query()->findOrFail($customer), null, 'Khách ngừng gói');
    app(ChangeCustomerPlan::class)->handle(Tenant::query()->findOrFail($customer), Plan::query()->findOrFail($plan), 'Khách mua lại');
    expect(kfOwn($a))->toBe(['contact.floating' => true, 'module.catalog' => true, 'site.pages_max' => 3])
        ->and(kfOwn($b))->toBe(['sections.jobs' => false])
        ->and($admin->table('tenant_history')->count())->toBe($historyBefore + 21);
});

it('names a plan refused when written and goes on, a plan that stays due still counted by the next preview', function (): void {
    $this->seed(BillingCatalogSeeder::class);
    $planOf = fn (string $code): int => (int) DB::table('billing_items')->where('code', $code)->value('plan_id');
    expect(kfCount('billing:rederive-plans', ['--dry-run' => true]))->toBe('4');   // plan.free, plan.lpk, plan.biz and plan.ind

    // a customer moves onto the one-page plan after the preview read it, before its lock: deriving it now
    // would take away what they have, so it is left as the preview would now leave it
    $joined = false;
    Event::listen(TransactionBeginning::class, function () use (&$joined, $planOf): void {
        if ($joined) {
            return;
        }
        $joined = true;
        DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['plan_id' => $planOf('plan.lpk')]);
        DB::connection('pgsql_admin')->table('sites')->whereIn('id', [1, 2])->update(['plan_id' => $planOf('plan.lpk')]);
    });
    [$code, $lines] = kfRun('billing:rederive-plans');
    expect($code)->toBe(0)
        ->and($lines)->toContain('plan.lpk: left as it is, refused when written (plan_customers_lose_features: ai.words_monthly, users.max).')
        ->and($lines)->toContain('Wrote 3 plan(s); refused 1.')
        ->and(end($lines))->toBe('3')
        ->and(PlanComposition::stored($planOf('plan.lpk')))->toBe([])
        ->and(kfCount('billing:rederive-plans', ['--dry-run' => true]))->toBe('0');

    // a refusal from the plan writer is named too, and the plan stays due: the next preview still counts it
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['plan_id' => null]);
    DB::connection('pgsql_admin')->table('sites')->whereIn('id', [1, 2])->update(['plan_id' => null]);
    app()->bind(SetPlanFeatures::class, fn (): never => throw new FeatureChangeRejectedException('unknown_plan'));
    [$code, $lines] = kfRun('billing:rederive-plans');
    expect($code)->toBe(0)
        ->and($lines)->toContain('plan.lpk: left as it is, refused when written (unknown_plan).')
        ->and(end($lines))->toBe('0')
        ->and(kfCount('billing:rederive-plans', ['--dry-run' => true]))->toBe('1');

    app()->offsetUnset(SetPlanFeatures::class);
    expect(kfCount('billing:rederive-plans'))->toBe('1')
        ->and(kfCount('billing:rederive-plans', ['--dry-run' => true]))->toBe('0');
});

it('leaves a kept value staff then grant again by hand when the plan is bought, the text marking a kept value pinned', function (): void {
    $admin = DB::connection('pgsql_admin');
    $plan = kfPlan('bought', ['sections.news' => true], item: false);
    $customer = kfCustomer(null);
    $site = kfSite($customer, null);
    $staff = (int) User::factory()->create()->getKey();
    $rows = fn () => $admin->table('tenant_history')->where('tenant_id', $customer)->where('kind', 'feature_overridden');

    app(Tenancy::class)->enter($site, fn (): int => app(KeepSiteFeatures::class)->fill(['contact.floating' => true, 'module.catalog' => true, 'sections.jobs' => true], false));
    // the rows already stored carry this text, and clear() finds a kept value by it: it never changes
    expect(KeepSiteFeatures::REASON)->toBe('Giữ quyền đang dùng khi thêm khóa tính năng mới')
        ->and($rows()->pluck('reason')->unique()->values()->all())->toBe(['Giữ quyền đang dùng khi thêm khóa tính năng mới'])
        ->and($rows()->count())->toBe(3);

    app(Tenancy::class)->enter($site, function () use ($staff): void {
        $override = app(OverrideSiteFeature::class);
        $override->handle('module.catalog', true, $staff, 'Khách mua thêm Sản phẩm');   // staff grant the kept value by hand: recorded, theirs now
        $override->handle('module.catalog', true, $staff, 'Khách mua thêm Sản phẩm');   // again: their own row is the latest, nothing more
        $override->handle('sections.jobs', true, null, 'Thử');                         // the console (no one named): nothing recorded, still kept
    });
    $byStaff = $rows()->where('actor_user_id', $staff)->get(['reason', 'meta']);
    expect($rows()->count())->toBe(4)
        ->and($byStaff)->toHaveCount(1)
        ->and($byStaff[0]->reason)->toBe('Khách mua thêm Sản phẩm')
        ->and(json_decode((string) $byStaff[0]->meta, true))->toMatchArray(['feature' => 'module.catalog', 'value' => true]);

    app(ChangeCustomerPlan::class)->handle(Tenant::query()->findOrFail($customer), Plan::query()->findOrFail($plan), 'Khách mua gói', $staff);

    expect(kfOwn($site))->toBe(['module.catalog' => true]);
});

it('skips a kept key no longer one website\'s own, and gives a caller inside another website its context back', function (): void {
    $admin = DB::connection('pgsql_admin');
    $plan = kfPlan('bought', ['sections.news' => true], item: false);
    $customer = kfCustomer(null);
    $site = kfSite($customer, null);
    $ulid = (string) $admin->table('sites')->where('id', $site)->value('ulid');
    app(Tenancy::class)->enter($site, fn (): int => app(KeepSiteFeatures::class)->fill(['module.catalog' => true], false));
    // kept values whose key later left the registry, or became customer-wide, stored as the release stored them
    foreach (['retired.switch' => true, 'sites.max' => 5] as $key => $value) {
        $admin->table('site_features')->insert(['site_id' => $site, 'feature_key' => $key, 'value' => json_encode($value), 'created_at' => now(), 'updated_at' => now()]);
        $admin->table('tenant_history')->insert([
            'tenant_id' => $customer, 'kind' => 'feature_overridden', 'reason' => KeepSiteFeatures::REASON,
            'meta' => json_encode(['site' => $ulid, 'site_name' => 'KF', 'feature' => $key, 'value' => $value]),
        ]);
    }

    // staff change the customer's plan from a page of another website (seedTenancy's first)
    $other = (int) $admin->table('sites')->where('tenant_id', '!=', $customer)->orderBy('id')->value('id');
    app(Tenancy::class)->enter($other, function () use ($customer, $plan, $other): void {
        app(ChangeCustomerPlan::class)->handle(Tenant::query()->findOrFail($customer), Plan::query()->findOrFail($plan), 'Khách mua gói');
        expect(app(CurrentSite::class)->id())->toBe($other)
            ->and(DB::scalar("select current_setting('app.current_site_id', true)"))->toBe((string) $other);
    });

    expect(kfOwn($site))->toBe(['retired.switch' => true, 'sites.max' => 5]);
});

it('leaves a bought key a release step once kept: only the paid plan writes or clears it', function (): void {
    $admin = DB::connection('pgsql_admin');
    $plan = kfPlan('bought', ['sections.news' => true], item: false);
    $customer = kfCustomer(null);
    $site = kfSite($customer, null);
    $ulid = (string) $admin->table('sites')->where('id', $site)->value('ulid');
    // a kept value of the bought key in the customer's history, and the same value the paid plan wrote since
    $admin->table('site_features')->insert([
        'site_id' => $site, 'feature_key' => 'locales.extra', 'value' => '1', 'reason' => SiteComposition::REASON, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $admin->table('tenant_history')->insert([
        'tenant_id' => $customer, 'kind' => 'feature_overridden', 'reason' => KeepSiteFeatures::REASON,
        'meta' => json_encode(['site' => $ulid, 'site_name' => 'KF', 'feature' => 'locales.extra', 'value' => 1]),
    ]);

    app(ChangeCustomerPlan::class)->handle(Tenant::query()->findOrFail($customer), Plan::query()->findOrFail($plan), 'Khách mua gói');

    expect(kfOwn($site))->toBe(['locales.extra' => 1]);
});

/** Gives website $site the address $host (its default language Vietnamese), so a visitor can reach it. */
function kfDomain(int $site, string $host): void
{
    $admin = DB::connection('pgsql_admin');
    $admin->table('domains')->insert(['site_id' => $site, 'hostname' => $host, 'kind' => 'subdomain', 'is_primary' => true, 'verified_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    $admin->table('site_locales')->insert(['site_id' => $site, 'locale' => 'vi', 'is_default' => true, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
}

/** A quote form on website $site whose file field takes $kind ('' names none: it reads as a drawing), or none. */
function kfQuoteForm(int $site, ?string $kind): void
{
    app(Tenancy::class)->enter($site, function () use ($kind): void {
        $form = Form::query()->create(['key' => 'quote', 'name' => ['vi' => 'Báo giá'], 'status' => 'active', 'notify_emails' => []]);
        $form->fields()->create(['key' => 'name', 'type' => 'text', 'label' => ['vi' => 'Họ tên'], 'is_required' => true, 'sort_order' => 1]);
        if ($kind !== null) {
            $form->fields()->create(['key' => 'drawing', 'type' => 'file', 'label' => ['vi' => 'Tệp'], 'is_required' => false, 'sort_order' => 2,
                'options' => $kind === '' ? [] : ['accept' => $kind], 'validation' => ['max_files' => 2]]);
        }
    });
}

/** Sends one lead with $file to the quote form at $host; how many files website $site has kept in all. */
function kfSendFile(string $host, int $site, UploadedFile $file): int
{
    app()->forgetScopedInstances(); // a new request: the plan is read again
    Cache::flush();                  // the per-IP rate limiter
    test()->from("http://{$host}/bao-gia")->post("http://{$host}/forms/quote", ['name' => 'Bình', 'drawing' => [$file]])->assertSessionHasNoErrors();

    return app(Tenancy::class)->enter($site, fn (): int => FormSubmissionFile::query()->where('status', FormSubmissionFile::STORED)->count());
}

it('keeps drawings and pictures for every website with no plan whose forms take them, no plan bought later taking them back, and leaves a website on a plan to it', function (): void {
    $admin = DB::connection('pgsql_admin');
    Notification::fake();
    Storage::fake('leads');
    config(['services.turnstile.secret_key' => '', 'services.turnstile.site_key' => '', 'forms.file_kinds' => ['cad', 'img'], 'forms.attachments_by_plan' => true]);
    $step = fn (): UploadedFile => UploadedFile::fake()->createWithContent('banh-rang.step', "ISO-10303-21;\nHEADER;\n".str_repeat('x', 64));
    $png = fn (): UploadedFile => UploadedFile::fake()->createWithContent('anh.png', "\x89PNG\r\n\x1A\n".str_repeat('x', 64));

    // a plan the catalog composed without «Nhận yêu cầu báo giá kèm tệp», and a plan from before the catalog
    $composed = kfPlan('composed', ['users.max' => 10], ownItemGrants: ['users.max' => 10]);
    $old = kfPlan('old', []);
    // customer 1 (seedTenancy) on the composed plan: website 1 takes drawings, website 2 only names
    $admin->table('tenants')->where('id', 1)->update(['plan_id' => $composed]);
    $admin->table('sites')->whereIn('id', [1, 2])->update(['plan_id' => $composed]);
    kfQuoteForm(1, 'cad');
    kfQuoteForm(2, null);
    $onOld = kfSite(kfCustomer($old), $old);
    kfDomain($onOld, 'c.test');
    kfQuoteForm($onOld, 'img');
    $none = kfCustomer(null);
    $planlessUsing = kfSite($none, null);
    kfDomain($planlessUsing, 'd.test');
    kfQuoteForm($planlessUsing, '');                 // a field naming no kind: a drawing
    $planlessIdle = kfSite($none, null);
    $trashedPlanless = kfSite($none, null, trashed: true);
    kfQuoteForm($trashedPlanless, 'img');
    $trashedOnPlan = kfSite(kfCustomer($composed), $composed, trashed: true);
    kfQuoteForm($trashedOnPlan, 'img');

    // the code checks the key before the release step has run: nobody's file box is drawn
    expect(kfSendFile('a.test', 1, $step()))->toBe(0);

    // the planless websites using the kinds (the live one, the trashed one) one value each; the old plan the
    // 11 kept keys; the planless websites 10 each (the key given already) + 11; the websites on a plan nothing
    expect(kfCount('billing:keep-existing-features', ['--dry-run' => true, '--in-use' => true]))->toBe('44')
        // the key alone: the two websites, the old plan, the planless website using none
        ->and(kfCount('billing:keep-existing-features', ['--dry-run' => true, '--in-use' => true, '--key' => ['forms.attachments']]))->toBe('4');
    [$code, $lines] = kfRun('billing:keep-existing-features', ['--in-use' => true]);
    expect($code)->toBe(0)
        ->and($lines)->toBe(['Added 11 value(s) to 1 plan(s) from before the catalog and 31 value(s) to 3 website(s) with no plan; 2 website(s) keep the file kinds their forms use.', '44'])
        ->and(kfCount('billing:keep-existing-features', ['--dry-run' => true, '--in-use' => true]))->toBe('0')
        ->and(kfCount('billing:keep-existing-features', ['--in-use' => true]))->toBe('0')
        ->and(kfCount('billing:keep-existing-features'))->toBe('0');

    // website 1's plan does not take drawings: hidden, not collected, the field and the lead kept
    expect(kfSendFile('a.test', 1, $step()))->toBe(0)
        ->and(app(Tenancy::class)->enter(1, fn () => FormSubmission::query()->count()))->toBe(2)
        ->and(app(Tenancy::class)->enter(1, fn () => FormField::query()->where('key', 'drawing')->value('options')))->toBe(['accept' => 'cad'])
        ->and(kfSendFile('c.test', $onOld, $png()))->toBe(1)       // the old plan takes them (the plan pass)
        ->and(kfSendFile('d.test', $planlessUsing, $step()))->toBe(1)
        ->and(kfOwn(1))->toBe([])                     // on a plan: the plan's answer, whatever the website uses
        ->and(kfOwn(2))->toBe([])
        ->and(kfOwn($onOld))->toBe([])
        ->and(kfOwn($trashedOnPlan))->toBe([])
        ->and(kfOwn($trashedPlanless)['forms.attachments'])->toBeTrue()
        ->and(PlanComposition::stored($old)['forms.attachments'])->toBeTrue()
        ->and(PlanComposition::stored($composed))->not->toHaveKey('forms.attachments');
    $reasons = $admin->table('tenant_history')->where('kind', 'feature_overridden')->whereRaw("meta->>'feature' = 'forms.attachments'")
        ->pluck('reason')->countBy()->all();
    expect($reasons)->toBe([KeepSiteFeatures::IN_USE_REASON => 2, KeepSiteFeatures::REASON => 1]);

    // the customer with no plan buys the composed one: the website using drawings keeps them, the other
    // website's kept value goes, the plan decides
    app(ChangeCustomerPlan::class)->handle(Tenant::query()->findOrFail($none), Plan::query()->findOrFail($composed), 'Khách mua gói');
    expect(kfOwn($planlessUsing))->toBe(['forms.attachments' => true])
        ->and(kfOwn($planlessIdle))->not->toHaveKey('forms.attachments')
        ->and(kfOwn($trashedPlanless))->toBe(['forms.attachments' => true])
        ->and(kfSendFile('d.test', $planlessUsing, $step()))->toBe(2);
});

it('gives a lasting value for the file kinds only when the run names --in-use, and only to a website with no plan', function (): void {
    $admin = DB::connection('pgsql_admin');
    // a plan the catalog composed without the key: customer 1 and its websites on it, website 1 takes drawings
    $composed = kfPlan('composed', ['users.max' => 10], ownItemGrants: ['users.max' => 10]);
    $admin->table('tenants')->where('id', 1)->update(['plan_id' => $composed]);
    $admin->table('sites')->whereIn('id', [1, 2])->update(['plan_id' => $composed]);
    kfQuoteForm(1, 'cad');
    $planless = kfSite(kfCustomer(null), null);
    kfQuoteForm($planless, 'img');
    $lasting = fn (): int => $admin->table('tenant_history')->where('reason', KeepSiteFeatures::IN_USE_REASON)->count();

    // a plain run: the website with no plan gets the value that lasts until its customer buys a plan; the
    // website on the composed plan nothing
    [$code, $lines] = kfRun('billing:keep-existing-features');
    expect($code)->toBe(0)
        ->and($lines)->toBe(['Added 0 value(s) to 0 plan(s) from before the catalog and 11 value(s) to 1 website(s) with no plan; 0 website(s) keep the file kinds their forms use.', '11'])
        ->and(kfOwn(1))->toBe([])
        ->and($lasting())->toBe(0);

    // a run naming the key: nothing more
    [$code, $lines] = kfRun('billing:keep-existing-features', ['--key' => ['forms.attachments']]);
    expect($code)->toBe(0)->and(end($lines))->toBe('0')
        ->and(kfOwn(1))->toBe([])
        ->and($lasting())->toBe(0);

    // --in-use needs the key among those of the run
    [$code, $lines] = kfRun('billing:keep-existing-features', ['--in-use' => true, '--key' => ['sections.news']]);
    expect($code)->toBe(1)->and($lines[0])->toStartWith('--in-use keeps forms.attachments')
        ->and($lasting())->toBe(0);

    // with it: the website with no plan, whose kept value becomes its own; website 1, on a plan, nothing
    expect(kfCount('billing:keep-existing-features', ['--dry-run' => true, '--in-use' => true]))->toBe('1')
        ->and(kfCount('billing:keep-existing-features', ['--in-use' => true]))->toBe('1')
        ->and(kfOwn(1))->toBe([])
        ->and($lasting())->toBe(1)
        ->and(kfCount('billing:keep-existing-features', ['--dry-run' => true, '--in-use' => true]))->toBe('0');
});

it('keeps the file kinds of a website with no plan that added a drawing field after its kept value, once a plan is bought', function (): void {
    Notification::fake();
    Storage::fake('leads');
    config(['services.turnstile.secret_key' => '', 'services.turnstile.site_key' => '', 'forms.file_kinds' => ['cad', 'img'], 'forms.attachments_by_plan' => true]);
    $admin = DB::connection('pgsql_admin');
    $composed = kfPlan('composed', ['users.max' => 10], ownItemGrants: ['users.max' => 10]);   // without the key
    $customer = kfCustomer(null);
    $site = kfSite($customer, null);
    kfDomain($site, 'd.test');

    // a plain run first: the website, using no file kind yet, is kept the key until its customer buys a plan
    kfRun('billing:keep-existing-features');
    expect(kfOwn($site)['forms.attachments'])->toBeTrue();
    // then the website adds a drawing field, and the release's run names --in-use
    kfQuoteForm($site, 'cad');
    expect(kfCount('billing:keep-existing-features', ['--dry-run' => true, '--in-use' => true]))->toBe('1');
    [$code, $lines] = kfRun('billing:keep-existing-features', ['--in-use' => true]);
    expect($code)->toBe(0)
        ->and($lines)->toBe(['Added 0 value(s) to 0 plan(s) from before the catalog and 0 value(s) to 0 website(s) with no plan; 1 website(s) keep the file kinds their forms use.', '1'])
        ->and(kfCount('billing:keep-existing-features', ['--dry-run' => true, '--in-use' => true]))->toBe('0');
    $last = $admin->table('tenant_history')->where('kind', 'feature_overridden')->whereRaw("meta->>'feature' = 'forms.attachments'")
        ->orderByDesc('id')->first(['reason', 'actor_user_id', 'meta']);
    expect($last->reason)->toBe(KeepSiteFeatures::IN_USE_REASON)
        ->and($last->actor_user_id)->toBeNull()
        ->and(json_decode((string) $last->meta, true)['value'])->toBeTrue();

    // the customer buys a plan without the key: the website's drawings stay, its other kept values go
    app(ChangeCustomerPlan::class)->handle(Tenant::query()->findOrFail($customer), Plan::query()->findOrFail($composed), 'Khách mua gói');
    expect(kfOwn($site))->toBe(['forms.attachments' => true])
        ->and(kfSendFile('d.test', $site, UploadedFile::fake()->createWithContent('banh-rang.step', "ISO-10303-21;\nHEADER;\n".str_repeat('x', 64))))->toBe(1);
});

it('leaves a website that added drawings through its plan to that plan: no lasting value, a move to a plan without the key hides the field without deleting it, and a plan with it shows it again', function (string $from): void {
    $admin = DB::connection('pgsql_admin');
    Notification::fake();
    Storage::fake('leads');
    config(['services.turnstile.secret_key' => '', 'services.turnstile.site_key' => '', 'forms.file_kinds' => ['cad', 'img'], 'forms.attachments_by_plan' => true]);
    $step = fn (): UploadedFile => UploadedFile::fake()->createWithContent('banh-rang.step', "ISO-10303-21;\nHEADER;\n".str_repeat('x', 64));
    $granting = match ($from) {
        'a plan from before the catalog' => kfPlan('old', []),     // the plan pass gives it the key
        'a composed plan granting the key' => kfPlan('shop', ['forms.attachments' => true, 'users.max' => 10], ownItemGrants: ['forms.attachments' => true]),
        'the trial' => kfPlan('free', ['forms.attachments' => true, 'users.max' => 2], ownItemGrants: ['forms.attachments' => true]),
    };
    $biz = kfPlan('biz', ['users.max' => 10], ownItemGrants: ['users.max' => 10]);   // without the key, as biz and lpk
    $ind = kfPlan('ind', ['forms.attachments' => true, 'users.max' => 10], ownItemGrants: ['forms.attachments' => true]);
    $customer = Tenant::query()->findOrFail(1);
    app(ChangeCustomerPlan::class)->handle($customer, Plan::query()->findOrFail($granting), 'Khách mua gói');
    kfRun('billing:keep-existing-features', ['--key' => ['forms.attachments']]);   // the release adding the key

    // the plan takes drawings: the website adds a field of that kind while the switch was off
    app()->forgetScopedInstances();
    expect(app(Tenancy::class)->enter(1, fn (): array => FormFieldTypes::addableFileKinds()))->toBe(['cad', 'img']);
    kfQuoteForm(1, 'cad');

    // the release turning the switch on: before the reload and after it, nothing lasting for a website on a plan
    foreach ([1, 2] as $run) {
        expect(kfCount('billing:keep-existing-features', ['--dry-run' => true, '--in-use' => true, '--key' => ['forms.attachments']]))->toBe('0');
        [$code, $lines] = kfRun('billing:keep-existing-features', ['--in-use' => true, '--key' => ['forms.attachments']]);
        expect($code)->toBe(0)->and($lines)->toBe(['Added 0 value(s) to 0 plan(s) from before the catalog and 0 value(s) to 0 website(s) with no plan; 0 website(s) keep the file kinds their forms use.', '0']);
    }
    expect(kfOwn(1))->toBe([])
        ->and($admin->table('tenant_history')->where('reason', KeepSiteFeatures::IN_USE_REASON)->count())->toBe(0)
        ->and(kfSendFile('a.test', 1, $step()))->toBe(1);

    // a move to a plan without the key: staff see it go, the field is hidden and its files not kept, the
    // field and every lead stay, and a later run still gives nothing
    $preview = app(PlanChangePreview::class)->values([$granting, $biz]);
    expect($preview[$granting]['forms.attachments'])->toBeTrue()
        ->and($preview[$biz]['forms.attachments'])->toBeFalse();
    app(ChangeCustomerPlan::class)->handle($customer, Plan::query()->findOrFail($biz), 'Khách đổi gói');
    expect(kfSendFile('a.test', 1, $step()))->toBe(1);
    app()->forgetScopedInstances();
    app(Tenancy::class)->enter(1, function (): void {
        expect(array_column(app(FormComponent::class)->data(['form_key' => 'quote'])['fields'], 'key'))->toBe(['name'])
            ->and(FormField::query()->where('key', 'drawing')->value('options'))->toBe(['accept' => 'cad'])
            ->and(FormSubmission::query()->count())->toBe(2);
    });
    expect(kfCount('billing:keep-existing-features', ['--dry-run' => true, '--in-use' => true, '--key' => ['forms.attachments']]))->toBe('0')
        ->and(kfOwn(1))->toBe([]);

    // a plan that takes them again: the same field is drawn and collected
    app(ChangeCustomerPlan::class)->handle($customer, Plan::query()->findOrFail($ind), 'Khách đổi gói');
    expect(kfSendFile('a.test', 1, $step()))->toBe(2);
})->with(['a plan from before the catalog', 'a composed plan granting the key', 'the trial']);

it('gives no lasting value to a website on a plan, its own or its customer\'s, read again inside the website\'s run', function (): void {
    $admin = DB::connection('pgsql_admin');
    $plan = kfPlan('composed', ['users.max' => 10], ownItemGrants: ['users.max' => 10]);
    kfQuoteForm(1, 'cad');
    $keep = fn (bool $dry): int => app(Tenancy::class)->enter(1, fn (): int => app(KeepSiteFeatures::class)->keepInUse(['forms.attachments' => true], $dry));

    // the customer is put on a plan after the run listed the website as one with none
    $admin->table('tenants')->where('id', 1)->update(['plan_id' => $plan]);
    expect($keep(true))->toBe(0)->and($keep(false))->toBe(0)->and(kfOwn(1))->toBe([]);
    // the website carries a plan of its own
    $admin->table('tenants')->where('id', 1)->update(['plan_id' => null]);
    $admin->table('sites')->where('id', 1)->update(['plan_id' => $plan]);
    expect($keep(true))->toBe(0)->and($keep(false))->toBe(0)->and(kfOwn(1))->toBe([]);
    // no plan at all: kept, once
    $admin->table('sites')->where('id', 1)->update(['plan_id' => null]);
    expect($keep(true))->toBe(1)->and($keep(false))->toBe(1)->and($keep(false))->toBe(0)
        ->and(kfOwn(1))->toBe(['forms.attachments' => true]);
});

it('counts in the release gate exactly the websites whose drawing or picture fields the switch hides', function (): void {
    // the release turning the switch on stops unless this is 0 before it migrates and after each keep run
    $atRisk = "select count(*) from sites s join tenants t on t.id = s.tenant_id where exists (select 1 from form_fields f where f.site_id = s.id and f.type = 'file' and coalesce(f.options->>'accept', '') <> 'cv') and coalesce((select sf.value from site_features sf where sf.site_id = s.id and sf.feature_key = 'forms.attachments'), (select pf.value from plan_features pf where pf.plan_id = coalesce(s.plan_id, t.plan_id) and pf.feature_key = 'forms.attachments')) is distinct from 'true'::jsonb";
    $admin = DB::connection('pgsql_admin');
    config(['forms.file_kinds' => ['cad', 'cv', 'img'], 'forms.attachments_by_plan' => true]);
    $without = kfPlan('biz', ['users.max' => 10], ownItemGrants: ['users.max' => 10]);
    $with = kfPlan('ind', ['forms.attachments' => true], ownItemGrants: ['forms.attachments' => true]);
    $none = kfCustomer(null);

    $sites = [
        'on a plan without the key' => [kfSite(kfCustomer($without), $without), 'cad', true],
        'on a plan with the key' => [kfSite(kfCustomer($with), $with), 'img', false],
        'no plan, kept value' => [kfSite($none, null), 'cad', false],
        'no plan, no value yet' => [kfSite(kfCustomer(null), null), '', true],
        'on a plan without the key, lasting value' => [kfSite(kfCustomer($without), $without), 'cad', false],
        'staff turned it off on a plan with it' => [kfSite(kfCustomer($with), $with), 'img', true],
        'CVs only' => [kfSite(kfCustomer($without), $without), 'cv', false],
        'no file field' => [kfSite(kfCustomer($without), $without), null, false],
    ];
    foreach ($sites as [$site, $kind]) {
        kfQuoteForm($site, $kind);
    }
    app(Tenancy::class)->enter($sites['no plan, kept value'][0], fn (): int => app(KeepSiteFeatures::class)->fill(['forms.attachments' => true], false));
    app(Tenancy::class)->enter($sites['on a plan without the key, lasting value'][0], fn () => app(OverrideSiteFeature::class)->handle('forms.attachments', true, null, KeepSiteFeatures::IN_USE_REASON));
    $admin->table('site_features')->insert(['site_id' => $sites['staff turned it off on a plan with it'][0], 'feature_key' => 'forms.attachments', 'value' => 'false', 'created_at' => now(), 'updated_at' => now()]);
    // a trashed website reads its plan again once restored: counted as the restore would read it
    $trashed = kfSite(kfCustomer($with), $with, trashed: true);
    kfQuoteForm($trashed, 'cad');

    $hidden = [];
    foreach ($sites as $case => [$site, $kind]) {
        app()->forgetScopedInstances();
        $hidden[$case] = $kind !== null && $kind !== 'cv' && ! in_array($kind === '' ? 'cad' : $kind, app(Tenancy::class)->enter($site, fn (): array => FormFieldTypes::fileKinds()), true);
    }
    expect($hidden)->toBe(array_map(fn (array $row): bool => $row[2], $sites))
        ->and((int) $admin->scalar($atRisk))->toBe(count(array_filter($hidden)))->toBe(3);
});
