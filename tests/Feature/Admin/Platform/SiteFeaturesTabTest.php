<?php

use App\Modules\Admin\Livewire\Platform\Sites\Detail;
use App\Modules\Admin\Livewire\Platform\Sites\Features;
use App\Modules\Admin\Support\Plans\PlanFeatureText;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Actions\KeepSiteFeatures;
use App\Modules\Tenancy\Actions\OverrideSiteFeature;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Models\SiteFeature;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Js;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * A website's «Tính năng» tab in the console (design 04): every feature with where its value comes
 * from, what the website uses of it and the value that holds; «Sửa» gives the website its own value
 * with a reason (kept in the audit entry), «Bỏ ghi đè — theo gói» hands it back to the plan. Only who
 * may grant features (`platform.entitlements.manage`, or a super admin) changes anything; a feature
 * of the whole customer is changed by the plan on the customer's page.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy(); // customer T1 (id 1) with websites A (id 1, a.test) and B (id 2, b.test)
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate audit_logs restart identity cascade');
    deleteAllPlans();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    Cache::flush();
    app()->setLocale('vi');
    $this->app->instance('request', Request::create(sftHost().'/sites'));
    $admin->table('tenants')->where('id', 1)->update(['ulid' => (string) Str::ulid()]);
    $this->ulid = (string) Str::ulid();
    $admin->table('sites')->where('id', 1)->update(['ulid' => $this->ulid]);
    // the customer's plan: two languages, no own groups
    $plan = (int) $admin->table('plans')->insertGetId(['key' => 'pro', 'name' => 'Chuyên nghiệp', 'is_active' => true, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]);
    $admin->table('plan_features')->insert([
        ['plan_id' => $plan, 'feature_key' => 'locales.max', 'value' => json_encode(2)],
        ['plan_id' => $plan, 'feature_key' => 'rbac.custom_roles', 'value' => json_encode(false)],
    ]);
    $admin->table('tenants')->where('id', 1)->update(['plan_id' => $plan]);
});

function sftHost(): string
{
    return 'http://'.config('tenancy.platform_host');
}

function sftStaff(string $role): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh();
}

/** A platform member holding exactly $permissions (no role). */
function sftGranted(string ...$permissions): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->givePermissionTo($permissions));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh();
}

/** What website 1 resolves $key to, and its own value for it (null = none). */
function sftState(string $key): array
{
    return app(Tenancy::class)->enter(1, fn (): array => [
        app(Entitlement::class)->featureValue($key),
        SiteFeature::query()->firstWhere('feature_key', $key)?->value,
    ]);
}

function sftOwnCount(): int
{
    return app(Tenancy::class)->enter(1, fn (): int => SiteFeature::query()->count());
}

it('shows every feature with its source, its use and the value that holds, for a member who may grant features', function (): void {
    $this->actingAs(sftStaff('super_admin'))->get(sftHost().'/sites/'.$this->ulid.'?tab=tinh-nang')->assertOk()
        ->assertSee(__('admin.psites.tab_tinh_nang'))
        ->assertSee(__('admin.psites.feat_list_label'))
        ->assertSee(PlanFeatureText::name('locales.max'))
        ->assertSee(PlanFeatureText::name('sites.max'))
        ->assertSee(__('admin.psites.feat_src_plan'))
        ->assertSee(__('admin.psites.feat_src_customer'))
        ->assertSee(__('admin.psites.feat_used', ['used' => __('admin.customers_usage_locales', ['n' => 1])]), false)
        ->assertSee(__('admin.psites.feat_edit'))
        ->assertDontSee(__('admin.psites.feat_lock', ['role' => __('admin.customers_role_super_admin')]));
});

it('puts the tab between «Tên miền» and «Quy trình duyệt», and an unknown tab falls back to the overview', function (): void {
    expect(Detail::TABS)->toBe(['tong-quan', 'ten-mien', 'tinh-nang', 'quy-trinh']);

    Livewire::actingAs(sftStaff('super_admin'))->test(Detail::class, ['ulid' => $this->ulid])
        ->set('tab', 'tinh-nang')->assertSet('tab', 'tinh-nang')->assertSee(__('admin.psites.feat_list_label'))
        ->set('tab', 'tinh-nang-x')->assertSet('tab', 'tong-quan')->assertDontSee(__('admin.psites.feat_list_label'));
});

it('shows a member who only sees websites the lock line, and refuses every change made directly', function (): void {
    $support = sftStaff('support');
    app(Tenancy::class)->enter(1, fn () => SiteFeature::query()->create(['feature_key' => 'locales.max', 'value' => 4]));

    $this->actingAs($support)->get(sftHost().'/sites/'.$this->ulid.'?tab=tinh-nang')->assertOk()
        ->assertSee(__('admin.psites.feat_lock', ['role' => __('admin.customers_role_support')]))
        ->assertSee('id="sf-lock"', false)
        ->assertSee('aria-disabled="true"', false);

    // a refused call leaves the component unusable: each one starts from a fresh render
    $tab = fn () => Livewire::actingAs($support)->test(Features::class, ['ulid' => $this->ulid]);
    $tab()->call('edit', 'locales.max')->assertForbidden();
    $tab()->call('clear', 'locales.max')->assertForbidden();
    $tab()->call('pick', 'on')->assertForbidden();
    $tab()->set('value', '9')->set('reason', 'x')->call('save')->assertForbidden();
    $tab()->call('undoClear')->assertOk(); // nothing to put back: nothing happens

    expect(sftState('locales.max'))->toBe([4, 4])
        ->and(AuditLog::query()->count())->toBe(0);
});

it('gives a website its own value for a switch, with the reason in the audit entry', function (): void {
    $staff = sftStaff('super_admin');

    Livewire::actingAs($staff)->test(Features::class, ['ulid' => $this->ulid])
        ->call('edit', 'rbac.custom_roles')
        ->assertSet('open', true)->assertSet('value', 'off')
        ->assertSee(__('admin.psites.feat_dlg_title', ['name' => PlanFeatureText::name('rbac.custom_roles')]), false)
        ->call('pick', 'on')
        ->set('reason', 'Khách thử nhóm quyền riêng')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('open', false)->assertSet('reason', '')->assertSet('value', '')
        ->assertSet('toast', __('admin.psites.feat_saved', ['name' => PlanFeatureText::name('rbac.custom_roles'), 'value' => __('admin.customers_value_yes')]))
        ->assertSee(__('admin.psites.feat_src_own'));

    expect(sftState('rbac.custom_roles'))->toBe([true, true]);

    $entry = AuditLog::query()->where('site_id', 1)->sole();
    expect($entry->action)->toBe('tenancy.site.feature_overridden')
        ->and($entry->actor_id)->toBe($staff->id)
        ->and($entry->meta)->toMatchArray(['feature' => 'rbac.custom_roles', 'value' => true, 'was' => false, 'reason' => 'Khách thử nhóm quyền riêng']);
});

it('gives a website its own limit, warning that a lower one keeps what is there', function (): void {
    Livewire::actingAs(sftStaff('super_admin'))->test(Features::class, ['ulid' => $this->ulid])
        ->call('edit', 'locales.max')->assertSet('value', '2')
        ->set('value', '1')
        ->assertSee(__('admin.psites.feat_dlg_save_low'))
        ->assertSee(__('admin.psites.feat_low_limit'))
        ->set('value', '5')
        ->assertDontSee(__('admin.psites.feat_dlg_save_low'))
        ->set('reason', 'Khách cần thêm tiếng Hàn cho hội chợ tháng 11')
        ->call('save')
        ->assertSet('open', false);

    expect(sftState('locales.max'))->toBe([5, 5])
        ->and(AuditLog::query()->where('site_id', 1)->sole()->meta)->toMatchArray(['feature' => 'locales.max', 'value' => 5, 'was' => 2]);
});

it('never warns that taking a trial restriction off a website keeps what is there, since nothing is lowered', function (string $key): void {
    $plan = (int) DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->value('plan_id');
    DB::connection('pgsql_admin')->table('plan_features')->insert(['plan_id' => $plan, 'feature_key' => $key, 'value' => json_encode(true)]);
    Cache::flush();

    Livewire::actingAs(sftStaff('super_admin'))->test(Features::class, ['ulid' => $this->ulid])
        ->call('edit', $key)->assertSet('value', 'on')
        ->set('value', 'off')
        ->assertDontSee(__('admin.psites.feat_dlg_save_low'))
        ->assertSee(__('admin.psites.feat_dlg_save'));
})->with(['trial.footer_notice', 'trial.readonly']);

it('says in plain words what is wrong, keeps what was typed and writes nothing', function (string $value, bool $reasonGiven): void {
    $tab = Livewire::actingAs(sftStaff('super_admin'))->test(Features::class, ['ulid' => $this->ulid])
        ->call('edit', 'locales.max')
        ->set('value', $value)
        ->set('reason', $reasonGiven ? 'Lý do' : '   ')
        ->call('save')
        ->assertSet('open', true)->assertSet('tried', true)->assertSet('value', $value);

    // a whole number under the least a plan gives (one language) is said as the plan editor says it
    $belowMin = $value === '0';
    $valueBad = Features::parse('limit', $value, 1) === null;
    $valueBad && ! $belowMin
        ? $tab->assertSee(__('admin.psites.feat_dlg_limit_error'))
        : $tab->assertDontSee(__('admin.psites.feat_dlg_limit_error'));
    $belowMin
        ? $tab->assertSee(__('admin.plans_err_min', ['min' => 1, 'unit' => PlanFeatureText::unit('locales.max')]))
        : $tab->assertDontSee(__('admin.plans_err_min', ['min' => 1, 'unit' => PlanFeatureText::unit('locales.max')]));
    $reasonGiven
        ? $tab->assertDontSee(__('admin.psites.feat_dlg_reason_error'))
        : $tab->assertSee(__('admin.psites.feat_dlg_reason_error'));

    expect(sftOwnCount())->toBe(0)->and(AuditLog::query()->count())->toBe(0);
})->with([
    'not a number' => ['năm', true],
    'below zero' => ['-1', true],
    'a fraction' => ['2.5', true],
    'empty' => ['', true],
    'wider than a plan takes (10 digits)' => ['1000000000', true],
    'under the least a plan gives (no language)' => ['0', true],
    'no reason' => ['3', false],
]);

it('hands a feature back to the plan, and «Hoàn tác» puts the website’s own value back', function (): void {
    app(Tenancy::class)->enter(1, fn () => SiteFeature::query()->create(['feature_key' => 'locales.max', 'value' => 4]));
    $name = PlanFeatureText::name('locales.max');

    $tab = Livewire::actingAs(sftStaff('super_admin'))->test(Features::class, ['ulid' => $this->ulid])
        ->assertSee(__('admin.psites.feat_plan_line', ['plan' => '2']))
        ->call('clear', 'locales.max')
        ->assertSet('toast', __('admin.psites.feat_cleared', ['name' => $name, 'plan' => '2']))
        ->assertSet('undo.key', 'locales.max')->assertSet('undo.value', 4)->assertSet('undo.was.reason', null);

    expect(sftState('locales.max'))->toBe([2, null])
        ->and(AuditLog::query()->where('site_id', 1)->pluck('action')->all())->toBe(['tenancy.site.feature_override_cleared']);

    $tab->call('undoClear')->assertSet('undo', null)->assertSet('toast', '');
    expect(sftState('locales.max'))->toBe([4, 4]);

    $back = AuditLog::query()->where('site_id', 1)->where('action', 'tenancy.site.feature_overridden')->sole();
    expect($back->actor_id)->not->toBeNull()
        ->and($back->meta)->toMatchArray(['feature' => 'locales.max', 'value' => 4, 'was' => 2])
        ->and($back->meta)->not->toHaveKey('reason');
});

it('keeps a value set after «Bỏ ghi đè» when «Hoàn tác» comes late', function (): void {
    app(Tenancy::class)->enter(1, fn () => SiteFeature::query()->create(['feature_key' => 'rbac.custom_roles', 'value' => true]));

    $tab = Livewire::actingAs(sftStaff('super_admin'))->test(Features::class, ['ulid' => $this->ulid])
        ->call('clear', 'rbac.custom_roles')
        ->assertSet('undo.key', 'rbac.custom_roles')->assertSet('undo.value', true);

    // another member gives the website a new value meanwhile: «Tắt», the same as its plan
    app(Tenancy::class)->enter(1, fn () => SiteFeature::query()->create(['feature_key' => 'rbac.custom_roles', 'value' => false]));

    $before = $tab->get('toastSeq');
    // said as an error, without «Hoàn tác», until it is closed; the row shows the value that holds
    $tab->call('undoClear')->assertSet('undo', null)
        ->assertSet('toast', __('admin.psites.feat_undo_changed'))->assertSet('toastTone', 'error')
        ->assertSeeHtml('data-tone="error"')->assertDontSeeHtml('data-toast-undo')->assertDontSeeHtml('this.arm(')
        ->assertSee(__('admin.psites.feat_src_own'));
    // the focus goes to the row's «Sửa», and the message before it, hiding late, leaves this one
    expect(json_encode($tab->effects['xjs'] ?? [], JSON_UNESCAPED_SLASHES))->toContain('data-sf-edit=')->toContain('rbac.custom_roles');
    $tab->call('dismissToast', $before)->assertSet('toast', __('admin.psites.feat_undo_changed'))
        ->call('dismissToast', $tab->get('toastSeq'))->assertSet('toast', '');
    expect(sftState('rbac.custom_roles'))->toBe([false, false])
        ->and(AuditLog::query()->where('site_id', 1)->pluck('action')->all())->toBe(['tenancy.site.feature_override_cleared']);
});

it('says so when «Hoàn tác» cannot put the value back because the account that set it is gone', function (): void {
    $setter = sftStaff('super_admin');
    app(Tenancy::class)->enter(1, fn () => app(OverrideSiteFeature::class)->handle('locales.max', 4, $setter->id, 'Khách cần thêm ngôn ngữ'));
    $tab = Livewire::actingAs(sftStaff('super_admin'))->test(Features::class, ['ulid' => $this->ulid])->call('clear', 'locales.max');
    DB::connection('pgsql_admin')->table('users')->where('id', $setter->id)->update(['ulid' => (string) Str::ulid()]);

    $tab->call('undoClear')->assertSet('undo', null)
        ->assertSet('toast', __('admin.psites.feat_undo_setter'))->assertSet('toastTone', 'error');
    expect(sftState('locales.max'))->toBe([2, null]);

    // the next message is an ordinary one again
    $tab->call('edit', 'locales.max')->set('value', '3')->set('reason', 'Đặt lại')->call('save')->assertSet('toastTone', 'success');
});

it('says so when «Hoàn tác» cannot put the value back because the feature no longer takes such a value', function (): void {
    // a limit of today that was a switch when «Bỏ ghi đè» read it
    Livewire::actingAs(sftStaff('super_admin'))->test(Features::class, [
        'ulid' => $this->ulid,
        'undo' => ['key' => 'locales.max', 'value' => true, 'was' => ['reason' => null, 'by' => null, 'at' => '2026-12-01T03:00:00+00:00']],
    ])->call('undoClear')->assertSet('undo', null)
        ->assertSet('toast', __('admin.psites.feat_undo_kind'))->assertSet('toastTone', 'error');

    expect(sftState('locales.max'))->toBe([2, null])->and(AuditLog::query()->count())->toBe(0);
});

it('writes only to the website it was opened for', function (): void {
    Livewire::actingAs(sftStaff('super_admin'))->test(Features::class, ['ulid' => $this->ulid])
        ->call('edit', 'locales.max')->set('value', '4')->set('reason', 'Khách cần thêm ngôn ngữ')->call('save')
        ->assertSet('open', false);

    expect(sftState('locales.max'))->toBe([4, 4])
        ->and(app(Tenancy::class)->enter(2, fn (): int => SiteFeature::query()->count()))->toBe(0)
        ->and(AuditLog::query()->where('site_id', 2)->count())->toBe(0);
});

it('leaves a feature of the whole customer to the plan on the customer’s page', function (): void {
    $html = Livewire::actingAs(sftStaff('super_admin'))->test(Features::class, ['ulid' => $this->ulid])
        ->assertSee(__('admin.psites.change_plan_at_customer'))
        ->assertDontSee('data-sf-edit="sites.max"', false)
        ->call('edit', 'sites.max')->assertSet('open', false)
        ->call('clear', 'sites.max')->assertSet('toast', '')
        ->html();

    expect($html)->toContain(route('platform.tenants.show', DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->value('ulid')))
        ->and(sftOwnCount())->toBe(0)
        ->and(AuditLog::query()->count())->toBe(0);
});

it('lets a member who may grant features change them, but leaves a switch no plan carries to a super admin', function (): void {
    $granter = sftGranted('platform.sites.view', 'platform.entitlements.manage');

    // no lock line; only the features no plan carries (a switch, the languages bought and given, and their first translation's words) have their buttons locked
    $html = Livewire::actingAs($granter)->test(Features::class, ['ulid' => $this->ulid])->assertDontSeeHtml('id="sf-lock"')->html();
    preg_match('/<[^>]*data-sf-edit="redirects\.external"[^>]*>/', $html, $locked);
    preg_match('/<[^>]*data-sf-edit="locales\.extra"[^>]*>/', $html, $lockedExtra);
    preg_match('/<[^>]*data-sf-edit="locales\.gift"[^>]*>/', $html, $lockedGift);
    preg_match('/<[^>]*data-sf-edit="ai\.translation_first_words"[^>]*>/', $html, $lockedWords);
    expect(substr_count($html, 'aria-disabled="true"'))->toBe(4)
        ->and($locked[0] ?? '')->toContain('aria-disabled="true"')
        ->and($lockedExtra[0] ?? '')->toContain('aria-disabled="true"')
        ->and($lockedGift[0] ?? '')->toContain('aria-disabled="true"')
        ->and($lockedWords[0] ?? '')->toContain('aria-disabled="true"');
    Livewire::actingAs($granter)->test(Features::class, ['ulid' => $this->ulid])->call('edit', 'locales.extra')->assertForbidden();
    Livewire::actingAs($granter)->test(Features::class, ['ulid' => $this->ulid])->call('edit', 'redirects.external')->assertForbidden();
    app(Tenancy::class)->enter(1, fn () => SiteFeature::query()->create(['feature_key' => 'redirects.external', 'value' => true]));
    Livewire::actingAs($granter)->test(Features::class, ['ulid' => $this->ulid])->call('clear', 'redirects.external')->assertForbidden();
    app(Tenancy::class)->enter(1, fn () => SiteFeature::query()->where('feature_key', 'redirects.external')->delete());

    Livewire::actingAs($granter)->test(Features::class, ['ulid' => $this->ulid])
        ->call('edit', 'locales.max')->set('value', '3')->set('reason', 'Khách cần thêm một ngôn ngữ')->call('save')
        ->assertSet('open', false);

    expect(sftState('locales.max'))->toBe([3, 3])
        ->and(sftState('redirects.external'))->toBe([false, null]);
});

it('counts the languages given to the website before it says the language limit is passed', function (): void {
    $staff = sftStaff('super_admin');
    // three languages on a plan that gives two
    DB::connection('pgsql_admin')->table('site_locales')->insert([
        ['site_id' => 1, 'locale' => 'en', 'is_default' => false, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()],
        ['site_id' => 1, 'locale' => 'ja', 'is_default' => false, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()],
    ]);
    $over = fn (): int => substr_count(Livewire::actingAs($staff)->test(Features::class, ['ulid' => $this->ulid])->html(), __('admin.psites.feat_over'));
    $before = $over();   // the language limit, and whatever else the seeded website passes
    expect($before)->toBeGreaterThan(0);

    // one language given: 2 + 1 covers the three
    Livewire::actingAs($staff)->test(Features::class, ['ulid' => $this->ulid])
        ->call('edit', 'locales.gift')->set('value', '1')->set('reason', 'Tặng tiếng Nhật')->call('save')
        ->assertSet('open', false)
        ->assertSee(PlanFeatureText::name('locales.gift'));
    expect(sftState('locales.gift'))->toBe([1, 1])
        ->and($over())->toBe($before - 1);
});

it('refuses a hand value for the languages bought: only what the customer pays for sets them', function (): void {
    $staff = sftStaff('super_admin');

    Livewire::actingAs($staff)->test(Features::class, ['ulid' => $this->ulid])
        ->call('edit', 'locales.extra')->set('value', '1')->set('reason', 'Khách mua thêm tiếng Nhật')->call('save')
        ->assertSet('open', true)
        ->assertSet('failure', 'bought_only')
        ->assertSee(__('admin.psites.feat_err_bought_only'));

    // nor taken away by hand: a value the paid plan wrote stays
    app(Tenancy::class)->enter(1, fn () => SiteFeature::query()->create(['feature_key' => 'locales.extra', 'value' => 1, 'reason' => 'Gói website khách đã mua']));

    // so both buttons of that row are locked, and say why when pressed; the row of what is given stays open
    $tab = fn (User $as): string => html_entity_decode(Livewire::actingAs($as)->test(Features::class, ['ulid' => $this->ulid])->html(), ENT_QUOTES);
    $rowOf = function (string $html): string {
        $start = (int) strpos($html, 'wire:key="sf-locales.extra"');

        return substr($html, $start, (int) strpos($html, 'wire:key="sf-', $start + 10) - $start);
    };
    $html = $tab($staff);
    $row = $rowOf($html);
    // whoever may not set the other rows either is told the same of this one: no role may
    expect($rowOf($tab(sftStaff('support'))))->toContain((string) Js::from(__('admin.psites.feat_err_bought_only')));
    expect(substr_count($row, 'aria-disabled="true"'))->toBe(2)
        ->and($row)->not->toContain('wire:click=')
        ->and(substr_count($row, (string) Js::from(__('admin.psites.feat_err_bought_only'))))->toBe(2)
        ->and($html)->toContain('wire:click="edit(\'locales.gift\')"');

    Livewire::actingAs($staff)->test(Features::class, ['ulid' => $this->ulid])->call('clear', 'locales.extra');

    expect(sftState('locales.extra'))->toBe([1, 1])
        ->and(AuditLog::query()->count())->toBe(0);
});

it('counts the languages bought when the dialog says whether a lower language limit keeps what is there', function (): void {
    $staff = sftStaff('super_admin');
    DB::connection('pgsql_admin')->table('site_locales')->insert([
        ['site_id' => 1, 'locale' => 'en', 'is_default' => false, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()],
        ['site_id' => 1, 'locale' => 'ja', 'is_default' => false, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()],
    ]);
    app(Tenancy::class)->enter(1, function (): void {
        SiteFeature::query()->create(['feature_key' => 'locales.max', 'value' => 4]);
        SiteFeature::query()->create(['feature_key' => 'locales.extra', 'value' => 1]);
    });
    $used = __('admin.customers_usage_locales', ['n' => 3]);

    // 2 + 1 bought still holds the three languages: nothing goes past the limit
    Livewire::actingAs($staff)->test(Features::class, ['ulid' => $this->ulid])->call('edit', 'locales.max')->set('value', '2')
        ->assertSee(__('admin.psites.feat_low_used', ['used' => $used]), false)
        ->assertDontSee(__('admin.psites.feat_low_used_keep_limit', ['used' => $used, 'n' => '2']), false)
        ->assertDontSee(__('admin.psites.feat_low_used_keep_limit', ['used' => $used, 'n' => '3']), false);

    // 1 + 1 bought is below the three: the limit named is the sum
    Livewire::actingAs($staff)->test(Features::class, ['ulid' => $this->ulid])->call('edit', 'locales.max')->set('value', '1')
        ->assertSee(__('admin.psites.feat_low_used_keep_limit', ['used' => $used, 'n' => '2']), false);

    // one language given as well: 1 + 1 bought + 1 given holds the three again
    app(Tenancy::class)->enter(1, fn () => SiteFeature::query()->create(['feature_key' => 'locales.gift', 'value' => 1]));
    Livewire::actingAs($staff)->test(Features::class, ['ulid' => $this->ulid])->call('edit', 'locales.max')->set('value', '1')
        ->assertSee(__('admin.psites.feat_low_used', ['used' => $used]), false)
        ->assertDontSee(__('admin.psites.feat_low_used_keep_limit', ['used' => $used, 'n' => '2']), false)
        ->assertDontSee(__('admin.psites.feat_low_used_keep_limit', ['used' => $used, 'n' => '3']), false);
});

it('reads a website\'s features from the plan it carries, and the whole customer\'s from the customer\'s plan', function (): void {
    $admin = DB::connection('pgsql_admin');
    $customer = (int) $admin->table('tenants')->where('id', 1)->value('plan_id');
    $admin->table('plan_features')->insert(['plan_id' => $customer, 'feature_key' => 'sites.max', 'value' => json_encode(4)]);
    // website A carries a plan its customer is not on
    $own = (int) $admin->table('plans')->insertGetId(['key' => 'rieng', 'name' => 'Gói riêng', 'is_active' => true, 'sort_order' => 1, 'created_at' => now(), 'updated_at' => now()]);
    $admin->table('plan_features')->insert([
        ['plan_id' => $own, 'feature_key' => 'locales.max', 'value' => json_encode(5)],
        ['plan_id' => $own, 'feature_key' => 'sites.max', 'value' => json_encode(9)],
    ]);
    $admin->table('sites')->where('id', 1)->update(['plan_id' => $own]);
    $staff = sftStaff('super_admin');

    $rows = collect(Livewire::actingAs($staff)->test(Features::class, ['ulid' => $this->ulid])->viewData('rows'))->keyBy('key');

    expect($rows['locales.max']['plan'])->toBe(5)
        ->and($rows['locales.max']['value'])->toBe(5)
        ->and($rows['sites.max']['plan'])->toBe(4)
        ->and(sftState('locales.max'))->toBe([5, null]);
    $this->actingAs($staff)->get(sftHost().'/sites/'.$this->ulid)->assertOk()->assertSee('Gói riêng');
});

it('answers an unknown website with not found', function (): void {
    Livewire::actingAs(sftStaff('super_admin'))->test(Features::class, ['ulid' => (string) Str::ulid()])->assertNotFound();
});

it('reads the tab in the same number of queries however much the website and its customer hold', function (): void {
    $staff = sftStaff('support');
    $admin = DB::connection('pgsql_admin');
    $queries = function () use ($staff): int {
        $this->actingAs($staff)->get(sftHost().'/sites/'.$this->ulid.'?tab=tinh-nang')->assertOk(); // warm up: grants, settings

        return countQueries(fn () => $this->actingAs($staff)->get(sftHost().'/sites/'.$this->ulid.'?tab=tinh-nang')->assertOk());
    };

    $few = $queries();
    app(Tenancy::class)->enter(1, function (): void {
        foreach (['locales.max' => 4, 'users.max' => 20, 'workflow.editorial' => true, 'rbac.custom_roles' => true] as $key => $value) {
            SiteFeature::query()->create(['feature_key' => $key, 'value' => $value]);
        }
    });
    for ($i = 0; $i < 6; $i++) {
        $id = (int) $admin->table('sites')->insertGetId(['ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'name' => 'Web '.$i, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $admin->table('domains')->insert(['site_id' => $id, 'hostname' => "w{$i}.vn", 'kind' => 'custom', 'is_primary' => false, 'created_at' => now(), 'updated_at' => now()]);
        $admin->table('domains')->insert(['site_id' => 1, 'hostname' => "rieng{$i}.vn", 'kind' => 'custom', 'is_primary' => false, 'created_at' => now(), 'updated_at' => now()]);
    }

    expect($queries())->toBe($few)
        ->and($few)->toBeLessThanOrEqual(18); // 16 measured; +1 each: the account menu's security reminder (one passkey lookup on this address) and the bell's unread count (support reads the notices of requests for more AI words or images)
});

it('shows beside a website\'s own value why it was given, who gave it and the day, as board 04 does', function (): void {
    $staff = sftStaff('super_admin');
    $staff->forceFill(['name' => 'Trần Thu Hà'])->save();
    $admin = DB::connection('pgsql_admin');
    Livewire::actingAs($staff)->test(Features::class, ['ulid' => $this->ulid])
        ->call('edit', 'locales.max')->set('value', '5')->set('reason', 'Khách cần thêm tiếng Hàn cho hội chợ')->call('save')
        ->assertSet('open', false);
    // a value the platform wrote itself, and one written before reasons were kept
    app(Tenancy::class)->enter(1, function (): void {
        app(OverrideSiteFeature::class)->handle('rbac.custom_roles', true, null, 'Giữ quyền đang dùng');
        SiteFeature::query()->create(['feature_key' => 'users.max', 'value' => 20]);
    });
    $admin->table('site_features')->where('site_id', 1)->update(['updated_at' => '2026-10-02 03:00:00+00']);

    // the plan line and the note are one line of text (Livewire marks the note's block in the HTML)
    $page = $this->actingAs($staff)->get(sftHost().'/sites/'.$this->ulid.'?tab=tinh-nang')->assertOk()
        ->assertSeeText(__('admin.psites.feat_plan_line', ['plan' => '2']).' · '.__('admin.psites.feat_own_reason', ['reason' => 'Khách cần thêm tiếng Hàn cho hội chợ', 'by' => 'Trần Thu Hà', 'at' => '02/10/2026']))
        ->assertSeeText('Lý do: Giữ quyền đang dùng (Hệ thống, 02/10/2026)');
    // the row with no reason shows its plan line alone: two reasons on the page, not three
    expect(substr_count((string) $page->getContent(), 'Lý do: '))->toBe(2);
});

it('keeps at most 500 characters of the reason typed, as the dialog shows it', function (): void {
    Livewire::actingAs(sftStaff('super_admin'))->test(Features::class, ['ulid' => $this->ulid])
        ->call('edit', 'locales.max')->set('value', '4')->set('reason', str_repeat('ê', 600))->call('save')
        ->assertSet('open', false);

    $reason = app(Tenancy::class)->enter(1, fn (): ?string => SiteFeature::query()->firstWhere('feature_key', 'locales.max')?->reason);
    expect(mb_strlen((string) $reason))->toBe(Features::REASON_MAX)
        ->and(AuditLog::query()->sole()->meta['reason'])->toBe($reason);
});

it('puts a value back with its reason, who and when through «Hoàn tác»', function (): void {
    $setter = sftStaff('super_admin');
    app(Tenancy::class)->enter(1, fn () => app(OverrideSiteFeature::class)->handle('locales.max', 4, $setter->id, 'Khách cần thêm ngôn ngữ'));
    DB::connection('pgsql_admin')->table('site_features')->where('site_id', 1)->update(['updated_at' => '2026-10-02 03:00:00+00']);

    $component = Livewire::actingAs(sftStaff('super_admin'))->test(Features::class, ['ulid' => $this->ulid])
        ->call('clear', 'locales.max')
        ->assertSet('undo.was.reason', 'Khách cần thêm ngôn ngữ')->assertSet('undo.was.by', $setter->ulid);
    // who set it travels to the browser as their ulid only: the page and its state carry no account id
    expect(array_keys($component->get('undo')['was']))->toBe(['reason', 'by', 'at'])
        ->and(json_encode($component->snapshot))->toContain($setter->ulid)->not->toContain('set_by')
        ->and($component->html())->not->toContain('set_by');
    $component->call('undoClear')->assertSet('undo', null);

    $row = DB::connection('pgsql_admin')->table('site_features')->where('site_id', 1)->sole();
    expect([$row->reason, (int) $row->set_by, CarbonImmutable::parse($row->updated_at)->utc()->format('Y-m-d H:i')])
        ->toBe(['Khách cần thêm ngôn ngữ', $setter->id, '2026-10-02 03:00']);
});

it('shows a reason the platform itself wrote in the reader\'s language, keeping the stored words', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $override = app(OverrideSiteFeature::class);
        $override->handle('rbac.custom_roles', true, null, KeepSiteFeatures::REASON);
        $override->handle('users.max', 20, null, KeepSiteFeatures::IN_USE_REASON);
        $override->handle('locales.max', 4, null, OverrideSiteFeature::CONSOLE_REASON);
    });
    $staff = sftStaff('super_admin');

    Livewire::actingAs($staff)->test(Features::class, ['ulid' => $this->ulid])
        ->assertSeeText('Lý do: Giữ quyền đang dùng khi thêm khóa tính năng mới (Hệ thống,')
        ->assertSeeText('Lý do: Giữ tính năng website đang dùng khi thêm khóa tính năng mới (Hệ thống,')
        ->assertSeeText('Lý do: Đặt bằng lệnh vận hành trên máy chủ (Hệ thống,');

    app()->setLocale('en');
    Livewire::actingAs($staff)->test(Features::class, ['ulid' => $this->ulid])
        ->assertSeeText('Reason: Keep the access in use when adding a new feature key (System,')
        ->assertSeeText('Reason: Keep the feature the website is using when adding a new feature key (System,')
        ->assertSeeText('Reason: Set with an operations command on the server (System,')
        ->assertDontSeeText(KeepSiteFeatures::REASON);

    expect(DB::connection('pgsql_admin')->table('site_features')->where('site_id', 1)->orderBy('feature_key')->pluck('reason')->all())
        ->toBe([OverrideSiteFeature::CONSOLE_REASON, KeepSiteFeatures::REASON, KeepSiteFeatures::IN_USE_REASON]);
});
