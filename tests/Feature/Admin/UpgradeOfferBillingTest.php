<?php

use App\Modules\Admin\Livewire\LanguageSettings;
use App\Modules\Admin\Livewire\Users\Index as UsersIndex;
use App\Modules\Admin\Support\UpgradeInvitation;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Support\MediaStorage;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Models\SiteFeature;
use App\Modules\Tenancy\Services\SiteCounters;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * A higher plan is offered only to who handles the website's payments (`billing.manage`, UpgradeInvitation::
 * mayTake()). The website's admin runs the settings and does not hold it: every lock that invites to a plan
 * shows them no button and no link, and says whom to ask. The owner sees the button, which opens the plans on
 * «Gói & mức dùng»; who handles the payments but may not open that screen (`settings.manage`) gets «Liên hệ hỗ
 * trợ» to the support mailbox in its place (UpgradeInvitation::way()). With the platform's
 * invitation off nobody is offered a plan, and nobody is told to ask for one.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate audit_logs, site_counters, users restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    config(['support.mailbox' => 'hotro@example.test', 'media.storage_enforce' => true]);
    app(UpgradeInvitation::class)->set(true);
});

afterEach(function (): void {
    app(UpgradeInvitation::class)->set(false);
});

/** A fresh user holding the corporate role template $name on site 1. */
function uobMember(string $name): User
{
    $tpl = PermissionRegistry::tenantRoleTemplates('corporate')[$name];
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, function () use ($name, $tpl, $user): void {
        $role = Role::findOrCreate($name, PermissionRegistry::GUARD);
        $role->forceFill(['level' => $tpl['level'], 'is_system' => true])->save();
        $role->syncPermissions($tpl['permissions'] === '*' ? PermissionRegistry::TENANT_PERMISSIONS : $tpl['permissions']);
        $user->assignRole($role);
    });
    app(TeamContext::class)->forget();

    return $user->fresh() ?? $user;
}

/** Site 1 with only these modules on. */
function uobModules(string ...$on): void
{
    $db = DB::connection('pgsql_admin');
    $db->table('sites')->where('id', 1)->update(['site_type_id' => null]);
    $db->table('site_modules')->where('site_id', 1)->delete();
    foreach ($on as $module) {
        $db->table('site_modules')->insert(['site_id' => 1, 'module_key' => $module, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    }
    app()->forgetInstance(Entitlement::class);
}

function uobFeature(string $key, mixed $value): void
{
    app(Tenancy::class)->enter(1, fn () => SiteFeature::query()->updateOrCreate(['feature_key' => $key], ['value' => $value]));
    app()->forgetInstance(Entitlement::class);
}

/** A member of site 1 who handles the payments and may not open «Gói & mức dùng». */
function uobPayer(string ...$also): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'uob-payer', ['entries.view', 'billing.manage', ...$also]));
    app(TeamContext::class)->forget();

    return $user->fresh() ?? $user;
}

const UOB_PLANS = 'href="http://a.test/admin/settings/plan-usage#pu-plans"';

dataset('uob screens', [
    'Members outside the plan' => ['/admin/users', fn () => uobModules()],
    'own roles outside the plan' => ['/admin/roles', function (): void {
        uobModules('users');
        uobFeature('rbac.custom_roles', false);
    }],
    'Leads outside the plan' => ['/admin/forms', fn () => uobModules()],
    'Forms outside the plan' => ['/admin/form-builder', fn () => uobModules()],
    'permalinks locked' => ['/admin/settings/permalinks', fn () => uobFeature('permalinks.custom', false)],
    'dashboard cards locked' => ['/admin', fn () => uobModules()],
    'languages at the limit' => ['/admin/settings/languages', fn () => uobFeature('locales.max', 1)],
]);

it('offers a higher plan to the owner, and tells the admin whom to ask', function (string $path, Closure $lock): void {
    $lock();

    $owner = (string) $this->actingAs(uobMember('owner'))->withSession(['locale' => 'vi'])->get('http://a.test'.$path)->assertOk()->getContent();
    expect($owner)->toContain('data-plan-lock-cta')->not->toContain('data-plan-lock-ask')
        // the languages are sold by the support desk: that button says so already
        ->and(str_contains($owner, UOB_PLANS))->toBe($path !== '/admin/settings/languages');

    $admin = uobMember('admin');
    $html = (string) $this->actingAs($admin)->withSession(['locale' => 'vi'])->get('http://a.test'.$path)->assertOk()->getContent();
    expect($html)->toContain('data-plan-lock-ask', e(__('admin.plan_lock.ask')))
        ->not->toContain('data-plan-lock-cta')->not->toContain(e(__('admin.plan_lock.cta')));

    // no invitation: nothing to ask anybody for
    app(UpgradeInvitation::class)->set(false);
    $off = (string) $this->actingAs($admin)->withSession(['locale' => 'vi'])->get('http://a.test'.$path)->assertOk()->getContent();
    expect($off)->not->toContain('data-plan-lock-ask')->not->toContain(e(__('admin.plan_lock.cta')));
})->with('uob screens');

it('leads a lock to the plans, to the support desk or nowhere, by what the member may do', function (): void {
    $lock = fn (User $member, string $more = ''): string => app(Tenancy::class)->enter(1, function () use ($member, $more): string {
        test()->actingAs($member);

        return Blade::render('<x-bs-admin::plan-lock icon="ri-vip-crown" '.$more.' />');
    });
    [$owner, $payer, $admin] = [uobMember('owner'), uobPayer(), uobMember('admin')];

    expect($lock($owner))->toContain('/admin/settings/plan-usage#pu-plans"', 'wire:navigate', e(__('admin.plan_lock.cta')))->not->toContain('mailto:')
        // the button names where it goes, whatever words the screen gave it
        ->and($lock($payer, 'label="Xem gói"'))->toContain('href="mailto:hotro@example.test"', e(__('admin.pu.contact')))
        ->not->toContain('Xem gói')->not->toContain('#pu-plans')->not->toContain('wire:navigate')
        ->and($lock($admin))->toContain('data-plan-lock-ask')->not->toContain('<a ')
        // an address of the screen's own keeps the screen's words
        ->and($lock($payer, 'href="mailto:x@example.test" label="Gọi"'))->toContain('href="mailto:x@example.test"', 'Gọi');

    // a plan is asked for by writing or calling: with no way to do either, nothing leads there
    config(['support.mailbox' => '', 'mail.from.address' => '']);
    expect($lock($owner))->not->toContain('<a ')->and($lock($payer))->not->toContain('<a ');
});

it('offers the support desk on the screens open to who handles the payments but not the settings', function (string $path, Closure $lock): void {
    $lock();
    $payer = uobPayer('forms.view', 'catalog.view', 'users.manage');

    expect((string) $this->actingAs($payer)->withSession(['locale' => 'vi'])->get('http://a.test'.$path)->assertOk()->getContent())
        ->toContain('data-plan-lock-cta', 'href="mailto:hotro@example.test"', e(__('admin.pu.contact')))
        ->not->toContain(e(__('admin.plan_lock.cta')))->not->toContain('#pu-plans')->not->toContain('data-plan-lock-ask');
})->with([
    'Members outside the plan' => ['/admin/users', fn () => uobModules()],
    'Leads outside the plan' => ['/admin/forms', fn () => uobModules()],
    'Forms outside the plan' => ['/admin/form-builder', fn () => uobModules()],
    'dashboard cards locked' => ['/admin', fn () => uobModules()],
]);

it('offers more room in a full library to the owner alone', function (): void {
    uobFeature(MediaStorage::FEATURE, 100);
    app(Tenancy::class)->enter(1, fn () => app(SiteCounters::class)->add(MediaStorage::BYTES, 100 * 1048576));

    expect((string) $this->actingAs(uobMember('owner'))->withSession(['locale' => 'vi'])->get('http://a.test/admin/media')->assertOk()->getContent())
        ->toContain('id="tv-full"', e(__('media.lib.st_see_plans')), UOB_PLANS)->not->toContain('data-plan-lock-ask');

    // the payments without the settings: the support desk
    expect((string) $this->actingAs(uobPayer('media.view', 'media.upload'))->withSession(['locale' => 'vi'])->get('http://a.test/admin/media')->assertOk()->getContent())
        ->toContain('id="tv-full"', 'data-plan-lock-cta', 'href="mailto:hotro@example.test"', e(__('media.lib.st_support')))
        ->not->toContain(e(__('media.lib.st_see_plans')))->not->toContain('#pu-plans');

    $admin = uobMember('admin');
    expect((string) $this->actingAs($admin)->withSession(['locale' => 'vi'])->get('http://a.test/admin/media')->assertOk()->getContent())
        ->toContain('id="tv-full"', 'data-plan-lock-ask')->not->toContain(e(__('media.lib.st_see_plans')));

    app(UpgradeInvitation::class)->set(false);
    expect((string) $this->actingAs($admin)->withSession(['locale' => 'vi'])->get('http://a.test/admin/media')->assertOk()->getContent())
        ->toContain('id="tv-full"', e(__('media.lib.st_support')))->not->toContain('data-plan-lock-ask');
});

it('offers the limits by category to the owner alone, in the invite box and in the member panel', function (): void {
    uobModules('users');
    uobFeature('rbac.category_scopes', false);
    [$owner, $admin, $editor] = [uobMember('owner'), uobMember('admin'), uobMember('editor')];

    app(Tenancy::class)->enter(1, function () use ($owner, $admin, $editor): void {
        foreach ([[$owner, true], [$admin, false]] as [$member, $mayTake]) {
            foreach ([
                fn () => Livewire::actingAs($member)->test(UsersIndex::class)->call('openInvite')->set('inviteRoles', ['editor']),
                fn () => Livewire::actingAs($member)->test(UsersIndex::class)->call('openPanel', $editor->ulid),
            ] as $open) {
                $html = $open()->assertSee(__('admin.members.inv_sc_plan_upsell'))->html();
                expect(str_contains($html, 'data-plan-lock-cta'))->toBe($mayTake)
                    ->and(str_contains($html, 'data-plan-lock-ask'))->toBe(! $mayTake);
            }
        }
    });
});

it('says at the language limit where to get more, or whom to ask', function (): void {
    uobFeature('locales.max', 1);
    [$owner, $admin] = [uobMember('owner'), uobMember('admin')];

    app(Tenancy::class)->enter(1, function () use ($owner, $admin): void {
        Livewire::actingAs($owner)->test(LanguageSettings::class)->call('chooseDefault', 'en')
            ->assertSee(__('admin.lng.n_limit_up', ['max' => 1]));
        Livewire::actingAs($admin)->test(LanguageSettings::class)->call('chooseDefault', 'en')
            ->assertSee(__('admin.lng.n_limit_ask', ['max' => 1]))->assertDontSee(__('admin.lng.n_limit_up', ['max' => 1]));
    });
});

it('draws the read-only strip with the way to the plans for the owner, and with whom to ask for the admin', function (): void {
    $strip = fn (User $member): string => app(Tenancy::class)->enter(1, function () use ($member): string {
        test()->actingAs($member);

        return Blade::render('<x-bs-admin::read-only-strip title="T" text="X" />');
    });

    expect($strip(uobMember('owner')))->toContain('#pu-plans')->not->toContain('data-plan-lock-ask')
        ->and($strip($admin = uobMember('admin')))->toContain('data-plan-lock-ask', e(__('admin.plan_lock.ask')))->not->toContain('<a ');

    app(UpgradeInvitation::class)->set(false);
    expect($strip($admin))->not->toContain('data-plan-lock-ask')->not->toContain('<a ');
});

it('sends who handles the payments but not the settings to the support mailbox, not to a screen closed to them', function (): void {
    $payer = uobPayer();
    $this->actingAs($payer)->get('http://a.test/admin/settings/plan-usage')->assertForbidden();
    $strip = fn (): string => app(Tenancy::class)->enter(1, function () use ($payer): string {
        test()->actingAs($payer);

        return Blade::render('<x-bs-admin::read-only-strip title="T" text="X" />');
    });

    expect($strip())->toContain('href="mailto:hotro@example.test"', e(__('admin.pu.contact')))
        ->not->toContain(e(__('admin.ro_strip.cta')))->not->toContain('#pu-plans')->not->toContain('data-plan-lock-ask');
});

it('names who can upgrade in every sentence that says so to whoever reads it', function (string $locale, string $who): void {
    foreach (['entries.err_cap_full', 'catalog.err_cap_full', 'entries.write_ai.err_room', 'entries.ai_check.err_room', 'entries.list.held_why_plan',
        'sections.legal_documents.entries.list.held_why_plan', 'notifications.workflow.scheduled.failed_plan',
        'notifications.workflow.scheduled.failed_plan_draft', 'notifications.workflow.scheduled.failed_plan_review',
        'rbac.invitation.error_user_limit', 'admin.int.tools_locked', 'rbac.role_change.custom_roles_disabled',
        'admin.plan_lock.ask', 'errors.paused.plan_ask_billing', 'admin.int.server_ask', 'admin.int.paused_ask', 'leads.trial_ask', 'entries.write_ai.card_plan_ask', 'catalog.ro_ask', 'catalog.ai.lock_toast_ask', 'catalog.ai.short_ask'] as $key) {
        expect(__($key, [], $locale))->toContain($who);
    }
})->with([
    'vi' => ['vi', 'người quản lý thanh toán của website'],
    'en' => ['en', "whoever manages the website's payments"],
    'ja' => ['ja', 'ウェブサイトの支払い担当者'],
    'zh' => ['zh', '网站的付款管理者'],
]);
