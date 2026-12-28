<?php

use App\Modules\Admin\Livewire\Platform\Plans\Index;
use App\Modules\Admin\Support\Customers\PlanChangePreview;
use App\Modules\Admin\Support\Plans\PlanCatalog;
use App\Modules\Admin\Support\Plans\PlanFeatureText;
use App\Modules\Admin\Support\PlatformPlans;
use App\Modules\Admin\Support\UpgradeInvitation;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Exceptions\PlanChangeRejectedException;
use App\Modules\Tenancy\Models\Plan;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Registry\FeatureRegistry;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * "Gói & tính năng" (design 30), the plan list: staff with platform.billing.manage switch a plan's
 * sale, reorder plans, duplicate one (and take the copy back with "Hoàn tác" while nobody has had it), and switch the
 * upgrade invitation for every website. Each change leaves an audit line; without the permission
 * every action is refused and nothing changes. Platform admins also see the website types, read only.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy(); // customer T1 (id 1) with websites A and B
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity cascade');
    DB::connection('pgsql_admin')->statement('truncate tenant_history restart identity cascade');
    DB::connection('pgsql_admin')->table('tenants')->update(['plan_id' => null]);
    deleteAllPlans();
    DB::connection('pgsql_admin')->table('platform_settings')->where('group_name', 'plans')->delete();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    app()->setLocale('vi');
    Cache::flush();
});

function plStaff(string $role): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh();
}

/** @param  array<string, bool|int>  $grants */
function plPlan(string $name, bool $sold = true, array $grants = []): Plan
{
    $staff = plStaff('billing');
    $plan = app(PlatformPlans::class)->create($staff, $name, $sold);
    if ($grants !== []) {
        app(PlatformPlans::class)->setFeatures($staff, $plan, $grants);
    }

    return $plan->fresh();
}

function plAudits(string $action): int
{
    return AuditLog::query()->where('action', $action)->count();
}

it('sends a guest to the platform login and refuses a website member', function (): void {
    $host = (string) config('tenancy.platform_host');
    $this->get("http://{$host}/plans")->assertRedirect(route('platform.login'));

    $member = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($member, 'admin', ['users.manage', 'entries.view']));
    $this->actingAs($member)->get("http://{$host}/plans")->assertForbidden();
});

it('leaves the free trial\'s restrictions off every plan card\'s short line', function (): void {
    $trialKeys = ['seo.indexable', 'trial.entries_max', 'trial.products_max', 'trial.form_submissions_monthly', 'trial.ads_after_days', 'trial.footer_notice', 'trial.readonly'];
    // a plan granting the trial's values, and one granting none of them (each at its default: indexable, 999.999.999, off)
    plPlan('Dùng thử', true, ['workflow.editorial' => true, 'seo.indexable' => false, 'trial.entries_max' => 30, 'trial.products_max' => 30,
        'trial.form_submissions_monthly' => 50, 'trial.ads_after_days' => 15, 'trial.footer_notice' => true, 'trial.readonly' => true]);
    plPlan('Cơ bản', true, ['sites.max' => 2]);

    $page = Livewire::actingAs(plStaff('billing'))->test(Index::class)
        ->assertSee('Duyệt nhiều cấp · 1 website')
        ->assertSee('2 website')
        ->assertDontSee('999.999.999');
    foreach ($trialKeys as $key) {
        $page->assertDontSee(FeatureRegistry::all()[$key]['name']);
        expect(PlanFeatureText::short($key, FeatureRegistry::default($key)))->toBeNull()
            ->and(PlanFeatureText::short($key, is_bool(FeatureRegistry::default($key)) ? ! FeatureRegistry::default($key) : 15))->toBeNull();
    }
});

it('tells a support operator their group cannot open the page, and refuses every action', function (): void {
    $plan = plPlan('Cơ bản');
    $support = plStaff('support');
    $host = (string) config('tenancy.platform_host');

    $this->actingAs($support)->get("http://{$host}/plans")->assertOk()
        ->assertSee(__('admin.plans_noperm_title'))
        ->assertDontSee(__('admin.plans_inv_title'))
        ->assertDontSee(__('admin.plans_types_title'));

    foreach ([['toggleSold', [$plan->key]], ['move', [$plan->key, 1]], ['sortPlan', [$plan->key, 0]], ['duplicate', [$plan->key]], ['toggleInvitation', []]] as [$method, $args]) {
        Livewire::actingAs($support)->test(Index::class)->call($method, ...$args)->assertForbidden();
    }

    expect($plan->fresh()->is_active)->toBeTrue()
        ->and(Plan::query()->count())->toBe(1)
        ->and(app(UpgradeInvitation::class)->isOn())->toBeFalse();
});

it('shows billing the plans with their customers and main features, but not the website types', function (): void {
    $basic = plPlan('Cơ bản', true, ['sites.max' => 2, 'workflow.editorial' => true]);
    plPlan('Chuyên nghiệp', false);
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['plan_id' => $basic->id]);

    Livewire::actingAs(plStaff('billing'))->test(Index::class)
        ->assertSee(__('admin.plans_role_strip_billing'))
        // below 768 the add button shows «+ Thêm», its name still «Thêm gói»
        ->assertSee('<span class="max-md:sr-only">'.e(__('admin.plans_add')).'</span><span class="md:hidden" aria-hidden="true">'.e(__('admin.list.add_short')).'</span>', false)
        ->assertSee('Cơ bản')
        ->assertSee('Chuyên nghiệp')
        ->assertSee(__('admin.plans_customers_n', ['n' => 1]))
        ->assertSee(__('admin.plans_customers_none'))
        ->assertSee('Duyệt nhiều cấp · 2 website')
        ->assertSee(__('admin.plans_list_count', ['n' => 2, 'sold' => 1]))
        ->assertDontSee('id="loai-website"', false);
});

it('shows a platform admin the website types, read only, with their websites, modules and role templates', function (): void {
    $admin = DB::connection('pgsql_admin');
    $admin->table('site_types')->insertOrIgnore(['key' => 'corporate', 'label' => json_encode(['vi' => 'Website doanh nghiệp', 'en' => 'Corporate website']), 'meta' => '{}']);
    $admin->table('sites')->update(['site_type_id' => $admin->table('site_types')->where('key', 'corporate')->value('id')]);

    Livewire::actingAs(plStaff('super_admin'))->test(Index::class)
        ->assertSee(__('admin.plans_types_title'))
        ->assertSee(__('admin.plans_types_read_only'))
        ->assertSee(__('admin.plans_types_sites', ['n' => 2]))
        ->assertSee(__('rbac.role.owner'))
        ->assertSee(__('rbac.role.editor'))
        ->assertDontSee(__('admin.plans_role_strip_billing'));
});

it('filters by name, ignoring accents, and by sale status', function (): void {
    plPlan('Cơ bản');
    plPlan('Doanh nghiệp lớn', false);

    // the search box's own example names a plan, so these look for names no example uses
    Livewire::actingAs(plStaff('billing'))->test(Index::class)
        ->set('search', 'doanh nghiep')
        ->assertSee('Doanh nghiệp lớn')->assertDontSee('Cơ bản')
        ->assertSee(__('admin.plans_matched', ['n' => 1, 'm' => 2]))
        ->call('clearFilters')
        ->set('filter', 'sold')
        ->assertSee('Cơ bản')->assertDontSee('Doanh nghiệp lớn')
        ->set('filter', 'nonsense')
        ->assertSet('filter', 'all');
});

it('takes a plan off sale with an audit line, keeps its customers and stops it being given out; Hoàn tác puts it back', function (): void {
    $plan = plPlan('Cơ bản');
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['plan_id' => $plan->id]);
    $staff = plStaff('billing');

    $page = Livewire::actingAs($staff)->test(Index::class)
        ->call('toggleSold', $plan->key)
        ->assertSet('toast', __('admin.plans_toast_sold_off_kept', ['name' => 'Cơ bản', 'n' => 1]));

    expect($plan->fresh()->is_active)->toBeFalse()
        ->and(Tenant::query()->findOrFail(1)->plan_id)->toBe($plan->id)
        ->and(plAudits('tenancy.plan.updated'))->toBe(1);

    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['plan_id' => null]);
    $other = Tenant::query()->findOrFail(1);
    expect(fn () => app(PlatformPlans::class)->changeCustomerPlan($staff, $other, $plan->fresh(), 'thử'))
        ->toThrow(PlanChangeRejectedException::class, 'plan_not_sold');

    $page->call('undo')->assertSet('toast', '');
    expect($plan->fresh()->is_active)->toBeTrue();
});

it('tells "no longer sold" from "not sold yet"', function (): void {
    $once = plPlan('Đã từng bán');
    plPlan('Mới', false);
    app(PlatformPlans::class)->update(plStaff('billing'), $once, $once->name, false);

    Livewire::actingAs(plStaff('billing'))->test(Index::class)
        ->assertSeeInOrder(['Đã từng bán', __('admin.plans_status_off'), 'Mới', __('admin.plans_status_new')]);
});

it('moves a plan up and down with an audit line, refuses past the ends, and Hoàn tác restores the order', function (): void {
    $a = plPlan('A');
    $b = plPlan('B');
    $c = plPlan('C');
    $order = fn (): array => Plan::query()->orderBy('sort_order')->pluck('key')->all();

    $page = Livewire::actingAs(plStaff('billing'))->test(Index::class);
    // the up and down items may be pressed again while the last move is on its way (admin-click-guard.js)
    $html = $page->html();
    expect(substr_count($html, 'data-repeat wire:click="move('))->toBe(4)
        ->and(substr_count($html, 'wire:click="move('))->toBe(4);

    $page->call('move', $c->key, -1)
        ->assertSet('toast', __('admin.plans_toast_moved_up', ['name' => 'C', 'pos' => 2]));
    expect($order())->toBe([$a->key, $c->key, $b->key])
        ->and(plAudits('tenancy.plan.reordered'))->toBe(1);

    $page->call('undo');
    expect($order())->toBe([$a->key, $b->key, $c->key]);

    $page->call('move', $a->key, -1)->call('move', $c->key, 1)->call('move', $b->key, 7);
    expect($order())->toBe([$a->key, $b->key, $c->key])
        ->and(plAudits('tenancy.plan.reordered'))->toBe(2);
});

it('drops a dragged plan where it lands, with an audit line and Hoàn tác, and ignores a drop it cannot place', function (): void {
    $a = plPlan('A');
    $b = plPlan('B');
    $c = plPlan('C');
    $order = fn (): array => Plan::query()->orderBy('sort_order')->pluck('key')->all();

    $page = Livewire::actingAs(plStaff('billing'))->test(Index::class)
        ->call('sortPlan', $c->key, 0)
        ->assertSet('toast', __('admin.plans_toast_moved_up', ['name' => 'C', 'pos' => 1]));
    expect($order())->toBe([$c->key, $a->key, $b->key])
        ->and(plAudits('tenancy.plan.reordered'))->toBe(1);

    $page->call('undo');
    expect($order())->toBe([$a->key, $b->key, $c->key]);

    $page->call('sortPlan', $a->key, 2)
        ->assertSet('toast', __('admin.plans_toast_moved_down', ['name' => 'A', 'pos' => 3]));
    expect($order())->toBe([$b->key, $c->key, $a->key]);

    // dropped where it already was, off either end, or while the list is filtered (the places on screen are not the
    // plans' places then): nothing changes and nothing is written
    $audits = plAudits('tenancy.plan.reordered');
    $page->call('sortPlan', $c->key, 1)->call('sortPlan', $c->key, -1)->call('sortPlan', $c->key, 3)
        ->set('search', 'A')->call('sortPlan', $a->key, 0)
        ->set('search', '')->set('filter', 'sold')->call('sortPlan', $a->key, 0);
    expect($order())->toBe([$b->key, $c->key, $a->key])
        ->and(plAudits('tenancy.plan.reordered'))->toBe($audits);

    $page->call('sortPlan', 'no-such-plan', 0)->assertNotFound();
});

it('places a plan dropped on the second page by its place in the whole list', function (): void {
    $plans = [];
    foreach (range(1, 12) as $i) {
        $plans[] = plPlan('Gói '.$i)->key;
    }

    Livewire::actingAs(plStaff('billing'))->test(Index::class)
        ->set('page', 2)
        ->call('sortPlan', $plans[11], 0)
        ->assertSet('toast', __('admin.plans_toast_moved_up', ['name' => 'Gói 12', 'pos' => 11]));

    expect(Plan::query()->orderBy('sort_order')->pluck('key')->all())
        ->toBe([...array_slice($plans, 0, 10), $plans[11], $plans[10]]);
});

it('gives every plan row a ⠿ handle to drag it by, before the name, and switches the drag off while filtering', function (): void {
    $names = [plPlan('Cơ bản')->key => 'Cơ bản', plPlan('Nâng cao')->key => 'Nâng cao'];

    $xpathOf = function (string $html): DOMXPath {
        $doc = new DOMDocument;
        libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8"?>'.$html);
        libxml_clear_errors();

        return new DOMXPath($doc);
    };
    $class = fn (?DOMNode $node): string => (string) $node?->attributes?->getNamedItem('class')?->nodeValue;
    $attr = fn (?DOMNode $node, string $name): ?string => $node?->attributes?->getNamedItem($name)?->nodeValue;
    $rowsQ = '//div[starts-with(@*[name()="wire:key"], "plan-")]';
    // the handle's first cell: the handle, then the name
    $gripOf = fn (DOMXPath $xpath, DOMNode $row): ?DOMNode => $xpath->query('./div[1]/*[1]', $row)->item(0);
    preg_match('/ d="([^"]+)"/', Blade::render('<x-bs-admin::icon name="ri-draggable" />'), $m);
    $draggable = $m[1] ?? 'missing';

    $page = Livewire::actingAs(plStaff('billing'))->test(Index::class);
    $xpath = $xpathOf($page->html());
    $rows = $xpath->query($rowsQ);
    expect($rows->length)->toBe(2);

    // the rows are the only children of the list that sorts, so where a row is dropped is its place on the page
    $list = $rows->item(0)?->parentNode;
    expect($attr($list, 'wire:sort'))->toBe('sortPlan')
        ->and($xpath->query('./*', $list)->length)->toBe(2)
        ->and($rows->item(1)?->parentNode)->toBe($list);

    foreach ($rows as $row) {
        $key = Str::after((string) $attr($row, 'wire:key'), 'plan-');
        $grip = $gripOf($xpath, $row);
        expect($attr($row, 'wire:sort:item'))->toBe($key)
            // the handle comes first, beside the name, and is hidden where the screen is touched (⋯ moves the plan there)
            ->and($grip?->nodeName)->toBe('span')
            ->and($grip?->attributes?->getNamedItem('wire:sort:handle'))->not->toBeNull()
            ->and($attr($grip, 'aria-hidden'))->toBe('true')
            ->and($attr($grip, 'title'))->toBe(__('admin.fc.drag'))
            ->and($class($grip))->toContain('cursor-grab')->toContain('any-pointer-coarse:hidden')->not->toContain('cursor-not-allowed')
            ->and($attr($xpath->query('.//*[local-name()="path"]', $grip)->item(0), 'd'))->toBe($draggable)
            ->and(trim((string) $xpath->query('./div[1]/*[2]/div[1]', $row)->item(0)?->textContent))->toBe($names[$key]);
    }

    // filtered: the list no longer sorts and the handles are greyed out, pointing to Bỏ lọc or the ⋯ menu
    $xpath = $xpathOf($page->set('filter', 'sold')->html());
    $rows = $xpath->query($rowsQ);
    $grip = $gripOf($xpath, $rows->item(0));
    expect($rows->length)->toBe(2)
        ->and($rows->item(0)?->parentNode?->attributes?->getNamedItem('wire:sort'))->toBeNull()
        ->and($xpath->query('//*[@*[name()="wire:sort:handle"] or @*[name()="wire:sort:item"]]')->length)->toBe(0)
        ->and($class($grip))->toContain('cursor-not-allowed')->not->toContain('cursor-grab')
        ->and($attr($grip, 'title'))->toBe('Bỏ lọc để kéo đổi thứ tự — hoặc dùng ⋯ › Chuyển lên')
        ->and($attr($xpath->query('.//*[local-name()="path"]', $grip)->item(0), 'd'))->toBe($draggable);
});

it('names the ⠿ handle in the order hint, with the drag icon while the list can be dragged, and says the drag is off while filtering', function (): void {
    plPlan('Cơ bản');
    plPlan('Nâng cao');
    $hint = function (string $html): array {
        preg_match('~<p class="m-0 flex items-start gap-2 px-4 pt-3[^"]*">(.*?)</p>~s', $html, $m);
        preg_match('/ d="([^"]+)"/', $m[1] ?? '', $d);

        return [trim(strip_tags($m[1] ?? '')), $d[1] ?? null];
    };
    $iconPath = function (string $name): ?string {
        preg_match('/ d="([^"]+)"/', Blade::render('<x-bs-admin::icon name="'.$name.'" />'), $m);

        return $m[1] ?? null;
    };

    $page = Livewire::actingAs(plStaff('billing'))->test(Index::class);
    [$text, $icon] = $hint($page->html());
    expect($text)->toBe('Thứ tự này là thứ tự khách thấy ở Đổi gói. Kéo biểu tượng ⠿ để đổi, hoặc dùng ⋯ › Chuyển lên / Chuyển xuống.')
        ->and($icon)->toBe($iconPath('ri-draggable'));

    [$text, $icon] = $hint($page->set('filter', 'sold')->html());
    expect($text)->toBe('Đang lọc nên kéo sắp xếp tạm tắt — bỏ lọc để kéo, hoặc dùng ⋯ › Chuyển lên / Chuyển xuống.')
        ->and($icon)->toBe($iconPath('ri-information'));
});

it('duplicates a plan as a copy not on sale, and Hoàn tác discards the copy with an audit line', function (): void {
    $plan = plPlan('Cơ bản', true, ['sites.max' => 3]);

    $page = Livewire::actingAs(plStaff('billing'))->test(Index::class)
        ->call('duplicate', $plan->key)
        ->assertSet('toast', __('admin.plans_toast_duplicated', ['name' => 'Bản sao của Cơ bản']))
        ->assertSet('toastTone', 'success');

    $copy = Plan::query()->where('name', 'Bản sao của Cơ bản')->firstOrFail();
    $page->assertSet('undoAction', ['kind' => 'discard', 'plan' => $copy->key, 'after' => ['name' => 'Bản sao của Cơ bản', 'features' => ['sites.max' => 3]]]);
    expect($copy->is_active)->toBeFalse()
        ->and($copy->features()->pluck('value', 'feature_key')->all())->toBe(['sites.max' => 3])
        ->and(plAudits('tenancy.plan.duplicated'))->toBe(1);

    $page->call('undo')->assertSet('toast', '')->assertSet('undoAction', null);
    expect(Plan::query()->whereKey($copy->id)->exists())->toBeFalse()
        ->and(Plan::query()->whereKey($plan->id)->exists())->toBeTrue()
        ->and(plAudits('tenancy.plan.discarded'))->toBe(1)
        ->and(AuditLog::query()->where('action', 'tenancy.plan.discarded')->value('meta'))->toMatchArray(['plan' => $copy->key]);
});

it('discards a copy with the bare sales item the catalog gave it, never one whose item has a price', function (): void {
    $staff = plStaff('billing');
    $admin = DB::connection('pgsql_admin');
    $bare = plPlan('Bản sao trơn', false);
    $priced = plPlan('Bản sao có giá', false);
    // the catalog gave each new plan its bare sales item when the plan was made
    expect($admin->table('billing_items')->whereIn('code', ['plan.'.$bare->key, 'plan.'.$priced->key])->count())->toBe(2);
    $admin->table('billing_item_prices')->insert(['item_id' => $admin->table('billing_items')->where('plan_id', $priced->id)->value('id'), 'effective_from' => now(), 'price_vnd' => 99_000]);

    app(PlatformPlans::class)->discardCopy($staff, $bare->fresh(), ['name' => $bare->name, 'features' => PlanCatalog::grantsOf($bare)]);
    expect(fn () => app(PlatformPlans::class)->discardCopy($staff, $priced->fresh(), ['name' => $priced->name, 'features' => PlanCatalog::grantsOf($priced)]))
        ->toThrow(PlanChangeRejectedException::class, 'plan_in_use');

    expect(Plan::query()->whereKey($bare->id)->exists())->toBeFalse()
        ->and($admin->table('billing_items')->where('code', 'plan.'.$bare->key)->exists())->toBeFalse()
        ->and(Plan::query()->whereKey($priced->id)->exists())->toBeTrue();
});

it('never discards a plan that is or was on sale, that a customer (a removed one too) is on, or that the plan history names', function (): void {
    $staff = plStaff('billing');
    $admin = DB::connection('pgsql_admin');
    $sold = plPlan('Đang bán');
    $once = plPlan('Từng bán');
    app(PlatformPlans::class)->update($staff, $once, $once->name, false);
    $held = plPlan('Có khách', false);
    $admin->table('tenants')->where('id', 1)->update(['plan_id' => $held->id]);
    $removed = plPlan('Khách đã xóa', false);
    $gone = $admin->table('tenants')->insertGetId([
        'ulid' => (string) Str::ulid(), 'name' => 'Đã xóa', 'plan_id' => $removed->id, 'deleted_at' => now(),
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $from = plPlan('Lịch sử từ', false);
    $to = plPlan('Lịch sử tới', false);
    $admin->table('tenant_history')->insert([
        ['tenant_id' => $gone, 'kind' => 'plan_changed', 'from_plan_id' => $from->id, 'to_plan_id' => null],
        ['tenant_id' => $gone, 'kind' => 'plan_changed', 'from_plan_id' => null, 'to_plan_id' => $to->id],
    ]);

    foreach ([$sold, $once, $held, $removed, $from, $to] as $plan) {
        expect(fn () => app(PlatformPlans::class)->discardCopy($staff, $plan->fresh(), ['name' => $plan->name, 'features' => PlanCatalog::grantsOf($plan)]))
            ->toThrow(PlanChangeRejectedException::class, 'plan_in_use');
    }
    expect(Plan::query()->count())->toBe(6)
        ->and(plAudits('tenancy.plan.discarded'))->toBe(0);

    // a copy someone was put on before "Hoàn tác": the screen says so in plain words and keeps it
    $page = Livewire::actingAs($staff)->test(Index::class)->call('duplicate', $sold->key);
    $copy = Plan::query()->latest('id')->firstOrFail();
    $admin->table('tenants')->where('id', 1)->update(['plan_id' => $copy->id]);
    $page->call('undo')
        ->assertSet('toast', __('admin.plans_toast_undo_failed'))
        ->assertSet('toastTone', 'error');
    expect(Plan::query()->whereKey($copy->id)->exists())->toBeTrue()
        ->and(plAudits('tenancy.plan.discarded'))->toBe(0);
});

it('never discards a plan a website is on (a removed one too), and the database refuses deleting it any other way', function (): void {
    $staff = plStaff('billing');
    $admin = DB::connection('pgsql_admin');
    $live = plPlan('Website đang dùng', false);
    $trashed = plPlan('Website đã xóa dùng', false);
    // only the websites carry these plans here (their customer is on none), to show the website check alone
    $admin->table('sites')->where('id', 1)->update(['plan_id' => $live->id]);
    $admin->table('sites')->where('id', 2)->update(['plan_id' => $trashed->id, 'deleted_at' => now()]);

    foreach ([$live, $trashed] as $plan) {
        expect(fn () => app(PlatformPlans::class)->discardCopy($staff, $plan->fresh(), ['name' => $plan->name, 'features' => PlanCatalog::grantsOf($plan)]))
            ->toThrow(PlanChangeRejectedException::class, 'plan_in_use');
    }
    expect(Plan::query()->whereKey([$live->id, $trashed->id])->count())->toBe(2)
        ->and(plAudits('tenancy.plan.discarded'))->toBe(0);

    // past the app, the key refuses the delete (RESTRICT, 23503) rather than strip the website of its plan
    $admin->table('billing_items')->whereIn('plan_id', [$live->id, $trashed->id])->delete();
    $code = null;
    try {
        $admin->transaction(fn () => $admin->table('plans')->where('id', $live->id)->delete());
    } catch (QueryException $e) {
        $code = $e->getCode();
    }
    expect($code)->toBe('23503')
        ->and($admin->table('sites')->where('id', 1)->value('plan_id'))->toBe($live->id);
});

it('keeps a copy someone renamed or gave other features to before Hoàn tác', function (): void {
    $plan = plPlan('Cơ bản', true, ['sites.max' => 3]);
    $other = plStaff('billing');

    // renamed in another tab while the toast is still open
    $page = Livewire::actingAs(plStaff('billing'))->test(Index::class)->call('duplicate', $plan->key);
    $copy = Plan::query()->latest('id')->firstOrFail();
    app(PlatformPlans::class)->update($other, $copy, 'Gói riêng', false);
    $page->call('undo')
        ->assertSet('toast', __('admin.plans_toast_undo_failed'))
        ->assertSet('toastTone', 'error');
    expect(Plan::query()->whereKey($copy->id)->value('name'))->toBe('Gói riêng');

    // feature table changed meanwhile
    $page = Livewire::actingAs(plStaff('billing'))->test(Index::class)->call('duplicate', $plan->key);
    $second = Plan::query()->latest('id')->firstOrFail();
    app(PlatformPlans::class)->setFeatures($other, $second, ['sites.max' => 5]);
    $page->call('undo')->assertSet('toast', __('admin.plans_toast_undo_failed'));
    expect(Plan::query()->whereKey($second->id)->exists())->toBeTrue();

    // an undo that does not say how the copy was left deletes nothing
    expect(fn () => app(PlatformPlans::class)->discardCopy($other, $second->fresh(), []))
        ->toThrow(PlanChangeRejectedException::class, 'plan_changed');
    $bare = plPlan('Trống hẳn', false);
    expect(fn () => app(PlatformPlans::class)->discardCopy($other, $bare, ['name' => 'Trống hẳn']))
        ->toThrow(PlanChangeRejectedException::class, 'plan_changed');
    expect(plAudits('tenancy.plan.discarded'))->toBe(0);
});

it('refuses the discard to staff without platform.billing.manage', function (): void {
    $free = plPlan('Trống', false);

    expect(fn () => app(PlatformPlans::class)->discardCopy(plStaff('support'), $free, ['name' => $free->name, 'features' => []]))
        ->toThrow(AuthorizationException::class);
    expect(Plan::query()->whereKey($free->id)->exists())->toBeTrue()
        ->and(plAudits('tenancy.plan.discarded'))->toBe(0);
});

it('switches the upgrade invitation with an audit line, warns while the plans do not differ, and Hoàn tác switches it back', function (): void {
    plPlan('Cơ bản', true, ['sites.max' => 1]);
    plPlan('Nâng cao', true, ['sites.max' => 1]);

    $page = Livewire::actingAs(plStaff('billing'))->test(Index::class)
        ->assertDontSee(__('admin.plans_inv_same'))
        ->call('toggleInvitation')
        ->assertSet('toast', __('admin.plans_toast_inv_on_same'))
        ->assertSee(__('admin.plans_inv_same'));

    expect(app(UpgradeInvitation::class)->isOn())->toBeTrue()
        ->and(AuditLog::query()->where('action', 'tenancy.plan.upgrade_invitation_changed')->value('meta'))->toBe(['on' => true]);

    $page->call('undo');
    expect(app(UpgradeInvitation::class)->isOn())->toBeFalse()
        ->and(plAudits('tenancy.plan.upgrade_invitation_changed'))->toBe(2);
});

it('answers an unknown plan key with 404', function (): void {
    Livewire::actingAs(plStaff('billing'))->test(Index::class)->call('toggleSold', 'no-such-plan')->assertNotFound();
});

it('reads the list in the same number of queries whatever the number of plans', function (): void {
    $host = (string) config('tenancy.platform_host');
    $top = plStaff('super_admin');
    $n = 0;
    $counting = false;
    DB::listen(function (QueryExecuted $q) use (&$n, &$counting): void {
        $n += (int) $counting;
    });
    $count = function () use ($host, $top, &$n, &$counting): int {
        app(PlatformAccess::class)->forgetMemo(); // each request starts with the role checks unanswered
        $n = 0;
        $counting = true;
        $this->actingAs($top)->get("http://{$host}/plans")->assertOk();
        $counting = false;

        return $n;
    };

    plPlan('Một');
    $count(); // the first request also warms the domain and role lookups
    $few = $count();
    foreach (range(2, 12) as $i) {
        plPlan('Gói '.$i, $i % 2 === 0, ['sites.max' => $i]);
    }

    expect($count())->toBe($few);
});

it('counts customers and websites once, not again on a search, a filter or a page turn', function (): void {
    $basic = plPlan('Cơ bản', true, ['sites.max' => 2]);
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['plan_id' => $basic->id]);
    $page = Livewire::actingAs(plStaff('super_admin'))->test(Index::class)
        ->assertSee(__('admin.plans_customers_n', ['n' => 1]));

    $counts = 0;
    DB::listen(function (QueryExecuted $q) use (&$counts): void {
        // the grouped counts of the list only (a write also counts one plan's customers on its own)
        $counts += (int) (str_contains($q->sql, 'group by') && (str_contains($q->sql, '"tenants"') || str_contains($q->sql, '"sites"')));
    });
    $page->set('search', 'co ban')->set('filter', 'sold')->set('per', 20)->call('clearFilters')
        ->assertSee(__('admin.plans_customers_n', ['n' => 1]));
    expect($counts)->toBe(0);

    // a write counts again on the next render
    $page->call('toggleSold', $basic->key)->assertSee(__('admin.plans_customers_n', ['n' => 1]));
    expect($counts)->toBeGreaterThan(0);
});

it('refuses, without an error page, a copy whose key another staffer took at that same moment', function (): void {
    $basic = plPlan('Cơ bản');
    $raced = false;
    Plan::creating(function (Plan $plan) use (&$raced): void {
        if (! $raced) {
            $raced = true;
            Plan::query()->insert(['key' => $plan->key, 'name' => 'Gói của người khác', 'is_active' => false, 'sort_order' => 999]);
        }
    });

    Livewire::actingAs(plStaff('super_admin'))->test(Index::class)
        ->call('duplicate', $basic->key)
        ->assertStatus(200)
        ->assertSee(__('admin.plans_toast_refused'));

    expect($raced)->toBeTrue()
        ->and(Plan::query()->where('name', 'Gói của người khác')->exists())->toBeFalse();
});

it('lays the plan rows out in the header order on a wide card, and keeps the invitation switch beside its title on a narrow one', function (): void {
    plPlan('Cơ bản');

    $page = Livewire::actingAs(plStaff('billing'))->test(Index::class);

    $doc = new DOMDocument;
    libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="utf-8"?>'.$page->html());
    libxml_clear_errors();
    $xpath = new DOMXPath($doc);
    $class = fn (?DOMNode $node): string => (string) $node?->attributes?->getNamedItem('class')?->nodeValue;
    $wide = '@min-[52rem]/pl:';
    $columns = 'grid-cols-[auto_minmax(10rem,1.3fr)_minmax(9rem,0.9fr)_minmax(8rem,0.9fr)_minmax(10rem,2fr)_auto]';

    // board «Gói & tính năng», the plan table: on a wide card the column grid sits on the table once, and the header
    // and every plan row take its columns (subgrid). A grid per row sized its own «Thao tác» column (Sửa + ⋯ is wider
    // than the heading), so «Đang bán», «Khách đang dùng» and «Tính năng chính» stood left of their cells.
    $head = $xpath->query('//div[@aria-hidden="true"][span[normalize-space()="'.__('admin.plans_col_sold').'"]]')->item(0);
    $table = $head?->parentNode;
    expect($class($table))->toContain($wide.'grid')->toContain($wide.$columns)
        ->and($class($head))->toContain($wide.'grid')->toContain($wide.'col-span-full')->toContain($wide.'grid-cols-subgrid')->not->toContain('grid-cols-[minmax');
    $rows = $xpath->query('//div[starts-with(@*[name()="wire:key"], "plan-")]');
    expect($rows->length)->toBe(1);
    foreach ($rows as $row) {
        // the rows sit in the sorting list inside the list wrapper; both pass the table's columns down and stretch every
        // child across them
        $sortList = $row->parentNode;
        expect($class($sortList))->toContain($wide.'grid')->toContain($wide.'grid-cols-subgrid')->toContain($wide.'*:col-span-full')
            ->and($class($sortList?->parentNode))->toContain($wide.'grid')->toContain($wide.'grid-cols-subgrid')->toContain($wide.'*:col-span-full')
            ->and($sortList?->parentNode?->parentNode)->toBe($table)
            ->and($class($row))->toContain($wide.'grid-cols-subgrid')->not->toContain($wide.'grid-cols-[')
            // one cell per header column, in the header's order: the drag handle and the name share a box on a narrow
            // card, which steps aside on a wide one (display: contents) so each takes its own column
            ->and($class($xpath->query('./div[1]', $row)->item(0)))->toContain($wide.'contents')
            ->and($xpath->query('./div[1]/* | ./div[position() > 1]', $row)->length)->toBe($xpath->query('./span', $head)->length)
            // the name keeps the second column where touch hides the handle, or it would slide under the handle's column
            ->and($class($xpath->query('./div[1]/div', $row)->item(0)))->toContain($wide.'col-start-2');
        // on a narrow card the sale switch sits top right of the name (row 1, column 2); on a wide one it must leave
        // row 1 too, or it is placed first and the name lands under «Đang bán»
        expect($class($xpath->query('./div', $row)->item(1)))->toContain('col-start-2 row-start-1')
            ->toContain($wide.'col-start-auto')->toContain($wide.'row-start-auto');
    }

    $page
        // the invitation card: the title and the switch share the first line while the card is under the board's
        // 480px page width (inner 445px or less), the explanation takes the next line; wider, the text and the switch stand side by side
        ->assertSee('<section class="min-w-0 rounded-md border border-border bg-surface shadow-card @container/inv', false)
        ->assertSeeInOrder([
            '@max-[27.875rem]/inv:flex-wrap',
            '@max-[27.875rem]/inv:contents',
            '@max-[27.875rem]/inv:flex-[1_1_9em]',
            __('admin.plans_inv_title'),
            '@max-[27.875rem]/inv:order-2 @max-[27.875rem]/inv:basis-full',
            __('admin.plans_inv_sub'),
            '@max-[27.875rem]/inv:order-1',
            'role="switch"',
        ], false);
});

it('says in plain words why a plan its sales catalog does not allow yet cannot go on sale', function (): void {
    $plan = plPlan('Sắp mở', false);
    DB::connection('pgsql_admin')->table('billing_items')->where('plan_id', $plan->id)->update(['is_coming_soon' => true]);

    Livewire::actingAs(plStaff('billing'))->test(Index::class)
        ->call('toggleSold', $plan->key)
        ->assertSet('toast', __('admin.plans_err_plan_not_ready'))
        ->assertSet('toastTone', 'error');

    expect($plan->fresh()->is_active)->toBeFalse();
});

it('names every feature in the reader\'s language', function (string $locale): void {
    app()->setLocale($locale);
    foreach (array_keys(FeatureRegistry::listed()) as $key) {
        // the registry's own name is Vietnamese: a feature without words would show it in any language
        expect(PlanFeatureText::name($key))->not->toBe(FeatureRegistry::all()[$key]['name'], $key);
    }
})->with(['en', 'ja', 'zh']);

it('says that a limit is not limited instead of the number that stands for it', function (): void {
    app()->setLocale('vi');
    $max = FeatureRegistry::LIMIT_MAX;
    expect(PlanFeatureText::value('site.pages_max', $max))->toBe('Không giới hạn')
        ->and(PlanFeatureText::value('trial.ads_after_days', $max))->toBe('Không bao giờ')
        ->and(PlanFeatureText::value('locales.max', $max + 2))->toBe('Không giới hạn')                     // a sum of the plan's and what was given
        ->and(PlanFeatureText::value('site.pages_max', $max - 1))->toBe('999.999.998')
        ->and(PlanFeatureText::sees('sites.max', $max))->toBe(PlanFeatureText::name('sites.max').': Không giới hạn')
        ->and(PlanFeatureText::short('sites.max', $max))->toBe(PlanFeatureText::name('sites.max').': Không giới hạn')
        ->and(PlanChangePreview::format('media.storage_mb', $max))->toBe('Không giới hạn')
        ->and(PlanChangePreview::format('sites.max', 3))->toBe('3');
});
