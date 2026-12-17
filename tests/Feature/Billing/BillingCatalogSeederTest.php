<?php

use App\Modules\Tenancy\Registry\FeatureRegistry;
use Database\Seeders\BillingCatalogSeeder;
use Illuminate\Support\Facades\DB;

/*
 * The starting catalog (issue #1312): the migration gives each plan that exists a bare item; the
 * seeder copies the owner's canvas (plans, features, AI packs, services, discounts, texts) and can run
 * again without touching what staff changed.
 */

beforeEach(function (): void {
    seedTenancy();
    deleteAllPlans();
    DB::connection('pgsql_admin')->statement('truncate billing_discount_groups restart identity cascade');
});

afterEach(function (): void {
    deleteAllPlans();
    DB::connection('pgsql_admin')->statement('truncate billing_discount_groups restart identity cascade');
});

/** Runs a migration of this change the way `migrate` does: on the privileged connection. */
function bcsMigrate(string $method): void
{
    $migration = require database_path('migrations/2110_01_01_000100_add_billing_items_for_existing_plans.php');
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');
    try {
        $migration->{$method}();
    } finally {
        DB::setDefaultConnection($default);
    }
}

/** @return array<string, int> row count of each catalog table */
function bcsCounts(): array
{
    $tables = ['billing_items', 'billing_item_grants', 'billing_plan_items', 'billing_item_prices', 'billing_item_price_tiers', 'billing_item_costs',
        'billing_item_translations', 'billing_item_counters', 'billing_discount_groups', 'billing_discount_rules', 'plans'];

    return array_combine($tables, array_map(fn (string $t): int => DB::connection('pgsql_admin')->table($t)->count(), $tables));
}

/** @return object{id: int, plan_id: int|null, parent_item_id: int|null, is_sold: bool, is_coming_soon: bool, is_quote_only: bool, is_recommended: bool, units: int|null, valid_months: int|null, recurrence: string, scope: string, discount_group: string|null, ai_words_monthly: int|null, ai_images_monthly: int|null, sort_order: int} */
function bcsItem(string $code): object
{
    $row = DB::table('billing_items')->where('code', $code)->first();
    expect($row)->not->toBeNull("item {$code}");

    return $row;
}

function bcsPrice(string $code): ?int
{
    $price = DB::table('billing_item_prices')->where('item_id', bcsItem($code)->id)->value('price_vnd');

    return $price === null ? null : (int) $price;
}

it('gives every plan that exists its item, text and customer count, once', function (): void {
    $admin = DB::connection('pgsql_admin');
    $plan = fn (string $key, bool $active, int $sort) => (int) $admin->table('plans')->insertGetId(['key' => $key, 'name' => "Gói {$key}", 'is_active' => $active, 'sort_order' => $sort, 'created_at' => now(), 'updated_at' => now()]);
    $basic = $plan('co-ban', true, 3);
    $old = $plan('cu', false, 9);
    $admin->table('plan_features')->insert([['plan_id' => $basic, 'feature_key' => 'ai.words_monthly', 'value' => '7000'], ['plan_id' => $old, 'feature_key' => 'users.max', 'value' => '2']]);
    $admin->table('tenants')->where('id', 1)->update(['plan_id' => $basic]);
    $admin->table('sites')->where('id', 2)->update(['deleted_at' => now()]);   // in the trash: not counted

    bcsMigrate('up');
    bcsMigrate('up');

    $basicItem = bcsItem('plan.co-ban');
    $oldItem = bcsItem('plan.cu');
    expect(bcsCounts())->toMatchArray(['billing_items' => 2, 'billing_item_translations' => 2, 'billing_item_counters' => 2, 'billing_item_prices' => 0])
        ->and([$basicItem->plan_id, $basicItem->is_sold, $basicItem->sort_order, $basicItem->ai_words_monthly, $basicItem->ai_images_monthly])->toBe([$basic, true, 3, 7000, null])
        ->and([$oldItem->is_sold, $oldItem->ai_words_monthly])->toBe([false, null])
        ->and(DB::table('billing_item_translations')->where('item_id', $basicItem->id)->first(['locale', 'name', 'status']))->toEqual((object) ['locale' => 'vi', 'name' => 'Gói co-ban', 'status' => 'source'])
        ->and(DB::table('billing_item_counters')->where('item_id', $basicItem->id)->value('active_count'))->toBe(1)
        ->and(DB::table('billing_item_counters')->where('item_id', $oldItem->id)->value('active_count'))->toBe(0);

    bcsMigrate('down');
    expect(bcsCounts())->toMatchArray(['billing_items' => 0, 'billing_item_translations' => 0, 'plans' => 2]);
});

it('copies a plan\'s AI words only when they are a whole number that fits', function (): void {
    $admin = DB::connection('pgsql_admin');
    $words = ['w-ok' => '40000', 'w-half' => '1.5', 'w-big' => '3000000000', 'w-neg' => '-1', 'w-huge' => '1e400', 'w-text' => '"nhiều"'];
    foreach ($words as $key => $value) {
        $id = $admin->table('plans')->insertGetId(['key' => $key, 'name' => "Gói {$key}", 'created_at' => now(), 'updated_at' => now()]);
        $admin->table('plan_features')->insert(['plan_id' => $id, 'feature_key' => 'ai.words_monthly', 'value' => $value]);
    }

    bcsMigrate('up');

    expect(collect(array_keys($words))->mapWithKeys(fn (string $key): array => [$key => bcsItem("plan.{$key}")->ai_words_monthly])->all())
        ->toBe(['w-ok' => 40_000, 'w-half' => null, 'w-big' => null, 'w-neg' => null, 'w-huge' => null, 'w-text' => null]);
});

it('copies the canvas it names', function (): void {
    $data = BillingCatalogSeeder::data();
    $grantKeys = collect($data['features'])->flatMap(fn (array $f): array => array_keys($f['grants']))->merge(array_keys($data['trial_overrides']))->unique();

    expect($data['canvas'])->toMatchArray(['version' => '1796994947-3ed2', 'file' => 'project/ai-quota.js', 'sha256' => '200f43de76c53eda0c48b98aeb89a6fb8ded5054c6bd4d789a47adaaeff9d461'])
        // keys the catalog grants that FeatureRegistry does not know yet: registered with the switches that use them
        ->and($grantKeys->reject(fn (string $k): bool => FeatureRegistry::has($k))->sort()->values()->all())->toBe([
            'contact.chat', 'forms.cv', 'module.orders', 'orders.coupons', 'sections.legal_documents',
        ]);
});

it('seeds the plans, features, AI packs and services of the canvas, before tax', function (): void {
    $this->seed(BillingCatalogSeeder::class);

    expect(bcsCounts())->toBe([
        'billing_items' => 71, 'billing_item_grants' => 43, 'billing_plan_items' => 28, 'billing_item_prices' => 62, 'billing_item_price_tiers' => 1, 'billing_item_costs' => 29,
        'billing_item_translations' => 132, 'billing_item_counters' => 71, 'billing_discount_groups' => 2, 'billing_discount_rules' => 8, 'plans' => 6,
    ])
        ->and(DB::table('billing_item_prices')->where(fn ($q) => $q->where('tax_code', '<>', 'vat')->orWhere('vat_rate_bp', '<>', 1000)->orWhere('effective_from', '>', now()))->count())->toBe(0);

    // plans: the price of each, a year is 10 months, the trial is free, «Cửa hàng» waits for orders;
    // none on sale until their features are derived from the catalog
    expect(collect(['free', 'lpk', 'biz', 'ind', 'shop'])->mapWithKeys(fn (string $k): array => [$k => bcsPrice("plan.{$k}")])->all())
        ->toBe(['free' => 0, 'lpk' => 129_000, 'biz' => 299_000, 'ind' => 499_000, 'shop' => 649_000])
        ->and(DB::table('billing_item_prices')->where('item_id', bcsItem('plan.lpk')->id)->value('yearly_months'))->toBe(10)
        ->and(DB::table('billing_item_prices')->where('item_id', bcsItem('plan.free')->id)->value('yearly_months'))->toBeNull()
        ->and(DB::table('plans')->orderBy('sort_order')->get(['key', 'is_active', 'is_free'])->map(fn ($p): array => [$p->key, $p->is_active, $p->is_free])->all())
        ->toBe([['free', false, true], ['lpk', false, false], ['biz', false, false], ['ind', false, false], ['shop', false, false], ['custom', false, false]])
        ->and(DB::table('billing_items')->where('kind', 'plan')->where('is_sold', true)->count())->toBe(0);

    // the custom plan: the one item flagged, with no price, components, grants or AI of its own
    $custom = bcsItem('plan.custom');
    expect(DB::table('billing_items')->where('is_composition', true)->pluck('code')->all())->toBe(['plan.custom'])
        ->and([$custom->plan_id, $custom->is_sold, $custom->ai_words_monthly, $custom->ai_images_monthly, bcsPrice('plan.custom')])
        ->toBe([DB::table('plans')->where('key', 'custom')->value('id'), false, null, null, null])
        ->and(DB::table('billing_plan_items')->where('plan_item_id', $custom->id)->count())->toBe(0)
        ->and(DB::table('billing_item_grants')->where('item_id', $custom->id)->count())->toBe(0)
        ->and(DB::table('plan_features')->where('plan_id', $custom->plan_id)->count())->toBe(0)
        ->and(DB::table('billing_item_translations')->where('item_id', $custom->id)->orderBy('locale')->pluck('status', 'locale')->all())->toBe(['en' => 'approved', 'ja' => 'approved', 'vi' => 'source', 'zh' => 'approved']);

    $shop = bcsItem('plan.shop');
    $ind = bcsItem('plan.ind');
    expect([$shop->is_sold, $shop->is_coming_soon, $ind->is_recommended, $ind->ai_words_monthly, $ind->ai_images_monthly])->toBe([false, true, true, 20_000, 15])
        ->and(DB::table('billing_plan_items')->where('plan_item_id', $shop->id)->count())->toBe(9);

    // the trial's own limits win over its components
    $free = bcsItem('plan.free');
    expect(DB::table('billing_item_grants')->where('item_id', $free->id)->pluck('value', 'feature_key')->map(fn (string $v): mixed => json_decode($v))->all())->toEqual([
        'media.storage_mb' => 300, 'users.max' => 2, 'custom_domains.max' => 0, 'trial.entries_max' => 30, 'trial.products_max' => 30,
        'trial.form_submissions_monthly' => 50, 'trial.ads_after_days' => 15, 'trial.footer_notice' => true, 'trial.readonly' => true, 'seo.indexable' => false,
        // tracking tools and tag codes are for paid plans only, though every plan's parts include them
        'tracking.integrations' => false,
    ]);

    // AI packs: monthly add-ons and 12-month top-ups, on the account
    $topUp = bcsItem('ai.words.w2');
    $images = bcsItem('ai.images.im');
    expect([$topUp->recurrence, $topUp->valid_months, $topUp->units, $topUp->scope, $topUp->is_recommended, bcsPrice('ai.words.w2')])->toBe(['once', 12, 60_000, 'account', true, 390_000])
        ->and([$images->recurrence, $images->valid_months, $images->units, bcsPrice('ai.images.im')])->toBe(['monthly', null, 100, 669_000]);

    // services: a service with levels has no price of its own; a level quoted on request has none either
    $build = bcsItem('service.build');
    expect(bcsPrice('service.build'))->toBeNull()
        ->and(DB::table('billing_items')->where('parent_item_id', $build->id)->orderBy('sort_order')->pluck('code')->all())->toBe(['service.build.1', 'service.build.2', 'service.build.3'])
        ->and(bcsPrice('service.build.2'))->toBe(4_990_000)
        ->and([bcsItem('service.move.2')->is_quote_only, bcsPrice('service.move.2')])->toBe([true, null])
        ->and([bcsItem('service.content.1')->discount_group, bcsItem('service.content.1')->recurrence, bcsPrice('service.content.1')])->toBe(['content_updates', 'monthly', 220_000])
        ->and([bcsItem('service.email')->is_quote_only, bcsPrice('service.email')])->toBe([true, 79_000])
        ->and([bcsItem('service.adsetup')->is_coming_soon, bcsItem('service.adsetup')->is_sold])->toBe([true, false])
        ->and([bcsItem('service.domain')->is_quote_only, bcsPrice('service.domain')])->toBe([true, null]);

    // discounts: «tối thiểu 3», 10 → 5%, 30 → 10%, 12 months → 5%, at most 15%; a custom pack by task count
    expect(DB::table('billing_discount_groups')->where('key', 'content_updates')->value('min_order_qty'))->toBe(3)
        ->and(DB::table('billing_discount_rules')->where('group_key', 'content_updates')->orderBy('id')->get(['basis', 'min_value', 'discount_bp'])->map(fn ($r): array => [$r->basis, $r->min_value, $r->discount_bp])->all())
        ->toBe([['quantity', 10, 500], ['quantity', 30, 1000], ['commitment_months', 12, 500], ['cap', 0, 1500]])
        ->and(DB::table('billing_discount_rules')->where('group_key', 'custom_pack')->orderBy('min_value')->pluck('discount_bp', 'min_value')->all())->toBe([2 => 500, 3 => 800, 5 => 1200, 7 => 1500]);

    // texts: Vietnamese is the source, English the owner's own wording
    $lpkTexts = DB::table('billing_item_translations')->where('item_id', bcsItem('plan.lpk')->id)->orderBy('locale')->get(['locale', 'name', 'status']);
    expect($lpkTexts->map(fn ($t): array => [$t->locale, $t->status])->all())->toBe([['en', 'approved'], ['vi', 'source']])
        ->and(DB::table('billing_item_translations')->where('locale', 'vi')->where('status', '<>', 'source')->count())->toBe(0)
        ->and(DB::table('billing_item_costs')->where('item_id', bcsItem('feature.news')->id)->value('cost_vnd'))->toBeInt();

    // an extra language: 199 000 for the first, 149 000 from the second (canvas priceNext), a cost of 14 000
    // with the 50 000 words of its first translation (declared only)
    $lang = bcsItem('feature.lang');
    $langPrice = DB::table('billing_item_prices')->where('item_id', $lang->id)->value('id');
    expect(bcsPrice('feature.lang'))->toBe(199_000)
        ->and(DB::table('billing_item_price_tiers')->where('price_id', $langPrice)->get(['from_unit', 'unit_price_vnd'])->map(fn ($t): array => [$t->from_unit, $t->unit_price_vnd])->all())->toBe([[2, 149_000]])
        ->and(DB::table('billing_item_costs')->where('item_id', $lang->id)->value('cost_vnd'))->toBe(14_000)
        ->and(DB::table('billing_item_grants')->where('item_id', $lang->id)->orderBy('feature_key')->pluck('value', 'feature_key')->map(fn (string $v): mixed => json_decode($v))->all())
        ->toBe(['ai.translation_first_words' => 50_000, 'locales.extra' => 1]);
});

it('leaves a plan that exists alone, and runs again without changing what staff changed', function (): void {
    $admin = DB::connection('pgsql_admin');
    $biz = (int) $admin->table('plans')->insertGetId(['key' => 'biz', 'name' => 'Doanh nghiệp (cũ)', 'is_active' => true, 'sort_order' => 1, 'created_at' => now(), 'updated_at' => now()]);
    $admin->table('plan_features')->insert(['plan_id' => $biz, 'feature_key' => 'ai.words_monthly', 'value' => '60000']);
    bcsMigrate('up');

    $this->seed(BillingCatalogSeeder::class);
    $counts = bcsCounts();
    $item = bcsItem('plan.biz');
    // staff's plan keeps its item as the migration made it: its AI words, no canvas price or components
    expect([$item->plan_id, $item->is_sold, $item->ai_words_monthly, $item->ai_images_monthly, bcsPrice('plan.biz')])->toBe([$biz, true, 60_000, null, null])
        ->and(DB::table('billing_plan_items')->where('plan_item_id', $item->id)->count())->toBe(0)
        ->and(DB::table('billing_item_translations')->where('item_id', $item->id)->pluck('name', 'locale')->all())->toBe(['vi' => 'Doanh nghiệp (cũ)'])
        ->and($counts['plans'])->toBe(6);

    $news = bcsItem('feature.news');
    DB::table('billing_item_translations')->where('item_id', $news->id)->where('locale', 'vi')->update(['name' => 'Tin tức & sự kiện']);
    DB::table('billing_items')->where('id', $news->id)->update(['is_sold' => false]);
    DB::table('billing_item_prices')->insert(['item_id' => $news->id, 'effective_from' => now()->addMonth(), 'price_vnd' => 59_000]);
    DB::table('billing_item_grants')->where('item_id', bcsItem('plan.free')->id)->where('feature_key', 'users.max')->delete();

    $this->seed(BillingCatalogSeeder::class);

    expect(bcsCounts())->toBe([...$counts, 'billing_item_prices' => $counts['billing_item_prices'] + 1, 'billing_item_grants' => $counts['billing_item_grants'] - 1])
        ->and(DB::table('billing_item_translations')->where('item_id', $news->id)->where('locale', 'vi')->value('name'))->toBe('Tin tức & sự kiện')
        ->and(bcsItem('feature.news')->is_sold)->toBeFalse()
        ->and(bcsPrice('plan.biz'))->toBeNull();
});

it('never takes over a plan staff made with the custom plan\'s key, and says to discard that plan, not rename it', function (): void {
    $admin = DB::connection('pgsql_admin');
    $admin->table('plans')->insert(['key' => 'custom', 'name' => 'Gói riêng', 'created_at' => now(), 'updated_at' => now()]);

    // a plan keeps the key it was created with, so renaming it would not help
    expect(fn () => (new BillingCatalogSeeder)->run())->toThrow(RuntimeException::class,
        "The custom plan's key custom or code plan.custom is taken by another plan. Renaming that plan does not free its key: discard (delete) that plan if it was never sold, or contact the platform team.")
        ->and(DB::table('billing_items')->where('is_composition', true)->count())->toBe(0)
        ->and(DB::table('plans')->where('key', 'custom')->value('name'))->toBe('Gói riêng');
});
