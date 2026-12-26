<?php

use App\Modules\Admin\Livewire\Platform\Pricing\Index;
use App\Modules\Billing\Actions\SaveItem;
use App\Modules\Billing\Actions\SchedulePrice;
use App\Modules\Billing\Exceptions\CatalogChangeRejected;
use App\Modules\Billing\Support\PriceTiers;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * «Giá & bán hàng»: the price tiers of a feature sold by the unit. The row shows them, the «Bậc giá» dialog
 * changes the page's draft only, and «Lưu» writes the price and its tiers in one new price row through the
 * catalog's own action. A price saved alone keeps the tiers its row has.
 */

const PRT_LANG = 'feature.lang';
const PRT_KEY = 'feature:lang';

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $admin = DB::connection('pgsql_admin');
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
    deleteAllPlans();
    DB::connection('pgsql_admin')->table('platform_settings')->where('group_name', 'billing')->delete();
});

function prTierStaff(string $role = 'billing'): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh();
}

function prTierItemId(string $code): int
{
    return (int) DB::table('billing_items')->where('code', $code)->value('id');
}

/**
 * A feature on sale at $vnd with its tiers, in force since an hour ago, and a cost of 40.000.
 *
 * @param  list<array{0: int, 1: int}>  $tiers
 */
function prTierFeature(User $staff, array $tiers = [[2, 149000]], int $vnd = 199000, string $code = PRT_LANG, string $name = 'Thêm ngôn ngữ'): void
{
    app(SaveItem::class)->create($staff, ['code' => $code, 'kind' => 'feature', 'text' => ['name' => $name]]);
    $admin = DB::connection('pgsql_admin');
    $admin->table('billing_item_costs')->insert(['item_id' => prTierItemId($code), 'effective_from' => now()->subHour(), 'cost_vnd' => 40000]);
    // a tier is written in the transaction of its price row
    $admin->transaction(function () use ($admin, $tiers, $vnd, $code): void {
        $id = $admin->table('billing_item_prices')->insertGetId(['item_id' => prTierItemId($code), 'effective_from' => now()->subHour(), 'price_vnd' => $vnd]);
        foreach ($tiers as [$from, $price]) {
            $admin->table('billing_item_price_tiers')->insert(['price_id' => $id, 'from_unit' => $from, 'unit_price_vnd' => $price]);
        }
    });
    app(SaveItem::class)->update($staff, $code, ['is_sold' => true]);
}

/** @return list<array{0: int, 1: list<array{0: int, 1: int|null}>}> each price row written for the feature with its tiers, oldest first */
function prTierRows(string $code = PRT_LANG): array
{
    $prices = DB::table('billing_item_prices')->where('item_id', prTierItemId($code))->orderBy('id')->pluck('price_vnd', 'id');
    $tiers = PriceTiers::of($prices->keys()->map(fn ($id): int => (int) $id)->all());

    return $prices->map(fn ($vnd, $id): array => [(int) $vnd, array_map(fn (array $t): array => [$t['from'], $t['vnd']], $tiers[(int) $id] ?? [])])->values()->all();
}

function prTierPage(User $user): Testable
{
    return Livewire::actingAs($user)->test(Index::class);
}

/** The feature's row of the table. */
function prTierRow(Testable $page, string $code = PRT_LANG): string
{
    return Str::before(Str::after($page->html(), 'wire:key="ft-'.$code.'"'), '</tr>');
}

it('shows the tiers of a feature sold by the unit under its price, and the button to change them only to staff who may', function (): void {
    $staff = prTierStaff();
    prTierFeature($staff);
    prTierFeature($staff, [], 29000, 'feature.dom', 'Thêm tên miền riêng');
    prTierFeature($staff, [], 99000, 'feature.ptnews', 'Tin tức');

    $page = prTierPage($staff);
    expect(prTierRow($page))->toContain('từ ngôn ngữ thứ 2:', '149.000 ₫', 'aria-label="Bậc giá: Thêm ngôn ngữ"', 'openTiers(')
        ->and(prTierRow($page, 'feature.dom'))->toContain('Một giá cho mọi tên miền', 'aria-label="Thêm bậc giá: Thêm tên miền riêng"')
        // sold once, not by the unit
        ->and(prTierRow($page, 'feature.ptnews'))->not->toContain('openTiers(')->not->toContain('Một giá cho mọi');

    $read = prTierPage(prTierStaff('support'));
    expect(prTierRow($read))->toContain('từ ngôn ngữ thứ 2:', '149.000 ₫')->not->toContain('openTiers(')
        ->and(prTierRow($read, 'feature.dom'))->toContain('Một giá cho mọi tên miền')->not->toContain('openTiers(');
});

it('refuses every method of the dialog to staff who only read the page', function (): void {
    prTierFeature(prTierStaff());
    $support = prTierStaff('support');

    foreach ([['openTiers', [PRT_LANG]], ['addTier', []], ['removeTier', [0]], ['applyTiers', []]] as [$method, $args]) {
        prTierPage($support)->call($method, ...$args)->assertForbidden();
    }
    expect(prTierRows())->toBe([[199000, [[2, 149000]]]]);
});

it('adds, changes and applies tiers in the draft only, and writes them with the price in one row on «Lưu»', function (): void {
    $staff = prTierStaff();
    prTierFeature($staff);

    $page = prTierPage($staff)
        ->call('openTiers', PRT_LANG)
        ->assertSet('tdOpen', true)
        ->assertSet('tdRows', [['from' => '2', 'vnd' => '149000']])
        ->assertDispatched('gb-td-focus', id: 'gb-td-f0')
        ->assertSee('Bậc giá · Thêm ngôn ngữ')
        ->assertSee('Ví dụ 3 ngôn ngữ / tháng')
        ->assertSee('199.000 + 2 × 149.000 = 497.000 ₫')
        ->call('addTier')
        ->assertSet('tdRows.1', ['from' => '3', 'vnd' => ''])
        ->assertDispatched('gb-td-focus', id: 'gb-td-v1')
        ->set('tdRows.1.from', '5')
        ->set('tdRows.1.vnd', '99.000')
        ->assertSee('Ví dụ 6 ngôn ngữ / tháng')
        ->assertSee('199.000 + 3 × 149.000 + 2 × 99.000 = 844.000 ₫')
        ->call('applyTiers')
        ->assertSet('tdOpen', false)
        ->assertSet('toast', __('admin.pricing_toast_tiers', ['name' => 'Thêm ngôn ngữ']))
        ->assertSeeHtml('data-unsaved-count="1"');
    expect(prTierRow($page))->toContain('từ ngôn ngữ thứ 5:', '99.000 ₫')
        ->and(prTierRows())->toHaveCount(1);

    $page->set('featPrice.'.PRT_KEY, '189000')->call('save')
        ->assertSet('toast', __('admin.pricing_toast_saved'))
        ->assertSeeHtml('data-unsaved-count="0"');
    expect(prTierRows())->toBe([[199000, [[2, 149000]]], [189000, [[2, 149000], [5, 99000]]]]);
});

it('writes a change of the tiers alone at the same price, and the removed last tier leaves none', function (): void {
    $staff = prTierStaff();
    prTierFeature($staff);

    prTierPage($staff)->call('openTiers', PRT_LANG)->set('tdRows.0.vnd', '129000')->call('applyTiers')->call('save')
        ->assertSet('toast', __('admin.pricing_toast_saved'));
    expect(prTierRows())->toBe([[199000, [[2, 149000]]], [199000, [[2, 129000]]]]);

    $page = prTierPage($staff)->call('openTiers', PRT_LANG)->call('removeTier', 0)
        ->assertSet('tdRows', [])
        ->assertDispatched('gb-td-focus', id: 'gb-td-add')
        ->assertSee('Chưa có bậc giá: mọi ngôn ngữ cùng giá 199.000 ₫ / tháng.')
        ->call('applyTiers')->call('save')
        ->assertSet('toast', __('admin.pricing_toast_saved'));
    expect(prTierRows())->toHaveCount(3)
        ->and(prTierRows()[2])->toBe([199000, []])
        ->and(prTierRow($page))->toContain('Một giá cho mọi ngôn ngữ');
});

it('keeps the tiers of the row when only the price changes, and writes nothing when nothing changed', function (): void {
    $staff = prTierStaff();
    prTierFeature($staff);

    // applied as they were, and the same amount typed another way
    prTierPage($staff)->call('openTiers', PRT_LANG)->call('applyTiers')->assertSeeHtml('data-unsaved-count="0"')->call('save');
    prTierPage($staff)->set('featPrice.'.PRT_KEY, '199.000')->call('save');
    expect(prTierRows())->toHaveCount(1);

    prTierPage($staff)->set('featPrice.'.PRT_KEY, '180000')->call('save')->assertSet('toast', __('admin.pricing_toast_saved'));
    expect(prTierRows()[1])->toBe([180000, [[2, 149000]]]);
});

it('drops what was typed in the dialog when it closes without «Áp dụng», and the draft with «Bỏ thay đổi»', function (): void {
    $staff = prTierStaff();
    prTierFeature($staff);

    prTierPage($staff)->call('openTiers', PRT_LANG)->set('tdRows.0.vnd', '99000')->set('tdOpen', false)
        ->assertSet('featTiers.'.PRT_KEY, [['from' => 2, 'vnd' => 149000]])
        ->assertSeeHtml('data-unsaved-count="0"')
        ->call('openTiers', PRT_LANG)
        ->assertSet('tdRows', [['from' => '2', 'vnd' => '149000']])
        ->set('tdRows.0.vnd', '99000')->call('applyTiers')->assertSeeHtml('data-unsaved-count="1"')
        ->call('resetChanges')
        ->assertSet('featTiers.'.PRT_KEY, [['from' => 2, 'vnd' => 149000]])
        ->assertSeeHtml('data-unsaved-count="0"');
    expect(prTierRows())->toHaveCount(1);
});

it('blocks a price below a tier, says so on the row, and opens the dialog on the tier to put right', function (): void {
    $staff = prTierStaff();
    prTierFeature($staff, [[2, 149000], [5, 159000]]);

    $page = prTierPage($staff)->set('featPrice.'.PRT_KEY, '155000');
    expect(prTierRow($page))->toContain('Thấp hơn bậc giá', __('admin.pricing_err_below_tier', ['from' => 5, 'tier' => '159.000 ₫']),
        'aria-label="Sửa bậc giá: Thêm ngôn ngữ"', 'aria-invalid="true"');
    $page->call('save')->assertSet('toast', __('admin.pricing_block_feats', ['n' => 1]));
    expect(prTierRows())->toHaveCount(1);
    // not a whole thousand is said first, with no second line: the field then points at no missing text
    expect(prTierRow($page->set('featPrice.'.PRT_KEY, '155500')))->toContain(__('admin.pricing_ft_not_round'))->not->toContain('aria-describedby');
    $page->set('featPrice.'.PRT_KEY, '155000');

    $page->call('openTiers', PRT_LANG)
        ->assertSet('tdTried', true)
        ->assertDispatched('gb-td-focus', id: 'gb-td-v1')
        ->assertSee('1 bậc giá cần sửa. Ô cần sửa có viền đỏ.')
        ->assertSee('Không cao hơn giá lẻ 155.000 ₫.')
        ->assertSeeHtml('aria-describedby="gb-td-ve1"')
        ->set('tdRows.1.vnd', '145000')
        ->assertDontSee('Không cao hơn giá lẻ')
        ->call('applyTiers')->call('save')
        ->assertSet('toast', __('admin.pricing_toast_saved'));
    expect(prTierRows()[1])->toBe([155000, [[2, 149000], [5, 145000]]]);
});

it('says what is wrong at the field, keeps the dialog open and puts the cursor in the first wrong field', function (string $field, string $typed, string $error): void {
    $staff = prTierStaff();
    prTierFeature($staff, [[2, 149000], [5, 99000]]);

    prTierPage($staff)->call('openTiers', PRT_LANG)
        ->set('tdRows.1.'.$field, $typed)
        ->assertDontSee($error)
        ->call('applyTiers')
        ->assertSet('tdOpen', true)
        ->assertSee($error)
        ->assertDispatched('gb-td-focus', id: $field === 'from' ? 'gb-td-f1' : 'gb-td-v1')
        ->assertSet('featTiers.'.PRT_KEY, [['from' => 2, 'vnd' => 149000], ['from' => 5, 'vnd' => 99000]]);
})->with([
    'not a later unit' => ['from', '2', 'Nhập số lớn hơn bậc trên (2).'],
    'no unit' => ['from', '', 'Nhập số lớn hơn bậc trên (2).'],
    'a unit out of range' => ['from', '1000001', 'Số quá lớn: tối đa 1.000.000.'],
    'no price' => ['vnd', '', 'Nhập giá, ví dụ 149000.'],
    'a price of 0' => ['vnd', '0', 'Nhập giá, ví dụ 149000.'],
    'a decimal' => ['vnd', '99000,5', 'Nhập số tiền nguyên, ví dụ 1.200.000'],
    'not a whole thousand' => ['vnd', '99500', 'Giá cần tròn tới 1.000 ₫, ví dụ 149000.'],
    'above the unit price' => ['vnd', '200000', 'Không cao hơn giá lẻ 199.000 ₫.'],
    'under the floor' => ['vnd', '39000', 'Không thấp hơn giá sàn 40.000 ₫.'],
]);

it('starts the first tier from unit 2, and lets a tier be dearer than the one before it', function (): void {
    $staff = prTierStaff();
    prTierFeature($staff, [[2, 149000], [5, 99000]]);

    prTierPage($staff)->call('openTiers', PRT_LANG)
        ->set('tdRows.0.from', '1')->call('applyTiers')
        ->assertSee('Bậc đầu bắt đầu từ ngôn ngữ thứ 2 trở lên.')
        ->set('tdRows.0.from', '2')->set('tdRows.1.vnd', '199000')->call('applyTiers')
        ->assertSet('tdOpen', false)
        ->call('save')->assertSet('toast', __('admin.pricing_toast_saved'));
    expect(prTierRows()[1])->toBe([199000, [[2, 149000], [5, 199000]]]);
});

it('moves the cursor to the row that takes the place of a removed one', function (): void {
    $staff = prTierStaff();
    prTierFeature($staff, [[2, 149000], [5, 99000], [9, 89000]]);

    prTierPage($staff)->call('openTiers', PRT_LANG)
        ->call('removeTier', 0)->assertDispatched('gb-td-focus', id: 'gb-td-rm0')
        ->assertSet('tdRows', [['from' => '5', 'vnd' => '99000'], ['from' => '9', 'vnd' => '89000']])
        ->call('removeTier', 1)->assertDispatched('gb-td-focus', id: 'gb-td-rm0')
        ->assertSet('tdRows', [['from' => '5', 'vnd' => '99000']]);
});

it('takes no forged feature, row, count or value', function (): void {
    $staff = prTierStaff();
    prTierFeature($staff);
    prTierFeature($staff, [], 99000, 'feature.ptnews', 'Tin tức');
    $page = fn () => prTierPage($staff);

    foreach (['feature.ptnews', 'feature.none', 'plan.basic', ''] as $code) {
        $page()->call('openTiers', $code)->assertNotFound();
    }
    $page()->call('openTiers', PRT_LANG)->set('tdRows.0.vnd', ['99000'])->assertForbidden();
    $page()->call('openTiers', PRT_LANG)->set('tdRows.0.vnd', 99000)->assertForbidden();
    $page()->call('openTiers', PRT_LANG)->set('tdRows.1.vnd', '99000')->assertForbidden();
    // the value Livewire reads as «take this key away»
    $page()->call('openTiers', PRT_LANG)->set('tdRows.0.vnd', '__rm__')->assertForbidden();
    $page()->set('featPrice.'.PRT_KEY, '__rm__')->assertForbidden();
    $page()->call('openTiers', PRT_LANG)->set('tdRows.0.other', '1')->assertForbidden();
    $page()->call('openTiers', PRT_LANG)->set('tdRows', array_fill(0, 9, ['from' => '2', 'vnd' => '1000']))->assertForbidden();
    foreach (['featTiers' => [], 'tdKey' => 'feature:ptnews', 'tdTried' => true, 'ftFail' => []] as $property => $value) {
        expect(fn () => $page()->set($property, $value))->toThrow(CannotUpdateLockedPropertyException::class);
    }

    // a ninth tier is never added, and a row that is not there never removed
    $full = $page()->call('openTiers', PRT_LANG)->call('removeTier', 7);
    foreach (range(1, 9) as $ignored) {
        $full->call('addTier');
    }
    expect($full->get('tdRows'))->toHaveCount(PriceTiers::MAX_TIERS);
    $full->assertSee('Tối đa 8 bậc giá.')->assertDontSeeHtml('id="gb-td-add"');

    // nothing open: nothing to apply
    $page()->call('addTier')->assertSet('tdRows', []);
    $page()->call('applyTiers')->assertSet('featTiers.'.PRT_KEY, [['from' => 2, 'vnd' => 149000]]);
    expect(prTierRows())->toHaveCount(1);
});

it('refuses tiers a colleague changed since the page read them, keeping the draft, and keeps those not changed here', function (): void {
    $staff = prTierStaff();
    prTierFeature($staff);
    $page = prTierPage($staff)->call('openTiers', PRT_LANG)->set('tdRows.0.vnd', '129000')->call('applyTiers');
    $idle = prTierPage($staff);
    app(SchedulePrice::class)->handle($staff, PRT_LANG, ['price_vnd' => 199000, 'tiers' => [[2, 139000]]]);

    $page->call('save')
        ->assertSet('toast', __('admin.pricing_err_conflict', ['list' => 'Thêm ngôn ngữ']))
        ->assertSet('featTiers.'.PRT_KEY, [['from' => 2, 'vnd' => 129000]]);
    // read again with the draft kept: the change is still known to be made over the old tiers
    $page->call('retry')->assertSet('featTiers.'.PRT_KEY, [['from' => 2, 'vnd' => 129000]])
        ->call('save')->assertSet('toast', __('admin.pricing_err_conflict', ['list' => 'Thêm ngôn ngữ']));
    $idle->call('retry')->assertSet('featTiers.'.PRT_KEY, [['from' => 2, 'vnd' => 139000]])->assertSeeHtml('data-unsaved-count="0"');
    expect(prTierRows())->toHaveCount(2);
});

it('checks applied tiers again at the save, against the price and the floor as they are then', function (): void {
    $staff = prTierStaff();
    prTierFeature($staff);
    $page = prTierPage($staff)->call('openTiers', PRT_LANG)->set('tdRows.0.vnd', '50000')->call('applyTiers');

    // the cost went up after «Áp dụng»
    DB::connection('pgsql_admin')->table('billing_item_costs')->insert(['item_id' => prTierItemId(PRT_LANG), 'effective_from' => now()->subMinute(), 'cost_vnd' => 60000]);
    $page->call('save')->assertSet('toast', __('admin.pricing_block_feats', ['n' => 1]));
    // the price alone is right, so the row says that its tiers are not, and the dialog opens on the one
    expect(prTierRow($page))->toContain(__('admin.pricing_err_tiers'));
    $page->call('openTiers', PRT_LANG)->assertSet('tdTried', true)->assertDispatched('gb-td-focus', id: 'gb-td-v0')->assertSee('Không thấp hơn giá sàn 60.000 ₫.');
    expect(prTierRows())->toHaveCount(1);
});

it('names the tiers when only the price changes and a tier it keeps is under a floor that rose', function (): void {
    $staff = prTierStaff();
    prTierFeature($staff, [[2, 50000]]);
    DB::connection('pgsql_admin')->table('billing_item_costs')->insert(['item_id' => prTierItemId(PRT_LANG), 'effective_from' => now()->subMinute(), 'cost_vnd' => 60000]);

    $page = prTierPage($staff)->set('featPrice.'.PRT_KEY, '189000')->call('save')->assertSet('toast', __('admin.pricing_block_feats', ['n' => 1]));
    expect(prTierRow($page))->toContain(__('admin.pricing_err_tiers'))
        ->and(prTierRows())->toHaveCount(1);
});

it('refuses tiers set against a price a colleague changed meanwhile, also once the page has read again', function (): void {
    $staff = prTierStaff();
    prTierFeature($staff);
    $page = prTierPage($staff)->call('openTiers', PRT_LANG)->set('tdRows.0.vnd', '129000')->call('applyTiers');
    app(SchedulePrice::class)->handle($staff, PRT_LANG, ['price_vnd' => 180000]);

    $page->call('save')->assertSet('toast', __('admin.pricing_err_conflict', ['list' => 'Thêm ngôn ngữ']));
    $page->call('retry')->assertSet('featPrice.'.PRT_KEY, '199000')->assertSet('featTiers.'.PRT_KEY, [['from' => 2, 'vnd' => 129000]])
        ->call('save')->assertSet('toast', __('admin.pricing_err_conflict', ['list' => 'Thêm ngôn ngữ']));
    expect(prTierRows())->toHaveCount(2);

    // the way out the message names: the new price is shown, and the tiers are set against it
    $page->call('resetChanges')->assertSet('featPrice.'.PRT_KEY, '180000')
        ->call('openTiers', PRT_LANG)->set('tdRows.0.vnd', '129000')->call('applyTiers')->call('save')
        ->assertSet('toast', __('admin.pricing_toast_saved'));
    expect(prTierRows()[2])->toBe([180000, [[2, 129000]]]);
});

it('refuses a price set beside tiers a colleague changed meanwhile, and saves it once they are shown', function (array $tiers): void {
    $staff = prTierStaff();
    prTierFeature($staff);
    $page = prTierPage($staff)->set('featPrice.'.PRT_KEY, '189000');
    app(SchedulePrice::class)->handle($staff, PRT_LANG, ['price_vnd' => 199000, 'tiers' => $tiers]);

    $page->call('save')->assertSet('toast', __('admin.pricing_err_conflict', ['list' => 'Thêm ngôn ngữ']));
    expect(prTierRows())->toHaveCount(2);

    // read again: the typed price stays, beside the tiers it is saved with
    $page->call('retry')->assertSet('featPrice.'.PRT_KEY, '189000')
        ->assertSet('featTiers.'.PRT_KEY, array_map(fn (array $t): array => ['from' => $t[0], 'vnd' => $t[1]], $tiers))
        ->call('save')->assertSet('toast', __('admin.pricing_toast_saved'));
    expect(prTierRows()[2])->toBe([189000, $tiers]);
})->with(['a cheaper tier' => [[[2, 139000]]], 'no tier left' => [[]]]);

it('takes a second change from the same page after a save', function (): void {
    $staff = prTierStaff();
    prTierFeature($staff);

    prTierPage($staff)->call('openTiers', PRT_LANG)->set('tdRows.0.vnd', '129000')->call('applyTiers')->call('save')
        ->assertSet('toast', __('admin.pricing_toast_saved'))
        ->set('featPrice.'.PRT_KEY, '189000')->call('save')
        ->assertSet('toast', __('admin.pricing_toast_saved'))
        // the same amount typed another way is no change
        ->set('featPrice.'.PRT_KEY, '189.000')->call('save');
    expect(array_slice(prTierRows(), 1))->toBe([[199000, [[2, 129000]]], [189000, [[2, 129000]]]]);
});

it('says nothing when «Áp dụng» changes nothing, and counts a feature with tiers and no unit word in units', function (): void {
    $staff = prTierStaff();
    prTierFeature($staff);
    prTierFeature($staff, [[2, 49000]], 99000, 'feature.ptnews', 'Tin tức');

    prTierPage($staff)->call('openTiers', PRT_LANG)->call('applyTiers')
        ->assertSet('tdOpen', false)->assertSet('toast', '')->assertSeeHtml('data-unsaved-count="0"')
        ->call('openTiers', 'feature.ptnews')->assertSee('Từ đơn vị thứ');
});

it('says on the feature that a dearer tier needs notice to its customers, and writes nothing of the save', function (): void {
    $staff = prTierStaff();
    prTierFeature($staff, [], 99000, 'feature.dom', 'Thêm tên miền riêng');
    prTierFeature($staff);
    DB::connection('pgsql_admin')->table('billing_item_counters')->updateOrInsert(['item_id' => prTierItemId(PRT_LANG)], ['active_count' => 3]);

    $page = prTierPage($staff);
    // the other feature is written first, so the refusal must take its price back too
    expect(array_keys($page->get('featPrice')))->toBe(['feature:dom', PRT_KEY]);
    $page->set('featPrice.feature:dom', '89000')
        ->call('openTiers', PRT_LANG)->set('tdRows.0.vnd', '159000')->call('applyTiers')
        ->call('setTab', 'packs')
        ->call('save')
        ->assertSet('toastTone', 'error')->assertSet('tab', 'feats');
    $said = Str::before(__('admin.pricing_err_notice_feature'), ':days');
    expect($page->get('toast'))->toStartWith($said)
        ->and(prTierRow($page))->toContain($said)
        ->and(prTierRow($page, 'feature.dom'))->not->toContain($said)
        ->and(prTierRows())->toHaveCount(1)
        ->and(prTierRows('feature.dom'))->toHaveCount(1);

    // the price typed again: the row no longer shows the old refusal
    expect(prTierRow($page->set('featPrice.'.PRT_KEY, '198000')))->not->toContain($said);
});

it('says on the feature that a price change already waits', function (): void {
    $staff = prTierStaff();
    prTierFeature($staff);
    app(SchedulePrice::class)->handle($staff, PRT_LANG, ['price_vnd' => 189000, 'effective_from' => now()->addMonths(2)]);

    $page = prTierPage($staff)->call('openTiers', PRT_LANG)->set('tdRows.0.vnd', '129000')->call('applyTiers')->call('save')
        ->assertSet('toast', __('admin.pricing_err_pending_feature'));
    expect(prTierRow($page))->toContain(__('admin.pricing_err_pending_feature'))
        ->and(prTierRows())->toHaveCount(2);
});

it('puts every other refusal of a feature\'s tiers in words of its own', function (): void {
    $staff = prTierStaff();
    prTierFeature($staff);
    $page = prTierPage($staff)->instance();
    (new ReflectionProperty($page, 'writing'))->setValue($page, PRT_LANG);
    $refusal = new ReflectionMethod($page, 'refusal');
    $board = [PRT_LANG => ['kind' => 'feature', 'code' => PRT_LANG, 'texts' => []]];

    foreach ([
        ['below_floor', ['floor_vnd' => 40000], 'Không thấp hơn giá sàn 40.000 ₫.'],
        ['invalid', ['field' => 'tiers'], __('admin.pricing_err_tiers')],
        ['invalid', ['field' => 'price_vnd'], __('admin.pricing_err_other')],
    ] as [$reason, $details, $words]) {
        expect($refusal->invoke($page, new CatalogChangeRejected($reason, $details), $board))->toBe($words);
    }
});
