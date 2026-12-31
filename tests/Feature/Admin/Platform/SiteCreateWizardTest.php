<?php

use App\Modules\Admin\Livewire\Platform\Sites\Create;
use App\Modules\Admin\Livewire\Platform\Sites\Index;
use App\Modules\Admin\Livewire\ResetPassword;
use App\Modules\Admin\Notifications\SiteOwnerInvitationNotification;
use App\Modules\Admin\Support\Sites\OwnerInvitation;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Passwords\OwnerInvites;
use App\Modules\Identity\Passwords\PasswordReplaced;
use App\Modules\Provisioning\Actions\ProvisionSite;
use App\Modules\Provisioning\Data\ProvisionSiteData;
use App\Modules\Provisioning\Exceptions\SiteLimitReachedException;
use App\Modules\Provisioning\Support\StaffSiteProvisioner;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Rbac\Support\PlatformStaffRoster;
use App\Modules\Shared\Contracts\SiteProvisioner;
use App\Modules\Shared\Sites\NewSite;
use App\Modules\Shared\Sites\SiteRefused;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Domains\HostnameRegistry;
use App\Modules\Tenancy\Exceptions\PlanChangeRejectedException;
use App\Modules\Tenancy\Models\Domain;
use App\Modules\Tenancy\Models\Plan;
use App\Modules\Tenancy\Models\PlanFeature;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Models\SiteModule;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Models\TenantHistory;
use App\Modules\Tenancy\Registry\FeatureRegistry;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * The console's «Tạo website mới» (design 04 "Website nền tảng", section #tao-website): six steps
 * (customer, website type, name and address, language, owner, review), each checked before moving on,
 * then the website made through ProvisionSite. A new customer starts on the plan chosen in step 1.
 * Only a member who may change websites (platform.sites.manage) and name a customer (an existing one:
 * platform.tenants.view; a new one: platform.billing.manage) gets past the first screen; the answers,
 * and what a stopped run made, are kept as a draft in the session. A customer at its website limit is
 * warned and still gets the website, recorded. `sites`, `tenants`, `plans`, `domains` are platform-wide.
 */

beforeEach(function (): void {
    DB::connection('pgsql_admin')->statement(
        'truncate tenant_probes, site_profile_translations, site_profiles, site_settings,
         site_locales, site_modules, site_features, content_sections, domains, sites, tenants,
         tenant_users, users, password_reset_tokens, audit_logs restart identity cascade'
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

/** A member holding only $permissions on the platform (no group): what each one opens is checked by itself. */
function scwGrant(string ...$permissions): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->givePermissionTo($permissions));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh();
}

/** Runs $before (someone else acting at that moment) as the wizard asks for the website, then makes it as usual. */
function scwMeanwhile(Closure $before): void
{
    $real = app(StaffSiteProvisioner::class);
    app()->instance(SiteProvisioner::class, new readonly class($real, $before) implements SiteProvisioner
    {
        public function __construct(private SiteProvisioner $real, private Closure $before) {}

        public function provision(NewSite $site, ?Closure $ownerMade = null): array
        {
            ($this->before)($site);

            return $this->real->provision($site, $ownerMade);
        }

        public function namesakes(string $name): string
        {
            return $this->real->namesakes($name);
        }
    });
}

/** The wizard at the review step for a new customer «Nha khoa Tâm Đức», address nha-khoa-tam-duc. */
function scwFilledNew(User $user): Testable
{
    return Livewire::actingAs($user)->test(Create::class)
        ->call('pickMode', 'new')->set('newName', 'Nha khoa Tâm Đức')->call('next')
        ->call('next')
        ->set('name', 'Nha khoa Tâm Đức')->call('next')
        ->call('next')
        ->set('email', 'chu@tamduc.vn')->call('next')
        ->assertSet('step', 6);
}

/** Makes the step that switches the website's modules on fail while $fail is true (a run stopped after commit). */
function scwFailModules(bool &$fail): void
{
    Event::listen('eloquent.creating: '.SiteModule::class, function () use (&$fail): void {
        if ($fail) {
            throw new RuntimeException('module insert failed');
        }
    });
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

it('warns at a customer whose plan allows no more websites, still creates one, and records who went past the limit', function (): void {
    scwSite($this->customer, 'first.platform.test'); // no plan: one website allowed
    $staff = scwStaff('super_admin');

    $full = __('admin.psites.wz_kh_full_none', ['count' => 1, 'max' => 1]);
    expect($full)->toContain('Vẫn tạo được');
    Livewire::actingAs($staff)->test(Create::class)
        ->call('pickCustomer', $this->customer->ulid)->assertSee($full)
        ->call('next')->assertSet('step', 2)->assertNotDispatched('wz-invalid')
        ->call('next')
        ->set('name', 'Nha khoa Tâm Đức')->set('sub', 'nha-khoa')->call('next')
        ->call('next')
        ->set('email', 'chu@tamduc.vn')->call('next')
        ->call('createSite')->assertSet('stopped', null)->assertSet('done.host', 'nha-khoa.platform.test');

    $site = Site::query()->where('name', 'Nha khoa Tâm Đức')->firstOrFail();
    $row = AuditLog::query()->where('action', 'provisioning.site.limit_overridden')->sole();
    expect(Site::query()->where('tenant_id', $this->customer->id)->count())->toBe(2)
        ->and($row->actor_id)->toBe($staff->id)
        ->and($row->site_id)->toBe($site->id)
        ->and($row->meta)->toMatchArray(['customer' => $this->customer->ulid, 'site' => $site->ulid, 'limit' => 1, 'count' => 1]);

    $this->customer->forceFill(['plan_id' => scwPlan('basic', 'Cơ bản')->id])->save();
    Livewire::actingAs(scwStaff('super_admin'))->test(Create::class)
        ->assertSee(__('admin.psites.wz_kh_row', ['plan' => 'Cơ bản', 'n' => 2]))
        ->call('pickCustomer', $this->customer->ulid)
        ->assertSee(__('admin.psites.wz_kh_full', ['count' => 2, 'max' => 1, 'plan' => 'Cơ bản']));
});

it('keeps the website limit for every caller but the console\'s staff run', function (): void {
    scwSite($this->customer, 'first.platform.test'); // no plan: one website allowed
    $data = fn (bool $allow, ?int $actor): ProvisionSiteData => new ProvisionSiteData(
        tenantName: $this->customer->name, siteName: 'Second', hostname: 'second.platform.test', ownerEmail: 'owner@second.platform.test',
        ownerName: 'Owner', ownerPassword: 'a-strong-password', tenantId: $this->customer->id, actorUserId: $actor, allowOverLimit: $allow,
    );

    expect(fn () => app(ProvisionSite::class)->handle($data(false, scwStaff('super_admin')->id)))->toThrow(SiteLimitReachedException::class);
    // an override must name the person behind it
    expect(fn () => app(ProvisionSite::class)->handle($data(true, null)))->toThrow(SiteLimitReachedException::class);
    expect(Site::query()->count())->toBe(1)
        ->and(AuditLog::query()->where('action', 'provisioning.site.limit_overridden')->exists())->toBeFalse();
});

it('checks a new customer\'s name, phone and plan', function (): void {
    scwPlan('basic', 'Cơ bản');
    scwPlan('any', 'Đại lý', FeatureRegistry::LIMIT_MAX);

    Livewire::actingAs(scwStaff('super_admin'))->test(Create::class)
        ->assertSet('newPlan', 'basic')
        ->call('pickMode', 'new')->assertSee('Cơ bản')->assertSee('không giới hạn website')->assertDontSee('999.999.999')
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
        ->assertSee(__('admin.psites.wz_done_invited', ['name' => 'Nha khoa Tâm Đức', 'host' => 'nha-khoa.platform.test', 'email' => 'chu@tamduc.vn']))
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

it('names the staff member who made the customer and the website in its history and the trail', function (): void {
    scwPlan('basic', 'Cơ bản');
    $staff = scwStaff('super_admin');

    scwFilledNew($staff)->call('createSite')->assertSet('done.host', 'nha-khoa-tam-duc.platform.test');

    $tenant = Tenant::query()->where('name', 'Nha khoa Tâm Đức')->firstOrFail();
    $history = TenantHistory::query()->where('tenant_id', $tenant->id)->orderBy('id')->pluck('actor_user_id', 'kind')->all();
    expect($history)->toBe([TenantHistory::KIND_CUSTOMER_CREATED => $staff->id, TenantHistory::KIND_SITE_CREATED => $staff->id])
        ->and(AuditLog::query()->where('action', 'provisioning.site.provisioned')->sole()->actor_id)->toBe($staff->id);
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
    // another customer took the address meanwhile
    scwSite(Tenant::query()->create(['name' => 'Other']), 'nha-khoa.platform.test');

    $wizard->call('createSite')->assertSet('step', 3)->assertSet('stopped', null)->assertDispatched('wz-invalid')
        ->assertSee(__('admin.psites.wz_err_sub_taken', ['sub' => 'nha-khoa']));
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
        ->assertSee(__('admin.psites.wz_run_stopped'))->assertSee(__('admin.psites.wz_retry'))
        ->assertSet('stoppedHost', 'nha-khoa-tam-duc.platform.test');
    expect(Tenant::query()->where('name', 'Nha khoa Tâm Đức')->count())->toBe(1);
    $wizard->assertSet('createdCustomer', Tenant::query()->where('name', 'Nha khoa Tâm Đức')->value('ulid'));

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

it('lets only a member who may change websites and name a customer make one', function (): void {
    // websites only: no way to name a customer, so the screen is locked and answers nothing
    $sitesOnly = scwGrant('platform.sites.view', 'platform.sites.manage');
    Livewire::actingAs($sitesOnly)->test(Create::class)->assertSee('data-state="noperm"', false)->assertDontSee(__('admin.psites.wz_kh_h'));
    foreach ([['next'], ['pickMode', 'old'], ['pickMode', 'new'], ['pickCustomer', $this->customer->ulid], ['createSite'], ['retry']] as $call) {
        Livewire::actingAs($sitesOnly)->test(Create::class)->call(...$call)->assertForbidden();
    }
    Livewire::actingAs($sitesOnly)->test(Create::class)->set('khQ', 'An Vinh')->assertForbidden();
    expect(Site::query()->count())->toBe(0);
});

it('keeps «Khách hàng mới» to a member who may change plans', function (): void {
    scwPlan('basic', 'Cơ bản');
    $member = scwGrant('platform.sites.view', 'platform.sites.manage', 'platform.tenants.view');

    Livewire::actingAs($member)->test(Create::class)
        ->assertSee(__('admin.psites.wz_kh_old'))->assertDontSee(__('admin.psites.wz_kh_new'))->assertSee('Công ty An Vinh')
        ->set('khMode', 'new')->assertSet('khMode', 'old');
    Livewire::actingAs($member)->test(Create::class)->call('pickMode', 'new')->assertForbidden();
    Livewire::actingAs($member)->test(Create::class)->call('pickPlan', 'basic')->assertForbidden();

    // a forged answer still makes no customer: the run goes to the customer picked, or nowhere
    Livewire::actingAs($member)->test(Create::class)
        ->set('newName', 'Nha khoa Tâm Đức')->set('khMode', 'new')->set('name', 'Nha khoa')->set('sub', 'nha-khoa')
        ->set('email', 'chu@tamduc.vn')->set('step', 6)->call('createSite')->assertSet('step', 1)->assertSet('done', null);
    expect(Tenant::query()->count())->toBe(1)->and(Site::query()->count())->toBe(0);
});

it('keeps the customer list to a member who may see customers', function (): void {
    scwPlan('basic', 'Cơ bản');
    $member = scwGrant('platform.sites.view', 'platform.sites.manage', 'platform.billing.manage');

    Livewire::actingAs($member)->test(Create::class)
        ->assertSet('khMode', 'new')->assertSee(__('admin.psites.wz_kh_new'))->assertDontSee(__('admin.psites.wz_kh_old'))
        ->set('khQ', 'An Vinh')->assertDontSee('Công ty An Vinh')
        ->set('khMode', 'old')->assertSet('khMode', 'new');
    Livewire::actingAs($member)->test(Create::class)->call('pickCustomer', $this->customer->ulid)->assertForbidden();
    Livewire::actingAs($member)->test(Create::class)->call('pickMode', 'old')->assertForbidden();

    scwFilledNew($member)->call('createSite')->assertSet('done.host', 'nha-khoa-tam-duc.platform.test');
    expect(Tenant::query()->where('name', 'Nha khoa Tâm Đức')->exists())->toBeTrue();
});

it('never makes a new customer with no plan when its plan stops being sold during the run', function (): void {
    $plan = scwPlan('basic', 'Cơ bản');
    $wizard = scwFilledNew(scwStaff('super_admin'));

    // the plan is taken off sale right after the run checked it
    $armed = true;
    DB::listen(function (QueryExecuted $query) use (&$armed, $plan): void {
        if ($armed && str_contains($query->sql, 'from "plans"') && str_contains($query->sql, 'exists')) {
            $armed = false;
            DB::connection('pgsql_admin')->table('plans')->where('id', $plan->id)->update(['is_active' => false]);
        }
    });

    $wizard->call('createSite')->assertSet('step', 1)->assertSet('done', null)->assertDispatched('wz-invalid')
        ->assertSee(__('admin.psites.wz_err_plan'));
    expect($armed)->toBeFalse()
        ->and(Tenant::query()->where('name', 'Nha khoa Tâm Đức')->exists())->toBeFalse()
        ->and(Site::query()->count())->toBe(0);
});

it('checks every answer again on «Thử lại»', function (): void {
    scwPlan('basic', 'Cơ bản');
    $fail = true;
    scwFailModules($fail);
    $wizard = scwFilledNew(scwStaff('super_admin'))->call('createSite')->assertSet('stopped.done', 3);
    $fail = false;

    // an answer changed after the run stopped is checked before the run goes on
    $wizard->set('email', 'not-an-email')->call('retry')
        ->assertSet('stopped', null)->assertSet('step', 5)->assertSee(__('admin.psites.wz_err_email'))->assertSet('done', null);
    expect(Site::query()->sole()->status)->toBe('provisioning')
        ->and(User::query()->where('email', 'not-an-email')->exists())->toBeFalse();

    // its own website, still being made at the address, does not count as taking it
    $wizard->set('email', 'khac@tamduc.vn')->call('next')->assertSet('step', 6)
        ->call('createSite')->assertSet('done.host', 'nha-khoa-tam-duc.platform.test');
    expect(Site::query()->sole()->status)->toBe('active')
        ->and(Tenant::query()->where('name', 'Nha khoa Tâm Đức')->count())->toBe(1)
        ->and(User::query()->where('email', 'khac@tamduc.vn')->exists())->toBeTrue();
});

it('finishes a stopped run from the draft after leaving the screen', function (): void {
    scwPlan('basic', 'Cơ bản');
    $user = scwStaff('super_admin');
    $fail = true;
    scwFailModules($fail);
    scwFilledNew($user)->call('createSite')->assertSet('stopped.done', 3);
    $fail = false;
    $made = Tenant::query()->where('name', 'Nha khoa Tâm Đức')->value('ulid');

    Livewire::actingAs($user)->test(Create::class)
        ->assertSee(__('admin.psites.wz_draft_use'))->call('useDraft')
        ->assertSet('createdCustomer', $made)->assertSet('stoppedHost', 'nha-khoa-tam-duc.platform.test')->assertSet('step', 6)
        ->call('createSite')->assertSet('stopped', null)->assertSet('done.host', 'nha-khoa-tam-duc.platform.test');

    expect(Tenant::query()->where('name', 'Nha khoa Tâm Đức')->count())->toBe(1)
        ->and(Site::query()->sole()->status)->toBe('active');
});

it('says an address another customer took during the run is taken, and keeps nothing of theirs', function (): void {
    scwPlan('basic', 'Cơ bản');
    scwMeanwhile(fn () => scwSite($this->customer, 'nha-khoa-tam-duc.platform.test'));

    scwFilledNew(scwStaff('super_admin'))->call('createSite')
        ->assertSet('stopped.done', 0)->assertSet('stopped.message', __('admin.psites.wz_err_sub_taken', ['sub' => 'nha-khoa-tam-duc']))
        ->assertSet('createdCustomer', '')->assertSet('stoppedHost', '');
    expect(Tenant::query()->count())->toBe(1);
});

it('never takes another customer\'s website for its own when a run fails', function (): void {
    scwPlan('basic', 'Cơ bản');
    scwMeanwhile(function (): void {
        scwSite($this->customer, 'nha-khoa-tam-duc.platform.test');

        throw new RuntimeException('the server went away');
    });

    scwFilledNew(scwStaff('super_admin'))->call('createSite')
        ->assertSet('stopped.done', 0)->assertSet('stopped.message', __('admin.psites.wz_run_failed'))
        ->assertSet('createdCustomer', '')->assertSet('stoppedHost', '');
});

it('says a customer of the same name made during the run exists', function (): void {
    scwPlan('basic', 'Cơ bản');
    scwMeanwhile(fn () => Tenant::query()->create(['name' => 'NHA KHOA TÂM ĐỨC']));

    scwFilledNew(scwStaff('super_admin'))->call('createSite')
        ->assertSet('stopped.done', 0)->assertSet('stopped.message', __('admin.psites.wz_err_new_name_taken', ['name' => 'Nha khoa Tâm Đức']))
        ->assertSet('createdCustomer', '');
    expect(Site::query()->count())->toBe(0);
});

it('says the owner\'s email is a staff account, makes nothing, and goes on with another email', function (): void {
    scwPlan('basic', 'Cơ bản');
    $admin = scwStaff('super_admin');
    $staff = User::factory()->create(['email' => 'chu@tamduc.vn']);
    app(PlatformStaffRoster::class)->setRole($staff, 'billing');

    $wizard = scwFilledNew($admin)->call('createSite')
        ->assertSet('stopped.done', 0)->assertSet('stopped.message', __('provisioning.owner_is_staff'))
        ->assertSee(__('provisioning.owner_is_staff'))
        ->assertSet('createdCustomer', '');
    expect(Site::query()->count())->toBe(0)
        ->and(Tenant::query()->count())->toBe(1);

    $wizard->call('edit', 5)->set('email', 'khac@tamduc.vn')->call('next')->call('createSite')
        ->assertSet('stopped', null)->assertSet('done.host', 'nha-khoa-tam-duc.platform.test');
});

it('turns the refusals a person can act on into SiteRefused', function (): void {
    scwSite($this->customer, 'first.platform.test'); // no plan: one website allowed
    $old = scwPlan('old', 'Cũ', 1, false);
    $staff = scwStaff('super_admin');
    $refused = function (NewSite $site): SiteRefused {
        try {
            app(SiteProvisioner::class)->provision($site);
        } catch (SiteRefused $e) {
            return $e;
        }

        throw new RuntimeException('not refused');
    };
    $new = fn (string $host, string $name = 'Fresh', ?int $plan = null, string $owner = 'owner@fresh.vn'): NewSite => new NewSite(
        siteName: 'Fresh', hostname: $host, locale: 'vi', ownerEmail: $owner, ownerName: 'Owner',
        newTenantName: $name, newTenantPlanId: $plan, actorUserId: $staff->id,
    );

    $limit = $refused(new NewSite(siteName: 'Second', hostname: 'second.platform.test', locale: 'vi', ownerEmail: 'owner@fresh.vn',
        ownerName: 'Owner', tenantId: $this->customer->id, actorUserId: $staff->id));
    expect([$limit->reason, $limit->count, $limit->limit])->toBe([SiteRefused::LIMIT, 1, 1])
        ->and($refused($new('shop.example.com'))->reason)->toBe(SiteRefused::ADDRESS)
        ->and($refused($new('first.platform.test'))->reason)->toBe(SiteRefused::ADDRESS)
        ->and($refused($new('fresh.platform.test', 'công ty an vinh'))->reason)->toBe(SiteRefused::NAME)
        ->and($refused($new('fresh.platform.test', 'Fresh', $old->id))->reason)->toBe(SiteRefused::PLAN)
        ->and($refused($new('fresh.platform.test', owner: $staff->email))->reason)->toBe(SiteRefused::OWNER)
        ->and(Site::query()->count())->toBe(1)
        ->and(Tenant::query()->count())->toBe(1);
});

it('keeps the address of the website a stopped run made, so finishing it never makes a second one', function (): void {
    scwPlan('basic', 'Cơ bản'); // one website
    $user = scwStaff('super_admin');
    $fail = true;
    scwFailModules($fail);
    $wizard = scwFilledNew($user)->call('createSite')->assertSet('stopped.done', 3);
    $fail = false;

    // typed, or following the name: the address stays where the website is
    $wizard->set('sub', 'nha-khoa-khac')->assertSet('sub', 'nha-khoa-tam-duc')
        ->set('name', 'Tên khác')->assertSet('sub', 'nha-khoa-tam-duc');

    // taken up from the draft later, the same
    Livewire::actingAs($user)->test(Create::class)->call('useDraft')
        ->set('sub', 'nha-khoa-khac')->assertSet('sub', 'nha-khoa-tam-duc')
        ->call('createSite')->assertSet('stopped', null)->assertSet('done.host', 'nha-khoa-tam-duc.platform.test');

    expect(Site::query()->sole()->status)->toBe('active')
        ->and(Domain::query()->where('hostname', 'nha-khoa-khac.platform.test')->exists())->toBeFalse()
        ->and(AuditLog::query()->where('action', 'provisioning.site.limit_overridden')->exists())->toBeFalse();
});

it('finishes a website whose address the platform has kept for itself since', function (): void {
    scwPlan('basic', 'Cơ bản');
    $fail = true;
    scwFailModules($fail);
    $wizard = scwFilledNew(scwStaff('super_admin'))->call('createSite')->assertSet('stopped.done', 3);
    $fail = false;
    config(['tenancy.reserved_labels' => ['nha-khoa-tam-duc']]);

    $wizard->call('createSite')->assertSet('stopped', null)->assertSet('done.host', 'nha-khoa-tam-duc.platform.test');

    expect(Site::query()->sole()->status)->toBe('active');
});

it('keeps the address and the customer of a run cut off after it made them', function (): void {
    scwPlan('basic', 'Cơ bản');
    $user = scwStaff('super_admin');
    $fail = true;
    scwFailModules($fail);
    scwFilledNew($user)->call('createSite')->assertSet('stopped.done', 3);
    $fail = false;
    $made = Tenant::query()->where('name', 'Nha khoa Tâm Đức')->value('ulid');
    // the draft as a run cut off before it could say what it made: only the code it gave the customer
    session()->put(Create::DRAFT.'.run', ['createdCustomer' => '', 'pendingCustomer' => $made, 'stoppedHost' => '']);
    session()->put(Create::DRAFT.'.wz.sub', 'nha-khoa-khac');

    Livewire::actingAs($user)->test(Create::class)->call('useDraft')
        ->assertSet('createdCustomer', $made)->assertSet('stoppedHost', 'nha-khoa-tam-duc.platform.test')->assertSet('sub', 'nha-khoa-tam-duc')
        ->call('pickMode', 'old')->assertSet('khMode', 'new')
        ->call('createSite')->assertSet('done.host', 'nha-khoa-tam-duc.platform.test');
    expect(Site::query()->sole()->status)->toBe('active');
});

it('never goes past the limit of a customer the run made, which no warning shows', function (): void {
    scwPlan('basic', 'Cơ bản'); // one website
    $fail = true;
    scwFailModules($fail);
    $wizard = scwFilledNew(scwStaff('super_admin'))->call('createSite')->assertSet('stopped.done', 3);
    $fail = false;
    // meanwhile the run's website was removed and the customer got another one: it is at its limit
    $made = Tenant::query()->where('name', 'Nha khoa Tâm Đức')->sole();
    Site::query()->sole()->delete();
    Domain::query()->where('hostname', 'nha-khoa-tam-duc.platform.test')->delete();
    scwSite($made, 'khac.platform.test');

    $wizard->call('retry')->assertSet('done', null)
        ->assertSet('stopped.message', __('provisioning.sites_limit_reached', ['limit' => 1, 'count' => 1]));
    expect(Site::query()->where('tenant_id', $made->id)->count())->toBe(1)
        ->and(AuditLog::query()->where('action', 'provisioning.site.limit_overridden')->exists())->toBeFalse();
});

it('opens the customer step again when the customer picked is removed during the run', function (): void {
    $wizard = scwFilled(scwStaff('super_admin'), $this->customer);
    // removed right after the run's re-check read it
    $armed = true;
    DB::listen(function (QueryExecuted $query) use (&$armed): void {
        if ($armed && str_contains($query->sql, 'from "tenants" where "ulid"')) {
            $armed = false;
            $this->customer->delete();
        }
    });

    $wizard->call('createSite')->assertSet('step', 1)->assertSet('done', null)->assertSet('stopped', null)
        ->assertSee(__('admin.psites.wz_err_kh'));
    expect($armed)->toBeFalse()
        ->and(Site::query()->count())->toBe(0)
        ->and(Tenant::withTrashed()->count())->toBe(1);
});

it('refuses a staff run that names no customer', function (): void {
    expect(fn () => app(SiteProvisioner::class)->provision(new NewSite(
        siteName: 'Fresh', hostname: 'fresh.platform.test', locale: 'vi', ownerEmail: 'owner@fresh.vn', ownerName: 'Owner',
        actorUserId: scwStaff('super_admin')->id,
    )))->toThrow(InvalidArgumentException::class);
    expect(Tenant::query()->count())->toBe(1)->and(Site::query()->count())->toBe(0);
});

it('starts afresh when the customer a stopped run made was removed since', function (): void {
    scwPlan('basic', 'Cơ bản');
    $user = scwStaff('super_admin');
    $fail = true;
    scwFailModules($fail);
    scwFilledNew($user)->call('createSite')->assertSet('stopped.done', 3);
    $fail = false;
    $made = Tenant::query()->where('name', 'Nha khoa Tâm Đức')->sole();
    $made->delete(); // soft-deleted: it still holds its code

    // known as made: the address it made is let go with it
    Livewire::actingAs($user)->test(Create::class)->call('useDraft')
        ->assertSet('createdCustomer', '')->assertSet('stoppedHost', '')
        ->set('sub', 'nha-khoa-moi')->assertSet('sub', 'nha-khoa-moi');

    // only its code known (a run cut off): never reused, so the next run is not refused on it
    session()->put(Create::DRAFT.'.run', ['createdCustomer' => '', 'pendingCustomer' => $made->ulid, 'stoppedHost' => '']);
    Livewire::actingAs($user)->test(Create::class)->call('useDraft')
        ->assertSet('createdCustomer', '')->assertSet('pendingCustomer', '')->assertSet('stoppedHost', '')
        ->call('createSite')->assertSet('done.host', 'nha-khoa-moi.platform.test');
    expect(Tenant::query()->where('name', 'Nha khoa Tâm Đức')->sole()->ulid)->not->toBe($made->ulid)
        ->and(Tenant::withTrashed()->where('name', 'Nha khoa Tâm Đức')->count())->toBe(2);
});

it('keeps the customer of a stopped run whose website exists', function (): void {
    $other = Tenant::query()->create(['name' => 'Công ty Khác']);
    $fail = true;
    scwFailModules($fail);
    $wizard = scwFilled(scwStaff('super_admin'), $this->customer)->call('createSite')
        ->assertSet('stoppedHost', 'nha-khoa.platform.test');
    $fail = false;

    $wizard->call('pickCustomer', $other->ulid)->assertSet('kh', $this->customer->ulid)
        ->call('pickMode', 'new')->assertSet('khMode', 'old')
        ->set('sub', 'nha-khoa-khac')->assertSet('sub', 'nha-khoa')
        ->call('retry')->assertSet('done.host', 'nha-khoa.platform.test');
    expect(Site::query()->sole()->tenant_id)->toBe($this->customer->id);
});

/** The set-password link of the invitation $owner was sent, and its query. */
function scwInviteLink(User $owner): array
{
    $url = '';
    Notification::assertSentTo($owner, SiteOwnerInvitationNotification::class, function (SiteOwnerInvitationNotification $mail) use ($owner, &$url): bool {
        $url = (string) $mail->toMail($owner)->actionUrl;

        return true;
    });
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    return ['url' => $url, 'query' => $query];
}

/** The website's reset page, opened from $query, asked to set $password. */
function scwSetPassword(int $siteId, array $query, string $password): Testable
{
    return app(Tenancy::class)->enter($siteId, fn () => Livewire::withQueryParams($query)->test(ResetPassword::class)
        ->set('password', $password)->set('password_confirmation', $password)
        ->call('resetPassword'));
}

it('invites an owner the run makes, once, with a link that sets the password on the website\'s admin', function (): void {
    Notification::fake();
    fakePwnedVerifier();

    scwFilled(scwStaff('super_admin'), $this->customer)
        ->assertSee(__('admin.psites.wz_run_invite', ['email' => 'chu@tamduc.vn']))
        ->call('createSite')->assertSet('stopped', null)->assertSet('done.invite', 'sent')
        ->assertSee(__('admin.psites.wz_done_invited', ['name' => 'Nha khoa Tâm Đức', 'host' => 'nha-khoa.platform.test', 'email' => 'chu@tamduc.vn']))
        ->assertDontSee(__('admin.psites.wz_invite_failed', ['email' => 'chu@tamduc.vn']));

    $site = Site::query()->where('name', 'Nha khoa Tâm Đức')->firstOrFail();
    $owner = User::query()->where('email', 'chu@tamduc.vn')->firstOrFail();
    Notification::assertSentToTimes($owner, SiteOwnerInvitationNotification::class, 1);
    Notification::assertSentTo($owner, SiteOwnerInvitationNotification::class, fn (SiteOwnerInvitationNotification $mail): bool => $mail->tenantSiteId === $site->id && $mail->afterCommit === true && $mail->locale === 'en'
        // never sent once the link is past its date
        && abs($mail->validUntil - app(OwnerInvites::class)->expiresAt()->getTimestamp()) < 60);

    $link = scwInviteLink($owner);
    expect(parse_url($link['url'], PHP_URL_HOST))->toBe('nha-khoa.platform.test')
        ->and(parse_url($link['url'], PHP_URL_PATH))->toBe('/'.config('admin.prefix', 'admin').'/reset-password')
        ->and($link['query'])->toMatchArray(['email' => 'chu@tamduc.vn', 'invite' => '1']);

    // until then the account has no password, rather than one nobody knows
    expect($owner->getAuthPassword())->toBe('');

    // opened days later, past a reset link's hour: the owner's own password, set on the website's page
    $this->travel(3)->days();
    scwSetPassword($site->id, $link['query'], 'chu-website-pass-2026')->assertHasNoErrors();
    expect(Hash::check('chu-website-pass-2026', (string) $owner->fresh()?->password))->toBeTrue();
});

it('sends no set-password link to an owner who already has an account', function (): void {
    Notification::fake();
    $owner = User::factory()->create(['email' => 'chu@tamduc.vn']);

    scwFilled(scwStaff('super_admin'), $this->customer)
        ->assertDontSee(__('admin.psites.wz_run_invite', ['email' => 'chu@tamduc.vn']))
        ->call('createSite')->assertSet('done.invite', 'none')
        ->assertSee(__('admin.psites.wz_done', ['name' => 'Nha khoa Tâm Đức', 'host' => 'nha-khoa.platform.test']));

    Notification::assertNotSentTo($owner, SiteOwnerInvitationNotification::class);
    expect(DB::table('password_reset_tokens')->where('email', 'chu@tamduc.vn')->exists())->toBeFalse();
});

it('invites the owner whose account a stopped run made, once the run is finished', function (): void {
    Notification::fake();
    $fail = true;
    // fails after the owner's account is committed, as the website is switched on
    Event::listen('eloquent.updating: '.Site::class, function (Site $site) use (&$fail): void {
        if ($fail && $site->status === 'active') {
            throw new RuntimeException('activation failed');
        }
    });
    $wizard = scwFilled(scwStaff('super_admin'), $this->customer)->call('createSite')->assertSet('done', null);
    $owner = User::query()->where('email', 'chu@tamduc.vn')->firstOrFail();
    Notification::assertNothingSent();
    $wizard->assertSee(__('admin.psites.wz_run_invite', ['email' => 'chu@tamduc.vn']));

    $fail = false;
    $wizard->call('retry')->assertSet('done.invite', 'sent');
    Notification::assertSentToTimes($owner, SiteOwnerInvitationNotification::class, 1);
});

it('invites no account made elsewhere after the run stopped before making the owner\'s', function (): void {
    Notification::fake();
    $fail = true;
    scwFailModules($fail); // rolls back with the owner's account: the run stops before it exists
    $wizard = scwFilled(scwStaff('super_admin'), $this->customer)->call('createSite')
        ->assertSet('done', null)->assertSet('ownerMade', '');
    expect(User::query()->where('email', 'chu@tamduc.vn')->exists())->toBeFalse();

    // meanwhile, an account for that email is made somewhere else (another website, a sign-up)
    $owner = User::factory()->create(['email' => 'chu@tamduc.vn']);
    $fail = false;
    $wizard->call('retry')->assertSet('done.invite', 'none');
    Notification::assertNotSentTo($owner, SiteOwnerInvitationNotification::class);
    expect(DB::table('password_reset_tokens')->where('email', 'chu@tamduc.vn')->exists())->toBeFalse();
});

it('queues the invitation encrypted, so its link is never kept readable in the queue', function (): void {
    Queue::fake();

    scwFilled(scwStaff('super_admin'), $this->customer)->call('createSite')->assertSet('done.invite', 'sent');

    Queue::assertPushed(SendQueuedNotifications::class, fn (SendQueuedNotifications $job): bool => $job->notification instanceof SiteOwnerInvitationNotification
        && $job->shouldBeEncrypted === true);
});

it('lets a reset request for the owner\'s email replace a pending invitation (one live link per person)', function (): void {
    fakePwnedVerifier();
    scwSite($this->customer, 'first.platform.test');
    $siteId = Site::query()->sole()->id;
    $owner = User::query()->where('email', 'owner@first.platform.test')->firstOrFail();
    $invites = app(OwnerInvites::class);
    $invite = $invites->broker()->createToken($owner);

    $reset = Password::broker()->createToken($owner); // «Quên mật khẩu» for the same email
    expect(DB::table('password_reset_tokens')->where('email', $owner->email)->count())->toBe(1)
        ->and($invites->broker()->tokenExists($owner, $invite))->toBeFalse()
        ->and(Password::broker()->tokenExists($owner, $reset))->toBeTrue();
    scwSetPassword($siteId, ['email' => $owner->email, 'invite' => '1', 'token' => $invite], 'replaced-invite-2026')->assertHasErrors('email');
    expect(Hash::check('replaced-invite-2026', (string) $owner->fresh()?->password))->toBeFalse();
});

it('keeps the address and the customer of a stopped run\'s website when the customer answer is cleared', function (): void {
    $fail = true;
    scwFailModules($fail);
    $wizard = scwFilled(scwStaff('super_admin'), $this->customer)->call('createSite')
        ->assertSet('stoppedHost', 'nha-khoa.platform.test');
    $fail = false;

    $wizard->set('kh', '')->assertSet('stoppedHost', 'nha-khoa.platform.test')->assertSet('kh', $this->customer->ulid)
        ->set('sub', 'nha-khoa-khac')->assertSet('sub', 'nha-khoa')
        ->call('retry')->assertSet('done.host', 'nha-khoa.platform.test');
    expect(Site::query()->sole()->tenant_id)->toBe($this->customer->id);
});

it('keeps the website when its invitation cannot be sent, and says so', function (): void {
    Event::listen(NotificationSending::class, function (NotificationSending $event): void {
        if ($event->notification instanceof SiteOwnerInvitationNotification) {
            throw new RuntimeException('mail server down');
        }
    });

    scwFilled(scwStaff('super_admin'), $this->customer)->call('createSite')
        ->assertSet('stopped', null)->assertSet('done.invite', 'failed')
        ->assertSee(__('admin.psites.wz_done', ['name' => 'Nha khoa Tâm Đức', 'host' => 'nha-khoa.platform.test']))
        ->assertSee(__('admin.psites.wz_invite_failed', ['email' => 'chu@tamduc.vn']));

    $site = Site::query()->where('name', 'Nha khoa Tâm Đức')->sole();
    expect($site->status)->toBe('active')
        ->and(User::query()->where('email', 'chu@tamduc.vn')->exists())->toBeTrue()
        ->and(AuditLog::query()->where('action', 'provisioning.site.owner_invite_failed')->exists())->toBeTrue();
});

it('makes the website and sends no invitation, as a session that is over, when the sender\'s password is another by now', function (string $moment): void {
    Notification::fake();
    $staff = scwStaff('super_admin');
    $wizard = scwFilled($staff, $this->customer);
    $came = $stood = false;
    $replace = function () use ($staff, &$came, &$stood): void {
        $elsewhere = DB::connection('pgsql_admin');
        $stood = $elsewhere->table('sites')->where('name', 'Nha khoa Tâm Đức')->exists();
        $came = $elsewhere->table('users')->where('id', $staff->id)->update(['password' => Hash::make('mat-khau-khac-13579')]) === 1;
    };
    if ($moment === 'making the website') {
        scwMeanwhile($replace);
    } else {
        DB::connection('pgsql')->beforeExecuting(function (string $sql) use ($replace, &$came): void {
            if (! $came && preg_match('/ from "users" where .* for share$/', $sql) === 1) {
                $replace();
            }
        });
    }

    expect(fn () => $wizard->call('createSite'))->toThrow(AuthenticationException::class)
        ->and($came)->toBeTrue()
        ->and($stood)->toBe($moment === 'making the invitation')
        ->and(session()->has(Create::DRAFT))->toBeFalse();   // the website is made: nothing is left to take up

    $site = Site::query()->where('name', 'Nha khoa Tâm Đức')->sole();
    $failed = AuditLog::query()->where('action', 'provisioning.site.owner_invite_failed')->get();
    expect($site->status)->toBe('active')
        ->and(User::query()->where('email', 'chu@tamduc.vn')->exists())->toBeTrue()
        ->and(DB::table('password_reset_tokens')->count())->toBe(0)
        ->and($failed)->toHaveCount(1)
        ->and($failed[0]->site_id)->toBe($site->id)
        ->and($failed[0]->actor_id)->toBe($staff->id)
        ->and($failed[0]->meta)->toBe(['error' => PasswordReplaced::class, 'by_platform' => true]);
    Notification::assertNothingSent();
})->with(['making the website', 'making the invitation']);

it('holds the sender\'s account while the invitation\'s link is made, and mails it once that is committed', function (): void {
    $staff = scwStaff('super_admin');
    $wizard = scwFilled($staff, $this->customer);
    $steps = [];
    $waited = null;
    DB::connection('pgsql')->beforeExecuting(function (string $sql) use ($staff, &$steps, &$waited): void {
        if (preg_match('/ from "users" where .* for share$/', $sql) === 1) {
            $steps[] = 'account';
        }
        if (! str_starts_with($sql, 'insert into "password_reset_tokens"')) {
            return;
        }
        $steps[] = 'link';
        $elsewhere = DB::connection('pgsql_admin');
        $elsewhere->statement("set lock_timeout = '300ms'");
        try {
            $elsewhere->table('users')->where('id', $staff->id)->update(['password' => Hash::make('mat-khau-khac-13579')]);
        } catch (QueryException $e) {
            $waited = $e->getCode();
        } finally {
            $elsewhere->statement('reset lock_timeout');
        }
    });
    Event::listen(TransactionCommitted::class, function (TransactionCommitted $event) use (&$steps): void {
        if (end($steps) === 'link' && $event->connection->transactionLevel() === 0) {
            $steps[] = 'committed';
        }
    });
    Event::listen(NotificationSending::class, function (NotificationSending $event) use (&$steps): void {
        $steps[] = $event->notification instanceof SiteOwnerInvitationNotification ? 'mail' : $event->notification::class;
    });

    $wizard->call('createSite')->assertSet('done.invite', 'sent');

    expect($steps)->toBe(['account', 'link', 'committed', 'mail'])
        ->and($waited)->toBe('55P03');
});

it('mails the invitation only after a transaction its caller holds open, and never when that is undone', function (): void {
    scwSite($this->customer, 'first.platform.test');
    $site = Site::query()->sole();
    $staff = scwStaff('super_admin');
    $mails = 0;
    Event::listen(NotificationSending::class, function () use (&$mails): void {
        $mails++;
    });
    $send = fn (): bool => app(OwnerInvitation::class)->send($site->ulid, 'owner@first.platform.test', 'vi', $staff);

    DB::beginTransaction();
    $handed = $send();
    DB::rollBack();
    expect([$handed, $mails, DB::table('password_reset_tokens')->count()])->toBe([true, 0, 0]);

    DB::transaction(function () use ($send, &$mails): void {
        expect([$send(), $mails])->toBe([true, 0]);
    });
    expect([$mails, DB::table('password_reset_tokens')->count()])->toBe([1, 1]);
});

it('lets an invitation link work for the invitation window only, and never as a reset link', function (): void {
    fakePwnedVerifier();
    scwSite($this->customer, 'first.platform.test');
    $siteId = Site::query()->sole()->id;
    $owner = User::query()->where('email', 'owner@first.platform.test')->firstOrFail(); // a member of that website
    $invites = app(OwnerInvites::class);
    $query = ['email' => $owner->email, 'invite' => '1'];

    // an invitation token is no reset token, and a reset token no invitation
    $token = $invites->broker()->createToken($owner);
    expect(Password::broker()->tokenExists($owner, $token))->toBeFalse()
        ->and($invites->broker()->tokenExists($owner, $token))->toBeTrue();
    $reset = Password::createToken($owner);
    expect($invites->broker()->tokenExists($owner, $reset))->toBeFalse();
    scwSetPassword($siteId, [...$query, 'token' => $reset], 'reset-as-invite-2026')->assertHasErrors('email');
    expect(Password::broker()->tokenExists($owner, $reset))->toBeTrue();

    // past the window: refused
    $token = $invites->broker()->createToken($owner);
    $this->travel($invites->minutes() + 1)->minutes();
    scwSetPassword($siteId, [...$query, 'token' => $token], 'too-late-pass-2026')->assertHasErrors('email');
    expect(Hash::check('too-late-pass-2026', (string) $owner->fresh()?->password))->toBeFalse();

    // inside it: the password is set, and the link is spent
    $token = $invites->broker()->createToken($owner);
    $this->travel($invites->minutes() - 1)->minutes();
    scwSetPassword($siteId, [...$query, 'token' => $token], 'in-time-pass-2026')->assertHasNoErrors();
    expect(Hash::check('in-time-pass-2026', (string) $owner->fresh()?->password))->toBeTrue()
        ->and($invites->broker()->tokenExists($owner, $token))->toBeFalse();
    // without the mark, the reset broker turns the same kind of link down
    $token = $invites->broker()->createToken($owner);
    scwSetPassword($siteId, ['email' => $owner->email, 'token' => $token], 'unmarked-pass-2026')->assertHasErrors('email');
});

it('shows the limit warning before going past it when the customer filled up after step 1', function (): void {
    $staff = scwStaff('super_admin');
    // under its limit (no plan: one website) when step 1 is passed
    $wizard = scwFilled($staff, $this->customer)->assertSet('warnedFor', '');
    scwSite($this->customer, 'first.platform.test'); // meanwhile, someone else's run fills it

    $wizard->call('createSite')->assertSet('step', 1)->assertSet('done', null)
        ->assertSee(__('admin.psites.wz_kh_full_none', ['count' => 1, 'max' => 1]));
    expect(Site::query()->where('tenant_id', $this->customer->id)->count())->toBe(1)
        ->and(AuditLog::query()->where('action', 'provisioning.site.limit_overridden')->exists())->toBeFalse();

    // seen now: going on makes it, recorded
    $wizard->call('next')->assertSet('warnedFor', $this->customer->ulid)
        ->call('next')->call('next')->call('next')->call('next')->assertSet('step', 6)
        ->call('createSite')->assertSet('done.host', 'nha-khoa.platform.test');
    expect(AuditLog::query()->where('action', 'provisioning.site.limit_overridden')->count())->toBe(1);
});

it('finds the address of a customer\'s first website by its platform subdomain, whichever domain is primary', function (): void {
    scwSite($this->customer, 'first.platform.test');
    $site = Site::query()->where('tenant_id', $this->customer->id)->sole();
    Domain::query()->where('hostname', 'first.platform.test')->update(['is_primary' => false]);
    Domain::query()->create(['site_id' => $site->id, 'hostname' => 'www.anvinh-example.vn', 'kind' => 'custom', 'is_primary' => true, 'verified_at' => now()]);

    expect(HostnameRegistry::firstSiteHost($this->customer->id))->toBe('first.platform.test');
});

it('lets another customer be picked when the customer of a stopped run is removed', function (): void {
    $other = Tenant::query()->create(['name' => 'Công ty Khác']);
    $fail = true;
    scwFailModules($fail);
    $wizard = scwFilled(scwStaff('super_admin'), $this->customer)->call('createSite')
        ->assertSet('stoppedHost', 'nha-khoa.platform.test');
    $fail = false;
    $this->customer->delete();

    $wizard->call('pickCustomer', $other->ulid)->assertSet('stoppedHost', '')->assertSet('kh', $other->ulid)
        ->set('sub', 'nha-khoa-khac')->assertSet('sub', 'nha-khoa-khac')
        ->call('retry')->assertSet('done.host', 'nha-khoa-khac.platform.test');
    expect(Site::query()->where('tenant_id', $other->id)->count())->toBe(1);
});
