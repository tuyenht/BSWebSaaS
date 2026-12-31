<?php

use App\Modules\Admin\Livewire\Platform\Pricing\Index;
use App\Modules\Billing\Actions\CancelScheduledPrice;
use App\Modules\Billing\Actions\SaveItem;
use App\Modules\Billing\Actions\SavePlanComposition;
use App\Modules\Billing\Actions\SchedulePrice;
use App\Modules\Billing\Exceptions\CatalogChangeRejected;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Support\BoundedRead;
use App\Modules\Tenancy\Actions\SavePlan;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\Plan;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Js;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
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
 * A small catalog: one feature, a website base (cost 20.000, retail 50.000, sold singly), one plan made of it at
 * 39.000 a month (10 months a year), one monthly AI words pack (cost 5.000, 20.000 a month).
 *
 * @return array{feature: string, plan: string, pack: string}
 */
function prCatalog(User $staff, string $planName = 'Cơ bản', string $suffix = ''): array
{
    $feature = app(SaveItem::class)->create($staff, ['code' => 'feature.pr'.$suffix, 'kind' => 'feature', 'text' => ['name' => 'Trang tin tức'.$suffix]]);
    // the website base a composition holds one of, set as install data
    DB::connection('pgsql_admin')->table('billing_items')->where('code', $feature)->update(['composition_role' => 'base']);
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
        ['toggleAddon', [$c['pack'], 'sold']], ['approveCell', []], ['save', []],
        ['translateCell', []], ['translateMissing', []], ['translateNext', []], ['cancelSchedule', [$c['plan'], 39000, '2026-01-01 00:00:00+00']],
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
        ->assertSee(__('admin.pricing_ft_below_cost'))
        ->assertSet('featPrice.'.Index::k($c['feature']), '15000');
    expect(prPrices($c['feature']))->toBe([50000]);

    Livewire::actingAs($staff)->test(Index::class)
        ->set('featPrice.'.Index::k($c['feature']), '60000')
        ->call('save')
        ->assertSet('toast', __('admin.pricing_toast_saved'));
    expect(prPrices($c['feature']))->toBe([50000, 60000]);
});

it('hands its unsaved count to the shared leave dialog, and drops it when the draft is saved or discarded', function (): void {
    $staff = prStaff();
    $c = prCatalog($staff);
    $field = 'featPrice.'.Index::k($c['feature']);

    Livewire::actingAs($staff)->test(Index::class)
        ->assertSeeHtml('data-bs-lazy="bsUnsaved"')
        ->assertSeeHtml('data-unsaved-count="0"')
        ->set($field, '60000')->assertSeeHtml('data-unsaved-count="1"')
        ->call('resetChanges')->assertSeeHtml('data-unsaved-count="0"')
        ->set($field, '60000')->assertSeeHtml('data-unsaved-count="1"')
        ->call('save')->assertSeeHtml('data-unsaved-count="0"');

    // support reads the board and can change nothing: no leave dialog to ask about
    Livewire::actingAs(prStaff('support'))->test(Index::class)->assertDontSeeHtml('data-bs-lazy="bsUnsaved"');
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

it('takes a day and a field name only when nothing follows them', function (): void {
    $staff = prStaff();
    $c = prCatalog($staff);
    $today = now('Asia/Ho_Chi_Minh')->toDateString();
    $before = prPrices($c['plan']);

    Livewire::actingAs($staff)->test(Index::class)
        ->call('openPlanPrice', $c['plan'])
        ->set('dlgPrice', '45000')
        ->set('dlgFrom', $today."\n")
        ->call('saveDialog')
        ->assertSet('dlgOpen', true);
    expect(prPrices($c['plan']))->toBe($before);

    $page = Livewire::actingAs($staff)->test(Index::class);
    $typed = new ReflectionMethod(Index::class, 'typedField');
    $field = 'featPrice.'.Index::k($c['feature']);
    expect($typed->invoke($page->instance(), $field, '1'))->toBeTrue()
        ->and($typed->invoke($page->instance(), $field."\n", '1'))->toBeFalse();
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
        ->assertSee(__('admin.pricing_err_schedule_pending'))
        ->assertDispatched('gb-focus', id: 'gb-d-p', keep: true);
    expect(prPrices($c['plan']))->toBe([39000, 42000]);

    $shown = (string) DB::table('billing_item_prices')->where('item_id', prItemId($c['plan']))->where('price_vnd', 42000)->value('effective_from');
    $page->set('dlgOpen', false)
        ->call('cancelSchedule', $c['plan'], 42000, $shown)
        ->assertSet('toast', __('admin.pricing_toast_cancelled', ['name' => 'Cơ bản']))
        ->assertDispatched('gb-focus', id: 'gb-pr-hist-'.$c['plan'], keep: false);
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

it('reads every tab, the open price histories and a change within a fixed query budget, whatever the size of the catalog', function (): void {
    $host = (string) config('tenancy.platform_host');
    $top = prStaff('super_admin');
    $staff = prStaff();
    $n = 0;
    $counting = false;
    DB::listen(function (QueryExecuted $q) use (&$n, &$counting): void {
        $n += (int) $counting;
    });
    $measure = function () use ($host, $top, &$n, &$counting): array {
        $out = [];
        foreach (Index::TABS as $tab) {
            app(PlatformAccess::class)->forgetMemo();
            $n = 0;
            $counting = true;
            $this->actingAs($top)->get("http://{$host}/pricing?tab={$tab}")->assertOk();
            $counting = false;
            $out[$tab] = $n;
        }
        // a round trip of the page with every plan's «Lịch sử» open: typing a price redraws them all
        $page = Livewire::actingAs($top)->test(Index::class)->call('setTab', 'prices');
        foreach (DB::table('billing_items')->where('kind', 'plan')->pluck('code') as $code) {
            $page->call('toggleHistory', $code);
        }
        app(PlatformAccess::class)->forgetMemo();
        $n = 0;
        $counting = true;
        $page->set('featPrice.'.Index::k('feature.pra'), '55.000');
        $counting = false;
        $out['update'] = $n;

        return $out;
    };

    // the most queries one request of the page may make: a tab, or a change with every history open
    $budget = 15;
    prCatalog($staff, 'Một', 'a');
    $measure(); // warms the domain and role lookups
    $few = $measure();
    foreach (range(2, 8) as $i) {
        prCatalog($staff, 'Gói '.$i, 'x'.$i);
    }
    $many = $measure();

    expect($many)->toBe($few)
        ->and(max($many))->toBeLessThanOrEqual($budget);
});

it('shows on the plan, in «Dựng gói», why its features cannot shrink while customers are on it', function (): void {
    $staff = prStaff();
    // 12 accounts, above the 10 a plan gives without it: taking it away lowers what customers have
    $users = app(SaveItem::class)->create($staff, ['code' => 'feature.users.pr', 'kind' => 'feature', 'text' => ['name' => 'Thành viên'], 'grants' => ['users.max' => 12]]);
    $c = prCatalog($staff);
    app(SavePlanComposition::class)->handle($staff, $c['plan'], [$c['feature'] => 1, $users => 1]);
    DB::connection('pgsql_admin')->table('billing_item_counters')->where('item_id', prItemId($c['plan']))->update(['active_count' => 4]);
    $message = __('admin.pricing_err_lose_features', ['list' => 'Cơ bản']);

    $other = prCatalog($staff, 'Khác', 'b')['plan'];

    // the change is made on «Cơ bản», then another plan is selected: the refusal brings «Cơ bản» back
    Livewire::actingAs($staff)->test(Index::class)
        ->call('setTab', 'feats')
        ->call('pickPack', $c['plan'])
        ->call('toggleComponent', $users)
        ->call('pickPack', $other)
        ->assertSet('pkSel', Index::k($other))
        ->call('save')
        ->assertSet('toast', $message)
        ->assertSet('tab', 'packs')
        ->assertSet('pkSel', Index::k($c['plan']))
        ->assertSet('pkFail', $message)
        ->assertSee($message);

    expect(DB::table('billing_plan_items')->where('plan_item_id', prItemId($c['plan']))->count())->toBe(2);
});

it('approves an AI translation as it stands with «Duyệt bản dịch» and «Lưu», changing its stored status', function (): void {
    $staff = prStaff();
    $c = prCatalog($staff);
    DB::connection('pgsql_admin')->table('billing_item_translations')->insert([
        'item_id' => prItemId($c['plan']), 'locale' => 'en', 'name' => 'Basic', 'benefits' => '{"One","Two","Three"}', 'status' => 'ai_draft',
    ]);
    $row = fn (): object => DB::table('billing_item_translations')->where('item_id', prItemId($c['plan']))->where('locale', 'en')->first(['name', 'status', 'approved_by']);
    expect($row()->status)->toBe('ai_draft');

    Livewire::actingAs($staff)->test(Index::class)
        ->call('setTab', 'langs')
        ->call('pickCell', $c['plan'], 'en')
        ->assertSee(__('admin.pricing_tr_ai'))
        ->call('approveCell')
        ->call('save')
        ->assertSet('toast', __('admin.pricing_toast_saved'))
        ->assertSet('tr.en.'.Index::k($c['plan']).'.approve', false)
        ->assertSee(__('admin.pricing_tr_ok'));

    expect($row())->toEqual((object) ['name' => 'Basic', 'status' => 'approved', 'approved_by' => $staff->id]);
});

it('never puts back a price another member saved meanwhile, and refuses a change to the same price keeping what was typed', function (): void {
    $staff = prStaff();
    $c = prCatalog($staff);
    $key = Index::k($c['feature']);
    $first = Livewire::actingAs($staff)->test(Index::class);
    $second = Livewire::actingAs($staff)->test(Index::class);
    $third = Livewire::actingAs($staff)->test(Index::class);

    $first->set('featPrice.'.$key, '60000')->call('save')->assertSet('toast', __('admin.pricing_toast_saved'));
    expect(prPrices($c['feature']))->toBe([50000, 60000]);

    // the second page still holds 50.000 for the feature, but changes only the AI pack: the price stays 60.000
    $second->call('toggleAddon', $c['pack'], 'sold')->call('save')->assertSet('toast', __('admin.pricing_toast_saved'));
    expect(prPrices($c['feature']))->toBe([50000, 60000])
        ->and((bool) DB::table('billing_items')->where('code', $c['pack'])->value('is_sold'))->toBeTrue();

    // the third page changes the same price from the 50.000 it read: refused, nothing written, the typed value kept
    $third->set('featPrice.'.$key, '70000')->call('save')
        ->assertSet('toast', __('admin.pricing_err_conflict', ['list' => 'Trang tin tức']))
        ->assertSet('toastTone', 'error')
        ->assertSet('featPrice.'.$key, '70000');
    expect(prPrices($c['feature']))->toBe([50000, 60000]);

    // «Bỏ thay đổi» reads the catalog again; the change then goes through
    $third->call('resetChanges')->assertSet('featPrice.'.$key, '60000')
        ->set('featPrice.'.$key, '70000')->call('save')->assertSet('toast', __('admin.pricing_toast_saved'));
    expect(prPrices($c['feature']))->toBe([50000, 60000, 70000]);
});

it('reads a price typed the Vietnamese way and refuses a decimal or a comma, writing nothing', function (): void {
    $staff = prStaff();
    $c = prCatalog($staff);
    $field = 'featPrice.'.Index::k($c['feature']);

    foreach (['1.200.000,00', '12,5', '490000.0', '1.20.000'] as $typed) {
        Livewire::actingAs($staff)->test(Index::class)
            ->set($field, $typed)
            ->assertSee(__('admin.pricing_err_money_shape'))
            ->call('save')
            ->assertSet('toast', __('admin.pricing_block_feats', ['n' => 1]))
            ->assertSet($field, $typed);
    }
    Livewire::actingAs($staff)->test(Index::class)
        ->set($field, '9.999.999.999.999')
        ->assertSee(Index::moneyText('max'))
        ->call('save')
        ->assertSet('toast', __('admin.pricing_block_feats', ['n' => 1]));
    expect(prPrices($c['feature']))->toBe([50000]);

    // one save after the other, as fast as they come
    Livewire::actingAs($staff)->test(Index::class)
        ->set($field, '1.200.000')
        ->call('save')->assertSet('toast', __('admin.pricing_toast_saved'));
    Livewire::actingAs($staff)->test(Index::class)
        ->set($field, '1 300 000 ₫')
        ->call('save')->assertSet('toast', __('admin.pricing_toast_saved'));
    expect(prPrices($c['feature']))->toBe([50000, 1200000, 1300000]);

    // the dialog reads its price the same way
    Livewire::actingAs($staff)->test(Index::class)
        ->call('openPlanPrice', $c['plan'])
        ->set('dlgPrice', '45.000,5')
        ->call('saveDialog')
        ->assertSet('dlgOpen', true)
        ->assertSee(__('admin.pricing_err_money_shape'));
    expect(prPrices($c['plan']))->toBe([39000]);
});

it('builds a new plan with «Thêm gói» and sells it with «Lưu»: the plan, its features, its price and its sale in one go', function (): void {
    $staff = prStaff();
    $c = prCatalog($staff);

    Livewire::actingAs($staff)->test(Index::class)
        ->call('setTab', 'packs')
        ->call('newPack')
        ->assertSet('pkSel', 'new')
        ->set('packs.new.name', 'Nâng cao')
        ->set('packs.new.fit', 'Công ty nhỏ')
        ->call('toggleComponent', $c['feature'])
        ->set('packs.new.price', '45.000')
        ->call('togglePackFlag', 'sold')
        ->call('save')
        ->assertSet('toast', __('admin.pricing_toast_saved'));

    $plan = Plan::query()->where('name', 'Nâng cao')->first();
    expect($plan)->not->toBeNull()->and($plan->is_active)->toBeTrue();
    $code = 'plan.'.$plan->key;
    expect(prPrices($code))->toBe([45000])
        ->and((bool) DB::table('billing_items')->where('code', $code)->value('is_sold'))->toBeTrue()
        ->and(DB::table('billing_plan_items')->where('plan_item_id', prItemId($code))->pluck('feature_item_id')->all())->toBe([prItemId($c['feature'])])
        ->and(DB::table('billing_item_translations')->where('item_id', prItemId($code))->where('locale', 'vi')->value('fit'))->toBe('Công ty nhỏ');
});

it('keeps a new plan with a feature still coming as a draft, says why on the plan and writes none of it', function (): void {
    $staff = prStaff();
    $c = prCatalog($staff);
    $soon = app(SaveItem::class)->create($staff, ['code' => 'feature.soon.pr', 'kind' => 'feature', 'is_coming_soon' => true, 'text' => ['name' => 'Cửa hàng']]);
    prPriceInForce($soon, 30000);
    $plans = Plan::query()->count();
    $text = __('admin.pricing_err_not_ready');

    Livewire::actingAs($staff)->test(Index::class)
        ->call('setTab', 'packs')
        ->call('newPack')
        ->set('packs.new.name', 'Bán hàng')
        ->call('toggleComponent', $c['feature'])
        ->call('toggleComponent', $soon)
        ->set('packs.new.price', '60.000')
        ->call('togglePackFlag', 'sold')
        ->call('save')
        ->assertSet('toast', $text)
        ->assertSet('pkFail', $text)
        ->assertSet('pkSel', 'new')
        ->assertSet('packs.new.name', 'Bán hàng')
        ->assertSee($text);

    expect(Plan::query()->count())->toBe($plans);
});

it('says on the plan that it holds exactly one website base, and writes none of it', function (): void {
    $staff = prStaff();
    prCatalog($staff);
    $form = app(SaveItem::class)->create($staff, ['code' => 'feature.form.pr', 'kind' => 'feature', 'text' => ['name' => 'Biểu mẫu']]);
    prPriceInForce($form, 30000);
    $plans = Plan::query()->count();
    $text = __('billing.quote.refusal.one_base');

    Livewire::actingAs($staff)->test(Index::class)
        ->call('setTab', 'packs')
        ->call('newPack')
        ->set('packs.new.name', 'Không nền')
        ->call('toggleComponent', $form)
        ->set('packs.new.price', '20.000')
        ->call('save')
        ->assertSet('toast', $text)
        ->assertSet('pkFail', $text)
        ->assertSet('pkSel', 'new')
        ->assertSee($text);

    expect(Plan::query()->count())->toBe($plans);
});

it('renames a plan with «Lưu», in the plan list and in its source text', function (): void {
    $staff = prStaff();
    $c = prCatalog($staff);

    Livewire::actingAs($staff)->test(Index::class)
        ->call('setTab', 'packs')
        ->call('pickPack', $c['plan'])
        ->set('packs.'.Index::k($c['plan']).'.name', 'Cơ bản Plus')
        ->call('save')
        ->assertSet('toast', __('admin.pricing_toast_saved'));

    expect(Plan::query()->where('key', Str::after($c['plan'], 'plan.'))->value('name'))->toBe('Cơ bản Plus')
        ->and(DB::table('billing_item_translations')->where('item_id', prItemId($c['plan']))->where('locale', 'vi')->value('name'))->toBe('Cơ bản Plus')
        ->and(prPrices($c['plan']))->toBe([39000]);
});

it('schedules a plan price from the first of next month by the calendar of Vietnam, and holds a rise for customers to the notice', function (): void {
    $staff = prStaff();
    $c = prCatalog($staff);
    $from = CarbonImmutable::now(Index::TIMEZONE)->startOfMonth()->addMonth();

    Livewire::actingAs($staff)->test(Index::class)
        ->call('openPlanPrice', $c['plan'])
        ->assertSet('dlgFrom', $from->format('Y-m-d'))
        ->set('dlgPrice', '45.000')
        ->call('saveDialog')
        ->assertSet('dlgOpen', false)
        ->assertSet('toast', __('admin.pricing_toast_plan_sched', ['name' => 'Cơ bản', 'date' => $from->format('d/m/Y')]))
        ->assertSet('histOpen', [$c['plan']]);

    $at = DB::table('billing_item_prices')->where('item_id', prItemId($c['plan']))->where('price_vnd', 45000)->value('effective_from');
    expect(CarbonImmutable::parse($at)->setTimezone(Index::TIMEZONE)->format('Y-m-d H:i'))->toBe($from->format('Y-m-d').' 00:00');

    // with customers on the plan, a rise for them waits the notice days
    app(CancelScheduledPrice::class)->handle($staff, $c['plan']);
    DB::connection('pgsql_admin')->table('billing_item_counters')->where('item_id', prItemId($c['plan']))->update(['active_count' => 4]);
    $tomorrow = CarbonImmutable::now(Index::TIMEZONE)->addDay()->format('Y-m-d');
    Livewire::actingAs($staff)->test(Index::class)
        ->call('openPlanPrice', $c['plan'])
        ->set('dlgPrice', '45000')
        ->set('dlgFrom', $tomorrow)
        ->call('saveDialog')
        ->assertSet('dlgOpen', true)
        ->assertSee(Str::before(__('admin.pricing_err_notice'), ':'));
    expect(prPrices($c['plan']))->toBe([39000]);
});

it('edits an AI pack\'s name and price, keeping its number of units', function (): void {
    $staff = prStaff();
    $c = prCatalog($staff);

    Livewire::actingAs($staff)->test(Index::class)
        ->call('setTab', 'addons')
        ->call('openAddon', $c['pack'])
        ->assertSet('dlgN', '10000')
        ->set('dlgN', '20000')
        ->set('dlgName', 'Nội dung S mới')
        ->set('dlgPrice', '25.000')
        ->set('dlgFrom', now(Index::TIMEZONE)->toDateString())
        ->call('saveDialog')
        ->assertSet('dlgOpen', false)
        ->assertSet('toast', __('admin.pricing_toast_add_saved', ['name' => 'Nội dung S mới']));

    $item = DB::table('billing_items')->where('code', $c['pack'])->first(['id', 'units']);
    expect((int) $item->units)->toBe(10000)
        ->and(prPrices($c['pack']))->toBe([20000, 25000])
        ->and(DB::table('billing_item_translations')->where('item_id', $item->id)->where('locale', 'vi')->value('name'))->toBe('Nội dung S mới');
});

it('moves the «Gợi ý chọn» star between two packs of one book with one «Lưu»', function (): void {
    $staff = prStaff();
    $c = prCatalog($staff);
    $other = app(SaveItem::class)->create($staff, ['code' => 'ai.words.pr2', 'kind' => 'ai_pack', 'book' => 'words', 'units' => 50000,
        'recurrence' => 'monthly', 'text' => ['name' => 'Nội dung M']]);
    prPriceInForce($other, 60000);
    app(SaveItem::class)->update($staff, $c['pack'], ['is_recommended' => true]);

    Livewire::actingAs($staff)->test(Index::class)
        ->call('setTab', 'addons')
        ->call('toggleAddon', $other, 'rec')
        ->assertSet('addRec.'.Index::k($c['pack']), false)
        ->assertSet('addRec.'.Index::k($other), true)
        ->call('save')
        ->assertSet('toast', __('admin.pricing_toast_saved'));

    expect(DB::table('billing_items')->whereIn('code', [$c['pack'], $other])->pluck('is_recommended', 'code')->map(fn ($v): bool => (bool) $v)->all())
        ->toBe([$c['pack'] => false, $other => true]);
});

it('lets the browser set only the fields the page shows, as text, and nothing it locks', function (): void {
    $staff = prStaff();
    $c = prCatalog($staff);
    $page = fn () => Livewire::actingAs($staff)->test(Index::class);

    $page()->set('tab', 'dialog')->assertForbidden();
    $page()->set('featPrice.feature:none', '1000')->assertForbidden();
    $page()->set('featPrice.'.Index::k($c['feature']), ['60000'])->assertForbidden();
    $page()->set('packs.'.Index::k($c['plan']).'.comps', [$c['feature'] => 3])->assertForbidden();
    $page()->set('packs.'.Index::k($c['plan']).'.price', '1000')->assertForbidden();
    $page()->set('tr.vi.'.Index::k($c['plan']).'.name', 'Khác')->assertForbidden();
    $page()->set('tr.fr.'.Index::k($c['plan']).'.name', 'Base')->assertForbidden();
    $page()->set('dlgMode', 'all')->assertForbidden();
    foreach (['dlgCode' => 'plan.x', 'histOpen' => [$c['plan'], $c['plan']], 'featSold' => [], 'pkSel' => 'x', 'saved' => []] as $property => $value) {
        expect(fn () => $page()->set($property, $value))->toThrow(CannotUpdateLockedPropertyException::class);
    }

    $page()->set('tab', 'prices')->assertSet('tab', 'prices');
    expect(prPrices($c['feature']))->toBe([50000]);
});

it('offers «Thử lại» when the board could not be read, and shows it once it can', function (): void {
    $staff = prStaff();
    prCatalog($staff);
    $slow = new class extends BoundedRead
    {
        public bool $slow = true;

        #[Override]
        public function run(Closure $read, int $milliseconds = 3000): mixed
        {
            return parent::run(function () use ($read): mixed {
                if ($this->slow) {
                    DB::select('select pg_sleep(0.2)');
                }

                return $read();
            }, $this->slow ? 50 : $milliseconds);
        }
    };
    app()->instance(BoundedRead::class, $slow);

    $page = Livewire::actingAs($staff)->test(Index::class)
        ->assertSee(__('admin.pricing_failed_title'))
        ->assertSee(__('admin.pricing_retry'))
        ->assertDontSee('Trang tin tức');

    $slow->slow = false;
    $page->call('retry')
        ->assertDontSee(__('admin.pricing_failed_title'))
        ->assertSee('Trang tin tức');

    // a read that fails while a price is typed: «Thử lại» keeps it, still waiting for «Lưu»
    $key = 'featPrice.'.Index::k('feature.pr');
    $page->set($key, '70000');
    $slow->slow = true;
    $page->call('setTab', 'packs')->assertSee(__('admin.pricing_failed_title'));
    $slow->slow = false;
    $page->call('retry')
        ->assertDontSee(__('admin.pricing_failed_title'))
        ->assertSet($key, '70000')
        ->assertSeeHtml('aria-label="'.__('admin.pricing_savebar').'"')
        ->call('save')->assertSet('toast', __('admin.pricing_toast_saved'));
    expect(prPrices('feature.pr'))->toBe([50000, 70000]);
});

it('drops a draft plan and puts back what was typed with «Bỏ thay đổi»', function (): void {
    $staff = prStaff();
    $c = prCatalog($staff);
    $key = Index::k($c['feature']);

    Livewire::actingAs($staff)->test(Index::class)
        ->call('setTab', 'packs')
        ->call('newPack')
        ->assertSet('pkSel', 'new')
        ->call('dropDraft')
        ->assertSet('pkSel', Index::k($c['plan']))
        ->assertSet('toast', __('admin.pricing_toast_dropped'))
        ->set('featPrice.'.$key, '70000')
        ->assertSeeHtml('aria-label="'.__('admin.pricing_savebar').'"')
        ->call('resetChanges')
        ->assertSet('featPrice.'.$key, '50000')
        ->assertDontSeeHtml('aria-label="'.__('admin.pricing_savebar').'"');

    expect(prPrices($c['feature']))->toBe([50000]);
});

it('keeps a price another member saved meanwhile through a dialog\'s save when this page did not type it, and refuses one it typed', function (): void {
    $staff = prStaff();
    $c = prCatalog($staff);
    $key = 'featPrice.'.Index::k($c['feature']);
    $today = now(Index::TIMEZONE)->toDateString();
    $untyped = Livewire::actingAs($staff)->test(Index::class);
    $typed = Livewire::actingAs($staff)->test(Index::class)->set($key, '70000');

    // another member sets the feature's price while both pages are open
    app(SchedulePrice::class)->handle($staff, $c['feature'], ['price_vnd' => 60000]);

    // the first page did not type that price: after a dialog's save it shows 60.000, and its «Lưu» keeps it
    $untyped->call('toggleAddon', $c['pack'], 'sold')
        ->call('openPlanPrice', $c['plan'])->set('dlgPrice', '45000')->set('dlgFrom', $today)->call('saveDialog')
        ->assertSet('dlgOpen', false)
        ->assertSet($key, '60000')
        ->assertSet('addSold.'.Index::k($c['pack']), true)
        ->call('save')->assertSet('toast', __('admin.pricing_toast_saved'));
    expect(prPrices($c['feature']))->toBe([50000, 60000])
        ->and(prPrices($c['plan']))->toBe([39000, 45000])
        ->and((bool) DB::table('billing_items')->where('code', $c['pack'])->value('is_sold'))->toBeTrue();

    // the second page typed 70.000 over the 50.000 it read: after a dialog's save its «Lưu» is still refused
    $typed->call('openAddon', $c['pack'])->set('dlgName', 'Nội dung S2')->call('saveDialog')
        ->assertSet('dlgOpen', false)
        ->assertSet($key, '70000')
        ->call('save')
        ->assertSet('toast', __('admin.pricing_err_conflict', ['list' => 'Trang tin tức']))
        ->assertSet($key, '70000');
    expect(prPrices($c['feature']))->toBe([50000, 60000]);
});

it('writes only what the dialog changed, and refuses a value someone else changed since it opened, keeping what was typed', function (): void {
    $staff = prStaff();
    $c = prCatalog($staff);
    $today = now(Index::TIMEZONE)->toDateString();
    $open = fn (string $method, string $code) => Livewire::actingAs($staff)->test(Index::class)->call($method, $code)->set('dlgFrom', $today);

    // an AI pack's name only, while someone else set its price: their price stays
    $page = $open('openAddon', $c['pack'])->set('dlgName', 'Nội dung S mới');
    app(SchedulePrice::class)->handle($staff, $c['pack'], ['price_vnd' => 30000]);
    $page->call('saveDialog')->assertSet('dlgOpen', false);
    expect(prPrices($c['pack']))->toBe([20000, 30000])
        ->and(DB::table('billing_item_translations')->where('item_id', prItemId($c['pack']))->where('locale', 'vi')->value('name'))->toBe('Nội dung S mới');

    // its price, while someone else set it: refused in the page's words, nothing written, the typed price kept
    $page = $open('openAddon', $c['pack'])->set('dlgPrice', '25000');
    app(SchedulePrice::class)->handle($staff, $c['pack'], ['price_vnd' => 35000]);
    $page->call('saveDialog')
        ->assertSet('dlgOpen', true)
        ->assertSet('dlgFail', __('admin.pricing_err_conflict', ['list' => 'Nội dung S mới']))
        ->assertSee(__('admin.pricing_err_conflict', ['list' => 'Nội dung S mới']))
        ->assertSet('dlgPrice', '25000');
    expect(prPrices($c['pack']))->toBe([20000, 30000, 35000]);

    // a plan's «12 tháng chỉ tính» only, while someone else set its price: their price stays, with the new months
    $page = $open('openPlanPrice', $c['plan'])->set('dlgYm', '11');
    app(SchedulePrice::class)->handle($staff, $c['plan'], ['price_vnd' => 42000, 'yearly_months' => 10]);
    $page->call('saveDialog')->assertSet('dlgOpen', false);
    $last = DB::table('billing_item_prices')->where('item_id', prItemId($c['plan']))->orderByDesc('id')->first(['price_vnd', 'yearly_months']);
    expect(prPrices($c['plan']))->toBe([39000, 42000, 42000])
        ->and((int) $last->yearly_months)->toBe(11);

    // its price, while someone else changed it: refused, nothing written
    $page = $open('openPlanPrice', $c['plan'])->set('dlgPrice', '41000');
    app(SchedulePrice::class)->handle($staff, $c['plan'], ['price_vnd' => 43000, 'yearly_months' => 11]);
    $page->call('saveDialog')
        ->assertSet('dlgOpen', true)
        ->assertSet('dlgFail', __('admin.pricing_err_conflict', ['list' => 'Cơ bản']))
        ->assertSet('dlgPrice', '41000');
    expect(prPrices($c['plan']))->toBe([39000, 42000, 42000, 43000]);
});

it('compares with the catalog inside the transaction that writes, so a price saved as «Lưu» begins is never overwritten', function (): void {
    $staff = prStaff();
    $c = prCatalog($staff);
    $key = 'featPrice.'.Index::k($c['feature']);
    $id = prItemId($c['feature']);
    $page = Livewire::actingAs($staff)->test(Index::class)->set($key, '70000');

    // another member's price commits once the page's save has begun its transaction
    $armed = true;
    Event::listen(TransactionBeginning::class, function () use (&$armed, $id): void {
        if ($armed) {
            $armed = false;
            DB::connection('pgsql_admin')->table('billing_item_prices')->insert(['item_id' => $id, 'effective_from' => now()->subSecond(), 'price_vnd' => 60000]);
        }
    });
    $page->call('save')
        ->assertSet('toast', __('admin.pricing_err_conflict', ['list' => 'Trang tin tức']))
        ->assertSet($key, '70000');
    expect($armed)->toBeFalse()
        ->and(prPrices($c['feature']))->toBe([50000, 60000]);
});

it('cancels only the price change the page showed', function (): void {
    $staff = prStaff();
    $c = prCatalog($staff);
    $when = now()->addMonths(2)->startOfDay();
    $pending = fn (int $vnd): string => (string) DB::table('billing_item_prices')->where('item_id', prItemId($c['plan']))
        ->whereNull('cancelled_at')->where('price_vnd', $vnd)->value('effective_from');
    app(SchedulePrice::class)->handle($staff, $c['plan'], ['price_vnd' => 42000, 'effective_from' => $when]);
    $shown = $pending(42000);

    $page = Livewire::actingAs($staff)->test(Index::class)
        ->call('setTab', 'prices')->call('toggleHistory', $c['plan'])
        ->assertSeeHtml('cancelSchedule('.Js::from($c['plan']).', '.Js::from(42000).', '.Js::from($shown).')');

    // someone else replaces that change with another for the same day: the click on the one shown cancels nothing
    app(CancelScheduledPrice::class)->handle($staff, $c['plan']);
    app(SchedulePrice::class)->handle($staff, $c['plan'], ['price_vnd' => 45000, 'effective_from' => $when]);
    $page->call('cancelSchedule', $c['plan'], 42000, $shown)
        ->assertSet('toast', __('admin.pricing_err_conflict', ['list' => 'Cơ bản']))
        ->assertSet('toastTone', 'error');
    expect(prPrices($c['plan']))->toBe([39000, 45000]);

    // the change shown now is cancelled
    $page->call('cancelSchedule', $c['plan'], 45000, $pending(45000))
        ->assertSet('toast', __('admin.pricing_toast_cancelled', ['name' => 'Cơ bản']));
    expect(prPrices($c['plan']))->toBe([39000]);
});

it('says a number of AI units is too large, not that it is not a whole number', function (): void {
    $staff = prStaff();
    prCatalog($staff);

    Livewire::actingAs($staff)->test(Index::class)
        ->call('openAddon', null, 'monthly', 'words')
        ->set('dlgName', 'Nội dung L')
        ->set('dlgN', '3.000.000.000')
        ->set('dlgPrice', '90000')
        ->call('saveDialog')
        ->assertSet('dlgOpen', true)
        ->assertSee(Index::countText('max'))
        ->assertDontSee(Index::countText('shape'));
});

it('checks a new plan against the feature prices saved in the same «Lưu»', function (): void {
    $staff = prStaff();
    $c = prCatalog($staff);
    $other = app(SaveItem::class)->create($staff, ['code' => 'feature.pr2', 'kind' => 'feature', 'text' => ['name' => 'Biểu mẫu']]);
    prPriceInForce($other, 30000);
    $plans = DB::table('billing_items')->where('kind', 'plan')->count();

    // a second turns while the save runs, between its transaction's start and its first write
    $armed = true;
    DB::listen(function (QueryExecuted $q) use (&$armed): void {
        if ($armed && str_contains($q->sql, 'for update')) {
            $armed = false;
            usleep(1_000_000 - (int) now()->format('u') + 20_000);
        }
    });

    // 60.000 is under the 80.000 the two features cost today, but not under the 55.000 they cost once
    // the second one drops to 5.000 in the same save
    Livewire::actingAs($staff)->test(Index::class)
        ->call('setTab', 'packs')
        ->call('newPack')
        ->set('packs.new.name', 'Gói mới')
        ->call('toggleComponent', $c['feature'])
        ->call('toggleComponent', $other)
        ->set('packs.new.price', '60000')
        ->set('featPrice.'.Index::k($other), '5000')
        ->call('save')
        ->assertSet('toast', __('admin.pricing_err_retail', ['retail' => Index::money(55000)]))
        ->assertSet('toastTone', 'error');
    expect($armed)->toBeFalse()
        ->and(prPrices($other))->toBe([30000])
        ->and(DB::table('billing_items')->where('kind', 'plan')->count())->toBe($plans);
});

it('sees a price another save committed after «Lưu» began as the price in force, never as a schedule waiting', function (): void {
    $staff = prStaff();
    $c = prCatalog($staff);
    $key = 'featPrice.'.Index::k($c['feature']);
    $id = prItemId($c['feature']);
    $page = Livewire::actingAs($staff)->test(Index::class)->set($key, '70000');

    // the other save starts after this one's transaction and commits its price from its own instant,
    // later than this transaction's now()
    $armed = true;
    Event::listen(TransactionBeginning::class, function () use (&$armed, $id): void {
        if ($armed) {
            $armed = false;
            DB::connection('pgsql_admin')->table('billing_item_prices')->insert(['item_id' => $id, 'effective_from' => DB::raw('clock_timestamp()'), 'price_vnd' => 60000]);
        }
    });
    $page->call('save')
        ->assertSet('toast', __('admin.pricing_err_conflict', ['list' => 'Trang tin tức']))
        ->assertSet($key, '70000');
    expect($armed)->toBeFalse()
        ->and(prPrices($c['feature']))->toBe([50000, 60000]);
});

it('refuses the included AI of a plan the catalog did not compose in words, and never shows it as saved', function (): void {
    $staff = prStaff();
    $plan = 'plan.'.app(SavePlan::class)->handle(null, 'Gói cũ', false)->key;
    prPriceInForce($plan, 39000);
    $field = 'packs.'.Index::k($plan).'.aiW';
    $message = __('admin.pricing_err_not_composed', ['plan' => 'Gói cũ']);

    Livewire::actingAs($staff)->test(Index::class)
        ->call('setTab', 'packs')
        ->call('pickPack', $plan)
        ->set($field, '5000')
        ->call('save')
        ->assertSet('toast', $message)
        ->assertSet('toastTone', 'error')
        ->assertSet('pkFail', $message)
        ->assertSet($field, '5000')
        ->assertSet('saved.packs.'.Index::k($plan).'.aiW', '')
        ->assertSee($message);
    expect(DB::table('billing_items')->where('code', $plan)->value('ai_words_monthly'))->toBeNull();
});

it('offers, and starts with, the first day a rise for customers may start, and that day goes through', function (): void {
    $staff = prStaff();
    $c = prCatalog($staff);
    DB::connection('pgsql_admin')->table('billing_item_counters')->where('item_id', prItemId($c['plan']))->update(['active_count' => 4]);
    // 15 days of notice: the first day whose 00:00 in Việt Nam is at least 15 days from now
    $now = CarbonImmutable::now(Index::TIMEZONE);
    $offered = $now->addDays(15)->startOfDay()->lt($now->addDays(15)) ? $now->addDays(15)->startOfDay()->addDay() : $now->addDays(15)->startOfDay();
    $first = $now->startOfMonth()->addMonth();

    Livewire::actingAs($staff)->test(Index::class)
        ->call('openPlanPrice', $c['plan'])
        ->assertSet('dlgFrom', max($first, $offered)->format('Y-m-d'))
        ->set('dlgPrice', '45000')
        ->set('dlgFrom', $offered->format('Y-m-d'))
        ->assertSee(__('admin.pricing_dlg_from_notice', ['days' => 15, 'date' => $offered->format('d/m/Y')]))
        ->call('saveDialog')
        ->assertSet('dlgFail', '')
        ->assertSet('dlgOpen', false);

    $at = DB::table('billing_item_prices')->where('item_id', prItemId($c['plan']))->where('price_vnd', 45000)->value('effective_from');
    expect(CarbonImmutable::parse((string) $at)->setTimezone(Index::TIMEZONE)->format('Y-m-d H:i'))->toBe($offered->format('Y-m-d').' 00:00');
});

it('says another save met this one when the database undoes it, keeping what was typed and writing nothing', function (): void {
    $staff = prStaff();
    $c = prCatalog($staff);
    $key = 'featPrice.'.Index::k($c['feature']);

    // the database ends this save as one half of a deadlock, after its first write
    $armed = true;
    DB::listen(function (QueryExecuted $q) use (&$armed): void {
        if ($armed && str_starts_with($q->sql, 'insert into "billing_item_prices"')) {
            $armed = false;
            $deadlock = new class('SQLSTATE[40P01]: Deadlock detected: 7 ERROR:  deadlock detected') extends PDOException
            {
                /** @var string */
                protected $code = '40P01';
            };

            throw new QueryException((string) $q->connectionName, $q->sql, [], $deadlock);
        }
    });

    Livewire::actingAs($staff)->test(Index::class)
        ->set($key, '70000')
        ->call('save')
        ->assertSet('toast', __('admin.pricing_err_busy'))
        ->assertSet('toastTone', 'error')
        ->assertSet($key, '70000')
        ->assertSee(__('admin.pricing_err_busy'));
    expect($armed)->toBeFalse()
        ->and(prPrices($c['feature']))->toBe([50000]);
});

it('locks the components of a plan it composes before its first write', function (): void {
    $staff = prStaff();
    $c = prCatalog($staff);
    $other = app(SaveItem::class)->create($staff, ['code' => 'feature.pr2', 'kind' => 'feature', 'text' => ['name' => 'Biểu mẫu']]);
    prPriceInForce($other, 30000);

    $sql = [];
    DB::listen(function (QueryExecuted $q) use (&$sql): void {
        $sql[] = $q->sql;
    });
    // a feature price and a plan made of it in one «Lưu»: the plan's components are read under a shared
    // lock, so they are locked up front, with the rest, before the price takes the catalog version's row
    Livewire::actingAs($staff)->test(Index::class)
        ->call('setTab', 'packs')
        ->call('pickPack', $c['plan'])
        ->call('toggleComponent', $other)
        ->set('featPrice.'.Index::k($c['feature']), '52000')
        ->call('save')
        ->assertSet('toast', __('admin.pricing_toast_saved'));

    $first = fn (Closure $match): ?int => array_key_first(array_filter($sql, $match));
    $share = $first(fn (string $q): bool => str_contains($q, 'from "billing_items"') && str_contains($q, 'for share'));
    $write = $first(fn (string $q): bool => str_starts_with($q, 'insert into "billing_item_prices"'));
    $version = $first(fn (string $q): bool => str_contains($q, 'catalog_version'));
    expect($share)->not->toBeNull()
        ->and($share)->toBeLessThan($write)
        ->and($write)->toBeLessThan($version)
        ->and(prPrices($c['feature']))->toBe([50000, 52000])
        ->and(DB::table('billing_plan_items')->where('plan_item_id', prItemId($c['plan']))->count())->toBe(2);
});

it('lists the features every plan has by their short name, and gives a price box the board\'s width', function (): void {
    $staff = prStaff();
    prCatalog($staff);
    app(SaveItem::class)->create($staff, ['code' => 'feature.prsocial', 'kind' => 'feature', 'is_included_everywhere' => true, 'text' => ['name' => 'Mạng xã hội: 12 kênh']]);

    $page = Livewire::actingAs($staff)->test(Index::class)->call('setTab', 'packs');
    expect($page->html())->toContain(__('admin.pricing_pk_free_all').'</b> ')->toMatch('/Mạng xã hội(\.| · )/')->not->toContain('Mạng xã hội: 12 kênh');

    $feats = $page->call('setTab', 'feats')->html();
    // the price box keeps 8.5rem on a phone (the table scrolls in its own frame), never squeezed to its padding
    expect($feats)->toContain('w-[8.5rem] shrink-0 text-right')->not->toMatch('/class="field [^"]*w-full[^"]*w-\[8\.5rem\]/');
});

it('keeps the words beside a feature\'s switch on one line, in a table that keeps the board\'s least width on a phone', function (): void {
    $staff = prStaff();
    $c = prCatalog($staff);

    $html = Livewire::actingAs($staff)->test(Index::class)->call('setTab', 'feats')->html();
    // the words may break anywhere, so without a width of their own a narrow column draws them a letter a line
    expect($html)->toMatch('/<table class="[^"]*\bmin-w-170\b/')
        ->and(Str::before(Str::after($html, 'wire:key="ft-'.$c['feature'].'"'), '</tr>'))
        ->toMatch('/<span class="[^"]*\bwhitespace-nowrap\b[^"]*">'.__('admin.pricing_ft_sold_on').'</');
});

it('says of each feature every plan has whether it runs, and nothing where that is not known', function (): void {
    $staff = prStaff();
    $c = prCatalog($staff);
    $names = ['feature.float' => 'Nút liên hệ nổi', 'feature.export' => 'Tự xuất dữ liệu', 'feature.mail' => 'Email thông báo', 'feature.aistart' => 'AI kèm gói', 'feature.prnew' => 'Tính năng mới'];
    foreach ($names as $code => $name) {
        app(SaveItem::class)->create($staff, ['code' => $code, 'kind' => 'feature', 'is_included_everywhere' => true, 'text' => ['name' => $name]]);
    }
    // the catalog's own «Sắp có» wins over the board's state
    DB::connection('pgsql_admin')->table('billing_items')->where('code', 'feature.mail')->update(['is_coming_soon' => true]);

    // support reads the same states
    foreach ([$staff, prStaff('support')] as $user) {
        $html = Livewire::actingAs($user)->test(Index::class)->html();
        $row = fn (string $code): string => Str::before(Str::after($html, 'wire:key="ft-'.$code.'"'), '</tr>');

        expect($row('feature.float'))->toContain('Nút liên hệ nổi', __('admin.pricing_ft_running'))->not->toContain(__('admin.pricing_soon'));
        foreach (['feature.export', 'feature.mail'] as $code) {
            expect($row($code))->toContain($names[$code], __('admin.pricing_soon'))->not->toContain(__('admin.pricing_ft_running'));
        }
        foreach (['feature.aistart', 'feature.prnew'] as $code) {
            expect($row($code))->toContain($names[$code])->not->toContain(__('admin.pricing_ft_running'))->not->toContain(__('admin.pricing_soon'));
        }
        // a feature sold on its own keeps its switch
        expect($row($c['feature']))->toContain('role="switch"')->not->toContain(__('admin.pricing_ft_running'));
    }
});

it('keeps a table\'s hidden column names inside its own scroll frame, so a phone never scrolls the whole page', function (): void {
    $staff = prStaff();
    prCatalog($staff);

    $page = Livewire::actingAs($staff)->test(Index::class);
    foreach (['prices', 'addons'] as $tab) {
        $html = $page->call('setTab', $tab)->html();
        // the frame places the absolutely positioned sr-only header label; a frame without it let the label
        // escape the scroll and widen the page (561 px of page on a 375 px phone, measured)
        expect($html)->toContain('<span class="sr-only">'.__('admin.pricing_actions').'</span>')
            ->toMatch('/<div class="relative overflow-x-auto">\s*<table/')
            ->not->toMatch('/<div class="overflow-x-auto">\s*<table/');
    }
});

it('says in plain words that the custom plan takes no price, cost, features or text of its own', function (): void {
    $staff = prStaff();
    prCatalog($staff);
    $page = Livewire::actingAs($staff)->test(Index::class)->instance();
    $refusal = new ReflectionMethod($page, 'refusal');

    // the board never lists the custom plan; a refusal about it still reads as a sentence, not «not saved»
    expect($refusal->invoke($page, new CatalogChangeRejected('composition_plan', ['code' => 'plan.custom']), []))
        ->toBe(__('admin.pricing_err_composition_plan'))
        ->not->toBe(__('admin.pricing_err_other'))
        ->not->toBe('admin.pricing_err_composition_plan');
});

it('says in the board\'s words that a feature price saved alone is below a tier it keeps, writing nothing', function (): void {
    $staff = prStaff();
    $c = prCatalog($staff);
    app(SchedulePrice::class)->handle($staff, $c['feature'], ['price_vnd' => 50000, 'tiers' => [[2, 40000]]]);
    usleep(1_000_000 - (int) now()->format('u') + 20_000);

    Livewire::actingAs($staff)->test(Index::class)
        ->set('featPrice.'.Index::k($c['feature']), '30000')
        ->call('save')
        ->assertSet('toast', __('admin.pricing_block_feats', ['n' => 1]))
        ->assertSet('toastTone', 'error')
        ->assertSee(__('admin.pricing_err_below_tier', ['from' => 2, 'tier' => Index::money(40000)]));
    expect(prPrices($c['feature']))->toBe([50000, 50000]);
});
