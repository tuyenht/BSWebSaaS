<?php

use App\Modules\Admin\Livewire\Platform\Pricing\Index;
use App\Modules\Billing\Actions\SaveItem;
use App\Modules\Billing\Actions\SavePlanComposition;
use App\Modules\Billing\Actions\SchedulePrice;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Actions\SavePlan;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * «Giá & bán hàng»: the platform's price board. Billing staff (and the top role) change feature prices,
 * build plans, schedule plan prices, run the AI add-on packs and the plan names per language, every
 * write through the catalog's own actions; support reads it to answer customers and can change
 * nothing. A refusal of the catalog reaches the operator in words, never as an error page.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate audit_logs restart identity cascade');
    $admin->table('tenants')->update(['plan_id' => null]);
    deleteAllPlans();
    $admin->table('platform_settings')->where('group_name', 'billing')->delete();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    app()->setLocale('vi');
    Cache::flush();
});

afterEach(function (): void {
    DB::connection('pgsql_admin')->table('tenants')->update(['plan_id' => null]);
    deleteAllPlans();
    DB::connection('pgsql_admin')->table('platform_settings')->where('group_name', 'billing')->delete();
});

function prStaff(?string $role = 'billing'): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    if ($role !== null) {
        app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
    }
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh();
}

function prItemId(string $code): int
{
    return (int) DB::table('billing_items')->where('code', $code)->value('id');
}

/** A price in force since an hour ago, written as install data. */
function prPriceInForce(string $code, int $vnd, ?int $yearly = null): void
{
    DB::connection('pgsql_admin')->table('billing_item_prices')->insert([
        'item_id' => prItemId($code), 'effective_from' => now()->subHour(), 'price_vnd' => $vnd, 'yearly_months' => $yearly,
    ]);
}

function prCostInForce(string $code, int $vnd): void
{
    DB::connection('pgsql_admin')->table('billing_item_costs')->insert([
        'item_id' => prItemId($code), 'effective_from' => now()->subHour(), 'cost_vnd' => $vnd,
    ]);
}

/**
 * A small catalog: one feature (cost 20.000, retail 50.000, sold singly), one plan made of it at
 * 39.000 a month (10 months a year), one monthly AI words pack (cost 5.000, 20.000 a month).
 *
 * @return array{feature: string, plan: string, pack: string}
 */
function prCatalog(User $staff, string $planName = 'Cơ bản', string $suffix = ''): array
{
    $feature = app(SaveItem::class)->create($staff, ['code' => 'feature.pr'.$suffix, 'kind' => 'feature', 'text' => ['name' => 'Trang tin tức'.$suffix]]);
    prCostInForce($feature, 20000);
    prPriceInForce($feature, 50000);
    app(SaveItem::class)->update($staff, $feature, ['is_sold' => true]);

    $plan = 'plan.'.app(SavePlan::class)->handle(null, $planName, false)->key;
    app(SavePlanComposition::class)->handle($staff, $plan, [$feature => 1]);
    prPriceInForce($plan, 39000, 10);

    $pack = app(SaveItem::class)->create($staff, ['code' => 'ai.words.pr'.$suffix, 'kind' => 'ai_pack', 'book' => 'words', 'units' => 10000,
        'recurrence' => 'monthly', 'text' => ['name' => 'Nội dung S'.$suffix]]);
    prCostInForce($pack, 5000);
    prPriceInForce($pack, 20000);

    return compact('feature', 'plan', 'pack');
}

/** @return list<int> the prices written for an item, oldest first */
function prPrices(string $code): array
{
    return DB::table('billing_item_prices')->where('item_id', prItemId($code))->whereNull('cancelled_at')
        ->orderBy('id')->pluck('price_vnd')->map(fn ($p): int => (int) $p)->all();
}

it('sends a guest to the platform login and refuses a website member', function (): void {
    $host = (string) config('tenancy.platform_host');
    $this->get("http://{$host}/pricing")->assertRedirect(route('platform.login'));

    $member = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($member, 'admin', ['users.manage', 'entries.view']));
    $this->actingAs($member)->get("http://{$host}/pricing")->assertForbidden();
});

it('shows billing staff the board on every tab, with the save bar and the price buttons', function (): void {
    $staff = prStaff();
    $c = prCatalog($staff);
    $host = (string) config('tenancy.platform_host');

    $this->actingAs($staff)->get("http://{$host}/pricing")->assertOk()
        ->assertSee(__('admin.platform_pricing'))
        ->assertSee(__('admin.pricing_rule_title'))
        ->assertSee('Trang tin tức')
        ->assertDontSee(Str::before(__('admin.pricing_readonly'), ':role'));

    $page = Livewire::actingAs($staff)->test(Index::class);
    foreach ([
        'feats' => [__('admin.pricing_rule_title'), __('admin.pricing_ft_sold_on')],
        'packs' => [__('admin.pricing_pk_info'), 'Cơ bản', __('admin.pricing_pk_add')],
        'prices' => [__('admin.pricing_pr_title'), __('admin.pricing_change_price')],
        'addons' => [__('admin.pricing_ad_sub_title'), 'Nội dung S', __('admin.pricing_ad_once_title')],
        'svcs' => [__('admin.pricing_sv_sub'), __('admin.pricing_sv_empty')],
        'langs' => [__('admin.pricing_tr_title'), __('admin.pricing_tr_missing')],
    ] as $tab => $texts) {
        $page->call('setTab', $tab)->assertSet('tab', $tab)->assertSee($texts);
    }
    $page->call('setTab', 'nope')->assertSet('tab', 'langs');
});

it('lets support read the board and refuses every write, changing nothing', function (): void {
    $staff = prStaff();
    $c = prCatalog($staff);
    $support = prStaff('support');
    $host = (string) config('tenancy.platform_host');

    $this->actingAs($support)->get("http://{$host}/pricing")->assertOk()
        ->assertSee('Trang tin tức')
        ->assertSee(Str::before(__('admin.pricing_readonly'), ':role'));

    foreach ([
        ['toggleFeatSold', [$c['feature']]], ['newPack', []], ['toggleComponent', [$c['feature']]], ['togglePackFlag', ['sold']],
        ['toggleAddon', [$c['pack'], 'sold']], ['approveCell', []], ['save', []], ['cancelSchedule', [$c['plan']]],
        ['openPlanPrice', [$c['plan']]], ['openAddon', [$c['pack']]], ['saveDialog', []],
    ] as [$method, $args]) {
        Livewire::actingAs($support)->test(Index::class)->call($method, ...$args)->assertForbidden();
    }

    expect(prPrices($c['plan']))->toBe([39000])
        ->and(prPrices($c['feature']))->toBe([50000]);
});

it('tells a platform user with no role here that the page is closed to their group', function (): void {
    $nobody = prStaff(null);

    Livewire::actingAs($nobody)->test(Index::class)
        ->assertSee(__('admin.pricing_noperm_title'))
        ->assertDontSee(__('admin.pricing_rule_title'));
    Livewire::actingAs($nobody)->test(Index::class)->call('save')->assertForbidden();
});

it('saves a new feature price through the catalog, and keeps one below its cost unsaved with the board\'s words', function (): void {
    $staff = prStaff();
    $c = prCatalog($staff);

    Livewire::actingAs($staff)->test(Index::class)
        ->set('featPrice.'.Index::k($c['feature']), '15000')
        ->call('save')
        ->assertSet('toast', __('admin.pricing_block_feats', ['n' => 1]))
        ->assertSee(__('admin.pricing_ft_below_cost'));
    expect(prPrices($c['feature']))->toBe([50000]);

    Livewire::actingAs($staff)->test(Index::class)
        ->set('featPrice.'.Index::k($c['feature']), '60000')
        ->call('save')
        ->assertSet('toast', __('admin.pricing_toast_saved'));
    expect(prPrices($c['feature']))->toBe([50000, 60000]);
});

it('changes a plan\'s price from today through the dialog', function (): void {
    $staff = prStaff();
    $c = prCatalog($staff);

    Livewire::actingAs($staff)->test(Index::class)
        ->call('setTab', 'prices')
        ->call('openPlanPrice', $c['plan'])
        ->assertSet('dlgOpen', true)
        ->assertSee(__('admin.pricing_dlg_plan_title', ['name' => 'Cơ bản']))
        ->set('dlgPrice', '45000')
        ->set('dlgFrom', now('Asia/Ho_Chi_Minh')->toDateString())
        ->call('saveDialog')
        ->assertSet('dlgOpen', false)
        ->assertSet('toast', __('admin.pricing_toast_plan_now', ['name' => 'Cơ bản']));

    expect(prPrices($c['plan']))->toBe([39000, 45000]);
});

it('keeps the dialog open with the board\'s words when the price is below the floor, writing nothing', function (): void {
    $staff = prStaff();
    $c = prCatalog($staff);

    Livewire::actingAs($staff)->test(Index::class)
        ->call('openPlanPrice', $c['plan'])
        ->set('dlgPrice', '10000')
        ->call('saveDialog')
        ->assertSet('dlgOpen', true)
        ->assertSee(__('admin.pricing_err_floor_plan', ['floor' => Index::money(20000)]));

    expect(prPrices($c['plan']))->toBe([39000]);
});

it('shows the catalog\'s refusal in words when a plan already has a price change waiting, and cancels that change', function (): void {
    $staff = prStaff();
    $c = prCatalog($staff);
    app(SchedulePrice::class)->handle($staff, $c['plan'], ['price_vnd' => 42000, 'effective_from' => now()->addMonths(2)]);

    $page = Livewire::actingAs($staff)->test(Index::class)
        ->call('openPlanPrice', $c['plan'])
        ->set('dlgPrice', '44000')
        ->call('saveDialog')
        ->assertSet('dlgOpen', true)
        ->assertSet('dlgFail', __('admin.pricing_err_schedule_pending'))
        ->assertSee(__('admin.pricing_err_schedule_pending'));
    expect(prPrices($c['plan']))->toBe([39000, 42000]);

    $page->set('dlgOpen', false)
        ->call('cancelSchedule', $c['plan'])
        ->assertSet('toast', __('admin.pricing_toast_cancelled', ['name' => 'Cơ bản']));
    expect(prPrices($c['plan']))->toBe([39000]);
});

it('adds an AI pack through the dialog, not on sale yet, and sells it with «Lưu»', function (): void {
    $staff = prStaff();
    prCatalog($staff);

    Livewire::actingAs($staff)->test(Index::class)
        ->call('setTab', 'addons')
        ->call('openAddon', null, 'once', 'words')
        ->set('dlgName', 'Nội dung M')
        ->set('dlgN', '50000')
        ->set('dlgPrice', '90000')
        ->set('dlgFrom', now('Asia/Ho_Chi_Minh')->toDateString())
        ->call('saveDialog')
        ->assertSet('toast', __('admin.pricing_toast_add_new', ['name' => 'Nội dung M']));

    $item = DB::table('billing_items')->where('kind', 'ai_pack')->where('units', 50000)->first();
    expect($item)->not->toBeNull()
        ->and($item->recurrence)->toBe('once')
        ->and((int) $item->valid_months)->toBe(12)
        ->and((bool) $item->is_sold)->toBeFalse()
        ->and(prPrices($item->code))->toBe([90000]);

    Livewire::actingAs($staff)->test(Index::class)
        ->call('toggleAddon', $item->code, 'sold')
        ->call('save')
        ->assertSet('toast', __('admin.pricing_toast_saved'));
    expect((bool) DB::table('billing_items')->where('code', $item->code)->value('is_sold'))->toBeTrue();
});

it('saves an approved translation of a plan\'s name and benefits, and refuses to approve fewer than three benefits', function (): void {
    $staff = prStaff();
    $c = prCatalog($staff);

    Livewire::actingAs($staff)->test(Index::class)
        ->call('setTab', 'langs')
        ->call('pickCell', $c['plan'], 'en')
        ->set('tr.en.'.Index::k($c['plan']).'.name', 'Basic')
        ->set('tr.en.'.Index::k($c['plan']).'.ben', "One\nTwo")
        ->call('approveCell')
        ->assertSet('toast', __('admin.pricing_tr_approve_err'))
        ->set('tr.en.'.Index::k($c['plan']).'.ben', "One\nTwo\nThree")
        ->call('save')
        ->assertSet('toast', __('admin.pricing_toast_saved'));

    $row = DB::table('billing_item_translations')->where('item_id', prItemId($c['plan']))->where('locale', 'en')->first();
    expect($row)->not->toBeNull()
        ->and($row->name)->toBe('Basic')
        ->and($row->status)->toBe('approved');
});

it('reads the board in the same number of queries whatever the size of the catalog', function (): void {
    $host = (string) config('tenancy.platform_host');
    $top = prStaff('super_admin');
    $staff = prStaff();
    $n = 0;
    $counting = false;
    DB::listen(function (QueryExecuted $q) use (&$n, &$counting): void {
        $n += (int) $counting;
    });
    $count = function (string $tab) use ($host, $top, &$n, &$counting): int {
        app(PlatformAccess::class)->forgetMemo();
        $n = 0;
        $counting = true;
        $this->actingAs($top)->get("http://{$host}/pricing?tab={$tab}")->assertOk();
        $counting = false;

        return $n;
    };

    prCatalog($staff, 'Một', 'a');
    $count('feats'); // warms the domain and role lookups
    $few = ['feats' => $count('feats'), 'prices' => $count('prices'), 'langs' => $count('langs')];
    foreach (range(2, 8) as $i) {
        prCatalog($staff, 'Gói '.$i, 'x'.$i);
    }

    expect(['feats' => $count('feats'), 'prices' => $count('prices'), 'langs' => $count('langs')])->toBe($few);
});

it('shows on the plan, in «Dựng gói», why its features cannot shrink while customers are on it', function (): void {
    $staff = prStaff();
    $users = app(SaveItem::class)->create($staff, ['code' => 'feature.users.pr', 'kind' => 'feature', 'text' => ['name' => 'Thành viên'], 'grants' => ['users.max' => 2]]);
    $c = prCatalog($staff);
    app(SavePlanComposition::class)->handle($staff, $c['plan'], [$c['feature'] => 1, $users => 1]);
    DB::connection('pgsql_admin')->table('billing_item_counters')->where('item_id', prItemId($c['plan']))->update(['active_count' => 4]);
    $message = __('admin.pricing_err_lose_features', ['list' => 'Cơ bản']);

    Livewire::actingAs($staff)->test(Index::class)
        ->call('setTab', 'feats')
        ->call('pickPack', $c['plan'])
        ->call('toggleComponent', $users)
        ->call('save')
        ->assertSet('toast', $message)
        ->assertSet('tab', 'packs')
        ->assertSet('pkSel', Index::k($c['plan']))
        ->assertSet('pkFail', $message)
        ->assertSee($message);

    expect(DB::table('billing_plan_items')->where('plan_item_id', prItemId($c['plan']))->count())->toBe(2);
});
