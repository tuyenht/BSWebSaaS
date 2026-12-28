<?php

use App\Modules\Admin\Livewire\Platform\Plans\Edit;
use App\Modules\Admin\Livewire\Platform\Plans\Index;
use App\Modules\Admin\Livewire\Platform\Pricing\Index as PricingIndex;
use App\Modules\Admin\Support\Plans\PlanCatalog;
use App\Modules\Admin\Support\Plans\PlanFeatureText;
use App\Modules\Admin\Support\Plans\PlanImpact;
use App\Modules\Admin\Support\PlatformPlans;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\SiteLimit;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Tenancy\Models\Plan;
use Dom\HTMLDocument;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * «Sửa gói» (design 30), its two read-only parts: «Giá bán» says the plan's price in force, or why there is
 * none, with a link to where prices change; and a feature row lowered under what customers on the plan
 * already use says whom it touches — customers, websites, three of them by name and use. Only the six
 * features with a usage figure warn; a website with its own value, an archived one and one on another plan
 * never count; past the most websites read one at a time nothing is said rather than a part of the count.
 * The page's own count of customers takes in those with only a website on the plan, so it never says fewer
 * than the line under a row.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy(); // customer T1 (id 1) with websites A (id 1) and B (id 2)
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity cascade');
    DB::connection('pgsql_admin')->table('tenants')->update(['plan_id' => null]);
    deleteAllPlans();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    app()->setLocale('vi');
    Cache::flush();
});

function peiStaff(string $role = 'billing'): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh();
}

/** @param  array<string, bool|int>  $grants */
function peiPlan(array $grants = [], string $name = 'Cơ bản'): Plan
{
    $staff = peiStaff();
    $plan = app(PlatformPlans::class)->create($staff, $name, true);
    app(PlatformPlans::class)->setFeatures($staff, $plan, $grants);

    return $plan->fresh();
}

/** Customer 1 and its websites on $plan. */
function peiOn(Plan $plan): Plan
{
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['plan_id' => $plan->id]);
    DB::connection('pgsql_admin')->table('sites')->where('tenant_id', 1)->update(['plan_id' => $plan->id]);

    return $plan;
}

/** One more customer with $websites websites, all on $plan ($onSite: the websites carry it themselves); the websites' ids. */
function peiCustomer(string $name, int $websites, ?Plan $plan, bool $onSite = true): array
{
    $admin = DB::connection('pgsql_admin');
    $customer = (int) $admin->table('tenants')->insertGetId([
        'ulid' => (string) Str::ulid(), 'name' => $name, 'settings' => '{}', 'plan_id' => $plan?->id, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $ids = [];
    for ($i = 1; $i <= $websites; $i++) {
        $ids[] = (int) $admin->table('sites')->insertGetId([
            'ulid' => (string) Str::ulid(), 'tenant_id' => $customer, 'name' => $name.' '.$i, 'status' => 'active',
            'plan_id' => $onSite ? $plan?->id : null, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    return $ids;
}

function peiOwnValue(int $site, string $key, bool|int $value): void
{
    DB::connection('pgsql_admin')->table('site_features')->insert([
        'site_id' => $site, 'feature_key' => $key, 'value' => json_encode($value), 'created_at' => now(), 'updated_at' => now(),
    ]);
}

/** Makes website $site use $n of $key. */
function peiUse(int $site, string $key, int $n): void
{
    $admin = DB::connection('pgsql_admin');
    $at = ['created_at' => now(), 'updated_at' => now()];
    match ($key) {
        'custom_domains.max' => $admin->table('domains')->insert(array_map(fn (int $i): array => [
            'site_id' => $site, 'hostname' => "rieng-{$site}-{$i}.test", 'kind' => 'custom', 'is_primary' => false, 'verified_at' => now(), ...$at,
        ], range(1, $n))),
        'locales.max' => $admin->table('site_locales')->upsert(array_map(fn (string $locale): array => [
            'site_id' => $site, 'locale' => $locale, 'is_default' => $locale === 'vi', 'enabled' => true, ...$at,
        ], array_slice(['vi', 'en', 'ja', 'zh', 'ko'], 0, $n)), ['site_id', 'locale']),
        'media.storage_mb' => $admin->table('site_counters')->insert([
            'site_id' => $site, 'metric' => 'media.bytes', 'subject_id' => 0, 'value' => $n * 1048576,
        ]),
        'rbac.custom_roles' => $admin->table('roles')->insert(array_map(fn (int $i): array => [
            'site_id' => $site, 'name' => 'own-'.$i, 'guard_name' => 'web', 'is_system' => false, ...$at,
        ], range(1, $n))),
        'workflow.editorial' => app(Tenancy::class)->enter($site, function () use ($n, $site, $at): void {
            foreach (range(1, $n) as $i) {
                $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => $i]);
                ContentSection::query()->create(['key' => 'loai-'.$i, 'label' => 'Loại '.$i, 'entry_type' => 'post', 'taxonomy_id' => $category->id]);
                DB::table('workflows')->insert([
                    'site_id' => $site, 'key' => 'loai-'.$i, 'name' => 'Duyệt '.$i, 'applies_to_type' => 'loai-'.$i,
                    'template' => 'admin_approval', 'is_active' => true, ...$at,
                ]);
            }
        }),
    };
}

/** The line under $key's row once its form field holds $value; null when there is none. */
function peiLine(Plan $plan, string $key, string $value, ?User $staff = null): ?string
{
    $page = Livewire::actingAs($staff ?? peiStaff())->test(Edit::class, ['key' => $plan->key]);
    PlanFeatureText::isLimit($key) ? $page->set('features.'.Edit::field($key), $value) : $page->call('pick', $key, $value);

    return $page->viewData('impact')[$key] ?? null;
}

function peiSays(string $key, int $customers, int $sites, string $list): string
{
    return __(PlanFeatureText::isLimit($key) ? 'admin.plans_impact_limit' : 'admin.plans_impact_switch', compact('customers', 'sites', 'list'));
}

/** @return list<string> the statements sent while $work runs */
function peiStatements(Closure $work): array
{
    $sent = [];
    $on = true;
    DB::listen(function (QueryExecuted $q) use (&$sent, &$on): void {
        if ($on) {
            $sent[] = $q->sql;
        }
    });
    $work();
    $on = false;

    return $sent;
}

function peiPrice(Plan $plan, int $vnd, ?int $yearly, string $from = '-1 hour', string $applyTo = 'renewal'): void
{
    DB::connection('pgsql_admin')->table('billing_item_prices')->insert([
        'item_id' => DB::table('billing_items')->where('plan_id', $plan->id)->value('id'), 'effective_from' => now()->modify($from),
        'price_vnd' => $vnd, 'yearly_months' => $yearly, 'apply_to' => $applyTo,
    ]);
}

/** A price cancelled while it waited, whose start has since passed (one already in force cannot be cancelled). */
function peiCancelledPrice(Plan $plan, int $vnd): void
{
    $admin = DB::connection('pgsql_admin');
    $id = $admin->table('billing_item_prices')->insertGetId([
        'item_id' => DB::table('billing_items')->where('plan_id', $plan->id)->value('id'),
        'effective_from' => DB::raw("clock_timestamp() + interval '2 seconds'"), 'price_vnd' => $vnd, 'yearly_months' => 10,
    ]);
    $admin->table('billing_item_prices')->where('id', $id)->update(['cancelled_at' => now()]);
    $admin->select('select pg_sleep(greatest(0, extract(epoch from effective_from - clock_timestamp())) + 0.05) from billing_item_prices where id = ?', [$id]);
}

/** The custom plan as the catalog adds it: its item is the composed one, never priced and never on sale. */
function peiCustomPlan(): Plan
{
    $admin = DB::connection('pgsql_admin');
    $id = (int) $admin->table('plans')->insertGetId([
        'key' => 'custom', 'name' => 'Tùy chỉnh', 'is_active' => false, 'is_free' => false, 'sort_order' => 90, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $admin->table('billing_items')->insert([
        'code' => 'plan.custom', 'kind' => 'plan', 'plan_id' => $id, 'recurrence' => 'monthly', 'scope' => 'site', 'is_sold' => false, 'is_composition' => true,
    ]);

    return Plan::query()->findOrFail($id);
}

// ---- «Giá bán» ----

it('shows the price in force now and what 12 months paid ahead cost, with the link to change it', function (int $months): void {
    $plan = peiPlan();
    peiPrice($plan, 99000, 12, '-2 days');
    peiPrice($plan, 390000, $months);
    peiPrice($plan, 990000, 9, '+10 days');

    Livewire::actingAs(peiStaff())->test(Edit::class, ['key' => $plan->key])
        ->assertSee(__('admin.plans_price_title'))
        ->assertSeeHtml('>390.000 ₫</b>')
        ->assertSee('/tháng · chưa gồm VAT')
        ->assertSee('Trả trước 12 tháng: '.PricingIndex::money(390000 * $months)." (tính {$months} tháng).")
        ->assertSee('Đổi giá ở Giá & bán hàng')
        ->assertSeeHtml('href="'.route('platform.pricing.index', ['tab' => 'prices']).'"')
        ->assertDontSee('990.000')
        ->assertDontSeeHtml('id="plan-price"');
})->with([10, 11, 12]);

it('says nothing about 12 months for a price sold by the month only', function (): void {
    $plan = peiPlan();
    peiPrice($plan, 390000, null);

    Livewire::actingAs(peiStaff())->test(Edit::class, ['key' => $plan->key])
        ->assertSee('390.000 ₫')
        ->assertDontSee('Trả trước 12 tháng');
});

it('says why a free plan, a plan without a price and a plan not saved yet show none, each with its own link', function (): void {
    $staff = peiStaff();
    $to = 'href="'.route('platform.pricing.index', ['tab' => 'prices']).'"';
    $free = peiPlan([], 'Miễn phí');
    DB::connection('pgsql_admin')->table('plans')->where('id', $free->id)->update(['is_free' => true]);
    $none = peiPlan([], 'Chưa giá');
    peiPrice($none, 500000, 10, '+5 days'); // waiting, not in force

    Livewire::actingAs($staff)->test(Edit::class, ['key' => $free->key])
        ->assertSee('Gói miễn phí, không thu tiền.')->assertSee('Xem ở Giá & bán hàng')->assertSeeHtml($to)->assertDontSee('chưa gồm VAT');
    Livewire::actingAs($staff)->test(Edit::class, ['key' => $none->key])
        ->assertSee('Gói này chưa có giá bán.')->assertSee('Đặt giá ở Giá & bán hàng')->assertSeeHtml($to)->assertDontSee('500.000');
    Livewire::actingAs($staff)->test(Edit::class)
        ->assertSee('Lưu gói trước, rồi đặt giá ở màn Giá & bán hàng.')->assertSee('Mở Giá & bán hàng')->assertSeeHtml($to);
});

it('passes over a cancelled price: the one before it is in force, and with none before it the plan has no price', function (): void {
    $plan = peiPlan();
    peiCancelledPrice($plan, 990000);

    Livewire::actingAs(peiStaff())->test(Edit::class, ['key' => $plan->key])
        ->assertSee('Gói này chưa có giá bán.')
        ->assertDontSee('990.000');

    peiPrice($plan, 390000, 10, '-2 days');
    Livewire::actingAs(peiStaff())->test(Edit::class, ['key' => $plan->key])
        ->assertSeeHtml('>390.000 ₫</b>')
        ->assertDontSee('990.000');
});

it('shows what a new customer pays now, a price for new customers only included', function (): void {
    $plan = peiPlan();
    peiPrice($plan, 390000, 10, '-2 days');
    peiPrice($plan, 450000, 11, '-1 hour', applyTo: 'new_only');

    Livewire::actingAs(peiStaff())->test(Edit::class, ['key' => $plan->key])
        ->assertSeeHtml('>450.000 ₫</b>')
        ->assertSee('(tính 11 tháng).')
        ->assertDontSee('390.000');
});

it('says the custom plan has no price of its own, and offers nowhere to set one', function (string $locale): void {
    app()->setLocale($locale);
    $custom = peiCustomPlan();

    Livewire::actingAs(peiStaff())->test(Edit::class, ['key' => $custom->key])
        ->assertViewHas('price', fn (array $price): bool => $price['state'] === 'composed')
        ->assertSee(__('admin.pricing_err_composition_plan'))
        ->assertDontSee(__('admin.plans_price_none'))
        ->assertDontSee(__('admin.plans_price_go_none'))
        ->assertDontSeeHtml('href="'.route('platform.pricing.index', ['tab' => 'prices']).'"');

    // any other plan keeps the link
    Livewire::actingAs(peiStaff())->test(Edit::class, ['key' => peiPlan()->key])
        ->assertSee(__('admin.plans_price_none'))
        ->assertSeeHtml('href="'.route('platform.pricing.index', ['tab' => 'prices']).'"');
})->with(['vi', 'en']);

it('shows neither the price nor the link, and reads no use, for a member who may not see plans', function (): void {
    $plan = peiOn(peiPlan(['sites.max' => 5]));
    peiPrice($plan, 390000, 10);
    $support = peiStaff('support');

    $sent = peiStatements(fn () => Livewire::actingAs($support)->test(Edit::class, ['key' => $plan->key])
        ->set('features.sites__max', '1')
        ->assertViewHas('impact', [])
        ->assertViewHas('price', fn (mixed $value): bool => $value === null)
        ->assertViewHas('canPricing', false)
        ->assertDontSee('390.000')
        ->assertDontSeeHtml('tab=prices'));

    expect(implode("\n", $sent))->not->toContain('billing_item_prices')->not->toContain('site_features')->not->toContain('"sites"');
});

// ---- the customers on the plan ----

it('counts a customer whose website alone carries the plan, so the page never says nobody above a line naming one', function (): void {
    $plan = peiPlan(['locales.max' => 5]);
    $other = peiPlan([], 'Gói khác');
    [$bought] = peiCustomer('Mua cho website', 2, $plan); // two websites carry it, the customer is on another plan
    DB::connection('pgsql_admin')->table('tenants')->where('name', 'Mua cho website')->update(['plan_id' => $other->id]);
    peiUse($bought, 'locales.max', 3);
    $staff = peiStaff();

    $page = Livewire::actingAs($staff)->test(Edit::class, ['key' => $plan->key])
        ->assertSee(__('admin.plans_edit_desc_customers', ['n' => 1]))
        ->assertDontSee(__('admin.plans_edit_desc_none'))
        ->set('features.locales__max', '2')
        ->assertViewHas('impact', ['locales.max' => peiSays('locales.max', 1, 1, 'Mua cho website 1 — 3 ngôn ngữ')])
        ->call('save');
    expect(session('plans.toast')['text'])->toBe(__('admin.plans_toast_saved_applied', ['name' => $plan->name, 'n' => 1]));
    $page->assertHasNoErrors();

    // the list says the same, and so does the note when it is taken off sale; the pill agrees on both pages
    Livewire::actingAs($staff)->test(Index::class)
        ->assertViewHas('all', fn (array $all): bool => array_column($all, 'customers', 'key') === [$plan->key => 1, $other->key => 1])
        ->call('toggleSold', $plan->key)
        ->assertSet('toast', __('admin.plans_toast_sold_off_kept', ['name' => $plan->name, 'n' => 1]));
});

it('counts each customer once per plan, live websites only, the same in the list and on each plan, in one statement', function (): void {
    $plan = peiOn(peiPlan());                                         // T1 and both its websites: 1
    $other = peiPlan([], 'Gói khác');
    peiCustomer('Chỉ khách', 1, $plan, onSite: false);                // on it, its website carrying none
    peiCustomer('Chỉ website', 3, $plan);
    [$archived] = peiCustomer('Lưu trữ', 1, $plan);
    [$trashed] = peiCustomer('Website đã xóa', 1, $plan);
    peiCustomer('Khách đã xóa', 1, $plan);
    [$both] = peiCustomer('Hai gói', 1, $other);                      // on the other plan, its website on this one
    $admin = DB::connection('pgsql_admin');
    $admin->table('tenants')->whereIn('name', ['Chỉ website', 'Lưu trữ', 'Website đã xóa'])->update(['plan_id' => null]);
    $admin->table('sites')->where('id', $archived)->update(['status' => 'archived']);
    $admin->table('sites')->where('id', $trashed)->update(['deleted_at' => now()]);
    $admin->table('sites')->where('id', $both)->update(['plan_id' => $plan->id]);
    $admin->table('tenants')->where('name', 'Khách đã xóa')->update(['deleted_at' => now()]);
    $catalog = app(PlanCatalog::class);

    $sent = peiStatements(function () use ($catalog, $plan, $other): void {
        expect($catalog->customerCounts())->toEqual([$plan->key => 4, $other->key => 1]);
    });
    expect($sent)->toHaveCount(1)
        ->and(peiStatements(fn () => expect($catalog->customersOn($plan))->toBe(4)))->toHaveCount(1)
        ->and($catalog->customersOn($other))->toBe(1)
        ->and(array_column($catalog->plans(), 'customers', 'key'))->toBe([$plan->key => 4, $other->key => 1]);
});

it('calls a plan off sale with a website on it «no longer sold», on its page as in the list', function (): void {
    $custom = peiCustomPlan();
    $status = fn (): array => [
        Livewire::actingAs(peiStaff())->test(Edit::class, ['key' => $custom->key])->viewData('status'),
        array_column(app(PlanCatalog::class)->plans(), 'status', 'key')[$custom->key],
    ];

    expect($status())->toBe(['new', 'new']);
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['plan_id' => $custom->id]);
    expect($status())->toBe(['off', 'off']);
});

// ---- the line under a lowered row ----

it('names the website using more than the new limit, and says nothing for a value it still fits', function (string $key, int $plan, int $uses, string $text): void {
    $plan = peiOn(peiPlan([$key => $plan]));
    peiUse(1, $key, $uses);

    expect(peiLine($plan, $key, (string) ($uses - 1)))->toBe(peiSays($key, 1, 1, 'A — '.$text))
        ->and(peiLine($plan, $key, (string) $uses))->toBeNull()
        ->and(peiLine($plan, $key, '9999'))->toBeNull();
})->with([
    'own domains' => ['custom_domains.max', 9, 3, '3 tên miền riêng'],
    'languages' => ['locales.max', 9, 3, '3 ngôn ngữ'],
    'media' => ['media.storage_mb', 9000, 1200, '1.200 MB'],
]);

it('names the website using a switch turned off, by «Không» or by its default', function (string $key, string $text): void {
    $plan = peiOn(peiPlan([$key => true]));
    peiUse(1, $key, 2);

    expect(peiLine($plan, $key, 'off'))->toBe(peiSays($key, 1, 1, 'A — '.$text))
        ->and(peiLine($plan, $key, ''))->toBe(peiSays($key, 1, 1, 'A — '.$text))
        ->and(peiLine($plan, $key, 'on'))->toBeNull();

    // a switch that was off already takes nothing away
    $off = peiOn(peiPlan([], 'Đang tắt'));
    expect(peiLine($off, $key, 'off'))->toBeNull()
        ->and(peiLine($off, $key, 'on'))->toBeNull();
})->with([
    'approval' => ['workflow.editorial', '2 loại nội dung đang bật duyệt'],
    'own groups' => ['rbac.custom_roles', '2 nhóm tự tạo'],
]);

it('warns when a limit is emptied and the system default is under what is used', function (string $key, int $uses, string $text): void {
    $plan = peiOn(peiPlan([$key => 900]));
    peiUse(1, $key, $uses);

    expect(peiLine($plan, $key, ''))->toBe(peiSays($key, 1, 1, 'A — '.$text));
})->with([
    'own domains, default 1' => ['custom_domains.max', 2, '2 tên miền riêng'],
    'languages, default 1' => ['locales.max', 2, '2 ngôn ngữ'],
    'media, default 500' => ['media.storage_mb', 600, '600 MB'],
]);

it('says nothing for a row with a wrong number', function (): void {
    $plan = peiOn(peiPlan(['sites.max' => 5]));

    Livewire::actingAs(peiStaff())->test(Edit::class, ['key' => $plan->key])
        ->set('features.sites__max', '0')
        ->assertSee(__('admin.plans_err_min', ['min' => 1, 'unit' => 'website']))
        ->assertViewHas('impact', []);
});

it('leaves out a website with its own value and an archived or removed one', function (string $key): void {
    $limit = PlanFeatureText::isLimit($key);
    $plan = peiOn(peiPlan([$key => $limit ? 9 : true]));
    peiUse(1, $key, 3);
    peiUse(2, $key, 3);
    $to = $limit ? '1' : 'off';
    $admin = DB::connection('pgsql_admin');

    expect(peiLine($plan, $key, $to))->toContain('(2 website)');

    peiOwnValue(1, $key, $limit ? 9 : true);
    Cache::flush();
    expect(peiLine($plan, $key, $to))->toContain('(1 website)')->toContain('B — ')->not->toContain('A — ');

    $admin->table('sites')->where('id', 2)->update(['status' => 'archived']);
    expect(peiLine($plan, $key, $to))->toBeNull();

    $admin->table('sites')->where('id', 2)->update(['status' => 'active', 'deleted_at' => now()]);
    expect(peiLine($plan, $key, $to))->toBeNull();

    $admin->table('sites')->where('id', 2)->update(['deleted_at' => null]);
    $admin->table('tenants')->where('id', 1)->update(['deleted_at' => now()]);
    expect(peiLine($plan, $key, $to))->toBeNull();
})->with(['custom_domains.max', 'locales.max', 'media.storage_mb', 'workflow.editorial', 'rbac.custom_roles']);

it('counts a name and its www. spelling as one domain', function (): void {
    $plan = peiOn(peiPlan(['custom_domains.max' => 5]));
    peiUse(1, 'custom_domains.max', 1);
    DB::connection('pgsql_admin')->table('domains')->insert([
        'site_id' => 1, 'hostname' => 'www.rieng-1-1.test', 'kind' => 'custom', 'is_primary' => false, 'verified_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);

    expect(peiLine($plan, 'custom_domains.max', '1'))->toBeNull()
        ->and(peiLine($plan, 'custom_domains.max', '0'))->toBe(peiSays('custom_domains.max', 1, 1, 'A — 1 tên miền riêng'));
});

it('adds the languages bought and given to the new language limit', function (): void {
    $plan = peiOn(peiPlan(['locales.max' => 4]));
    peiUse(1, 'locales.max', 4);
    peiOwnValue(1, 'locales.extra', 1);
    peiOwnValue(1, 'locales.gift', 1);

    expect(peiLine($plan, 'locales.max', '2'))->toBeNull()
        ->and(peiLine($plan, 'locales.max', '1'))->toBe(peiSays('locales.max', 1, 1, 'A — 4 ngôn ngữ'));
});

it('follows the plan a website carries, else its customer\'s', function (): void {
    $plan = peiPlan(['custom_domains.max' => 5]);
    $other = peiPlan(['custom_domains.max' => 5], 'Gói khác');
    [$inherits] = peiCustomer('Theo khách', 1, $plan, onSite: false);
    [$paysOther] = peiCustomer('Tự trả gói khác', 1, $plan);
    DB::connection('pgsql_admin')->table('sites')->where('id', $paysOther)->update(['plan_id' => $other->id]);
    foreach ([$inherits, $paysOther] as $site) {
        peiUse($site, 'custom_domains.max', 2);
    }

    expect(peiLine($plan, 'custom_domains.max', '1'))->toBe(peiSays('custom_domains.max', 1, 1, 'Theo khách 1 — 2 tên miền riêng'))
        ->and(peiLine($other, 'custom_domains.max', '1'))->toBe(peiSays('custom_domains.max', 1, 1, 'Tự trả gói khác 1 — 2 tên miền riêng'));
});

it('counts the customers over the website limit exactly as the limit itself does', function (): void {
    $plan = peiOn(peiPlan(['sites.max' => 9]));                 // T1: A and B
    [$paid] = peiCustomer('Có trả tiền', 3, $plan);             // 3, one of them paid up: counts 2
    [$late] = peiCustomer('Trễ hạn', 2, $plan);                 // 2, one past due: still counts 2
    [$archived] = peiCustomer('Có lưu trữ', 2, $plan);          // an archived one still takes its place
    [$gone] = peiCustomer('Có xóa', 2, $plan);                  // one in the trash: counts 1
    peiCustomer('Gói khác', 4, null);
    $admin = DB::connection('pgsql_admin');
    $admin->table('sites')->where('id', $archived)->update(['status' => 'archived']);
    $admin->table('sites')->where('id', $gone)->update(['deleted_at' => now()]);
    peiPrice($plan, 100000, 10);
    $item = DB::table('billing_items')->where('plan_id', $plan->id)->value('id');
    foreach ([[$paid, 'active'], [$late, 'past_due']] as [$site, $status]) {
        $admin->table('subscriptions')->insert([
            'ulid' => (string) Str::ulid(), 'tenant_id' => $admin->table('sites')->where('id', $site)->value('tenant_id'), 'site_id' => $site,
            'item_id' => $item, 'kind' => 'plan', 'quantity' => 1, 'cycle' => 'monthly', 'status' => $status,
            'price_id' => $admin->table('billing_item_prices')->where('item_id', $item)->value('id'),
            'current_period_start' => now()->subDays(3), 'current_period_end' => now()->addDays(27),
        ]);
    }

    $expected = $admin->table('tenants')->where('plan_id', $plan->id)->pluck('id')
        ->map(fn (mixed $id): int => app(SiteLimit::class)->counted((int) $id))->filter(fn (int $n): bool => $n > 1);
    expect($expected->values()->all())->toBe([2, 2, 2, 2])
        ->and(peiLine($plan, 'sites.max', '1'))->toBe(peiSays('sites.max', 4, 8, 'T1 — 2 website; Có trả tiền — 2 website; Trễ hạn — 2 website; …'))
        ->and(peiLine($plan, 'sites.max', ''))->toContain('4 khách') // the default is 1
        ->and(peiLine($plan, 'sites.max', '2'))->toBeNull();
});

it('names three websites, then «…», with every customer and website counted', function (): void {
    $plan = peiOn(peiPlan(['custom_domains.max' => 5, 'locales.max' => 5]));
    $more = peiCustomer('Khách hai', 2, $plan);
    foreach ([1, 2, ...$more] as $site) {
        peiUse($site, 'custom_domains.max', 2);
        peiUse($site, 'locales.max', 2);
    }

    expect(peiLine($plan, 'custom_domains.max', '1'))->toBe(peiSays('custom_domains.max', 2, 4, 'A — 2 tên miền riêng; B — 2 tên miền riêng; Khách hai 1 — 2 tên miền riêng; …'))
        ->and(peiLine($plan, 'locales.max', '1'))->toBe(peiSays('locales.max', 2, 4, 'A — 2 ngôn ngữ; B — 2 ngôn ngữ; Khách hai 1 — 2 ngôn ngữ; …'));

    DB::connection('pgsql_admin')->table('sites')->where('id', $more[1])->update(['deleted_at' => now()]);
    expect(peiLine($plan, 'locales.max', '1'))->toEndWith('Khách hai 1 — 2 ngôn ngữ. Không gỡ thứ khách đang có, chỉ chặn thêm mới.');
});

it('draws the line as a polite warning under its row, the website\'s name escaped', function (): void {
    $plan = peiOn(peiPlan(['locales.max' => 5]));
    peiUse(1, 'locales.max', 3);
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['name' => '<b>Shop</b> :sites']);

    $page = Livewire::actingAs(peiStaff())->test(Edit::class, ['key' => $plan->key])
        ->assertDontSee('Ảnh hưởng')
        ->set('features.locales__max', '2')
        ->assertSeeHtml('&lt;b&gt;Shop&lt;/b&gt; :sites — 3 ngôn ngữ.')
        ->assertDontSeeHtml('<b>Shop</b>');

    expect($page->html())->toMatch('/<div role="none"[^>]*bg-admin-warning/')
        // what the browser holds and sends back never carries customers' websites
        ->and(json_encode($page->snapshot))->not->toContain('Shop');
});

it('ties a row\'s control to its warning, in a status line that is there before its text', function (string $key, string $wrong, string $lower): void {
    $plan = peiOn(peiPlan([$key => $lower === 'off' ? true : 5]));
    peiUse(1, $key, 3);
    $id = 'plan-f-'.str_replace(['.', '_'], '-', $key);
    $page = Livewire::actingAs(peiStaff())->test(Edit::class, ['key' => $plan->key]);
    $row = function () use ($page, $id): array {
        $html = HTMLDocument::createFromString($page->html(), LIBXML_NOERROR);

        return [
            $html->querySelector('[aria-labelledby="'.$id.'-l"]')?->getAttribute('aria-describedby'),
            $html->getElementById($id.'-live')?->getAttribute('role'),
            trim((string) $html->getElementById($id.'-live')?->textContent),
            trim((string) $html->getElementById($id.'-w')?->textContent),
        ];
    };
    $put = fn (string $value) => $lower === 'off' ? $page->call('pick', $key, $value) : $page->set('features.'.Edit::field($key), $value);

    expect($row())->toBe([null, 'status', '', '']);

    $put($lower);
    $line = $page->viewData('impact')[$key];
    expect($row())->toBe([$id.'-w', 'status', $line, $line]);

    if ($wrong !== '') {
        $put($wrong);
        expect($row())->toBe([$id.'-e', 'status', '', '']);
    }
    $page->call('resetChanges');
    expect($row())->toBe([null, 'status', '', '']);
})->with([
    'a number' => ['locales.max', '0', '2'],
    'a switch' => ['rbac.custom_roles', '', 'off'],
]);

it('says nothing for the four features read website by website past the most it reads, and stays exact for the two others', function (): void {
    app()->bind(PlanImpact::class, fn ($app): PlanImpact => new PlanImpact($app->make(Tenancy::class), 2));
    $plan = peiOn(peiPlan(['sites.max' => 9, 'custom_domains.max' => 9, 'locales.max' => 9, 'media.storage_mb' => 900, 'workflow.editorial' => true, 'rbac.custom_roles' => true]));
    peiUse(1, 'custom_domains.max', 2);
    peiUse(1, 'locales.max', 3);
    peiUse(1, 'media.storage_mb', 800);
    peiUse(1, 'workflow.editorial', 1);
    peiUse(1, 'rbac.custom_roles', 1);
    $lower = ['locales.max' => '1', 'media.storage_mb' => '1', 'workflow.editorial' => 'off', 'rbac.custom_roles' => 'off'];

    foreach ($lower as $key => $value) {
        expect(peiLine($plan, $key, $value))->toContain('A — '); // two websites: at the most, all read
    }

    [$third] = peiCustomer('Khách hai', 1, $plan);
    $sent = peiStatements(function () use ($plan, $lower): void {
        foreach ($lower as $key => $value) {
            expect(peiLine($plan, $key, $value))->toBeNull();
        }
    });
    expect(implode("\n", $sent))->not->toContain('site_features')
        ->and(peiLine($plan, 'sites.max', '1'))->toBe(peiSays('sites.max', 1, 2, 'T1 — 2 website'))
        ->and(peiLine($plan, 'custom_domains.max', '1'))->toBe(peiSays('custom_domains.max', 1, 1, 'A — 2 tên miền riêng'));

    // own values are read only for the websites over the new domain limit; past the most, no part of a count is shown
    peiUse(2, 'custom_domains.max', 2);
    peiUse($third, 'custom_domains.max', 2);
    expect(peiLine($plan, 'custom_domains.max', '1'))->toBeNull()
        ->and((new ReflectionClass(PlanImpact::class))->getConstant('MAX_WEBSITES'))->toBe(100);
});

it('reads no use on opening, nor while nothing is lowered', function (): void {
    $plan = peiOn(peiPlan(['sites.max' => 1, 'locales.max' => 2, 'media.storage_mb' => 100, 'custom_domains.max' => 1, 'users.max' => 9]));
    peiUse(1, 'locales.max', 3);
    $staff = peiStaff();

    $opened = null;
    $opening = peiStatements(function () use ($staff, $plan, &$opened): void {
        $opened = Livewire::actingAs($staff)->test(Edit::class, ['key' => $plan->key])->assertViewHas('impact', []);
    });
    // opening counts the customers on the plan (one statement, over the websites too) and reads no use
    expect(count(array_filter($opening, fn (string $sql): bool => str_contains($sql, '"sites"'))))->toBe(1)
        ->and(implode("\n", $opening))->not->toContain('site_features')->not->toContain('site_locales')->not->toContain('"domains"');

    $sent = peiStatements(fn () => $opened
        ->set('name', 'Tên mới')
        ->set('features.locales__max', '3')      // raised
        ->set('features.locales__max', '2')      // back to the saved value
        ->set('features.sites__max', '')         // emptied: the default is the same 1
        ->set('features.site__pages_max', '0')   // no usage figure for this feature
        ->call('pick', 'rbac.custom_roles', 'off')
        ->assertViewHas('impact', []));

    expect(implode("\n", $sent))->not->toContain('"sites"')->not->toContain('site_features')->not->toContain('site_locales')->not->toContain('"domains"');
});

it('reads each website once in five minutes however much is typed, and sends one statement for the two platform-wide counts', function (): void {
    $plan = peiOn(peiPlan(['sites.max' => 9, 'custom_domains.max' => 9, 'locales.max' => 9]));
    peiUse(1, 'locales.max', 3);
    $page = Livewire::actingAs(peiStaff())->test(Edit::class, ['key' => $plan->key]);
    $reads = fn (array $sent, string $table): int => count(array_filter($sent, fn (string $sql): bool => str_contains($sql, $table)));

    $first = peiStatements(fn () => $page->set('features.locales__max', '2')->assertViewHas('impact', fn (array $i): bool => isset($i['locales.max'])));
    $again = peiStatements(fn () => $page->set('features.locales__max', '1')->set('name', 'Khác')->assertViewHas('impact', fn (array $i): bool => isset($i['locales.max'])));

    // two websites: a row of counts and the media total each (both naming the own values)
    expect($reads($first, 'site_features'))->toBe(4)
        ->and($reads($again, 'site_features'))->toBe(0)
        ->and($reads($again, 'as "w"'))->toBe(2);

    $this->travel(PlanImpact::CACHE_SECONDS + 1)->seconds();
    expect($reads(peiStatements(fn () => $page->set('features.locales__max', '2')), 'site_features'))->toBe(4);

    // ten more customers change nothing in how many statements the platform-wide counts take
    $wide = fn (): array => peiStatements(fn () => $page->set('features.locales__max', '9')->set('features.sites__max', '1')->set('features.sites__max', '9')->set('features.custom_domains__max', '0'));
    $few = count($wide());
    $page->set('features.custom_domains__max', '9');
    foreach (range(1, 10) as $i) {
        peiCustomer('Khách '.$i, 2, $plan);
    }
    expect(count($wide()))->toBe($few);
});

it('leaves no website current after the reads, cut short or not, and keeps what it had read', function (): void {
    $plan = peiOn(peiPlan(['locales.max' => 5]));
    peiUse(1, 'locales.max', 3);
    $stored = fn (int $site): bool => Cache::has("admin:plans:usage:v1:{$plan->id}:{$site}");
    $reads = 0;
    DB::listen(function (QueryExecuted $q) use (&$reads): void {
        if ($reads !== null && str_contains($q->sql, 'site_locales') && ++$reads === 2) {
            throw new RuntimeException('cut short on the second website');
        }
    });

    expect(fn () => app(PlanImpact::class)->lines($plan->id, ['locales.max' => 1]))->toThrow(RuntimeException::class, 'cut short')
        ->and(app(CurrentSite::class)->hasId())->toBeFalse()
        ->and([$stored(1), $stored(2)])->toBe([true, false]);

    $reads = null;
    expect(app(PlanImpact::class)->lines($plan->id, ['locales.max' => 1]))->toHaveKey('locales.max')
        ->and(app(CurrentSite::class)->hasId())->toBeFalse()
        ->and([$stored(1), $stored(2)])->toBe([true, true]);
});

it('never shows a website of another plan, nor one that has left the plan', function (): void {
    $plan = peiOn(peiPlan(['locales.max' => 5, 'media.storage_mb' => 900]));
    $other = peiPlan(['locales.max' => 5, 'media.storage_mb' => 900], 'Gói khác');
    [$site] = peiCustomer('Người khác', 1, $other);
    peiUse(1, 'locales.max', 3);
    peiUse($site, 'locales.max', 4);

    expect(peiLine($plan, 'locales.max', '1'))->toBe(peiSays('locales.max', 1, 1, 'A — 3 ngôn ngữ'))
        ->and(peiLine($other, 'locales.max', '1'))->toBe(peiSays('locales.max', 1, 1, 'Người khác 1 — 4 ngôn ngữ'));

    // the reading is still cached, the website is no longer on the plan
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['plan_id' => $other->id]);
    expect(peiLine($plan, 'locales.max', '1'))->toBeNull()
        ->and(peiLine($other, 'locales.max', '1'))->toContain('2 khách (2 website)');
});

it('says nothing on a plan not saved yet', function (): void {
    peiOn(peiPlan(['sites.max' => 5]));

    Livewire::actingAs(peiStaff())->test(Edit::class)
        ->set('features.sites__max', '1')
        ->assertViewHas('impact', []);
});
