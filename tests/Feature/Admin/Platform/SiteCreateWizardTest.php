<?php

use App\Modules\Admin\Livewire\Platform\Sites\Create;
use App\Modules\Admin\Livewire\Platform\Sites\Index;
use App\Modules\Identity\Models\User;
use App\Modules\Provisioning\Actions\ProvisionSite;
use App\Modules\Provisioning\Data\ProvisionSiteData;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Exceptions\PlanChangeRejectedException;
use App\Modules\Tenancy\Models\Domain;
use App\Modules\Tenancy\Models\Plan;
use App\Modules\Tenancy\Models\PlanFeature;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Models\SiteModule;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Models\TenantHistory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * The console's «Tạo website mới» (design 04 "Website nền tảng", section #tao-website): six steps
 * (customer, website type, name and address, language, owner, review), each checked before moving on,
 * then the website made through ProvisionSite. A new customer starts on the plan chosen in step 1.
 * Only a member who may change websites (platform.sites.manage) gets past the first screen; the
 * answers are kept as a draft in the session. `sites`, `tenants`, `plans`, `domains` are platform-wide.
 */

beforeEach(function (): void {
    DB::connection('pgsql_admin')->statement(
        'truncate tenant_probes, site_profile_translations, site_profiles, site_settings,
         site_locales, site_modules, site_features, content_sections, domains, sites, tenants,
         tenant_users, users restart identity cascade'
    );
    deleteAllPlans();
    truncateRbac();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    app()->setLocale('vi');
    $this->app->instance('request', Request::create(scwHost().'/sites/new'));
    $this->customer = Tenant::query()->create(['name' => 'Công ty An Vinh']);
});

function scwStaff(string $role): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh();
}

function scwHost(): string
{
    return 'http://'.config('tenancy.platform_host');
}

/** A plan on sale allowing $sites websites. */
function scwPlan(string $key, string $name, int $sites = 1, bool $active = true): Plan
{
    $plan = Plan::query()->create(['key' => $key, 'name' => $name, 'is_active' => $active, 'sort_order' => 1]);
    PlanFeature::query()->create(['plan_id' => $plan->id, 'feature_key' => 'sites.max', 'value' => $sites]);

    return $plan;
}

/** A website at $host (a platform subdomain) for $tenant. */
function scwSite(Tenant $tenant, string $host): void
{
    app(ProvisionSite::class)->handle(new ProvisionSiteData(
        tenantName: $tenant->name, siteName: $host, hostname: $host, ownerEmail: 'owner@'.$host,
        ownerName: 'Owner', ownerPassword: 'a-strong-password', tenantId: $tenant->id,
    ));
}

/** The wizard at the review step for the existing customer, with every answer given. */
function scwFilled(User $user, Tenant $customer, string $sub = 'nha-khoa'): Testable
{
    return Livewire::actingAs($user)->test(Create::class)
        ->call('pickCustomer', $customer->ulid)->call('next')
        ->call('next')
        ->set('name', 'Nha khoa Tâm Đức')->set('sub', $sub)->call('next')
        ->call('pickLang', 'en')->call('next')
        ->set('email', 'Chu@TamDuc.vn')->call('next')
        ->assertSet('step', 6);
}

it('opens for a member who may see websites, and refuses one who may not', function (): void {
    $this->actingAs(scwStaff('super_admin'))->get(scwHost().'/sites/new')->assertOk()
        ->assertSee(__('admin.psites.wz_title'))->assertSee(__('admin.psites.wz_kh_h'))
        ->assertDontSee('data-state="noperm"', false);

    $this->actingAs(scwStaff('billing'))->get(scwHost().'/sites/new')->assertForbidden();
});

it('shows a member who may only look why it is locked, and answers nothing it is sent', function (): void {
    $support = scwStaff('support');
    $this->actingAs($support)->get(scwHost().'/sites/new')->assertOk()
        ->assertSee('data-state="noperm"', false)->assertSee(__('admin.psites.wz_locked_title'))
        ->assertDontSee(__('admin.psites.wz_kh_h'));

    foreach ([['next'], ['pickMode', 'new'], ['createSite'], ['retry'], ['useDraft']] as $call) {
        Livewire::actingAs($support)->test(Create::class)->call(...$call)->assertForbidden();
    }
    Livewire::actingAs($support)->test(Create::class)->set('name', 'X')->assertForbidden();
    expect(Site::query()->count())->toBe(0);
});

it('offers «Tạo website» on the website list, locked with the reason for a member who may only look', function (): void {
    $create = route('platform.sites.create');
    Livewire::actingAs(scwStaff('super_admin'))->test(Index::class)
        ->assertSeeHtml('href="'.$create.'"')->assertSee(__('admin.psites.wz_add'));

    Livewire::actingAs(scwStaff('support'))->test(Index::class)
        ->assertDontSeeHtml('href="'.$create.'"')->assertSee(__('admin.psites.wz_add'))
        ->assertSeeHtml('aria-disabled="true"');
});

it('asks for a customer before moving on, and moves on with one', function (): void {
    Livewire::actingAs(scwStaff('super_admin'))->test(Create::class)
        ->assertSee('Công ty An Vinh')
        ->call('next')->assertSet('step', 1)->assertDispatched('wz-invalid')->assertSee(__('admin.psites.wz_err_kh'))
        ->call('pickCustomer', 'NOTAULID')->assertSet('kh', '')
        ->call('pickCustomer', $this->customer->ulid)->call('next')
        ->assertSet('step', 2)->assertDispatched('wz-step')->assertSee(__('admin.psites.wz_step_text', ['n' => 2, 'label' => __('admin.psites.wz_step_2')]));
});

it('finds a customer by name', function (): void {
    Tenant::query()->create(['name' => 'Nhựa Bình Minh']);

    Livewire::actingAs(scwStaff('super_admin'))->test(Create::class)
        ->set('khQ', 'binh minh')->assertSee('Nhựa Bình Minh')->assertDontSee('Công ty An Vinh')
        ->set('khQ', 'zzz-none')->assertSee(__('admin.psites.wz_kh_none'));
});

it('stops at a customer whose plan allows no more websites, and says so', function (): void {
    scwSite($this->customer, 'first.platform.test'); // no plan: one website allowed

    $full = __('admin.psites.wz_kh_full_none', ['count' => 1, 'max' => 1]);
    Livewire::actingAs(scwStaff('super_admin'))->test(Create::class)
        ->call('pickCustomer', $this->customer->ulid)->assertSee($full)
        ->call('next')->assertSet('step', 1)->assertDispatched('wz-invalid');

    $this->customer->forceFill(['plan_id' => scwPlan('basic', 'Cơ bản')->id])->save();
    Livewire::actingAs(scwStaff('super_admin'))->test(Create::class)
        ->assertSee(__('admin.psites.wz_kh_row', ['plan' => 'Cơ bản', 'n' => 1]))
        ->call('pickCustomer', $this->customer->ulid)
        ->assertSee(__('admin.psites.wz_kh_full', ['count' => 1, 'max' => 1, 'plan' => 'Cơ bản']));
});

it('checks a new customer\'s name, phone and plan', function (): void {
    scwPlan('basic', 'Cơ bản');

    Livewire::actingAs(scwStaff('super_admin'))->test(Create::class)
        ->assertSet('newPlan', 'basic')
        ->call('pickMode', 'new')->assertSee('Cơ bản')
        ->call('next')->assertSet('step', 1)->assertSee(__('admin.psites.wz_err_new_name'))
        ->set('newName', 'công ty an vinh')->call('next')->assertSet('step', 1)->assertSee(__('admin.psites.wz_err_new_name_taken', ['name' => 'công ty an vinh']))
        ->set('newName', 'Nha khoa Tâm Đức')->set('newPhone', '12ab')->call('next')->assertSet('step', 1)->assertSee(__('customers.phone_invalid'))
        ->set('newPhone', '0901 234 567')->call('pickPlan', 'nope')->assertSet('newPlan', 'basic')
        ->call('next')->assertSet('step', 2);
});

it('fills the address from the name until it is typed, and checks it', function (): void {
    DB::connection('pgsql_admin')->table('tenants')->insert(['ulid' => (string) Str::ulid(), 'name' => 'Other', 'settings' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    scwSite(Tenant::query()->where('name', 'Other')->firstOrFail(), 'taken.platform.test');

    $wizard = Livewire::actingAs(scwStaff('super_admin'))->test(Create::class)
        ->set('step', 3)
        ->set('name', 'Nha khoa Tâm Đức')->assertSet('sub', 'nha-khoa-tam-duc')
        ->assertSee(__('admin.psites.wz_sub_ok', ['host' => 'nha-khoa-tam-duc.platform.test']));

    foreach ([
        'ab' => __('admin.psites.wz_err_sub_length'),
        'nha_khoa' => __('admin.psites.wz_err_sub_chars'),
        '-nhakhoa' => __('admin.psites.wz_err_sub_dash'),
        'taken' => __('admin.psites.wz_err_sub_taken', ['sub' => 'taken']),
    ] as $typed => $error) {
        $wizard->set('sub', $typed)->assertSee($error);
    }
    $wizard->set('sub', 'NhaKhoa')->assertSet('sub', 'nhakhoa')->assertSet('subEdited', true)
        ->set('name', 'Something else')->assertSet('sub', 'nhakhoa')
        ->set('sub', '')->call('next')->assertSet('step', 3)->assertSee(__('admin.psites.wz_err_sub_empty'));
});

it('checks the owner\'s email once it is left', function (): void {
    Livewire::actingAs(scwStaff('super_admin'))->test(Create::class)
        ->set('step', 5)
        ->assertDontSee(__('admin.psites.wz_err_email'))
        ->set('email', 'not-an-email')->assertSee(__('admin.psites.wz_err_email'))
        ->set('email', 'chu@tamduc.vn')->assertDontSee(__('admin.psites.wz_err_email'))
        ->call('next')->assertSet('step', 6);
});

it('creates a website for an existing customer, with its owner and language', function (): void {
    $plan = scwPlan('pro', 'Chuyên nghiệp', 5);
    $this->customer->forceFill(['plan_id' => $plan->id])->save();

    $wizard = scwFilled(scwStaff('super_admin'), $this->customer)
        ->assertSee('nha-khoa.platform.test')->assertSee('Công ty An Vinh')
        ->call('edit', 3)->assertSet('step', 3)->call('next')->call('next')->call('next')
        ->call('createSite')->assertHasNoErrors();

    $site = Site::query()->where('name', 'Nha khoa Tâm Đức')->firstOrFail();
    expect($site->tenant_id)->toBe($this->customer->id)
        ->and($site->plan_id)->toBe($plan->id)
        ->and(Domain::query()->where('hostname', 'nha-khoa.platform.test')->value('site_id'))->toBe($site->id)
        ->and(User::query()->where('email', 'chu@tamduc.vn')->exists())->toBeTrue()
        ->and(DB::connection('pgsql_admin')->table('site_locales')->where('site_id', $site->id)->where('is_default', true)->value('locale'))->toBe('en')
        ->and(Tenant::query()->count())->toBe(1);

    $wizard->assertSet('done.ulid', $site->ulid)->assertSet('step', 1)->assertSet('name', '')
        ->assertSee(__('admin.psites.wz_done', ['name' => 'Nha khoa Tâm Đức', 'host' => 'nha-khoa.platform.test']))
        ->assertSeeHtml('href="'.route('platform.sites.show', $site->ulid).'"')
        ->call('again')->assertSet('done', null)->assertSee(__('admin.psites.wz_kh_h'));
    expect(session()->has(Create::DRAFT))->toBeFalse();
});

it('creates a new customer on the chosen plan, with its phone, and its first website on that plan', function (): void {
    scwPlan('basic', 'Cơ bản');
    $pro = scwPlan('pro', 'Chuyên nghiệp', 3);

    Livewire::actingAs(scwStaff('super_admin'))->test(Create::class)
        ->call('pickMode', 'new')->set('newName', 'Nha khoa Tâm Đức')->set('newPhone', '0901 234 567')->call('pickPlan', 'pro')->call('next')
        ->call('next')
        ->set('name', 'Nha khoa Tâm Đức')->call('next')
        ->call('next')
        ->set('email', 'chu@tamduc.vn')->call('next')
        ->assertSee(__('admin.psites.wz_rv_new', ['name' => 'Nha khoa Tâm Đức', 'plan' => 'Chuyên nghiệp']))
        ->call('createSite')->assertSet('done.host', 'nha-khoa-tam-duc.platform.test');

    $tenant = Tenant::query()->where('name', 'Nha khoa Tâm Đức')->firstOrFail();
    $site = Site::query()->where('tenant_id', $tenant->id)->firstOrFail();
    expect($tenant->plan_id)->toBe($pro->id)
        ->and($tenant->contact_phone)->not->toBeNull()
        ->and($site->plan_id)->toBe($pro->id)
        ->and(TenantHistory::query()->where('tenant_id', $tenant->id)->where('kind', TenantHistory::KIND_CUSTOMER_CREATED)->value('to_plan_id'))->toBe($pro->id);
});

it('never starts a new customer on a plan that is not sold', function (): void {
    $old = scwPlan('old', 'Cũ', 1, false);

    expect(fn () => app(ProvisionSite::class)->handle(new ProvisionSiteData(
        tenantName: 'Fresh', newTenantName: 'Fresh', newTenantPlanId: $old->id, siteName: 'Fresh',
        hostname: 'fresh.platform.test', ownerEmail: 'owner@fresh.platform.test', ownerName: 'Owner', ownerPassword: 'a-strong-password',
    )))->toThrow(PlanChangeRejectedException::class);

    expect(Tenant::query()->where('name', 'Fresh')->exists())->toBeFalse()
        ->and(Site::query()->count())->toBe(0);
});

it('checks every answer again when «Tạo website» is pressed, opening the first step with a problem', function (): void {
    $wizard = scwFilled(scwStaff('super_admin'), $this->customer);
    // the customer reached its limit meanwhile
    scwSite($this->customer, 'other.platform.test');

    $wizard->call('createSite')->assertSet('step', 1)->assertSet('stopped', null)->assertDispatched('wz-invalid');
    expect(Site::query()->count())->toBe(1);
});

it('says where a run stopped and finishes it with «Thử lại»', function (): void {
    scwPlan('basic', 'Cơ bản');
    $fail = true;
    Event::listen('eloquent.creating: '.SiteModule::class, function () use (&$fail): void {
        if ($fail) {
            throw new RuntimeException('module insert failed');
        }
    });

    $wizard = Livewire::actingAs(scwStaff('super_admin'))->test(Create::class)
        ->call('pickMode', 'new')->set('newName', 'Nha khoa Tâm Đức')->call('next')
        ->call('next')
        ->set('name', 'Nha khoa Tâm Đức')->call('next')
        ->call('next')
        ->set('email', 'chu@tamduc.vn')->call('next')
        ->call('createSite')
        ->assertSet('stopped.done', 3)->assertSet('stopped.message', __('admin.psites.wz_run_failed'))
        ->assertSee(__('admin.psites.wz_run_stopped'))->assertSee(__('admin.psites.wz_retry'));
    expect(Tenant::query()->where('name', 'Nha khoa Tâm Đức')->count())->toBe(1);

    $fail = false;
    $wizard->call('retry')->assertSet('stopped', null)->assertSet('done.host', 'nha-khoa-tam-duc.platform.test');
    expect(Tenant::query()->where('name', 'Nha khoa Tâm Đức')->count())->toBe(1)
        ->and(Site::query()->count())->toBe(1);
});

it('says an address someone took meanwhile is taken, and counts nothing of theirs as done', function (): void {
    scwPlan('basic', 'Cơ bản');
    $wizard = Livewire::actingAs(scwStaff('super_admin'))->test(Create::class)
        ->call('pickMode', 'new')->set('newName', 'Nha khoa Tâm Đức')->call('next')
        ->call('next')
        ->set('name', 'Nha khoa')->call('next')
        ->call('next')
        ->set('email', 'chu@tamduc.vn')->call('next');
    scwSite($this->customer, 'nha-khoa.platform.test');

    // the review re-checks the address first
    $wizard->call('createSite')->assertSet('step', 3)->assertSet('createdCustomer', '');
    expect(Tenant::query()->count())->toBe(1);
});

it('keeps the answers as a draft and offers them back', function (): void {
    $user = scwStaff('super_admin');
    Livewire::actingAs($user)->test(Create::class)
        ->call('pickCustomer', $this->customer->ulid)->call('next')->call('next')
        ->set('name', 'Nha khoa Tâm Đức');
    expect(session(Create::DRAFT.'.wz.name'))->toBe('Nha khoa Tâm Đức');

    Livewire::actingAs($user)->test(Create::class)
        ->assertSee(__('admin.psites.wz_draft_use'))->assertSet('step', 1)
        ->call('useDraft')->assertSet('step', 3)->assertSet('name', 'Nha khoa Tâm Đức')->assertSet('kh', $this->customer->ulid)
        ->assertDontSee(__('admin.psites.wz_draft_use'));

    Livewire::actingAs($user)->test(Create::class)->call('dropDraft')->assertDontSee(__('admin.psites.wz_draft_use'));
    expect(session()->has(Create::DRAFT))->toBeFalse();
});
