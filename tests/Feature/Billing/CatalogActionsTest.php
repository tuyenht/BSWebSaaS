<?php

use App\Modules\Admin\Support\PlatformPlans;
use App\Modules\Admin\Support\Pricing\PricingBoard;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Billing\Actions\CancelDiscountRule;
use App\Modules\Billing\Actions\CancelScheduledPrice;
use App\Modules\Billing\Actions\RecordItemCost;
use App\Modules\Billing\Actions\SaveItem;
use App\Modules\Billing\Actions\SaveItemText;
use App\Modules\Billing\Actions\SavePlanComposition;
use App\Modules\Billing\Actions\ScheduleDiscountRule;
use App\Modules\Billing\Actions\SchedulePrice;
use App\Modules\Billing\Exceptions\CatalogChangeRejected;
use App\Modules\Billing\Support\Catalog;
use App\Modules\Billing\Support\CatalogSettings;
use App\Modules\Billing\Support\CustomPlan;
use App\Modules\Billing\Support\PlanComposition;
use App\Modules\Billing\Support\PriceTiers;
use App\Modules\Billing\Support\SiteCatalog;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Contracts\PriceFloor;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Actions\ReorderPlans;
use App\Modules\Tenancy\Actions\SavePlan;
use App\Modules\Tenancy\Exceptions\FeatureChangeRejectedException;
use App\Modules\Tenancy\Exceptions\PlanChangeRejectedException;
use App\Modules\Tenancy\Models\Plan;
use App\Modules\Tenancy\Registry\FeatureRegistry;
use Carbon\CarbonImmutable;
use Database\Seeders\BillingCatalogSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/*
 * The sales catalog's writers (billing-pricing-spec §2.3): items, their texts, dated prices and costs,
 * discount steps and plan compositions. Each is for platform staff with platform.billing.manage only,
 * writes one trail line in its transaction, and keeps the money rules: integer VND before tax, never
 * below the floor, never in the past, a rise for customers already on an item announced 15 days
 * ahead. A plan's sales item follows the plan (created with it, «Đang bán» and order mirrored), and a
 * composed plan's feature table is only ever what its components derive.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate audit_logs restart identity cascade');
    $admin->table('tenants')->update(['plan_id' => null]);
    deleteAllPlans();
    $admin->statement('truncate billing_discount_groups restart identity cascade');
    $admin->table('platform_settings')->where('group_name', 'billing')->delete();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    Cache::flush();
});

afterEach(function (): void {
    DB::connection('pgsql_admin')->table('tenants')->update(['plan_id' => null]);
    deleteAllPlans();
    DB::connection('pgsql_admin')->statement('truncate billing_discount_groups restart identity cascade');
    DB::connection('pgsql_admin')->table('platform_settings')->where('group_name', 'billing')->delete();
});

function bkStaff(): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole('billing'));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh();
}

/** The reason a catalog write is refused with, or null when it goes through. */
function bkRefusal(Closure $run): ?string
{
    try {
        $run();
    } catch (CatalogChangeRejected $e) {
        return $e->reason;
    }

    return null;
}

/**
 * A feature item with its Vietnamese name and what one unit grants.
 *
 * @param  array<string, bool|int>  $grants
 * @param  array<string, mixed>  $more
 */
function bkFeature(User $staff, string $code, array $grants = [], array $more = []): string
{
    return app(SaveItem::class)->create($staff, ['code' => $code, 'kind' => 'feature', 'text' => ['name' => 'Tính năng '.$code], 'grants' => $grants, ...$more]);
}

/**
 * A website base (composition_role `base`, «Nền website · chọn một»): a composition holds exactly one.
 * Set as install data, as the catalog's seeder and one-off set it.
 *
 * @param  array<string, bool|int>  $grants
 */
function bkBase(User $staff, string $code = 'feature.base', array $grants = []): string
{
    $base = bkFeature($staff, $code, $grants);
    DB::connection('pgsql_admin')->table('billing_items')->where('code', $base)->update(['composition_role' => 'base']);

    return $base;
}

/** A plan made the console's way (SavePlan), not on sale; returns its sales item's code. */
function bkPlan(string $name): string
{
    $plan = app(SavePlan::class)->handle(null, $name, false);

    return 'plan.'.$plan->key;
}

function bkItemId(string $code): int
{
    return (int) DB::table('billing_items')->where('code', $code)->value('id');
}

function bkPlanOf(string $code): Plan
{
    return Plan::query()->findOrFail(DB::table('billing_items')->where('code', $code)->value('plan_id'));
}

/** A price in force since an hour ago, written as install data (the privileged role may backdate). */
function bkPriceInForce(string $code, int $vnd, ?int $yearly = null): void
{
    DB::connection('pgsql_admin')->table('billing_item_prices')->insert([
        'item_id' => bkItemId($code), 'effective_from' => now()->subHour(), 'price_vnd' => $vnd, 'yearly_months' => $yearly,
    ]);
}

function bkCostInForce(string $code, int $vnd): void
{
    DB::connection('pgsql_admin')->table('billing_item_costs')->insert([
        'item_id' => bkItemId($code), 'effective_from' => now()->subHour(), 'cost_vnd' => $vnd,
    ]);
}

/** Waits until the clock has just turned a second, so what follows at once runs within one second. */
function bkNextSecond(): void
{
    usleep(1_000_000 - (int) CarbonImmutable::now()->format('u') + 20_000);
}

function bkCustomers(string $code, int $count): void
{
    DB::connection('pgsql_admin')->table('billing_item_counters')->where('item_id', bkItemId($code))->update(['active_count' => $count]);
}

it('refuses every catalog write to anyone without platform.billing.manage, writing nothing', function (): void {
    $staff = bkStaff();
    $feature = bkFeature($staff, 'feature.news');
    DB::table('billing_discount_groups')->insert(['key' => 'content_updates']);
    $plan = bkPlan('Cơ bản');
    $outsider = User::factory()->withAuthenticatorApp()->create();
    $support = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $support->assignRole('support'));
    app(PlatformAccess::class)->forgetMemo();
    $trail = AuditLog::query()->count();

    foreach ([$outsider, $support->fresh()] as $who) {
        $writes = [
            fn () => app(SaveItem::class)->create($who, ['code' => 'feature.other', 'kind' => 'feature', 'text' => ['name' => 'Khác']]),
            fn () => app(SaveItem::class)->update($who, $feature, ['is_sold' => true]),
            fn () => app(SaveItemText::class)->handle($who, $feature, 'vi', ['name' => 'Đổi tên']),
            fn () => app(SchedulePrice::class)->handle($who, $feature, ['price_vnd' => 10_000]),
            fn () => app(CancelScheduledPrice::class)->handle($who, $feature),
            fn () => app(RecordItemCost::class)->handle($who, $feature, 1_000),
            fn () => app(ScheduleDiscountRule::class)->handle($who, 'content_updates', 'quantity', 10, 500),
            fn () => app(CancelDiscountRule::class)->handle($who, 'content_updates', 'quantity', 10),
            fn () => app(SavePlanComposition::class)->handle($who, $plan, [$feature => 1]),
        ];
        foreach ($writes as $write) {
            expect($write)->toThrow(AuthorizationException::class);
        }
    }

    expect(DB::table('billing_items')->count())->toBe(2)
        ->and(DB::table('billing_item_prices')->count() + DB::table('billing_item_costs')->count() + DB::table('billing_discount_rules')->count())->toBe(0)
        ->and(DB::table('billing_plan_items')->count())->toBe(0)
        ->and(AuditLog::query()->count())->toBe($trail);
});

it('creates an item with its source text, a counter at 0 and no price, and keeps what it is', function (): void {
    $staff = bkStaff();
    $code = bkFeature($staff, 'feature.news', ['workflow.editorial' => true]);
    $id = bkItemId($code);

    expect(DB::table('billing_items')->where('id', $id)->first(['kind', 'recurrence', 'scope', 'is_sold']))
        ->toEqual((object) ['kind' => 'feature', 'recurrence' => 'monthly', 'scope' => 'site', 'is_sold' => false])
        ->and(DB::table('billing_item_translations')->where('item_id', $id)->first(['locale', 'name', 'status']))
        ->toEqual((object) ['locale' => 'vi', 'name' => 'Tính năng feature.news', 'status' => 'source'])
        ->and(DB::table('billing_item_counters')->where('item_id', $id)->value('active_count'))->toBe(0)
        ->and(DB::table('billing_item_grants')->where('item_id', $id)->pluck('value', 'feature_key')->all())->toBe(['workflow.editorial' => 'true'])
        ->and(DB::table('billing_item_prices')->where('item_id', $id)->exists())->toBeFalse()
        ->and(AuditLog::query()->where('action', 'billing.item.created')->value('meta'))->toMatchArray(['item' => 'feature.news', 'kind' => 'feature']);

    expect(bkRefusal(fn () => bkFeature($staff, 'feature.news')))->toBe('code_taken')
        ->and(bkRefusal(fn () => bkFeature($staff, 'FEATURE.NEWS')))->toBe('invalid')              // codes are lower case
        ->and(bkRefusal(fn () => bkFeature($staff, 'service.news')))->toBe('invalid')              // a feature's code says so
        ->and(bkRefusal(fn () => app(SaveItem::class)->create($staff, ['code' => 'plan.x', 'kind' => 'plan', 'text' => ['name' => 'X']])))->toBe('plan_items_follow_plans')
        ->and(bkRefusal(fn () => app(SaveItem::class)->create($staff, ['code' => 'feature.y', 'kind' => 'feature'])))->toBe('name_required')
        ->and(bkRefusal(fn () => app(SaveItem::class)->update($staff, $code, ['recurrence' => 'once'])))->toBe('identity_fixed')
        ->and(bkRefusal(fn () => app(SaveItem::class)->update($staff, $code, ['code' => 'feature.other'])))->toBe('identity_fixed')
        ->and(bkRefusal(fn () => app(SaveItem::class)->update($staff, $code, ['recurrence' => 'monthly', 'is_sold' => true])))->toBeNull()
        ->and(bkRefusal(fn () => app(SaveItem::class)->update($staff, $code, ['is_coming_soon' => true])))->toBe('coming_soon')
        ->and(bkRefusal(fn () => app(SaveItem::class)->update($staff, $code, ['ai_words_monthly' => 100])))->toBe('not_a_plan')
        ->and(bkRefusal(fn () => app(SaveItem::class)->update($staff, $code, ['grants' => ['Bad Key' => true]])))->toBe('invalid')
        ->and(DB::table('billing_items')->where('id', $id)->value('is_sold'))->toBeTrue();
});

it('never lets a sales item grant what staff give one website for free, new or changed', function (): void {
    $staff = bkStaff();
    $code = bkFeature($staff, 'feature.lang_more', ['locales.extra' => 1]);

    // a paid plan would write the gift key over what staff gave, and the languages bought would be lost
    expect(bkRefusal(fn () => bkFeature($staff, 'feature.lang_gift', ['locales.gift' => 1])))->toBe('gift_key')
        ->and(DB::table('billing_items')->where('code', 'feature.lang_gift')->exists())->toBeFalse()
        ->and(bkRefusal(fn () => app(SaveItem::class)->update($staff, $code, ['grants' => ['locales.extra' => 1, 'locales.gift' => 2]])))->toBe('gift_key')
        ->and(DB::table('billing_item_grants')->where('item_id', bkItemId($code))->pluck('value', 'feature_key')->all())->toBe(['locales.extra' => '1']);

    // the refusal names the key, for the words the pricing screen shows
    expect(fn () => app(SaveItem::class)->update($staff, $code, ['grants' => ['locales.gift' => 2]]))
        ->toThrow(fn (CatalogChangeRejected $e) => expect($e->details)->toBe(['key' => 'locales.gift']));
});

it('creates AI packs and service levels to their shape only', function (): void {
    $staff = bkStaff();
    $pack = ['kind' => 'ai_pack', 'book' => 'words', 'units' => 20_000, 'recurrence' => 'once', 'valid_months' => 12, 'text' => ['name' => '20.000 từ AI']];

    expect(bkRefusal(fn () => app(SaveItem::class)->create($staff, ['code' => 'ai.words.20k', ...$pack])))->toBeNull()
        ->and(DB::table('billing_items')->where('code', 'ai.words.20k')->value('scope'))->toBe('account')
        ->and(bkRefusal(fn () => app(SaveItem::class)->create($staff, ['code' => 'ai.words.x', ...$pack, 'valid_months' => null])))->toBe('invalid')
        ->and(bkRefusal(fn () => app(SaveItem::class)->create($staff, ['code' => 'ai.words.y', ...$pack, 'recurrence' => 'monthly'])))->toBe('invalid')
        ->and(bkRefusal(fn () => app(SaveItem::class)->create($staff, ['code' => 'feature.z', 'kind' => 'feature', 'units' => 3, 'text' => ['name' => 'Z']])))->toBe('invalid');

    app(SaveItem::class)->create($staff, ['code' => 'service.build', 'kind' => 'service', 'text' => ['name' => 'Làm website']]);
    expect(bkRefusal(fn () => app(SaveItem::class)->create($staff, ['code' => 'service.build.basic', 'kind' => 'service', 'parent' => 'service.build', 'text' => ['name' => 'Cơ bản']])))->toBeNull()
        ->and(bkRefusal(fn () => app(SaveItem::class)->create($staff, ['code' => 'service.build.deep', 'kind' => 'service', 'parent' => 'service.build.basic', 'text' => ['name' => 'Sâu']])))->toBe('not_a_service')
        ->and(bkRefusal(fn () => app(SaveItem::class)->create($staff, ['code' => 'feature.lvl', 'kind' => 'feature', 'parent' => 'service.build', 'text' => ['name' => 'Lv']])))->toBe('not_a_service')
        // a service with levels has no price of its own: «Từ» is its cheapest level
        ->and(bkRefusal(fn () => app(SchedulePrice::class)->handle($staff, 'service.build', ['price_vnd' => 1_000_000])))->toBe('has_levels');
});

it('keeps «Gợi ý chọn» on one item of a kind and leaves a plan item\'s «Đang bán» to its plan', function (): void {
    $staff = bkStaff();
    $a = bkFeature($staff, 'feature.a');
    $b = bkFeature($staff, 'feature.b');
    $plan = bkPlan('Cơ bản');

    app(SaveItem::class)->update($staff, $a, ['is_recommended' => true]);
    app(SaveItem::class)->update($staff, $b, ['is_recommended' => true]);
    app(SaveItem::class)->update($staff, $plan, ['is_recommended' => true]);

    expect(DB::table('billing_items')->where('is_recommended', true)->orderBy('code')->pluck('code')->all())->toBe(['feature.b', $plan])
        ->and(bkRefusal(fn () => app(SaveItem::class)->update($staff, $plan, ['is_sold' => true])))->toBe('plan_sale_follows_plan');
});

it('changes the discount group only while the item has no price in force', function (): void {
    $staff = bkStaff();
    DB::table('billing_discount_groups')->insert([['key' => 'content_updates'], ['key' => 'custom_pack']]);
    $code = app(SaveItem::class)->create($staff, ['code' => 'service.post', 'kind' => 'service', 'text' => ['name' => 'Đăng bài']]);

    expect(bkRefusal(fn () => app(SaveItem::class)->update($staff, $code, ['discount_group' => 'nope'])))->toBe('unknown_group')
        ->and(bkRefusal(fn () => app(SaveItem::class)->update($staff, $code, ['discount_group' => 'content_updates'])))->toBeNull();

    // a scheduled price is not in force yet: the group may still move
    app(SchedulePrice::class)->handle($staff, $code, ['price_vnd' => 50_000, 'effective_from' => now()->addDays(3)]);
    expect(bkRefusal(fn () => app(SaveItem::class)->update($staff, $code, ['discount_group' => 'custom_pack'])))->toBeNull();

    app(CancelScheduledPrice::class)->handle($staff, $code);
    bkPriceInForce($code, 50_000);

    expect(bkRefusal(fn () => app(SaveItem::class)->update($staff, $code, ['discount_group' => 'content_updates'])))->toBe('discount_group_locked')
        ->and(bkRefusal(fn () => app(SaveItem::class)->update($staff, $code, ['discount_group' => null])))->toBe('discount_group_locked')
        ->and(bkRefusal(fn () => app(SaveItem::class)->update($staff, $code, ['discount_group' => 'CUSTOM_PACK', 'sort_order' => 4])))->toBeNull()   // same group, any case
        ->and(DB::table('billing_items')->where('code', $code)->first(['discount_group', 'sort_order']))
        ->toEqual((object) ['discount_group' => 'custom_pack', 'sort_order' => 4]);
});

it('holds a plan\'s and a feature\'s texts to 40 and 90 characters only where staff edit them', function (): void {
    $staff = bkStaff();
    $feature = bkFeature($staff, 'feature.news');
    $id = bkItemId($feature);
    // a longer text copied from the canvas, as the seeder writes it
    DB::connection('pgsql_admin')->table('billing_item_translations')->where('item_id', $id)
        ->update(['name' => str_repeat('n', 60), 'fit' => str_repeat('f', 120)]);
    $save = fn (array $text, string $locale = 'vi') => fn () => app(SaveItemText::class)->handle($staff, $feature, $locale, $text);

    expect(bkRefusal($save(['benefits' => ['Một', 'Hai']])))->toBeNull()                                  // untouched texts are kept
        ->and(bkRefusal($save(['name' => str_repeat('n', 60), 'fit' => str_repeat('f', 120)])))->toBeNull()  // given back unchanged
        ->and(bkRefusal($save(['name' => str_repeat('m', 41)])))->toBe('name_too_long')
        ->and(bkRefusal($save(['fit' => str_repeat('g', 91)])))->toBe('fit_too_long')
        ->and(bkRefusal($save(['name' => '  '])))->toBe('name_required')
        ->and(bkRefusal($save(['benefits' => array_fill(0, 13, 'x')])))->toBe('benefits_count')
        ->and(bkRefusal($save(['name' => str_repeat('m', 40), 'fit' => str_repeat('g', 90)])))->toBeNull()
        ->and(DB::table('billing_item_translations')->where('item_id', $id)->first(['name', 'fit']))
        ->toEqual((object) ['name' => str_repeat('m', 40), 'fit' => str_repeat('g', 90)]);

    // a service's texts take the columns' own limits
    $service = app(SaveItem::class)->create($staff, ['code' => 'service.move', 'kind' => 'service', 'text' => ['name' => str_repeat('s', 80)]]);
    expect(bkRefusal(fn () => app(SaveItemText::class)->handle($staff, $service, 'vi', ['name' => str_repeat('s', 81)])))->toBe('name_too_long');

    // a plan lists 3 to 12 benefits
    $plan = bkPlan('Cơ bản');
    expect(bkRefusal(fn () => app(SaveItemText::class)->handle($staff, $plan, 'vi', ['benefits' => ['Một', 'Hai']])))->toBe('benefits_count')
        ->and(bkRefusal(fn () => app(SaveItemText::class)->handle($staff, $plan, 'vi', ['benefits' => ['Một', 'Hai', 'Ba']])))->toBeNull();
});

it('approves a translation staff write and sends approved ones back to review when the source changes', function (): void {
    $staff = bkStaff();
    $feature = bkFeature($staff, 'feature.news');
    $id = bkItemId($feature);

    app(SaveItemText::class)->handle($staff, $feature, 'en', ['name' => 'News', 'fit' => 'Companies that publish']);
    expect(DB::table('billing_item_translations')->where('item_id', $id)->where('locale', 'en')->first(['status', 'approved_by']))
        ->toEqual((object) ['status' => 'approved', 'approved_by' => $staff->id]);

    app(SaveItemText::class)->handle($staff, $feature, 'vi', ['name' => 'Tin tức']);
    expect(DB::table('billing_item_translations')->where('item_id', $id)->orderBy('locale')->pluck('status', 'locale')->all())
        ->toBe(['en' => 'ai_draft', 'vi' => 'source'])
        ->and(AuditLog::query()->where('action', 'billing.item.text_saved')->count())->toBe(2);
});

it('approves a translation waiting for review as it is stored, and only one that can go live', function (): void {
    $staff = bkStaff();
    $plan = bkPlan('Cơ bản');
    $id = bkItemId($plan);
    $admin = DB::connection('pgsql_admin');
    $admin->table('billing_item_translations')->insert([
        ['item_id' => $id, 'locale' => 'en', 'name' => 'Basic', 'benefits' => '{"One","Two","Three"}', 'status' => 'ai_draft'],
        ['item_id' => $id, 'locale' => 'ja', 'name' => 'ベーシック', 'benefits' => '{"一","二"}', 'status' => 'ai_draft'],
    ]);
    $status = fn (string $locale): ?string => DB::table('billing_item_translations')->where('item_id', $id)->where('locale', $locale)->value('status');

    app(SaveItemText::class)->approve($staff, $plan, 'en');
    expect(DB::table('billing_item_translations')->where('item_id', $id)->where('locale', 'en')->first(['name', 'status', 'approved_by']))
        ->toEqual((object) ['name' => 'Basic', 'status' => 'approved', 'approved_by' => $staff->id])
        ->and(AuditLog::query()->where('action', 'billing.item.text_approved')->count())->toBe(1);

    // a plan's translation with fewer than three benefits, the source text, a language with no text
    expect(bkRefusal(fn () => app(SaveItemText::class)->approve($staff, $plan, 'ja')))->toBe('benefits_count')
        ->and($status('ja'))->toBe('ai_draft')
        ->and(bkRefusal(fn () => app(SaveItemText::class)->approve($staff, $plan, 'vi')))->toBe('invalid')
        ->and(bkRefusal(fn () => app(SaveItemText::class)->approve($staff, $plan, 'zh')))->toBe('invalid')
        ->and(bkRefusal(fn () => app(SaveItemText::class)->approve($staff, 'plan.none', 'en')))->toBe('item_not_found');

    // approving again changes nothing; staff without billing.manage may not approve
    app(SaveItemText::class)->approve($staff, $plan, 'en');
    expect(AuditLog::query()->where('action', 'billing.item.text_approved')->count())->toBe(1);
    $other = User::factory()->create();
    expect(fn () => app(SaveItemText::class)->approve($other, $plan, 'ja'))->toThrow(AuthorizationException::class);
});

it('schedules a price from now on, one at a time, before tax and with its tax on the row', function (): void {
    $staff = bkStaff();
    $code = bkFeature($staff, 'feature.news');
    $schedule = fn (array $price) => fn () => app(SchedulePrice::class)->handle($staff, $code, $price);

    expect(bkRefusal($schedule(['price_vnd' => 50_000, 'effective_from' => now()->subHour()])))->toBe('past')
        ->and(bkRefusal($schedule(['price_vnd' => 50.5])))->toBe('invalid')                       // whole VND
        ->and(bkRefusal($schedule(['price_vnd' => -1])))->toBe('invalid')
        ->and(bkRefusal($schedule(['price_vnd' => 50_000, 'tax_code' => 'exempt', 'vat_rate_bp' => 1000])))->toBe('invalid')
        ->and(bkRefusal($schedule(['price_vnd' => 50_000, 'yearly_months' => 10])))->toBe('yearly_plan_only')
        ->and(bkRefusal($schedule(['price_vnd' => 50_000, 'effective_from' => now()->addDays(2), 'tax_code' => 'exempt', 'vat_rate_bp' => 0])))->toBeNull()
        ->and(bkRefusal($schedule(['price_vnd' => 60_000, 'effective_from' => now()->addDays(5)])))->toBe('schedule_pending')
        ->and(DB::table('billing_item_prices')->first(['price_vnd', 'tax_code', 'vat_rate_bp', 'apply_to', 'reason', 'created_by']))
        ->toEqual((object) ['price_vnd' => 50_000, 'tax_code' => 'exempt', 'vat_rate_bp' => 0, 'apply_to' => 'renewal', 'reason' => 'manual', 'created_by' => $staff->id])
        ->and(DB::table('platform_settings')->where('group_name', 'billing')->where('key', 'catalog_version')->value('value'))->toBe('{"version": 1}');

    expect(bkRefusal(fn () => app(CancelScheduledPrice::class)->handle($staff, $code)))->toBeNull()
        ->and(bkRefusal(fn () => app(CancelScheduledPrice::class)->handle($staff, $code)))->toBe('no_schedule')
        ->and(DB::table('billing_item_prices')->whereNotNull('cancelled_at')->value('cancelled_by'))->toBe($staff->id)
        ->and(DB::table('platform_settings')->where('group_name', 'billing')->where('key', 'catalog_version')->value('value'))->toBe('{"version": 2}')
        ->and(AuditLog::query()->whereIn('action', ['billing.price.scheduled', 'billing.price.cancelled'])->count())->toBe(2);

    // a price in force is never cancelled
    bkPriceInForce($code, 40_000);
    expect(bkRefusal(fn () => app(CancelScheduledPrice::class)->handle($staff, $code)))->toBe('no_schedule');
});

it('refuses a price under the floor, monthly and as the yearly price per month, and records the floor', function (): void {
    $staff = bkStaff();
    $code = bkFeature($staff, 'feature.news');

    // no cost recorded: no floor («Không áp dụng»)
    expect(app(PriceFloor::class)->floorFor($code, CarbonImmutable::now()))->toBeNull();

    app(RecordItemCost::class)->handle($staff, $code, 50_000);
    expect(app(PriceFloor::class)->floorFor($code, CarbonImmutable::now()))->toBe(50_000)
        ->and(bkRefusal(fn () => app(SchedulePrice::class)->handle($staff, $code, ['price_vnd' => 49_999])))->toBe('below_floor')
        ->and(bkRefusal(fn () => app(SchedulePrice::class)->handle($staff, $code, ['price_vnd' => 50_000])))->toBeNull()
        ->and(DB::table('billing_item_prices')->value('floor_vnd'))->toBe(50_000);

    // an AI pack's floor is its worst cost × 1.5, rounded up
    $pack = app(SaveItem::class)->create($staff, ['code' => 'ai.words.ws', 'kind' => 'ai_pack', 'book' => 'words', 'units' => 20_000, 'text' => ['name' => 'Gói từ']]);
    bkCostInForce($pack, 21_201);
    expect(app(PriceFloor::class)->floorFor($pack, CarbonImmutable::now()))->toBe(31_802);

    // a plan: components' cost × qty + the features in every plan + its own AI cost × 1.5; a yearly
    // price counted per month must stay above it too
    $users = bkFeature($staff, 'feature.users', ['users.max' => 2]);
    $track = bkFeature($staff, 'feature.track', ['tracking.server_side' => true], ['is_included_everywhere' => true]);
    $base = bkBase($staff);                                                                      // no cost: counts 0
    $plan = bkPlan('Cơ bản');
    bkPriceInForce($base, 0);
    bkPriceInForce($users, 100_000);
    bkCostInForce($users, 10_000);
    bkCostInForce($track, 3_000);
    bkCostInForce($plan, 20_000);
    app(SavePlanComposition::class)->handle($staff, $plan, [$base => 1, $users => 3]);
    expect(app(PriceFloor::class)->floorFor($plan, CarbonImmutable::now()))->toBe(30_000 + 3_000 + 30_000)
        ->and(bkRefusal(fn () => app(SchedulePrice::class)->handle($staff, $plan, ['price_vnd' => 70_000, 'yearly_months' => 10])))->toBe('below_floor')
        ->and(bkRefusal(fn () => app(SchedulePrice::class)->handle($staff, $plan, ['price_vnd' => 76_000, 'yearly_months' => 10])))->toBeNull();

    // a free plan is given away
    DB::connection('pgsql_admin')->table('plans')->where('id', bkPlanOf($plan)->id)->update(['is_free' => true]);
    expect(app(PriceFloor::class)->floorFor($plan, CarbonImmutable::now()))->toBeNull()
        ->and(bkRefusal(fn () => app(RecordItemCost::class)->handle($staff, $code, 1, now()->subHour())))->toBe('past')
        ->and(bkRefusal(fn () => app(RecordItemCost::class)->handle($staff, $code, -1)))->toBe('invalid');
});

it('asks 15 days notice for a rise on an item customers are on, and none for a cut or new buyers', function (): void {
    $staff = bkStaff();
    $code = bkFeature($staff, 'feature.news');
    bkPriceInForce($code, 100_000);
    $schedule = fn (array $price) => fn () => app(SchedulePrice::class)->handle($staff, $code, $price);

    // nobody on it yet: a rise may start now
    expect(bkRefusal($schedule(['price_vnd' => 120_000, 'effective_from' => now()->addDays(3)])))->toBeNull();
    app(CancelScheduledPrice::class)->handle($staff, $code);

    bkCustomers($code, 3);
    expect(bkRefusal($schedule(['price_vnd' => 120_000, 'effective_from' => now()->addDays(14)])))->toBe('notice')
        ->and(bkRefusal($schedule(['price_vnd' => 120_000, 'effective_from' => now()->addDays(15)->addMinute()])))->toBeNull()
        ->and(DB::table('billing_item_prices')->whereNull('cancelled_at')->where('price_vnd', 120_000)->value('notice_days'))->toBe(15);
    app(CancelScheduledPrice::class)->handle($staff, $code);

    expect(bkRefusal($schedule(['price_vnd' => 90_000])))->toBeNull()                          // a cut: today
        ->and(DB::table('billing_item_prices')->where('price_vnd', 90_000)->value('notice_days'))->toBeNull();

    $other = bkFeature($staff, 'feature.other');
    bkPriceInForce($other, 100_000);
    bkCustomers($other, 1);
    expect(bkRefusal(fn () => app(SchedulePrice::class)->handle($staff, $other, ['price_vnd' => 150_000, 'apply_to' => 'new_only'])))->toBeNull();

    // the notice is a platform setting
    DB::table('platform_settings')->insert(['group_name' => 'billing', 'key' => 'price_increase_notice_days', 'value' => '{"days": 30}', 'created_at' => now(), 'updated_at' => now()]);
    $third = bkFeature($staff, 'feature.third');
    bkPriceInForce($third, 100_000);
    bkCustomers($third, 1);
    expect(bkRefusal(fn () => app(SchedulePrice::class)->handle($staff, $third, ['price_vnd' => 110_000, 'effective_from' => now()->addDays(20)])))->toBe('notice');
});

it('asks notice for a plan rise when a live website is on the plan, even before the nightly recount', function (): void {
    $staff = bkStaff();
    $plan = bkPlan('Cơ bản');
    bkPriceInForce($plan, 200_000, 10);
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['plan_id' => bkPlanOf($plan)->id]);

    expect(DB::table('billing_item_counters')->where('item_id', bkItemId($plan))->value('active_count'))->toBe(0)
        ->and(bkRefusal(fn () => app(SchedulePrice::class)->handle($staff, $plan, ['price_vnd' => 210_000, 'yearly_months' => 10])))->toBe('notice')
        // the same monthly price with fewer months free is a rise of the yearly price
        ->and(bkRefusal(fn () => app(SchedulePrice::class)->handle($staff, $plan, ['price_vnd' => 200_000, 'yearly_months' => 11])))->toBe('notice')
        ->and(bkRefusal(fn () => app(SchedulePrice::class)->handle($staff, $plan, ['price_vnd' => 190_000, 'yearly_months' => 10])))->toBeNull();
});

it('prices a plan of several features below buying them one by one, with a warning outside 10–35%', function (): void {
    $staff = bkStaff();
    $a = bkBase($staff, 'feature.a', ['users.max' => 1]);
    $b = bkFeature($staff, 'feature.b', ['custom_domains.max' => 1]);
    $plan = bkPlan('Cơ bản');
    app(SavePlanComposition::class)->handle($staff, $plan, [$a => 1, $b => 2]);
    bkPriceInForce($a, 100_000);

    expect(bkRefusal(fn () => app(SchedulePrice::class)->handle($staff, $plan, ['price_vnd' => 150_000])))->toBe('components_unpriced');

    bkPriceInForce($b, 40_000);                                                                  // retail 100k + 2 × 40k = 180k
    expect(bkRefusal(fn () => app(SchedulePrice::class)->handle($staff, $plan, ['price_vnd' => 180_000])))->toBe('not_below_retail')
        ->and(app(SchedulePrice::class)->handle($staff, $plan, ['price_vnd' => 170_000, 'effective_from' => now()->addDay()])['warnings'])->toBe(['discount_outside_range']);
    app(CancelScheduledPrice::class)->handle($staff, $plan);
    expect(app(SchedulePrice::class)->handle($staff, $plan, ['price_vnd' => 150_000])['warnings'])->toBe([]);

    // a plan of a single feature line may cost what the feature costs
    $single = bkPlan('Một tính năng');
    app(SavePlanComposition::class)->handle($staff, $single, [$a => 1]);
    expect(bkRefusal(fn () => app(SchedulePrice::class)->handle($staff, $single, ['price_vnd' => 100_000])))->toBeNull();
});

it('derives a plan\'s features from its components, the features in every plan, its AI and its own grants', function (): void {
    $staff = bkStaff();
    $users = bkFeature($staff, 'feature.users', ['users.max' => 2, 'workflow.editorial' => true, 'media.storage_mb' => 1000]);
    $lang = bkFeature($staff, 'feature.lang', ['locales.extra' => 1]);
    $seo = bkBase($staff, 'feature.seo');                                                        // the website base, grants nothing
    bkFeature($staff, 'feature.track', ['tracking.server_side' => true], ['is_included_everywhere' => true]);
    $plan = bkPlan('Doanh nghiệp');
    // the plan item's included AI words and images become the plan's two AI limits
    app(SaveItem::class)->update($staff, $plan, ['ai_words_monthly' => 5000, 'ai_images_monthly' => 8, 'grants' => ['media.storage_mb' => 300]]);

    $table = app(SavePlanComposition::class)->handle($staff, $plan, [$users => 3, $lang => 2, $seo => 1]);

    $expected = ['ai.images_monthly' => 8, 'ai.quota_per_website' => true, 'ai.words_monthly' => 5000, 'locales.max' => 3, 'media.storage_mb' => 300, 'tracking.server_side' => true, 'users.max' => 6, 'workflow.editorial' => true];
    expect($table)->toBe($expected)
        ->and(DB::table('plan_features')->where('plan_id', bkPlanOf($plan)->id)->orderBy('feature_key')->pluck('value', 'feature_key')->all())
        ->toBe(['ai.images_monthly' => '8', 'ai.quota_per_website' => 'true', 'ai.words_monthly' => '5000', 'locales.max' => '3', 'media.storage_mb' => '300', 'tracking.server_side' => 'true', 'users.max' => '6', 'workflow.editorial' => 'true'])
        ->and(AuditLog::query()->where('action', 'billing.plan.composition_saved')->value('meta'))->toMatchArray(['plan' => $plan, 'features' => $expected]);

    // a component dropped from the list is no longer part of the plan
    expect(app(SavePlanComposition::class)->handle($staff, $plan, [$seo => 1, $users => 1]))
        ->toBe(['ai.images_monthly' => 8, 'ai.quota_per_website' => true, 'ai.words_monthly' => 5000, 'media.storage_mb' => 300, 'tracking.server_side' => true, 'users.max' => 2, 'workflow.editorial' => true]);

    // a change to what a component grants reaches every plan made of it, in the same save
    app(SaveItem::class)->update($staff, $users, ['grants' => ['users.max' => 4]]);
    expect(DB::table('plan_features')->where('plan_id', bkPlanOf($plan)->id)->orderBy('feature_key')->pluck('value', 'feature_key')->all())
        ->toBe(['ai.images_monthly' => '8', 'ai.quota_per_website' => 'true', 'ai.words_monthly' => '5000', 'media.storage_mb' => '300', 'tracking.server_side' => 'true', 'users.max' => '4']);

    expect(bkRefusal(fn () => app(SavePlanComposition::class)->handle($staff, $plan, ['feature.track' => 1])))->toBe('not_a_feature')   // in every plan already
        ->and(bkRefusal(fn () => app(SavePlanComposition::class)->handle($staff, $plan, ['feature.none' => 1])))->toBe('not_a_feature')
        ->and(bkRefusal(fn () => app(SavePlanComposition::class)->handle($staff, $plan, [$users => 21])))->toBe('invalid')
        ->and(bkRefusal(fn () => app(SavePlanComposition::class)->handle($staff, $users, [$lang => 1])))->toBe('not_a_plan')
        ->and(bkRefusal(fn () => app(SaveItem::class)->update($staff, $users, ['is_included_everywhere' => true])))->toBe('in_plans');
});

it('takes a count up to the most a feature\'s limit holds and refuses a larger one, writing nothing', function (): void {
    $staff = bkStaff();
    $max = FeatureRegistry::LIMIT_MAX;
    $plan = bkPlan('Gói rộng');
    app(SaveItem::class)->update($staff, $plan, ['ai_words_monthly' => $max, 'grants' => ['media.storage_mb' => $max]]);
    expect(bkPlanOf($plan)->features()->pluck('value', 'feature_key')->all())->toMatchArray(['ai.words_monthly' => $max, 'media.storage_mb' => $max]);

    $refused = function (Closure $run): array {
        try {
            $run();
        } catch (CatalogChangeRejected $e) {
            return [$e->reason, $e->details['field'] ?? null];
        }

        return [null, null];
    };
    $pack = fn (string $code, int $units) => app(SaveItem::class)->create($staff, ['code' => $code, 'kind' => 'ai_pack', 'book' => 'words', 'units' => $units, 'text' => ['name' => 'Gói từ']]);
    expect($refused(fn () => app(SaveItem::class)->update($staff, $plan, ['ai_words_monthly' => $max + 1])))->toBe(['invalid', 'ai_words_monthly'])
        ->and($refused(fn () => app(SaveItem::class)->update($staff, $plan, ['ai_images_monthly' => $max + 1])))->toBe(['invalid', 'ai_images_monthly'])
        ->and($refused(fn () => app(SaveItem::class)->update($staff, $plan, ['grants' => ['media.storage_mb' => $max + 1]])))->toBe(['invalid', 'grants'])
        ->and($refused(fn () => $pack('ai.words.over', $max + 1)))->toBe(['invalid', 'units'])
        ->and($refused(fn () => $pack('ai.words.most', $max)))->toBe([null, null])
        ->and(DB::table('billing_items')->where('code', 'ai.words.over')->exists())->toBeFalse();

    // the plan can still be changed
    app(SaveItem::class)->update($staff, $plan, ['ai_words_monthly' => 5000]);
    expect(bkPlanOf($plan)->features()->pluck('value', 'feature_key')->all())->toMatchArray(['ai.words_monthly' => 5000, 'media.storage_mb' => $max]);
});

it('refuses a plan whose components add up to more than a feature\'s limit holds, keeping the plan as it was', function (): void {
    $staff = bkStaff();
    $half = intdiv(FeatureRegistry::LIMIT_MAX, 2) + 1;
    $base = bkBase($staff);
    $room = bkFeature($staff, 'feature.room', ['media.storage_mb' => $half]);
    $plan = bkPlan('Gói cộng');
    app(SavePlanComposition::class)->handle($staff, $plan, [$base => 1, $room => 1]);
    $stored = fn (): array => bkPlanOf($plan)->features()->pluck('value', 'feature_key')->all();
    $before = $stored();
    expect($before)->toMatchArray(['media.storage_mb' => $half]);

    expect(bkRefusal(fn () => app(SavePlanComposition::class)->handle($staff, $plan, [$base => 1, $room => 2])))->toBe('wrong_kind')
        ->and($stored())->toBe($before)
        ->and((int) DB::table('billing_plan_items')->where('plan_item_id', bkItemId($plan))->where('feature_item_id', bkItemId($room))->value('qty'))->toBe(1);
});

it('makes a plan built from the catalog count its AI per website, and the free trial once per customer', function (): void {
    $staff = bkStaff();
    $users = bkBase($staff, 'feature.users', ['users.max' => 2]);
    $biz = bkPlan('Doanh nghiệp');
    $trial = bkPlan('Dùng thử');
    DB::connection('pgsql_admin')->table('plans')->where('id', bkPlanOf($trial)->id)->update(['is_free' => true]);
    // a grant on the plan item cannot turn it around: the catalog sets it last
    app(SaveItem::class)->update($staff, $trial, ['ai_words_monthly' => 2000, 'grants' => ['media.storage_mb' => 300]]);

    $bizTable = app(SavePlanComposition::class)->handle($staff, $biz, [$users => 1]);
    $trialTable = app(SavePlanComposition::class)->handle($staff, $trial, [$users => 1]);

    expect($bizTable[FeatureRegistry::AI_PER_WEBSITE] ?? null)->toBeTrue()
        ->and($trialTable[FeatureRegistry::AI_PER_WEBSITE] ?? null)->toBeFalse()
        ->and(PlanComposition::stored(bkPlanOf($biz)->id)[FeatureRegistry::AI_PER_WEBSITE] ?? null)->toBeTrue()
        ->and(PlanComposition::stored(bkPlanOf($trial)->id)[FeatureRegistry::AI_PER_WEBSITE] ?? null)->toBeFalse()
        // it is never sold: neither a plan nor a feature grants it
        ->and(bkRefusal(fn () => app(SaveItem::class)->update($staff, $biz, ['grants' => [FeatureRegistry::AI_PER_WEBSITE => false]])))->toBe('unknown_feature')
        ->and(bkRefusal(fn () => app(SaveItem::class)->update($staff, $users, ['grants' => ['users.max' => 2, FeatureRegistry::AI_PER_WEBSITE => false]])))->toBe('unknown_feature')
        ->and(PlanComposition::stored(bkPlanOf($biz)->id)[FeatureRegistry::AI_PER_WEBSITE] ?? null)->toBeTrue();
});

it('refuses a composition that grants a key the registry does not know yet, writing nothing', function (): void {
    $staff = bkStaff();
    $users = bkBase($staff, 'feature.users', ['users.max' => 2]);
    $blog = bkFeature($staff, 'feature.blog', ['sections.blog' => true]);
    $plan = bkPlan('Cơ bản');
    app(SavePlanComposition::class)->handle($staff, $plan, [$users => 1]);

    try {
        app(SavePlanComposition::class)->handle($staff, $plan, [$users => 1, $blog => 1]);
        $this->fail('The unknown key was accepted.');
    } catch (CatalogChangeRejected $e) {
        expect($e->reason)->toBe('unknown_feature')->and($e->details)->toBe(['keys' => ['sections.blog']]);
    }

    expect(DB::table('billing_plan_items')->where('plan_item_id', bkItemId($plan))->count())->toBe(1)
        ->and(DB::table('plan_features')->where('plan_id', bkPlanOf($plan)->id)->pluck('value', 'feature_key')->all())->toBe(['ai.quota_per_website' => 'true', 'users.max' => '2'])
        // a key no plan may carry, given straight on a plan
        ->and(bkRefusal(fn () => app(SaveItem::class)->update($staff, $plan, ['grants' => ['redirects.external' => true]])))->toBe('unknown_feature');
});

it('keeps a plan\'s sales item in step with the plan: made with it, on sale and in order with it', function (): void {
    $staff = bkStaff();
    $plans = app(PlatformPlans::class);
    $basic = $plans->create($staff, 'Cơ bản', false);
    $pro = $plans->create($staff, 'Chuyên nghiệp', true);

    $items = fn (): array => DB::table('billing_items')->orderBy('sort_order')->get(['code', 'kind', 'plan_id', 'is_sold', 'sort_order', 'recurrence', 'scope'])
        ->map(fn (object $row): array => (array) $row)->all();
    expect($items())->toBe([
        ['code' => 'plan.'.$basic->key, 'kind' => 'plan', 'plan_id' => $basic->id, 'is_sold' => false, 'sort_order' => $basic->sort_order, 'recurrence' => 'monthly', 'scope' => 'site'],
        ['code' => 'plan.'.$pro->key, 'kind' => 'plan', 'plan_id' => $pro->id, 'is_sold' => true, 'sort_order' => $pro->sort_order, 'recurrence' => 'monthly', 'scope' => 'site'],
    ])
        ->and(DB::table('billing_item_translations')->where('item_id', bkItemId('plan.'.$pro->key))->first(['locale', 'name', 'status']))
        ->toEqual((object) ['locale' => 'vi', 'name' => 'Chuyên nghiệp', 'status' => 'source'])
        ->and(DB::table('billing_item_counters')->where('item_id', bkItemId('plan.'.$pro->key))->value('active_count'))->toBe(0);

    $plans->update($staff, $basic->fresh(), 'Cơ bản', true);
    $plans->update($staff, $pro->fresh(), 'Chuyên nghiệp', false);
    app(ReorderPlans::class)->handle([$pro->id, $basic->id]);

    expect(DB::table('billing_items')->orderBy('sort_order')->pluck('is_sold', 'code')->all())
        ->toBe(['plan.'.$pro->key => false, 'plan.'.$basic->key => true])
        ->and(DB::table('billing_items')->orderBy('sort_order')->pluck('sort_order')->all())->toBe([1, 2]);
});

it('puts a composed plan on sale only once its features are what its components derive', function (): void {
    $staff = bkStaff();
    $users = bkBase($staff, 'feature.users', ['users.max' => 2]);
    $orders = bkFeature($staff, 'feature.orders', ['users.max' => 1], ['is_coming_soon' => true]);
    $code = bkPlan('Cơ bản');
    $planItem = bkItemId($code);
    // components written straight in, as the seeder does: the plan's table is not derived yet
    DB::connection('pgsql_admin')->table('billing_plan_items')->insert(['plan_item_id' => $planItem, 'feature_item_id' => bkItemId($users), 'qty' => 1]);

    expect(fn () => app(PlatformPlans::class)->update($staff, bkPlanOf($code), 'Cơ bản', true))
        ->toThrow(PlanChangeRejectedException::class, 'plan_not_ready')
        ->and(bkPlanOf($code)->is_active)->toBeFalse()
        ->and(DB::table('billing_items')->where('id', $planItem)->value('is_sold'))->toBeFalse();

    app(SavePlanComposition::class)->handle($staff, $code, [$users => 1, $orders => 1]);
    expect(fn () => app(PlatformPlans::class)->update($staff, bkPlanOf($code), 'Cơ bản', true))
        ->toThrow(PlanChangeRejectedException::class, 'plan_not_ready');                         // a component is coming soon

    app(SavePlanComposition::class)->handle($staff, $code, [$users => 1]);
    app(PlatformPlans::class)->update($staff, bkPlanOf($code), 'Cơ bản', true);
    expect(bkPlanOf($code)->is_active)->toBeTrue()
        ->and(DB::table('billing_items')->where('id', $planItem)->value('is_sold'))->toBeTrue();

    // its table is never edited by hand any more; a plan the catalog did not compose still is
    expect(fn () => app(PlatformPlans::class)->setFeatures($staff, bkPlanOf($code), ['users.max' => 50]))
        ->toThrow(FeatureChangeRejectedException::class, 'plan_composed')
        ->and(DB::table('plan_features')->where('plan_id', bkPlanOf($code)->id)->pluck('value', 'feature_key')->all())->toBe(['ai.quota_per_website' => 'true', 'users.max' => '2']);

    $plain = app(PlatformPlans::class)->create($staff, 'Thủ công', true);
    app(PlatformPlans::class)->setFeatures($staff, $plain, ['users.max' => 50]);
    expect(DB::table('plan_features')->where('plan_id', $plain->id)->value('value'))->toBe('50');
});

it('schedules and cancels a discount step, with notice when it lowers the discount of a group customers are in', function (): void {
    $staff = bkStaff();
    DB::table('billing_discount_groups')->insert(['key' => 'content_updates']);
    $post = app(SaveItem::class)->create($staff, ['code' => 'service.post', 'kind' => 'service', 'discount_group' => 'content_updates', 'text' => ['name' => 'Đăng bài']]);
    $rule = app(ScheduleDiscountRule::class);

    expect(bkRefusal(fn () => $rule->handle($staff, 'nope', 'quantity', 10, 500)))->toBe('unknown_group')
        ->and(bkRefusal(fn () => $rule->handle($staff, 'content_updates', 'volume', 10, 500)))->toBe('invalid')
        ->and(bkRefusal(fn () => $rule->handle($staff, 'content_updates', 'quantity', 10, 5001)))->toBe('invalid')
        ->and(bkRefusal(fn () => $rule->handle($staff, 'content_updates', 'cap', 5, 1500)))->toBe('invalid')
        ->and(bkRefusal(fn () => $rule->handle($staff, 'content_updates', 'quantity', 10, 500, now()->subHour())))->toBe('past')
        ->and(bkRefusal(fn () => $rule->handle($staff, 'content_updates', 'quantity', 10, 500, now()->addDay())))->toBeNull()
        ->and(bkRefusal(fn () => $rule->handle($staff, 'content_updates', 'quantity', 10, 600, now()->addDays(2))))->toBe('schedule_pending')
        ->and(bkRefusal(fn () => app(CancelDiscountRule::class)->handle($staff, 'content_updates', 'quantity', 10)))->toBeNull()
        ->and(bkRefusal(fn () => app(CancelDiscountRule::class)->handle($staff, 'content_updates', 'quantity', 10)))->toBe('no_schedule')
        ->and(DB::table('platform_settings')->where('group_name', 'billing')->where('key', 'catalog_version')->value('value'))->toBe('{"version": 2}');

    DB::connection('pgsql_admin')->table('billing_discount_rules')->insert(['group_key' => 'content_updates', 'basis' => 'quantity', 'min_value' => 10, 'discount_bp' => 500, 'effective_from' => now()->subDay()]);
    bkCustomers($post, 2);

    expect(bkRefusal(fn () => $rule->handle($staff, 'content_updates', 'quantity', 10, 300, now()->addDays(3))))->toBe('notice')
        ->and(bkRefusal(fn () => $rule->handle($staff, 'content_updates', 'quantity', 10, 300, now()->addDays(3), 'new_only')))->toBeNull()
        ->and(bkRefusal(fn () => app(CancelDiscountRule::class)->handle($staff, 'content_updates', 'quantity', 10)))->toBeNull()
        ->and(bkRefusal(fn () => $rule->handle($staff, 'content_updates', 'quantity', 10, 800)))->toBeNull()                   // a larger discount: today
        ->and(bkRefusal(fn () => $rule->handle($staff, 'content_updates', 'quantity', 30, 1000)))->toBe('notice')              // a new step: with notice
        ->and(bkRefusal(fn () => $rule->handle($staff, 'content_updates', 'quantity', 30, 1000, now()->addDays(15)->addMinute())))->toBeNull()
        ->and(AuditLog::query()->where('action', 'billing.discount.scheduled')->count())->toBe(4);
});

it('saves a composition in the same number of queries whatever its number of components and keys', function (): void {
    $staff = bkStaff();
    $codes = [];
    // each component grants a key of its own, so the plan's table grows with them
    foreach (['users.max' => 1, 'sites.max' => 1, 'media.storage_mb' => 100, 'custom_domains.max' => 1, 'mail.platform_daily' => 10, 'workflow.editorial' => true] as $key => $value) {
        $codes[] = bkFeature($staff, 'feature.'.str_replace(['.', '_'], '', $key), [$key => $value]);
    }
    $base = bkBase($staff);
    $plan = bkPlan('Cơ bản');
    app(SavePlanComposition::class)->handle($staff, $plan, []);

    $one = countQueries(fn () => app(SavePlanComposition::class)->handle($staff, $plan, [$base => 1, $codes[0] => 1]));
    $six = countQueries(fn () => app(SavePlanComposition::class)->handle($staff, $plan, [$base => 1, ...array_fill_keys($codes, 1)]));

    // six keys and the plan's AI per-website switch
    expect(DB::table('plan_features')->where('plan_id', bkPlanOf($plan)->id)->count())->toBe(7)
        ->and($six)->toBe($one)->and($six)->toBeLessThanOrEqual(30);

    // so does a plan price checked against its components' retail prices
    bkPriceInForce($base, 0);
    foreach ($codes as $code) {
        bkPriceInForce($code, 10_000);
    }
    expect(countQueries(fn () => app(SchedulePrice::class)->handle($staff, $plan, ['price_vnd' => 50_000])))->toBeLessThanOrEqual(20);
});

it('re-derives the plans made of a feature in the same number of queries whatever the number of keys it grants', function (): void {
    $staff = bkStaff();
    $f = bkBase($staff, 'feature.f', ['users.max' => 1]);
    foreach (['Một', 'Hai', 'Ba'] as $name) {
        app(SavePlanComposition::class)->handle($staff, bkPlan($name), [$f => 1]);
    }

    $one = countQueries(fn () => app(SaveItem::class)->update($staff, $f, ['grants' => ['users.max' => 2]]));
    // every key raised, none under what a plan gives without it (the registry's default)
    $six = countQueries(fn () => app(SaveItem::class)->update($staff, $f, ['grants' => [
        'users.max' => 3, 'sites.max' => 2, 'media.storage_mb' => 600, 'custom_domains.max' => 2, 'mail.platform_daily' => 40, 'workflow.editorial' => true,
    ]]));

    // three plans of six keys and their AI per-website switch
    expect(DB::table('plan_features')->count())->toBe(21)
        ->and($six)->toBe($one);
});

it('tells a rise from the price customers renew at, never from a price for new buyers only', function (): void {
    $staff = bkStaff();
    $code = bkFeature($staff, 'feature.news');
    bkPriceInForce($code, 300_000);                                                              // renewal
    DB::connection('pgsql_admin')->table('billing_item_prices')->insert([
        'item_id' => bkItemId($code), 'effective_from' => now()->subMinutes(30), 'price_vnd' => 600_000, 'apply_to' => 'new_only',
    ]);
    bkCustomers($code, 2);

    // 300k → 500k for the customers already on it is a rise, though the newest row says 600k
    expect(bkRefusal(fn () => app(SchedulePrice::class)->handle($staff, $code, ['price_vnd' => 500_000])))->toBe('notice')
        ->and(bkRefusal(fn () => app(SchedulePrice::class)->handle($staff, $code, ['price_vnd' => 500_000, 'effective_from' => now()->addDays(15)->addMinute()])))->toBeNull()
        ->and(DB::table('billing_item_prices')->where('price_vnd', 500_000)->value('notice_days'))->toBe(15)
        ->and(AuditLog::query()->where('action', 'billing.price.scheduled')->value('meta'))->toMatchArray(['was_vnd' => 300_000]);
});

it('tells a smaller discount from the step customers renew with, never from a step for new buyers only', function (): void {
    $staff = bkStaff();
    DB::table('billing_discount_groups')->insert(['key' => 'content_updates']);
    $post = app(SaveItem::class)->create($staff, ['code' => 'service.post', 'kind' => 'service', 'discount_group' => 'content_updates', 'text' => ['name' => 'Đăng bài']]);
    bkCustomers($post, 2);
    $admin = DB::connection('pgsql_admin')->table('billing_discount_rules');
    $admin->insert(['group_key' => 'content_updates', 'basis' => 'quantity', 'min_value' => 10, 'discount_bp' => 1000, 'effective_from' => now()->subDay()]);
    $admin->insert(['group_key' => 'content_updates', 'basis' => 'quantity', 'min_value' => 10, 'discount_bp' => 500, 'effective_from' => now()->subHour(), 'apply_to' => 'new_only']);

    expect(bkRefusal(fn () => app(ScheduleDiscountRule::class)->handle($staff, 'content_updates', 'quantity', 10, 500)))->toBe('notice')
        ->and(bkRefusal(fn () => app(ScheduleDiscountRule::class)->handle($staff, 'content_updates', 'quantity', 10, 500, now()->addDays(15)->addMinute())))->toBeNull();
});

it('asks notice when a step offered to new buyers only is extended to those who renew', function (): void {
    $staff = bkStaff();
    DB::table('billing_discount_groups')->insert(['key' => 'content_updates']);
    $post = app(SaveItem::class)->create($staff, ['code' => 'service.post', 'kind' => 'service', 'discount_group' => 'content_updates', 'text' => ['name' => 'Đăng bài']]);
    bkCustomers($post, 2);
    $admin = DB::connection('pgsql_admin')->table('billing_discount_rules');
    $admin->insert(['group_key' => 'content_updates', 'basis' => 'quantity', 'min_value' => 10, 'discount_bp' => 500, 'effective_from' => now()->subDay()]);
    $admin->insert(['group_key' => 'content_updates', 'basis' => 'quantity', 'min_value' => 30, 'discount_bp' => 300, 'effective_from' => now()->subHour(), 'apply_to' => 'new_only']);

    // those who renew at 30 or more hold 5% from the step at 10; a 3% step at 30 for them is a cut, though new buyers have it
    expect(bkRefusal(fn () => app(ScheduleDiscountRule::class)->handle($staff, 'content_updates', 'quantity', 30, 300)))->toBe('notice')
        ->and(bkRefusal(fn () => app(ScheduleDiscountRule::class)->handle($staff, 'content_updates', 'quantity', 30, 300, now()->addDays(15)->addMinute())))->toBeNull();
});

it('tells a rise from the lowest price a customer may hold, one bought for new buyers only included', function (): void {
    $staff = bkStaff();
    $code = bkFeature($staff, 'feature.news');
    $admin = DB::connection('pgsql_admin')->table('billing_item_prices');
    $admin->insert(['item_id' => bkItemId($code), 'effective_from' => now()->subHours(2), 'price_vnd' => 600_000]);                          // renewal
    $admin->insert(['item_id' => bkItemId($code), 'effective_from' => now()->subHour(), 'price_vnd' => 300_000, 'apply_to' => 'new_only']);
    bkCustomers($code, 2);

    // those who bought at 300k move to the next renewal row: 500k is a rise for them, though below 600k
    expect(bkRefusal(fn () => app(SchedulePrice::class)->handle($staff, $code, ['price_vnd' => 500_000])))->toBe('notice')
        ->and(bkRefusal(fn () => app(SchedulePrice::class)->handle($staff, $code, ['price_vnd' => 300_000])))->toBeNull()
        ->and(DB::table('billing_item_prices')->where('price_vnd', 300_000)->where('apply_to', 'renewal')->value('notice_days'))->toBeNull();

    // the yearly price too: the lowest yearly price a customer may hold
    $plan = bkPlan('Cơ bản');
    $admin->insert(['item_id' => bkItemId($plan), 'effective_from' => now()->subHours(2), 'price_vnd' => 200_000, 'yearly_months' => 12]);
    $admin->insert(['item_id' => bkItemId($plan), 'effective_from' => now()->subHour(), 'price_vnd' => 200_000, 'yearly_months' => 10, 'apply_to' => 'new_only']);
    bkCustomers($plan, 1);
    expect(bkRefusal(fn () => app(SchedulePrice::class)->handle($staff, $plan, ['price_vnd' => 190_000, 'yearly_months' => 11])))->toBe('notice')
        ->and(bkRefusal(fn () => app(SchedulePrice::class)->handle($staff, $plan, ['price_vnd' => 190_000, 'yearly_months' => 10])))->toBeNull();
});

it('tells a smaller discount from the largest one a customer may hold, one for new buyers only included', function (): void {
    $staff = bkStaff();
    DB::table('billing_discount_groups')->insert(['key' => 'content_updates']);
    $post = app(SaveItem::class)->create($staff, ['code' => 'service.post', 'kind' => 'service', 'discount_group' => 'content_updates', 'text' => ['name' => 'Đăng bài']]);
    bkCustomers($post, 2);
    $admin = DB::connection('pgsql_admin')->table('billing_discount_rules');
    $admin->insert(['group_key' => 'content_updates', 'basis' => 'quantity', 'min_value' => 10, 'discount_bp' => 1000, 'effective_from' => now()->subDay()]);
    $admin->insert(['group_key' => 'content_updates', 'basis' => 'quantity', 'min_value' => 10, 'discount_bp' => 2000, 'effective_from' => now()->subHour(), 'apply_to' => 'new_only']);

    expect(bkRefusal(fn () => app(ScheduleDiscountRule::class)->handle($staff, 'content_updates', 'quantity', 10, 1500)))->toBe('notice')
        ->and(bkRefusal(fn () => app(ScheduleDiscountRule::class)->handle($staff, 'content_updates', 'quantity', 10, 1500, now()->addDays(15)->addMinute())))->toBeNull();
    app(CancelDiscountRule::class)->handle($staff, 'content_updates', 'quantity', 10);
    expect(bkRefusal(fn () => app(ScheduleDiscountRule::class)->handle($staff, 'content_updates', 'quantity', 10, 2000)))->toBeNull();
});

it('lets a cut start today: a price older than the renewal price in force is held by no one', function (): void {
    $staff = bkStaff();
    $code = bkFeature($staff, 'feature.news');
    $admin = DB::connection('pgsql_admin')->table('billing_item_prices');
    $admin->insert(['item_id' => bkItemId($code), 'effective_from' => now()->subDays(40), 'price_vnd' => 0]);           // renewal
    $admin->insert(['item_id' => bkItemId($code), 'effective_from' => now()->subDays(20), 'price_vnd' => 100_000]);     // renewal
    $admin->insert(['item_id' => bkItemId($code), 'effective_from' => now()->subHour(), 'price_vnd' => 600_000]);       // renewal, given with notice
    bkCustomers($code, 2);

    // everyone renews at 600k now: 550k from tomorrow is a cut, though 0 and 100k were in force before
    expect(bkRefusal(fn () => app(SchedulePrice::class)->handle($staff, $code, ['price_vnd' => 550_000, 'effective_from' => now()->addDay()])))->toBeNull()
        ->and(DB::table('billing_item_prices')->where('price_vnd', 550_000)->value('notice_days'))->toBeNull();
    app(CancelScheduledPrice::class)->handle($staff, $code);
    expect(bkRefusal(fn () => app(SchedulePrice::class)->handle($staff, $code, ['price_vnd' => 650_000])))->toBe('notice');
});

it('lets a larger discount start today: a step older than the renewal step in force is held by no one', function (): void {
    $staff = bkStaff();
    DB::table('billing_discount_groups')->insert(['key' => 'content_updates']);
    $post = app(SaveItem::class)->create($staff, ['code' => 'service.post', 'kind' => 'service', 'discount_group' => 'content_updates', 'text' => ['name' => 'Đăng bài']]);
    bkCustomers($post, 2);
    $admin = DB::connection('pgsql_admin')->table('billing_discount_rules');
    $admin->insert(['group_key' => 'content_updates', 'basis' => 'quantity', 'min_value' => 10, 'discount_bp' => 3000, 'effective_from' => now()->subDays(30)]);
    $admin->insert(['group_key' => 'content_updates', 'basis' => 'quantity', 'min_value' => 10, 'discount_bp' => 1000, 'effective_from' => now()->subHour()]);

    expect(bkRefusal(fn () => app(ScheduleDiscountRule::class)->handle($staff, 'content_updates', 'quantity', 10, 1200, now()->addDay())))->toBeNull();
    app(CancelDiscountRule::class)->handle($staff, 'content_updates', 'quantity', 10);
    expect(bkRefusal(fn () => app(ScheduleDiscountRule::class)->handle($staff, 'content_updates', 'quantity', 10, 800)))->toBe('notice');
});

it('never leaves a plan customers are on without its composition', function (): void {
    $staff = bkStaff();
    $users = bkBase($staff, 'feature.users', ['users.max' => 2]);
    $plan = bkPlan('Cơ bản');
    app(SavePlanComposition::class)->handle($staff, $plan, [$users => 1]);
    bkCustomers($plan, 1);

    expect(bkRefusal(fn () => app(SavePlanComposition::class)->handle($staff, $plan, [])))->toBe('plan_has_customers')
        ->and(DB::table('billing_plan_items')->where('plan_item_id', bkItemId($plan))->count())->toBe(1);
});

it('stores a date given in another time zone as the same instant', function (): void {
    $staff = bkStaff();
    $code = bkFeature($staff, 'feature.news');
    DB::table('billing_discount_groups')->insert(['key' => 'content_updates']);
    // 20:30 in Việt Nam (+07:00) is 13:30 UTC: written without its offset it would land 7 hours late
    $at = CarbonImmutable::now('Asia/Ho_Chi_Minh')->addDays(20)->setTime(20, 30);
    $epoch = fn (string $table): int => (int) DB::selectOne("select extract(epoch from effective_from)::bigint as e from {$table} order by id desc limit 1")->e;

    app(SchedulePrice::class)->handle($staff, $code, ['price_vnd' => 100_000, 'effective_from' => $at]);
    app(RecordItemCost::class)->handle($staff, $code, 10_000, $at);
    app(ScheduleDiscountRule::class)->handle($staff, 'content_updates', 'quantity', 10, 500, $at);

    expect($epoch('billing_item_prices'))->toBe($at->getTimestamp())
        ->and($epoch('billing_item_costs'))->toBe($at->getTimestamp())
        ->and($epoch('billing_discount_rules'))->toBe($at->getTimestamp())
        ->and(app(PriceFloor::class)->floorFor($code, $at))->toBe(10_000)
        ->and(app(PriceFloor::class)->floorFor($code, $at->subMinute()))->toBeNull();

    // «now» given in +07:00 is now, not a schedule seven hours ahead
    $other = bkFeature($staff, 'feature.other');
    app(SchedulePrice::class)->handle($staff, $other, ['price_vnd' => 100_000, 'effective_from' => CarbonImmutable::now('Asia/Ho_Chi_Minh')]);
    expect(DB::table('billing_item_prices')->where('item_id', bkItemId($other))->whereRaw('effective_from <= now()')->count())->toBe(1);
});

it('sets no floor on a feature included in every plan, so it is sold at 0', function (): void {
    $staff = bkStaff();
    $track = bkFeature($staff, 'feature.track', ['tracking.server_side' => true], ['is_included_everywhere' => true]);
    bkCostInForce($track, 3_000);

    expect(app(PriceFloor::class)->floorFor($track, CarbonImmutable::now()))->toBeNull()
        ->and(bkRefusal(fn () => app(SchedulePrice::class)->handle($staff, $track, ['price_vnd' => 0])))->toBeNull()
        ->and(DB::table('billing_item_prices')->where('item_id', bkItemId($track))->first(['price_vnd', 'floor_vnd']))
        ->toEqual((object) ['price_vnd' => 0, 'floor_vnd' => null]);
});

it('never composes a plan customers are on that the catalog did not compose, writing nothing', function (): void {
    $staff = bkStaff();
    $users = bkFeature($staff, 'feature.users', ['users.max' => 2]);
    $plan = bkPlan('Cơ bản');
    DB::connection('pgsql_admin')->table('plan_features')->insert(['plan_id' => bkPlanOf($plan)->id, 'feature_key' => 'users.max', 'value' => '10']);
    // a live website on the plan, before the nightly recount
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['plan_id' => bkPlanOf($plan)->id]);
    $trail = AuditLog::query()->count();

    expect(bkRefusal(fn () => app(SavePlanComposition::class)->handle($staff, $plan, [$users => 1])))->toBe('plan_has_customers')
        ->and(DB::table('billing_plan_items')->count())->toBe(0)
        ->and(DB::table('plan_features')->where('plan_id', bkPlanOf($plan)->id)->pluck('value', 'feature_key')->all())->toBe(['users.max' => '10'])
        ->and(AuditLog::query()->count())->toBe($trail);
});

it('composes a plan customers are on again when it keeps or raises what they have, never when it takes some away', function (): void {
    $staff = bkStaff();
    $users = bkFeature($staff, 'feature.users', ['users.max' => 2]);
    $domains = bkFeature($staff, 'feature.domains', ['custom_domains.max' => 2]);                // above the default of 1
    $base = bkBase($staff);
    $plan = bkPlan('Cơ bản');
    app(SavePlanComposition::class)->handle($staff, $plan, [$base => 1, $users => 1]);
    bkCustomers($plan, 4);
    $table = fn (): array => DB::table('plan_features')->where('plan_id', bkPlanOf($plan)->id)->orderBy('feature_key')->pluck('value', 'feature_key')->all();
    $lines = fn (): array => DB::table('billing_plan_items as pi')->join('billing_items as f', 'f.id', '=', 'pi.feature_item_id')
        ->where('pi.plan_item_id', bkItemId($plan))->orderBy('f.code')->pluck('pi.qty', 'f.code')->all();
    $refusal = function (Closure $run): array {
        try {
            $run();
        } catch (CatalogChangeRejected $e) {
            return [$e->reason, $e->details];
        }

        return [];
    };

    // the same components again, then one more and a larger quantity: nothing they have shrinks
    expect(bkRefusal(fn () => app(SavePlanComposition::class)->handle($staff, $plan, [$base => 1, $users => 1])))->toBeNull()
        ->and(bkRefusal(fn () => app(SavePlanComposition::class)->handle($staff, $plan, [$base => 1, $users => 2, $domains => 1])))->toBeNull()
        ->and($table())->toBe(['ai.quota_per_website' => 'true', 'custom_domains.max' => '2', 'users.max' => '4']);

    $trail = AuditLog::query()->count();
    expect($refusal(fn () => app(SavePlanComposition::class)->handle($staff, $plan, [$base => 1, $users => 2])))
        ->toBe(['plan_customers_lose_features', ['plans' => [$plan], 'keys' => ['custom_domains.max']]])
        ->and($refusal(fn () => app(SavePlanComposition::class)->handle($staff, $plan, [$base => 1, $users => 1, $domains => 1])))
        ->toBe(['plan_customers_lose_features', ['plans' => [$plan], 'keys' => ['users.max']]])
        ->and($table())->toBe(['ai.quota_per_website' => 'true', 'custom_domains.max' => '2', 'users.max' => '4'])
        ->and($lines())->toBe(['feature.base' => 1, 'feature.domains' => 1, 'feature.users' => 2])
        ->and(AuditLog::query()->count())->toBe($trail);
});

it('never takes a key away from, or lowers one of, a composed plan customers are on', function (): void {
    $staff = bkStaff();
    $users = bkFeature($staff, 'feature.users', ['users.max' => 2, 'workflow.editorial' => true]);
    $track = bkFeature($staff, 'feature.track', ['tracking.server_side' => true], ['is_included_everywhere' => true]);
    $base = bkBase($staff);
    $plan = bkPlan('Cơ bản');
    app(SavePlanComposition::class)->handle($staff, $plan, [$base => 1, $users => 1]);
    app(SaveItem::class)->update($staff, $plan, ['ai_words_monthly' => 5000]);
    $empty = bkPlan('Trống');                                                                    // composed, nobody on it
    app(SavePlanComposition::class)->handle($staff, $empty, [$base => 1, $users => 2]);
    bkCustomers($plan, 4);
    $table = fn (string $code): array => DB::table('plan_features')->where('plan_id', bkPlanOf($code)->id)->orderBy('feature_key')->pluck('value', 'feature_key')->all();
    $before = $table($plan);

    $refusal = function (Closure $run): array {
        try {
            $run();
        } catch (CatalogChangeRejected $e) {
            return [$e->reason, $e->details];
        }

        return [];
    };

    expect($refusal(fn () => app(SaveItem::class)->update($staff, $users, ['grants' => ['users.max' => 1, 'workflow.editorial' => true]])))
        ->toBe(['plan_customers_lose_features', ['plans' => [$plan], 'keys' => ['users.max']]])
        ->and($refusal(fn () => app(SaveItem::class)->update($staff, $users, ['grants' => ['users.max' => 2]])))
        ->toBe(['plan_customers_lose_features', ['plans' => [$plan], 'keys' => ['workflow.editorial']]])
        ->and($refusal(fn () => app(SaveItem::class)->update($staff, $track, ['is_included_everywhere' => false])))
        ->toBe(['plan_customers_lose_features', ['plans' => [$plan], 'keys' => ['tracking.server_side']]])
        ->and($refusal(fn () => app(SaveItem::class)->update($staff, $plan, ['ai_words_monthly' => 4000])))
        ->toBe(['plan_customers_lose_features', ['plans' => [$plan], 'keys' => ['ai.words_monthly']]])
        ->and($table($plan))->toBe($before)
        ->and(DB::table('billing_item_grants')->where('item_id', bkItemId($users))->orderBy('feature_key')->pluck('value', 'feature_key')->all())
        ->toBe(['users.max' => '2', 'workflow.editorial' => 'true']);

    // adding or raising reaches them in the same save
    app(SaveItem::class)->update($staff, $users, ['grants' => ['users.max' => 3, 'workflow.editorial' => true, 'sites.max' => 2]]);
    app(SaveItem::class)->update($staff, $plan, ['ai_words_monthly' => 6000]);
    expect($table($plan))->toBe(['ai.quota_per_website' => 'true', 'ai.words_monthly' => '6000', 'sites.max' => '2', 'tracking.server_side' => 'true', 'users.max' => '3', 'workflow.editorial' => 'true']);
});

it('never derives a plan the catalog did not compose: it keeps its hand-set table', function (): void {
    $staff = bkStaff();
    $old = app(PlatformPlans::class)->create($staff, 'Cơ bản', true);
    app(PlatformPlans::class)->setFeatures($staff, $old, ['users.max' => 10, 'workflow.editorial' => true]);
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['plan_id' => $old->id]);
    $code = 'plan.'.$old->key;
    $table = fn (): array => DB::table('plan_features')->where('plan_id', $old->id)->orderBy('feature_key')->pluck('value', 'feature_key')->all();
    $before = $table();

    // its item's own grants would compose it over its customers' table
    expect(bkRefusal(fn () => app(SaveItem::class)->update($staff, $code, ['grants' => ['media.storage_mb' => 300]])))->toBe('plan_has_customers')
        ->and(DB::table('billing_item_grants')->where('item_id', bkItemId($code))->count())->toBe(0);

    // its included AI would never reach its table: refused; a feature put in every plan leaves its table alone
    expect(bkRefusal(fn () => app(SaveItem::class)->update($staff, $code, ['ai_words_monthly' => 7000])))->toBe('plan_not_composed')
        ->and(DB::table('billing_items')->where('code', $code)->value('ai_words_monthly'))->toBeNull();
    bkFeature($staff, 'feature.track', ['tracking.server_side' => true], ['is_included_everywhere' => true]);
    expect($table())->toBe($before)
        ->and(PlanComposition::rederive([bkItemId($code)]))->toBe(0)
        ->and($table())->toBe($before);
});

it('keeps «Sắp có» off every plan on sale', function (): void {
    $staff = bkStaff();
    $users = bkBase($staff, 'feature.users', ['users.max' => 2]);
    $orders = bkFeature($staff, 'feature.orders', ['sites.max' => 1], ['is_coming_soon' => true]);
    $plan = bkPlan('Cơ bản');
    app(SavePlanComposition::class)->handle($staff, $plan, [$users => 1]);
    app(PlatformPlans::class)->update($staff, bkPlanOf($plan), 'Cơ bản', true);

    try {
        app(SaveItem::class)->update($staff, $users, ['is_coming_soon' => true]);
        $this->fail('A component of a plan on sale became «Sắp có».');
    } catch (CatalogChangeRejected $e) {
        expect($e->reason)->toBe('in_plans_on_sale')->and($e->details)->toBe(['plans' => [$plan]]);
    }

    expect(bkRefusal(fn () => app(SavePlanComposition::class)->handle($staff, $plan, [$users => 1, $orders => 1])))->toBe('component_coming_soon')
        ->and(bkRefusal(fn () => app(SaveItem::class)->update($staff, $plan, ['is_coming_soon' => true])))->toBe('coming_soon')
        ->and(DB::table('billing_items')->whereIn('code', [$users, $plan])->pluck('is_coming_soon')->all())->toBe([false, false])
        ->and(DB::table('billing_plan_items')->where('plan_item_id', bkItemId($plan))->count())->toBe(1);

    // off sale, the plan may be reworked with what is coming
    app(PlatformPlans::class)->update($staff, bkPlanOf($plan), 'Cơ bản', false);
    expect(bkRefusal(fn () => app(SavePlanComposition::class)->handle($staff, $plan, [$users => 1, $orders => 1])))->toBeNull()
        ->and(bkRefusal(fn () => app(SaveItem::class)->update($staff, $users, ['is_coming_soon' => true])))->toBeNull()
        ->and(bkRefusal(fn () => app(SaveItem::class)->update($staff, $plan, ['is_coming_soon' => true])))->toBeNull();
});

it('keeps a «Sắp có» feature in every plan out of the plans\' tables until it is ready', function (): void {
    $staff = bkStaff();
    $users = bkBase($staff, 'feature.users', ['users.max' => 2]);
    $track = bkFeature($staff, 'feature.track', ['tracking.server_side' => true], ['is_included_everywhere' => true, 'is_coming_soon' => true]);
    $plan = bkPlan('Cơ bản');
    app(SavePlanComposition::class)->handle($staff, $plan, [$users => 1]);
    app(PlatformPlans::class)->update($staff, bkPlanOf($plan), 'Cơ bản', true);
    $empty = bkPlan('Trống');                                                                    // composed, nobody on it
    app(SavePlanComposition::class)->handle($staff, $empty, [$users => 1]);
    $table = fn (string $code): array => DB::table('plan_features')->where('plan_id', bkPlanOf($code)->id)->orderBy('feature_key')->pluck('value', 'feature_key')->all();

    expect(bkPlanOf($plan)->is_active)->toBeTrue()
        ->and($table($plan))->toBe(['ai.quota_per_website' => 'true', 'users.max' => '2'])
        ->and($table($empty))->toBe(['ai.quota_per_website' => 'true', 'users.max' => '2']);

    // ready: it reaches every composed plan
    app(SaveItem::class)->update($staff, $track, ['is_coming_soon' => false]);
    expect($table($plan))->toBe(['ai.quota_per_website' => 'true', 'tracking.server_side' => 'true', 'users.max' => '2'])
        ->and($table($empty))->toBe(['ai.quota_per_website' => 'true', 'tracking.server_side' => 'true', 'users.max' => '2']);

    // «Sắp có» again would take it from the customers on the plan
    bkCustomers($plan, 3);
    try {
        app(SaveItem::class)->update($staff, $track, ['is_coming_soon' => true]);
        $this->fail('A feature in every plan became «Sắp có» over the customers of a plan granting it.');
    } catch (CatalogChangeRejected $e) {
        expect($e->reason)->toBe('plan_customers_lose_features')
            ->and($e->details)->toBe(['plans' => [$plan], 'keys' => ['tracking.server_side']]);
    }
    expect(DB::table('billing_items')->where('code', $track)->value('is_coming_soon'))->toBeFalse()
        ->and($table($plan))->toBe(['ai.quota_per_website' => 'true', 'tracking.server_side' => 'true', 'users.max' => '2'])
        ->and($table($empty))->toBe(['ai.quota_per_website' => 'true', 'tracking.server_side' => 'true', 'users.max' => '2']);

    // with nobody on the plans it goes back to «Sắp có» and leaves their tables
    bkCustomers($plan, 0);
    expect(bkRefusal(fn () => app(SaveItem::class)->update($staff, $track, ['is_coming_soon' => true])))->toBeNull()
        ->and($table($plan))->toBe(['ai.quota_per_website' => 'true', 'users.max' => '2'])
        ->and($table($empty))->toBe(['ai.quota_per_website' => 'true', 'users.max' => '2']);
});

it('flags a plan discount outside 10–35% without overflowing on the largest plan', function (): void {
    $staff = bkStaff();
    // the largest plan the Actions take: 60 lines at the highest price, its base × 1 and 59 × 20, a retail
    // sum of about 1.2 × 10^15
    $admin = DB::connection('pgsql_admin');
    $codes = array_map(fn (int $n): string => "feature.big{$n}", range(1, SavePlanComposition::MAX_COMPONENTS));
    $admin->table('billing_items')->insert(array_map(fn (string $code): array => [
        'code' => $code, 'kind' => 'feature', 'recurrence' => 'monthly', 'scope' => 'site', 'composition_role' => $code === $codes[0] ? 'base' : 'other',
    ], $codes));
    $admin->table('billing_item_prices')->insert(array_map(fn (string $code): array => ['item_id' => bkItemId($code), 'effective_from' => now()->subHour(), 'price_vnd' => SchedulePrice::MAX_PRICE], $codes));
    $big = bkPlan('Lớn');
    app(SavePlanComposition::class)->handle($staff, $big, [...array_fill_keys($codes, 20), $codes[0] => 1]);

    expect(app(SchedulePrice::class)->handle($staff, $big, ['price_vnd' => SchedulePrice::MAX_PRICE])['warnings'])->toBe(['discount_outside_range']);

    // exactly 35% off is in range; 64% off is not
    $a = bkBase($staff, 'feature.a', ['users.max' => 1]);
    $b = bkFeature($staff, 'feature.b', ['sites.max' => 1]);
    bkPriceInForce($a, 50_000);
    bkPriceInForce($b, 50_000);
    $small = bkPlan('Nhỏ');
    app(SavePlanComposition::class)->handle($staff, $small, [$a => 1, $b => 1]);
    expect(app(SchedulePrice::class)->handle($staff, $small, ['price_vnd' => 65_000, 'effective_from' => now()->addDay()])['warnings'])->toBe([]);
    app(CancelScheduledPrice::class)->handle($staff, $small);
    expect(app(SchedulePrice::class)->handle($staff, $small, ['price_vnd' => 36_000])['warnings'])->toBe(['discount_outside_range']);
});

it('starts a price saved without a date at the database\'s instant, so two saves of one item within a second both go through', function (): void {
    $staff = bkStaff();
    $code = bkFeature($staff, 'feature.news');

    // within one second, as two staff saving one after the other: the newer price is the one in force
    bkNextSecond();
    expect(bkRefusal(fn () => app(SchedulePrice::class)->handle($staff, $code, ['price_vnd' => 50_000])))->toBeNull()
        ->and(bkRefusal(fn () => app(SchedulePrice::class)->handle($staff, $code, ['price_vnd' => 60_000])))->toBeNull()
        ->and(bkRefusal(fn () => app(RecordItemCost::class)->handle($staff, $code, 10_000)))->toBeNull()
        ->and(bkRefusal(fn () => app(RecordItemCost::class)->handle($staff, $code, 12_000)))->toBeNull()
        ->and(Cast::int(Catalog::priceInForce(bkItemId($code))?->price_vnd))->toBe(60_000)
        ->and(app(PriceFloor::class)->floorFor($code, CarbonImmutable::now()))->toBe(12_000);

    // two prices of one item in one transaction read the clock twice: both go through, never taken for a
    // schedule waiting, and the later one is in force
    expect(bkRefusal(fn () => DB::transaction(function () use ($staff, $code): void {
        app(SchedulePrice::class)->handle($staff, $code, ['price_vnd' => 70_000]);
        app(SchedulePrice::class)->handle($staff, $code, ['price_vnd' => 80_000]);
    })))->toBeNull()
        ->and(DB::table('billing_item_prices')->where('item_id', bkItemId($code))->orderBy('id')->pluck('price_vnd')->all())->toBe([50_000, 60_000, 70_000, 80_000])
        ->and(Cast::int(Catalog::priceInForce(bkItemId($code))?->price_vnd))->toBe(80_000);
});

it('counts a key a composed plan leaves out as the registry\'s default, so a value under it lowers what customers have', function (): void {
    $staff = bkStaff();
    $seo = bkBase($staff, 'feature.seo', ['workflow.editorial' => true]);
    $plan = bkPlan('Cơ bản');
    app(SavePlanComposition::class)->handle($staff, $plan, [$seo => 1]);
    bkCustomers($plan, 3);
    $table = fn (): array => DB::table('plan_features')->where('plan_id', bkPlanOf($plan)->id)->orderBy('feature_key')->pluck('value', 'feature_key')->all();
    $refusal = function (Closure $run): array {
        try {
            $run();
        } catch (CatalogChangeRejected $e) {
            return [$e->reason, $e->details];
        }

        return [];
    };
    $default = Cast::int(FeatureRegistry::default('ai.words_monthly'));
    expect($table())->toBe(['ai.quota_per_website' => 'true', 'workflow.editorial' => 'true'])
        ->and($default)->toBeGreaterThan(5000);

    // no ai.words_monthly row: its customers get the default words, so 5 000 is a cut
    expect($refusal(fn () => app(SaveItem::class)->update($staff, $plan, ['ai_words_monthly' => 5000])))
        ->toBe(['plan_customers_lose_features', ['plans' => [$plan], 'keys' => ['ai.words_monthly']]])
        ->and(DB::table('billing_items')->where('code', $plan)->value('ai_words_monthly'))->toBeNull();

    // a component granting 2 accounts, under the 10 a plan without the key gives, is a cut too
    $users = bkFeature($staff, 'feature.users', ['users.max' => 2]);
    expect($refusal(fn () => app(SavePlanComposition::class)->handle($staff, $plan, [$seo => 1, $users => 1])))
        ->toBe(['plan_customers_lose_features', ['plans' => [$plan], 'keys' => ['users.max']]])
        ->and($table())->toBe(['ai.quota_per_website' => 'true', 'workflow.editorial' => 'true']);

    // above the default both go through
    $more = bkFeature($staff, 'feature.users12', ['users.max' => 12]);
    expect(bkRefusal(fn () => app(SavePlanComposition::class)->handle($staff, $plan, [$seo => 1, $more => 1])))->toBeNull()
        ->and(bkRefusal(fn () => app(SaveItem::class)->update($staff, $plan, ['ai_words_monthly' => $default + 1000])))->toBeNull()
        ->and($table())->toBe(['ai.quota_per_website' => 'true', 'ai.words_monthly' => (string) ($default + 1000), 'users.max' => '12', 'workflow.editorial' => 'true']);
});

it('asks notice for every discount row customers do not hold already, and none for a step they hold made larger', function (): void {
    $staff = bkStaff();
    DB::table('billing_discount_groups')->insert(['key' => 'content_updates']);
    $post = app(SaveItem::class)->create($staff, ['code' => 'service.post', 'kind' => 'service', 'discount_group' => 'content_updates', 'text' => ['name' => 'Đăng bài']]);
    DB::connection('pgsql_admin')->table('billing_discount_rules')->insert(['group_key' => 'content_updates', 'basis' => 'quantity', 'min_value' => 10, 'discount_bp' => 500, 'effective_from' => now()->subDay()]);
    bkCustomers($post, 2);
    $rule = app(ScheduleDiscountRule::class);
    $rows = fn (): int => DB::table('billing_discount_rules')->count();

    // the group's first cap: it limits every step, so it may lower what customers get
    expect(bkRefusal(fn () => $rule->handle($staff, 'content_updates', 'cap', 0, 3000)))->toBe('notice')
        // a new step at a higher threshold with a smaller discount: a customer there may lose part of it
        ->and(bkRefusal(fn () => $rule->handle($staff, 'content_updates', 'quantity', 30, 300)))->toBe('notice')
        // a new step of another basis: they add up, but it is still new
        ->and(bkRefusal(fn () => $rule->handle($staff, 'content_updates', 'commitment_months', 12, 500)))->toBe('notice')
        ->and($rows())->toBe(1);

    // the step customers hold, made larger: today
    expect(bkRefusal(fn () => $rule->handle($staff, 'content_updates', 'quantity', 10, 800)))->toBeNull()
        ->and($rows())->toBe(2);

    // with the cap in force, a larger cap still needs notice; a new step without customers does not
    DB::connection('pgsql_admin')->table('billing_discount_rules')->insert(['group_key' => 'content_updates', 'basis' => 'cap', 'min_value' => 0, 'discount_bp' => 1500, 'effective_from' => now()->subDay()]);
    expect(bkRefusal(fn () => $rule->handle($staff, 'content_updates', 'cap', 0, 2000)))->toBe('notice');
    bkCustomers($post, 0);
    expect(bkRefusal(fn () => $rule->handle($staff, 'content_updates', 'quantity', 30, 300)))->toBeNull();
});

it('refuses the included AI of a plan the catalog did not compose, words or images, writing nothing', function (): void {
    $staff = bkStaff();
    $plan = bkPlan('Cũ');
    $version = fn (): mixed => DB::table('platform_settings')->where('group_name', 'billing')->where('key', 'catalog_version')->value('value');
    $before = $version();

    expect(bkRefusal(fn () => app(SaveItem::class)->update($staff, $plan, ['ai_words_monthly' => 5000])))->toBe('plan_not_composed')
        ->and(bkRefusal(fn () => app(SaveItem::class)->update($staff, $plan, ['ai_images_monthly' => 10])))->toBe('plan_not_composed')
        ->and(DB::table('billing_items')->where('code', $plan)->first(['ai_words_monthly', 'ai_images_monthly']))->toEqual((object) ['ai_words_monthly' => null, 'ai_images_monthly' => null])
        ->and($version())->toBe($before)
        ->and(AuditLog::query()->where('action', 'billing.item.updated')->where('meta->item', $plan)->exists())->toBeFalse();

    // the same plan given its own grants in the same save is composed by them: its AI then counts
    expect(bkRefusal(fn () => app(SaveItem::class)->update($staff, $plan, ['grants' => ['users.max' => 12], 'ai_words_monthly' => 25000])))->toBeNull()
        ->and(DB::table('plan_features')->where('plan_id', bkPlanOf($plan)->id)->orderBy('feature_key')->pluck('value', 'feature_key')->all())
        ->toBe(['ai.quota_per_website' => 'true', 'ai.words_monthly' => '25000', 'users.max' => '12']);
});

it('never takes every own grant from a plan they alone compose while customers are on it', function (): void {
    $staff = bkStaff();
    $plan = bkPlan('Riêng');
    app(SaveItem::class)->update($staff, $plan, ['grants' => ['users.max' => 12]]);
    bkCustomers($plan, 2);

    expect(bkRefusal(fn () => app(SaveItem::class)->update($staff, $plan, ['grants' => []])))->toBe('plan_has_customers')
        ->and(DB::table('billing_item_grants')->where('item_id', bkItemId($plan))->count())->toBe(1)
        ->and(DB::table('plan_features')->where('plan_id', bkPlanOf($plan)->id)->pluck('value', 'feature_key')->all())->toBe(['ai.quota_per_website' => 'true', 'users.max' => '12']);

    // with nobody on it, the plan goes back to a hand-set table
    bkCustomers($plan, 0);
    expect(bkRefusal(fn () => app(SaveItem::class)->update($staff, $plan, ['grants' => []])))->toBeNull()
        ->and(PlanComposition::isComposed(bkItemId($plan)))->toBeFalse();
});

it('writes nothing for an empty composition of a plan the catalog did not compose', function (): void {
    $staff = bkStaff();
    $plan = bkPlan('Thủ công');
    app(PlatformPlans::class)->setFeatures($staff, bkPlanOf($plan), ['users.max' => 50]);
    $version = fn (): mixed => DB::table('platform_settings')->where('group_name', 'billing')->where('key', 'catalog_version')->value('value');
    $before = $version();

    expect(app(SavePlanComposition::class)->handle($staff, $plan, []))->toBe(['users.max' => 50])
        ->and(DB::table('plan_features')->where('plan_id', bkPlanOf($plan)->id)->pluck('value', 'feature_key')->all())->toBe(['users.max' => '50'])
        ->and(AuditLog::query()->where('action', 'billing.plan.composition_saved')->exists())->toBeFalse()
        ->and($version())->toBe($before)
        ->and(PlanComposition::isComposed(bkItemId($plan)))->toBeFalse();
});

it('counts a plan price without «Trả trước 12 tháng chỉ tính» as twelve months, on both sides of a rise', function (): void {
    $staff = bkStaff();
    $plan = bkPlan('Năm');
    bkPriceInForce($plan, 200_000, 10);                                                      // 2 000 000 a year held
    bkCustomers($plan, 2);

    // the same monthly price with no months set is 2 400 000 a year: a rise
    expect(bkRefusal(fn () => app(SchedulePrice::class)->handle($staff, $plan, ['price_vnd' => 200_000])))->toBe('notice');

    // held at 12 months by default: 10 months of the same price is a cut, 12 written out the same price
    $other = bkPlan('Tháng');
    bkPriceInForce($other, 200_000);
    bkCustomers($other, 2);
    expect(bkRefusal(fn () => app(SchedulePrice::class)->handle($staff, $other, ['price_vnd' => 200_000, 'yearly_months' => 10])))->toBeNull()
        ->and(bkRefusal(fn () => app(CancelScheduledPrice::class)->handle($staff, $other)))->toBe('no_schedule');
});

it('reads what is in force from the database\'s clock after the lock, so a price committed after the transaction began is in force, not waiting', function (): void {
    $staff = bkStaff();
    $code = bkFeature($staff, 'feature.news');
    bkPriceInForce($code, 50_000);
    $id = bkItemId($code);

    $seen = DB::transaction(function () use ($staff, $code, $id): array {
        DB::select('select 1');                                                                 // this transaction's now() is fixed here
        usleep(20_000);
        // another save commits its price from its own clock, later than this transaction's now(): the
        // database lets it through (its guard refuses only rows more than five minutes back)
        DB::connection('pgsql_admin')->table('billing_item_prices')->insert(['item_id' => $id, 'effective_from' => DB::raw('clock_timestamp()'), 'price_vnd' => 60_000]);
        $seen = [Catalog::pendingPrice($id)?->price_vnd, Cast::int(Catalog::priceInForce($id)?->price_vnd)];
        app(SchedulePrice::class)->handle($staff, $code, ['price_vnd' => 70_000]);

        return $seen;
    });

    expect($seen)->toBe([null, 60_000])
        ->and(Cast::int(Catalog::priceInForce($id)?->price_vnd))->toBe(70_000);
});

it('writes the start of a price, a cost and a discount step to the trail to the microsecond, with its offset', function (): void {
    $staff = bkStaff();
    $code = bkFeature($staff, 'feature.news');
    DB::table('billing_discount_groups')->insert(['key' => 'content_updates']);
    app(SchedulePrice::class)->handle($staff, $code, ['price_vnd' => 100_000]);
    app(RecordItemCost::class)->handle($staff, $code, 10_000);
    app(ScheduleDiscountRule::class)->handle($staff, 'content_updates', 'quantity', 10, 500);

    foreach (['billing.price.scheduled' => 'billing_item_prices', 'billing.cost.recorded' => 'billing_item_costs', 'billing.discount.scheduled' => 'billing_discount_rules'] as $action => $table) {
        $logged = Cast::string(Cast::arr(AuditLog::query()->where('action', $action)->value('meta'))['effective_from'] ?? '');
        $stored = DB::selectOne("select to_char(effective_from at time zone 'UTC', 'YYYY-MM-DD HH24:MI:SS.US') as at from {$table} order by id desc limit 1")->at;
        expect($logged)->toMatch('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d\.\d{6}\+00:00$/')
            ->and(substr($logged, 0, 26))->toBe($stored);
    }
});

it('raises the catalog version on every write that can move a quote, and on none that changes nothing', function (): void {
    $staff = bkStaff();
    $feature = bkBase($staff, 'feature.cv');
    $plan = bkPlan('Gói thử giá');
    $start = CatalogSettings::version();                                                // a new item has no price or cost: it moves no quote

    $writes = [
        'a cost' => fn () => app(RecordItemCost::class)->handle($staff, $feature, 5_000),
        'a plan composition' => fn () => app(SavePlanComposition::class)->handle($staff, $plan, [$feature => 1]),
        'an item change' => fn () => app(SaveItem::class)->update($staff, $plan, ['ai_words_monthly' => 3_000]),
        'a plan put on sale' => fn () => app(SavePlan::class)->handle(bkPlanOf($plan), 'Gói thử giá', true),
        'a plan taken off sale' => fn () => app(SavePlan::class)->handle(bkPlanOf($plan), 'Gói thử giá', false),
    ];
    $raised = [];
    foreach ($writes as $name => $write) {
        $before = CatalogSettings::version();
        $write();
        $raised[$name] = CatalogSettings::version() - $before;
    }
    $after = CatalogSettings::version();
    app(SaveItem::class)->update($staff, $plan, ['ai_words_monthly' => 3_000]);               // the same value: nothing written
    app(SavePlan::class)->handle(bkPlanOf($plan), 'Gói thử giá (đổi tên)', false);           // a new name only

    expect($raised)->toBe(array_fill_keys(array_keys($writes), 1))
        ->and($after)->toBe($start + 5)
        ->and(CatalogSettings::version())->toBe($after);
});

it('keeps the custom plan off sale, with no price, components or grants of its own, and out of the catalog lists', function (): void {
    $staff = bkStaff();
    expect(CustomPlan::fromArray(BillingCatalogSeeder::data()['composition_plan'])->addIfMissing())->toBeTrue()
        ->and(CustomPlan::fromArray(BillingCatalogSeeder::data()['composition_plan'])->addIfMissing())->toBeFalse();     // once
    $users = bkFeature($staff, 'feature.users', ['users.max' => 2]);
    $plan = bkPlanOf('plan.custom');

    expect(bkRefusal(fn () => app(SchedulePrice::class)->handle($staff, 'plan.custom', ['price_vnd' => 100_000])))->toBe('composition_plan')
        ->and(bkRefusal(fn () => app(SavePlanComposition::class)->handle($staff, 'plan.custom', [$users => 1])))->toBe('composition_plan')
        ->and(bkRefusal(fn () => app(SaveItem::class)->update($staff, 'plan.custom', ['is_recommended' => true])))->toBe('composition_plan')
        ->and(bkRefusal(fn () => app(RecordItemCost::class)->handle($staff, 'plan.custom', 10_000)))->toBe('composition_plan')
        ->and(bkRefusal(fn () => app(SaveItemText::class)->handle($staff, 'plan.custom', 'vi', ['name' => 'Gói riêng'])))->toBe('composition_plan')
        ->and(bkRefusal(fn () => app(SaveItemText::class)->handle($staff, 'plan.custom', 'en', ['name' => 'Own plan'])))->toBe('composition_plan')
        ->and(bkRefusal(fn () => app(SaveItemText::class)->approve($staff, 'plan.custom', 'ja')))->toBe('composition_plan')
        ->and(DB::table('billing_item_costs')->where('item_id', bkItemId('plan.custom'))->count())->toBe(0)
        // named in the four languages of the admin, from the catalog data file
        ->and(DB::table('billing_item_translations')->where('item_id', bkItemId('plan.custom'))->orderBy('locale')->pluck('name', 'locale')->all())
        ->toBe(['en' => 'Custom plan', 'ja' => 'カスタムプラン', 'vi' => 'Gói tùy chỉnh', 'zh' => '自定义套餐'])
        ->and(fn () => app(PlatformPlans::class)->update($staff, $plan, $plan->name, true))->toThrow(PlanChangeRejectedException::class, 'plan_not_ready')
        ->and(fn () => app(PlatformPlans::class)->setFeatures($staff, $plan->fresh(), ['users.max' => 5]))->toThrow(FeatureChangeRejectedException::class, 'plan_composed')
        ->and(fn () => app(PlatformPlans::class)->discardCopy($staff, $plan->fresh(), ['name' => $plan->name, 'features' => []]))->toThrow(PlanChangeRejectedException::class, 'plan_in_use')
        ->and(DB::table('billing_item_prices')->where('item_id', bkItemId('plan.custom'))->count())->toBe(0)
        ->and(DB::table('plan_features')->where('plan_id', $plan->id)->count())->toBe(0)
        ->and(bkPlanOf('plan.custom')->is_active)->toBeFalse()
        ->and(array_keys(SiteCatalog::at(CarbonImmutable::now())->plans))->not->toContain('plan.custom')
        ->and(array_keys(app(PricingBoard::class)->read()))->not->toContain('plan.custom')
        ->and(array_keys(app(PricingBoard::class)->read()))->toContain($users);

    // renaming it keeps it what it is; a staff plan named so gets a key of its own
    app(PlatformPlans::class)->update($staff, $plan->fresh(), 'Gói theo nhu cầu', false);
    $named = app(PlatformPlans::class)->create($staff, 'Custom', false);
    expect(bkPlanOf('plan.custom')->name)->toBe('Gói theo nhu cầu')
        ->and($named->key)->toStartWith('custom-')
        ->and(DB::table('billing_items')->where('plan_id', $named->id)->value('is_composition'))->toBeFalse();
});

it('asks no notice for a discount step that only features are in: a running custom plan keeps the amount it holds', function (): void {
    $staff = bkStaff();
    DB::table('billing_discount_groups')->insert(['key' => 'custom_pack']);
    $news = bkFeature($staff, 'feature.news', [], ['discount_group' => 'custom_pack']);
    DB::connection('pgsql_admin')->table('billing_discount_rules')->insert(['group_key' => 'custom_pack', 'basis' => 'quantity', 'min_value' => 3, 'discount_bp' => 800, 'effective_from' => now()->subDay()]);
    bkCustomers($news, 4);
    $rule = app(ScheduleDiscountRule::class);

    expect(ScheduleDiscountRule::hasCustomers('custom_pack'))->toBeFalse()
        ->and(bkRefusal(fn () => $rule->handle($staff, 'custom_pack', 'quantity', 3, 500)))->toBeNull();          // a smaller step, today

    $post = app(SaveItem::class)->create($staff, ['code' => 'service.post', 'kind' => 'service', 'discount_group' => 'custom_pack', 'text' => ['name' => 'Đăng bài']]);
    bkCustomers($post, 1);
    expect(ScheduleDiscountRule::hasCustomers('custom_pack'))->toBeTrue()
        ->and(bkRefusal(fn () => $rule->handle($staff, 'custom_pack', 'quantity', 3, 300, now()->addDays(3))))->toBe('notice');
});

it('composes a plan of exactly one website base, as a custom plan holds', function (): void {
    $staff = bkStaff();
    $lp = bkBase($staff, 'feature.lp');
    $intro = bkBase($staff, 'feature.intro');
    $users = bkFeature($staff, 'feature.users', ['users.max' => 2]);
    $plan = bkPlan('Gói một nền');
    $refused = function (array $components) use ($staff, $plan): ?array {
        try {
            app(SavePlanComposition::class)->handle($staff, $plan, $components);
        } catch (CatalogChangeRejected $e) {
            return [$e->reason, $e->details];
        }

        return null;
    };

    expect($refused([$users => 1]))->toBe(['one_base', ['plan' => $plan]])                          // none
        ->and($refused([$lp => 1, $intro => 1, $users => 1]))->toBe(['one_base', ['plan' => $plan]])  // two
        ->and($refused([$lp => 2]))->toBe(['one_base', ['plan' => $plan]])                           // two of one
        ->and(DB::table('billing_plan_items')->count())->toBe(0)
        ->and($refused([$lp => 1, $users => 3]))->toBeNull()
        ->and(DB::table('billing_plan_items')->where('plan_item_id', bkItemId($plan))->orderBy('feature_item_id')->pluck('qty')->all())->toBe([1, 3])
        ->and($refused([]))->toBeNull();                                                               // taken apart: no base to hold
});

/** @return list<array{from: int, vnd: int|null}> the tiers of $code's price in force */
function bkTiersInForce(string $code): array
{
    $id = (int) Catalog::priceInForce(bkItemId($code))?->id;

    return PriceTiers::of([$id])[$id] ?? [];
}

it('schedules a price with its tiers, keeps them through a price-only change, and drops them only when told', function (): void {
    $staff = bkStaff();
    $code = bkFeature($staff, 'feature.lang');
    bkPriceInForce($code, 199_000);
    $schedule = fn (array $price): Closure => fn () => app(SchedulePrice::class)->handle($staff, $code, $price);

    expect(bkRefusal($schedule(['price_vnd' => 199_000, 'tiers' => [[2, 149_000]]])))->toBeNull()
        ->and(bkTiersInForce($code))->toBe([['from' => 2, 'vnd' => 149_000]])
        ->and(AuditLog::query()->where('action', 'billing.price.scheduled')->latest('id')->value('meta'))->toMatchArray(['tiers' => [[2, 149_000]]]);

    bkNextSecond();
    expect(bkRefusal($schedule(['price_vnd' => 189_000])))->toBeNull()
        ->and([Catalog::priceInForce(bkItemId($code))?->price_vnd, bkTiersInForce($code)])->toBe([189_000, [['from' => 2, 'vnd' => 149_000]]]);

    bkNextSecond();
    expect(bkRefusal($schedule(['price_vnd' => 189_000, 'tiers' => []])))->toBeNull()
        ->and(bkTiersInForce($code))->toBe([]);

    // what no price can have: from the first unit, out of order, a quote on a feature, dearer than the unit, nine tiers
    foreach ([[[1, 1_000]], [[3, 1_000], [2, 1_000]], [[2, null]], [[2, 190_000]], array_map(fn (int $n): array => [$n, 1_000], range(2, 10)), [[2, -1]], [[2, '1000']], 'x'] as $tiers) {
        expect(bkRefusal($schedule(['price_vnd' => 189_000, 'tiers' => $tiers])))->toBe('invalid');
    }
    $plan = bkPlan('Gói bậc');
    expect(bkRefusal(fn () => app(SchedulePrice::class)->handle($staff, $plan, ['price_vnd' => 300_000, 'tiers' => [[2, 200_000]]])))->toBe('invalid');
});

it('holds every tier to the floor, and asks notice for a rise of any unit, a tier alone included', function (): void {
    $staff = bkStaff();
    $code = bkFeature($staff, 'feature.lang');
    bkPriceInForce($code, 199_000);
    app(RecordItemCost::class)->handle($staff, $code, 14_000);
    $schedule = fn (array $price): Closure => fn () => app(SchedulePrice::class)->handle($staff, $code, $price);

    // the floor formula is unchanged (the cost, 14 000), and the cheapest tier is held to it
    expect(app(PriceFloor::class)->floorFor($code, CarbonImmutable::now()))->toBe(14_000)
        ->and(bkRefusal($schedule(['price_vnd' => 199_000, 'tiers' => [[2, 13_999]]])))->toBe('below_floor')
        ->and(bkRefusal($schedule(['price_vnd' => 199_000, 'tiers' => [[2, 149_000]]])))->toBeNull();             // a cut from the second unit: today

    bkCustomers($code, 3);
    bkNextSecond();
    expect(bkRefusal($schedule(['price_vnd' => 199_000, 'tiers' => [[2, 169_000]]])))->toBe('notice')          // the next units rise
        ->and(bkRefusal($schedule(['price_vnd' => 199_000, 'tiers' => []])))->toBe('notice')                   // dropping the tiers is a rise too
        ->and(bkRefusal($schedule(['price_vnd' => 199_000, 'tiers' => [[2, 149_000], [3, 159_000]]])))->toBe('notice')
        ->and(bkRefusal($schedule(['price_vnd' => 199_000, 'tiers' => [[2, 169_000]], 'effective_from' => now()->addDays(15)->addMinute()])))->toBeNull()
        ->and(DB::table('billing_item_prices')->whereNull('cancelled_at')->latest('id')->value('notice_days'))->toBe(15);
    app(CancelScheduledPrice::class)->handle($staff, $code);

    expect(bkRefusal($schedule(['price_vnd' => 199_000, 'tiers' => [[2, 129_000]]])))->toBeNull()              // a cut of the next units: today
        ->and(DB::table('billing_item_prices')->whereNull('cancelled_at')->latest('id')->value('notice_days'))->toBeNull();
});

it('checks a plan\'s price against its components\' tiered amounts', function (): void {
    $staff = bkStaff();
    $base = bkBase($staff);
    $lang = bkFeature($staff, 'feature.lang', ['locales.extra' => 1]);
    bkPriceInForce($base, 100_000);
    app(SchedulePrice::class)->handle($staff, $lang, ['price_vnd' => 199_000, 'tiers' => [[2, 149_000]]]);
    $plan = bkPlan('Gói ba tiếng');
    app(SavePlanComposition::class)->handle($staff, $plan, [$base => 1, $lang => 3]);
    $refused = function (int $vnd) use ($staff, $plan): ?array {
        try {
            app(SchedulePrice::class)->handle($staff, $plan, ['price_vnd' => $vnd]);
        } catch (CatalogChangeRejected $e) {
            return [$e->reason, $e->details];
        }

        return null;
    };

    // components: 100 000 + 199 000 + 2 × 149 000 = 597 000, not 100 000 + 3 × 199 000 = 697 000
    expect($refused(600_000))->toBe(['not_below_retail', ['retail_vnd' => 597_000]])
        ->and($refused(500_000))->toBeNull()
        // the board's «Cộng giá lẻ» says what the check says
        ->and(PricingBoard::retail([$base => 1, $lang => 3], app(PricingBoard::class)->read()))->toBe([597_000, 2]);
});

/** @return list<array{from: int, vnd: int|null}> the tiers of $code's price in force for the customers of $applyTo */
function bkTiersFor(string $code, string $applyTo): array
{
    $id = (int) Catalog::priceInForce(bkItemId($code), $applyTo)?->id;

    return PriceTiers::of([$id])[$id] ?? [];
}

it('keeps, through a price-only change, the tiers of the row it replaces for its customers', function (): void {
    $staff = bkStaff();
    $code = bkFeature($staff, 'feature.lang');
    bkPriceInForce($code, 199_000);
    $schedule = fn (array $price): Closure => fn () => app(SchedulePrice::class)->handle($staff, $code, $price);

    // a renewal row with its tiers, then an offer to new buyers with tiers of its own, in force after it
    expect(bkRefusal($schedule(['price_vnd' => 199_000, 'tiers' => [[2, 149_000]]])))->toBeNull();
    bkNextSecond();
    expect(bkRefusal($schedule(['price_vnd' => 199_000, 'apply_to' => 'new_only', 'tiers' => [[2, 99_000]]])))->toBeNull();
    bkNextSecond();

    // the renewal price alone keeps the renewal tiers, never the offer's
    expect(bkRefusal($schedule(['price_vnd' => 189_000])))->toBeNull()
        ->and(bkTiersFor($code, 'renewal'))->toBe([['from' => 2, 'vnd' => 149_000]]);
    bkNextSecond();
    // an offer's price alone keeps the tiers of the row a new buyer pays now (the renewal 189 000 one,
    // which replaced the offer), never the superseded offer's
    expect(bkRefusal($schedule(['price_vnd' => 179_000, 'apply_to' => 'new_only'])))->toBeNull()
        ->and(bkTiersFor($code, 'new_only'))->toBe([['from' => 2, 'vnd' => 149_000]]);

    // a first offer to new buyers keeps the tiers they have from the renewal row
    $other = bkFeature($staff, 'feature.lang2');
    bkPriceInForce($other, 199_000);
    expect(bkRefusal(fn () => app(SchedulePrice::class)->handle($staff, $other, ['price_vnd' => 199_000, 'tiers' => [[2, 149_000]]])))->toBeNull();
    bkNextSecond();
    expect(bkRefusal(fn () => app(SchedulePrice::class)->handle($staff, $other, ['price_vnd' => 169_000, 'apply_to' => 'new_only'])))->toBeNull()
        ->and(bkTiersFor($other, 'new_only'))->toBe([['from' => 2, 'vnd' => 149_000]]);
});

it('quotes a new buyer the tiered amount after an offer that changes the price alone', function (): void {
    $staff = bkStaff();
    $code = bkFeature($staff, 'feature.lang');
    bkPriceInForce($code, 199_000);
    app(SchedulePrice::class)->handle($staff, $code, ['price_vnd' => 199_000, 'tiers' => [[2, 149_000]]]);
    bkNextSecond();
    app(SchedulePrice::class)->handle($staff, $code, ['price_vnd' => 189_000, 'apply_to' => 'new_only']);
    bkNextSecond();

    // what a new buyer of two languages is quoted (SiteCatalog → QuoteCatalog::prices, as a quote reads it)
    $price = SiteCatalog::at(CarbonImmutable::now())->features['feature.lang']['price'] ?? null;
    expect($price)->not->toBeNull()
        ->and([$price['vnd'] ?? null, $price['tiers'] ?? null])->toBe([189_000, [['from' => 2, 'vnd' => 149_000]]])
        ->and(PriceTiers::amount($price['vnd'] ?? 0, $price['tiers'] ?? [], 2))->toBe(338_000);                // 189 000 + 149 000, not 2 × 189 000
});

it('says in its own words that a price saved alone is below a tier it keeps, writing nothing', function (): void {
    $staff = bkStaff();
    $code = bkFeature($staff, 'feature.lang');
    bkPriceInForce($code, 199_000);
    app(SchedulePrice::class)->handle($staff, $code, ['price_vnd' => 199_000, 'tiers' => [[2, 149_000]]]);
    bkNextSecond();
    $rows = DB::table('billing_item_prices')->count();

    try {
        app(SchedulePrice::class)->handle($staff, $code, ['price_vnd' => 139_000]);
        $refusal = null;
    } catch (CatalogChangeRejected $e) {
        $refusal = [$e->reason, $e->details];
    }

    expect($refusal)->toBe(['below_tier', ['from' => 2, 'tier_vnd' => 149_000]])
        ->and(DB::table('billing_item_prices')->count())->toBe($rows)
        // the same price with tiers set again goes through; tiers given that do not fit stay `invalid`
        ->and(bkRefusal(fn () => app(SchedulePrice::class)->handle($staff, $code, ['price_vnd' => 139_000, 'tiers' => [[2, 149_000]]])))->toBe('invalid')
        ->and(bkRefusal(fn () => app(SchedulePrice::class)->handle($staff, $code, ['price_vnd' => 139_000, 'tiers' => [[2, 129_000]]])))->toBeNull();
});
