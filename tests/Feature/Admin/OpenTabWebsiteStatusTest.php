<?php

use App\Modules\Admin\Http\Middleware\ResumePausedSite;
use App\Modules\Admin\Livewire\AcceptInvitation;
use App\Modules\Admin\Livewire\Account;
use App\Modules\Admin\Livewire\AdvancedSettings;
use App\Modules\Admin\Livewire\Dashboard;
use App\Modules\Admin\Livewire\ForgotPassword;
use App\Modules\Admin\Livewire\Login;
use App\Modules\Admin\Livewire\NotMe;
use App\Modules\Admin\Livewire\ResetPassword;
use App\Modules\Admin\Support\SupportSignIn;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Billing\Actions\PauseIdleTrialSites;
use App\Modules\Billing\Support\TrialClaimKind;
use App\Modules\Billing\Support\TrialClaims;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Http\Middleware\EnsureSiteActive;
use App\Modules\Tenancy\Models\Plan;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Models\SiteSetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleComponents\CorruptComponentPayloadException;

/*
 * A page of a website's admin opened while the website was open, and used after it stopped being open:
 * the update it sends (/livewire/update, over HTTP as its script does) is answered by the same rule as
 * opening that page, and what it asked for is not done. The pages that stay open on such a website keep
 * their updates; the platform console has no website to ask about.
 */

const OT_UA = 'Mozilla/5.0 (support desk)';

beforeEach(function (): void {
    config(['tenancy.assert' => 'strict']);
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate site_notifications, users, site_settings, platform_settings, audit_logs restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    Cache::flush();
    app()->setLocale('vi');
    Notification::fake();
    Mail::fake();
});

afterEach(function (): void {
    Livewire::flushState();
    DB::connection('pgsql_admin')->statement('truncate site_settings, trial_claims, trial_claim_keys restart identity cascade');
    seedTenancy();
    deleteAllPlans();
});

/** A fresh user holding the built-in role $name on website 1. */
function otMember(string $name): User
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

    return $user;
}

/** A platform operator holding $role, with the authenticator app the console asks for. */
function otStaff(string $role): User
{
    $user = User::factory()->create(['name' => 'Staff '.$role, 'two_factor_confirmed_at' => now()]);
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
    app(PlatformAccess::class)->forgetMemo();

    return $user;
}

function otStatus(string $status): void
{
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => $status]);
}

function otStatusNow(): string
{
    return (string) DB::connection('pgsql_admin')->table('sites')->where('id', 1)->value('status');
}

/**
 * Open the page at $url and keep the snapshot of its $component, as an open tab does.
 *
 * @param  class-string  $component
 */
function otOpen(object $test, string $url, string $component): string
{
    Livewire::flushState(); // each request of a worker starts so (Octane's PrepareLivewireForNextOperation)
    $html = (string) $test->get($url)->assertOk()->getContent();
    preg_match_all('/wire:snapshot="([^"]*)"/', $html, $found);
    foreach ($found[1] as $raw) {
        $snapshot = html_entity_decode($raw, ENT_QUOTES);
        if (json_decode($snapshot, true)['memo']['name'] === app('livewire.finder')->normalizeName($component)) {
            return $snapshot;
        }
    }

    throw new RuntimeException("No {$component} on {$url}");
}

/**
 * The update an open tab sends: $methods called on the component of each snapshot.
 *
 * @param  list<string>  $snapshots
 * @param  list<string>  $methods
 */
function otSend(object $test, array $snapshots, array $methods = ['$refresh'], string $host = 'a.test'): TestResponse
{
    Livewire::flushState();

    return $test->postJson("http://{$host}/livewire/update", ['components' => array_map(fn (string $snapshot): array => [
        'snapshot' => $snapshot, 'updates' => [],
        'calls' => array_map(fn (string $method): array => ['method' => $method, 'params' => [], 'metadata' => []], $methods),
    ], $snapshots)], ['X-Livewire' => '1']);
}

function otSavedSettings(): int
{
    return app(Tenancy::class)->enter(1, fn (): int => SiteSetting::query()->where('group_name', 'admin_access')->count());
}

/** @return list<string> the statements $do runs that read a website's status */
function otStatusReads(Closure $do): array
{
    $reads = [];
    $on = true;
    DB::listen(function ($query) use (&$reads, &$on): void {
        if ($on && str_starts_with($query->sql, 'select "status" from "sites"')) {
            $reads[] = $query->sql;
        }
    });
    $do();
    $on = false;

    return $reads;
}

// ── a website that is not open ───────────────────────────────────────────────────────────────

it('answers an open tab as opening its page would once the website is not open, and does nothing it asked', function (string $status): void {
    $this->actingAs(otMember('owner'));
    $tab = otOpen($this, 'http://a.test/admin/settings/advanced', AdvancedSettings::class);
    otStatus($status);

    $page = (string) $this->get('http://a.test/admin/settings/advanced')->assertForbidden()->getContent();
    $update = (string) otSend($this, [$tab], ['toggleIp', 'save'])->assertForbidden()->getContent();

    expect($page)->toContain('data-te-page="'.$status.'"')
        ->and($update)->toContain('data-te-page="'.$status.'"')
        ->and(otSavedSettings())->toBe(0)
        ->and(otStatusNow())->toBe($status);

    // the same update goes through once the website is open again: only its status held it
    otStatus('active');
    otSend($this, [$tab], ['toggleIp', 'save'])->assertOk();
    expect(otSavedSettings())->toBe(1);
})->with(['provisioning', 'suspended', 'archived']);

it('refuses an open tab of a paused trial and leaves it paused, until a page load of its owner or an admin opens it', function (string $role, bool $opens): void {
    $this->actingAs(otMember($role));
    $tab = otOpen($this, 'http://a.test/admin', Dashboard::class);
    otStatus('paused');

    expect((string) otSend($this, [$tab])->assertForbidden()->getContent())->toContain('data-te-page="suspended"')
        ->and(otStatusNow())->toBe('paused')
        ->and(session()->has('admin.site_reopened'))->toBeFalse()
        ->and(AuditLog::query()->where('action', 'billing.site.resumed')->count())->toBe(0);

    $this->get('http://a.test/admin')->assertStatus($opens ? 200 : 403);
    expect(otStatusNow())->toBe($opens ? 'active' : 'paused');
    otSend($this, [$tab])->assertStatus($opens ? 200 : 403);
})->with(['owner' => ['owner', true], 'admin' => ['admin', true], 'editor' => ['editor', false]]);

it('leaves a paused trial paused when an editor left open says its member is still there', function (string $address): void {
    $this->actingAs(otMember('owner'));
    otStatus('paused');

    $this->post("http://a.test/admin/{$address}", ['kind' => 'entry', 'ulid' => (string) Str::ulid()], ['Accept' => 'application/json'])->assertForbidden();

    expect(otStatusNow())->toBe('paused')
        ->and(AuditLog::query()->where('action', 'billing.site.resumed')->count())->toBe(0);
})->with(['edit-presence', 'edit-presence/leave']);

it('refuses an open tab of platform staff on a paused trial', function (): void {
    $this->actingAs(otStaff('super_admin'));
    $tab = otOpen($this, 'http://a.test/admin', Dashboard::class);
    otSend($this, [$tab])->assertOk();
    otStatus('paused');

    otSend($this, [$tab])->assertForbidden();
    expect(otStatusNow())->toBe('paused');
});

it('ends a support session whose open tab sends an update once the trial is paused', function (): void {
    $owner = otMember('owner');
    $token = app(SupportSignIn::class)->issue(otStaff('support'), Site::query()->findOrFail(1), $owner, 'Khách nhờ sửa trang chủ', 30, OT_UA);
    $this->withHeader('User-Agent', OT_UA)->get("http://a.test/admin/support/enter?token={$token}")->assertStatus(303);
    $tab = otOpen($this, 'http://a.test/admin', Dashboard::class);
    otSend($this, [$tab])->assertOk();
    otStatus('paused');

    otSend($this, [$tab])->assertForbidden();

    $this->assertGuest();
    expect(otStatusNow())->toBe('paused')
        ->and(AuditLog::query()->where('action', 'support.session.ended')->sole()->meta)->toBe(['why' => 'site_inactive']);
});

// ── the pages that stay open ─────────────────────────────────────────────────────────────────

it('keeps the sign-in pages working on a paused trial, and on no other website that is not open', function (string $path, string $component): void {
    otStatus('paused');
    $tab = otOpen($this, 'http://a.test'.$path, $component);
    otSend($this, [$tab])->assertOk();
    expect(otStatusNow())->toBe('paused');

    foreach (['provisioning', 'suspended', 'archived'] as $status) {
        otStatus($status);
        otSend($this, [$tab])->assertForbidden();
    }
})->with([
    'sign in' => ['/admin/login', Login::class],
    'forgotten password' => ['/admin/forgot-password', ForgotPassword::class],
]);

it('keeps the account recovery pages working whatever the website\'s status', function (string $path, string $component): void {
    $tab = otOpen($this, 'http://a.test'.$path, $component);

    foreach (['paused', 'provisioning', 'suspended', 'archived'] as $status) {
        otStatus($status);
        otSend($this, [$tab])->assertOk();
    }
})->with([
    '«Không phải tôi»' => ['/admin/email/not-me', NotMe::class],
    '«Đặt mật khẩu mới»' => ['/admin/reset-password', ResetPassword::class],
]);

it('shuts the invitation page on a paused trial too, as opening it does', function (): void {
    $url = 'http://a.test/admin/invitations/'.str_repeat('x', 64);
    $tab = otOpen($this, $url, AcceptInvitation::class);
    otSend($this, [$tab])->assertOk();
    otStatus('paused');

    $this->get($url)->assertForbidden();
    otSend($this, [$tab])->assertForbidden();
});

it('leaves the platform console alone', function (): void {
    $host = (string) config('tenancy.platform_host');
    otStatus('suspended');

    $guest = otOpen($this, "http://{$host}/login", Login::class);
    expect(otStatusReads(fn () => otSend($this, [$guest], host: $host)->assertOk()))->toBe([]);

    $this->actingAs(otStaff('super_admin'));
    $tab = otOpen($this, "http://{$host}/account", Account::class);
    expect(otStatusReads(fn () => otSend($this, [$tab], host: $host)->assertOk()))->toBe([]);
});

// ── which page an update belongs to ──────────────────────────────────────────────────────────

it('refuses a tab that names a page without the check as its own', function (): void {
    config(['app.debug' => false]); // Livewire answers a broken checksum with its own status, as in production
    $recovery = json_decode(otOpen($this, 'http://a.test/admin/email/not-me', NotMe::class), true);
    $this->actingAs(otMember('owner'));
    $tab = json_decode(otOpen($this, 'http://a.test/admin/settings/advanced', AdvancedSettings::class), true);
    otStatus('suspended');
    foreach (['path', 'method', 'route'] as $key) {
        $tab['memo'][$key] = $recovery['memo'][$key];
    }

    $answer = otSend($this, [(string) json_encode($tab)], ['toggleIp', 'save']);

    expect($answer->exception)->toBeInstanceOf(CorruptComponentPayloadException::class)
        ->and($answer->status())->toBe(419)
        ->and(otSavedSettings())->toBe(0);
});

it('judges each component of an update by its own page, in any order', function (): void {
    $recovery = otOpen($this, 'http://a.test/admin/email/not-me', NotMe::class);
    $this->actingAs(otMember('owner'));
    $tab = otOpen($this, 'http://a.test/admin/settings/advanced', AdvancedSettings::class);
    otStatus('suspended');

    otSend($this, [$tab, $recovery])->assertForbidden();
    otSend($this, [$recovery, $tab])->assertForbidden();
    otSend($this, [$recovery])->assertOk();
    expect(otSavedSettings())->toBe(0);
});

// ── the query budget ─────────────────────────────────────────────────────────────────────────

it('costs an update one lookup of the website by its key, however many components it carries', function (): void {
    $this->actingAs(otMember('owner'));
    $tab = otOpen($this, 'http://a.test/admin', Dashboard::class);
    $send = fn (int $components): Closure => fn () => otSend($this, array_fill(0, $components, $tab))->assertOk();
    $send(1)(); // the caches fill
    $send(1)();

    $with = countQueries($send(1));
    $reads = [count(otStatusReads($send(1))), count(otStatusReads($send(3)))];

    $kept = Livewire::getPersistentMiddleware();
    try {
        Livewire::setPersistentMiddleware(array_values(array_diff($kept, [EnsureSiteActive::class, ResumePausedSite::class])));
        $without = countQueries($send(1));
        $before = [count(otStatusReads($send(1))), count(otStatusReads($send(3)))];
    } finally {
        Livewire::setPersistentMiddleware($kept);
    }

    expect($with)->toBe($without + 1)
        ->and($reads)->toBe([$before[0] + 1, $before[1] + 1]);
});

// ── who reads the refusal: the page's own box ────────────────────────────────────────────────

/** Website 1 paused for being left idle, with that pause on record. */
function otPauseIdle(): void
{
    otStatus('paused');
    app(Tenancy::class)->enter(1, fn () => Audit::recordOrFail(PauseIdleTrialSites::AUDIT, ['site_id' => 1, 'meta' => ['days' => 30]]));
}

it('names to an open tab who reads the refusal of an idle paused trial, and writes nothing', function (string $role, string $reader): void {
    $this->actingAs(otMember($role));
    $tab = otOpen($this, 'http://a.test/admin', Dashboard::class);
    otPauseIdle();
    $audits = AuditLog::query()->count();

    otSend($this, [$tab])->assertForbidden()->assertHeader('X-Bs-Site-Closed', $reader);

    expect(otStatusNow())->toBe('paused')
        ->and(AuditLog::query()->count())->toBe($audits);
})->with(['owner' => ['owner', 'owner'], 'admin' => ['admin', 'owner'], 'editor' => ['editor', 'member']]);

it('says «closed» for a paused trial whose record does not say it was left idle', function (): void {
    $this->actingAs(otMember('owner'));
    $tab = otOpen($this, 'http://a.test/admin', Dashboard::class);
    otStatus('paused');

    otSend($this, [$tab])->assertForbidden()->assertHeader('X-Bs-Site-Closed', 'closed');
});

it('says «closed» to platform staff and to an ended support session', function (): void {
    $owner = otMember('owner');
    $this->actingAs(otStaff('super_admin'));
    $tab = otOpen($this, 'http://a.test/admin', Dashboard::class);
    otPauseIdle();
    otSend($this, [$tab])->assertForbidden()->assertHeader('X-Bs-Site-Closed', 'closed');

    otStatus('active');
    $token = app(SupportSignIn::class)->issue(otStaff('support'), Site::query()->findOrFail(1), $owner, 'Khách nhờ sửa trang chủ', 30, OT_UA);
    $this->withHeader('User-Agent', OT_UA)->get("http://a.test/admin/support/enter?token={$token}")->assertStatus(303);
    $supported = otOpen($this, 'http://a.test/admin', Dashboard::class);
    otPauseIdle();
    otSend($this, [$supported])->assertForbidden()->assertHeader('X-Bs-Site-Closed', 'closed');
    $this->assertGuest();
});

it('tells an editor’s «I am here» that the website closed when that ends a support session, and a member’s nothing', function (): void {
    $owner = otMember('owner');
    $beat = fn (): TestResponse => $this->post('http://a.test/admin/edit-presence', ['kind' => 'entry', 'ulid' => (string) Str::ulid()], ['Accept' => 'application/json']);
    $token = app(SupportSignIn::class)->issue(otStaff('support'), Site::query()->findOrFail(1), $owner, 'Khách nhờ sửa trang chủ', 30, OT_UA);
    $this->withHeader('User-Agent', OT_UA)->get("http://a.test/admin/support/enter?token={$token}")->assertStatus(303);
    $beat()->assertHeaderMissing('X-Bs-Site-Closed');
    otPauseIdle();
    $beat()->assertForbidden()->assertHeader('X-Bs-Site-Closed', 'closed');
    $this->assertGuest();

    $this->actingAs($owner);
    $beat()->assertForbidden()->assertHeaderMissing('X-Bs-Site-Closed');
    $this->assertAuthenticated();
    expect(otStatusNow())->toBe('paused');
});

it('names no reader when a support session ends for another reason than the website', function (): void {
    $token = app(SupportSignIn::class)->issue(otStaff('support'), Site::query()->findOrFail(1), otMember('owner'), 'Khách nhờ sửa trang chủ', 30, OT_UA);
    $this->withHeader('User-Agent', OT_UA)->get("http://a.test/admin/support/enter?token={$token}")->assertStatus(303);
    $tab = otOpen($this, 'http://a.test/admin', Dashboard::class);
    $this->travel(31)->minutes();

    otSend($this, [$tab])->assertForbidden()->assertHeaderMissing('X-Bs-Site-Closed');
    $this->assertGuest();
});

it('says «closed» for a website suspended, archived or being set up', function (string $status): void {
    $this->actingAs(otMember('owner'));
    $tab = otOpen($this, 'http://a.test/admin', Dashboard::class);
    otStatus($status);

    otSend($this, [$tab])->assertForbidden()->assertHeader('X-Bs-Site-Closed', 'closed');
})->with(['provisioning', 'suspended', 'archived']);

/** Customer T1 on the free plan, $owner the person its trial is judged for, and a key to check trials with. */
function otTrial(User $owner): void
{
    config(['billing.trial_claim_keys' => ['current' => ['version' => 1, 'key' => 'base64:'.base64_encode(str_repeat('a', 32))], 'previous' => ['version' => 0, 'key' => '']]]);
    $plan = Plan::query()->create(['key' => 'ot-'.strtolower((string) Str::ulid()), 'name' => 'Dùng thử', 'is_active' => true, 'sort_order' => 1, 'is_free' => true]);
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['plan_id' => $plan->id, 'owner_user_id' => $owner->id]);
}

/** Website B handed to another customer, so that website A is the only one of customer T1. */
function otOtherCustomer(): void
{
    $admin = DB::connection('pgsql_admin');
    $other = (int) $admin->table('tenants')->insertGetId(['ulid' => 'TENANT0000000000000000002', 'name' => 'T2', 'settings' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    $admin->table('sites')->where('id', 2)->update(['tenant_id' => $other]);
}

function otClaims(): int
{
    return (int) DB::connection('pgsql_admin')->table('trial_claims')->count();
}

it('says «hold» to an owner or an admin whom the trial would not let open the website, as the full page does', function (string $why, string $role, bool $idle): void {
    $owner = otMember('owner');
    $this->actingAs($role === 'owner' ? $owner : otMember($role));
    $tab = otOpen($this, 'http://a.test/admin', Dashboard::class);
    otTrial($owner);
    if ($why === 'trial used elsewhere') {
        otOtherCustomer();
        expect(DB::transaction(fn (): bool => app(TrialClaims::class)->claim(TrialClaimKind::Email, $owner->email, 2, true)))->toBeTrue();
    } // else website B, unpaid and open, takes the only place
    $idle ? otPauseIdle() : otStatus('paused'); // its words say nothing of idleness, so the record of the pause is no matter
    $claims = otClaims();

    otSend($this, [$tab])->assertForbidden()->assertHeader('X-Bs-Site-Closed', 'hold');

    expect(otStatusNow())->toBe('paused')
        ->and(otClaims())->toBe($claims);
    $this->get('http://a.test/admin')->assertForbidden()->assertSee('data-te-page="paused-trial"', false);
})->with(['over the limit', 'trial used elsewhere'])->with(['owner', 'admin'])->with(['left idle' => true, 'no record of why' => false]);

it('tells another member of the same website to ask, and platform staff nothing of its trial', function (): void {
    $owner = otMember('owner');
    otTrial($owner); // website B, unpaid and open, takes the only place
    $editor = otMember('editor');
    $this->actingAs($editor);
    $tab = otOpen($this, 'http://a.test/admin', Dashboard::class);
    otPauseIdle();
    otSend($this, [$tab])->assertForbidden()->assertHeader('X-Bs-Site-Closed', 'member');
    $this->get('http://a.test/admin')->assertForbidden()->assertSee('data-te-page="paused-member"', false);

    otStatus('active');
    $this->actingAs(otStaff('super_admin'));
    $tab = otOpen($this, 'http://a.test/admin', Dashboard::class);
    otPauseIdle();
    otSend($this, [$tab])->assertForbidden()->assertHeader('X-Bs-Site-Closed', 'closed');
    $this->get('http://a.test/admin')->assertForbidden()->assertSee('data-te-page="suspended"', false);
});

it('says «closed» to an owner whose trial cannot be judged', function (): void {
    $owner = otMember('owner');
    $this->actingAs($owner);
    $tab = otOpen($this, 'http://a.test/admin', Dashboard::class);
    otTrial($owner);
    otOtherCustomer();
    // a verified trial is on record, and the key to look it up with is missing
    expect(DB::transaction(fn (): bool => app(TrialClaims::class)->claim(TrialClaimKind::Email, $owner->email, 2, true)))->toBeTrue();
    config(['billing.trial_claim_keys' => ['current' => ['version' => 1, 'key' => ''], 'previous' => ['version' => 0, 'key' => '']]]);
    otPauseIdle();

    otSend($this, [$tab])->assertForbidden()->assertHeader('X-Bs-Site-Closed', 'closed');
    $this->get('http://a.test/admin')->assertForbidden()->assertSee('data-te-page="paused-failed"', false);
});

it('leaves no trial claim behind when it tells an owner that loading a page opens the website', function (): void {
    $owner = otMember('owner');
    $this->actingAs($owner);
    $tab = otOpen($this, 'http://a.test/admin', Dashboard::class);
    otTrial($owner);
    otOtherCustomer();
    otPauseIdle();

    otSend($this, [$tab])->assertForbidden()->assertHeader('X-Bs-Site-Closed', 'owner');
    expect(otClaims())->toBe(0);

    // the same judgement does record one when a page load really opens the website
    $this->get('http://a.test/admin')->assertOk();
    expect(otClaims())->toBeGreaterThan(0);
});

it('says «closed» to a person removed from the website whose tab was left open', function (): void {
    $editor = otMember('editor');
    $this->actingAs($editor);
    $tab = otOpen($this, 'http://a.test/admin', Dashboard::class);
    DB::connection('pgsql_admin')->table('model_has_roles')->where('model_id', $editor->id)->delete();
    otPauseIdle();

    otSend($this, [$tab])->assertForbidden()->assertHeader('X-Bs-Site-Closed', 'closed');
});

it('names no reader on a page load or on another refusal', function (): void {
    $this->actingAs(otMember('editor'));
    $this->get('http://a.test/admin/settings/advanced')->assertForbidden()->assertHeaderMissing('X-Bs-Site-Closed');
    otPauseIdle();
    $this->get('http://a.test/admin')->assertForbidden()->assertHeaderMissing('X-Bs-Site-Closed');
});

it('draws the paused-website box in the admin frame', function (): void {
    $this->actingAs(otMember('owner'));

    $html = (string) $this->get('http://a.test/admin')->assertOk()->getContent();

    expect($html)->toContain('x-data="bsSiteClosed"');
    foreach (['owner', 'hold', 'member'] as $reader) {
        expect($html)->toContain(e(__("errors.stale.line_{$reader}")))->toContain(e(__("errors.stale.strip_{$reader}")));
    }
});
