<?php

use App\Modules\Admin\Http\Middleware\EnforceSupportSession;
use App\Modules\Admin\Livewire\AdvancedSettings;
use App\Modules\Admin\Notifications\SupportSignInNotification;
use App\Modules\Admin\Support\FirstHints;
use App\Modules\Admin\Support\SettingsRepository;
use App\Modules\Admin\Support\SignedInDevices;
use App\Modules\Admin\Support\SupportAccess;
use App\Modules\Admin\Support\SupportSignIn;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Identity\Support\UserPreferences;
use App\Modules\Rbac\Actions\AcceptInvitation as AcceptInvitationAction;
use App\Modules\Rbac\Actions\AssignRole;
use App\Modules\Rbac\Actions\CreateCustomRole;
use App\Modules\Rbac\Actions\DeleteCustomRole;
use App\Modules\Rbac\Actions\InviteMember;
use App\Modules\Rbac\Actions\RestoreCustomRole;
use App\Modules\Rbac\Actions\RevokeInvitation;
use App\Modules\Rbac\Actions\RevokeRole;
use App\Modules\Rbac\Actions\UpdateCustomRole;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Models\Invitation;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\Site;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
 * Support sign-in (design.md v2.33–v2.34): platform staff enter a website's admin AS one of its
 * members — only with the permission, only while the owner allows it, for a stated reason and a
 * fixed time — through a single-use link bound to the site and the browser. Inside, the member's
 * own limits apply, account and membership changes are locked, every audit row names the staff
 * member behind the account, and the website's owners are told.
 */

const SUPPORT_UA = 'Mozilla/5.0 (support desk)';

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate site_notifications, users, site_settings, platform_settings, audit_logs restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    Notification::fake();
    Mail::fake();
});

/** A fresh user holding the corporate role template $name in $site. */
function supportMember(int $site, string $name): User
{
    $tpl = PermissionRegistry::tenantRoleTemplates('corporate')[$name];
    $perms = $tpl['permissions'] === '*' ? PermissionRegistry::TENANT_PERMISSIONS : $tpl['permissions'];
    $user = User::factory()->create();

    app(Tenancy::class)->enter($site, function () use ($name, $tpl, $perms, $user): void {
        $role = Role::findOrCreate($name, PermissionRegistry::GUARD);
        $role->forceFill(['level' => $tpl['level'], 'is_system' => true])->save();
        $role->syncPermissions($perms);
        $user->assignRole($role);
    });
    app(TeamContext::class)->forget();

    return $user;
}

/** A platform operator holding $role (support · billing · super_admin). */
function platformStaff(string $role): User
{
    $user = User::factory()->create(['name' => 'Staff '.$role]);
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
    app(PlatformAccess::class)->forgetMemo();

    return $user;
}

function siteA(): Site
{
    return Site::query()->findOrFail(1);
}

/** A sign-in link token for $member of site A, issued by $staff from the support desk browser. */
function supportToken(User $staff, User $member, int $minutes = 30): string
{
    return app(SupportSignIn::class)->issue($staff, siteA(), $member, 'Khách nhờ sửa trang chủ', $minutes, SUPPORT_UA);
}

/** Enter site A's admin with $token from the support desk browser. */
function enterSupport(mixed $test, string $token, string $host = 'a.test', string $ua = SUPPORT_UA): mixed
{
    return $test->withHeader('User-Agent', $ua)->get("http://{$host}/admin/support/enter?token={$token}");
}

/** @return list<string> audit actions, oldest first */
function supportAudit(): array
{
    return AuditLog::query()->orderBy('id')->pluck('action')->all();
}

/** Where website $site sends the support desk's browser back: the console, with what went wrong and which website. */
function supportBack(string $code, int $site = 1): string
{
    return route('platform.support.back', ['e' => $code, 's' => Site::query()->findOrFail($site)->ulid]);
}

// ── entering ────────────────────────────────────────────────────────────────────────

it('signs the staff member in as the chosen member, on record, and tells the owners', function (): void {
    $owner = supportMember(1, 'owner');
    $editor = supportMember(1, 'editor');
    $staff = platformStaff('support');

    enterSupport($this, supportToken($staff, $editor))
        ->assertStatus(303)
        ->assertRedirect(route('admin.dashboard'));

    $this->assertAuthenticatedAs($editor);
    expect(session('signed_in_host'))->toBe('a.test');

    $entered = AuditLog::query()->where('action', 'support.session.entered')->sole();
    expect($entered->actor_id)->toBe($editor->getKey())
        ->and($entered->impersonator_id)->toBe($staff->getKey())
        ->and($entered->impersonator_label)->toBe('Staff support')
        ->and($entered->site_id)->toBe(1)
        ->and(supportAudit())->toBe(['support.session.issued', 'support.session.entered'])
        ->and(supportAudit())->not->toContain('auth.login.succeeded');

    Notification::assertSentTo($owner, SupportSignInNotification::class);
    Notification::assertNotSentTo($editor, SupportSignInNotification::class);
});

it('names the staff member and the platform in the owner notice', function (): void {
    $owner = supportMember(1, 'owner');
    config(['admin.brand.name' => 'Nền tảng X']);

    $notice = new SupportSignInNotification('Staff support', $owner->name, 'Sửa menu', '30/09/2026 21:00');
    $row = $notice->toSiteDatabase($owner);

    expect($row['kind'])->toBe('security.support_sign_in')
        ->and(__('notifications.security.support_sign_in', $row['data']))
        ->toContain('Staff support')->toContain('Nền tảng X')->toContain('Sửa menu')->not->toContain(':platform');
});

it('stores no name for a staff member without one, so each reader reads the words in their own language', function (): void {
    $owner = supportMember(1, 'owner');
    $staff = platformStaff('support');
    $staff->forceFill(['name' => ' '])->save();

    enterSupport($this, supportToken($staff, supportMember(1, 'editor')))->assertStatus(303);

    Notification::assertSentTo($owner, SupportSignInNotification::class,
        fn (SupportSignInNotification $notice): bool => $notice->toSiteDatabase($owner)['data']['staff'] === '');
});

it('lets each link work once, within a minute, in the browser it was made for, on its own site', function (string $case): void {
    $owner = supportMember(1, 'owner');
    $staff = platformStaff('support');
    $token = supportToken($staff, $owner);

    match ($case) {
        'used twice' => (function () use ($token): void {
            enterSupport($this, $token)->assertStatus(303);
            auth()->logout();
            $this->flushSession();
            enterSupport($this, $token)->assertRedirect(supportBack('link_invalid'));
        })(),
        'too late' => (function () use ($token): void {
            $this->travel(61)->seconds();
            enterSupport($this, $token)->assertRedirect(supportBack('link_invalid'));
        })(),
        'another browser' => enterSupport($this, $token, ua: 'Mozilla/5.0 (someone else)')->assertRedirect(supportBack('link_invalid')),
        'another site' => enterSupport($this, $token, host: 'b.test')->assertRedirect(supportBack('link_invalid', 2)),
    };

    if ($case !== 'used twice') {
        $this->assertGuest();
    }
})->with(['used twice', 'too late', 'another browser', 'another site']);

it('keeps the console\'s address from an address with no token: it goes to the website\'s sign-in page', function (string $url): void {
    supportMember(1, 'owner');

    $this->get($url)->assertRedirect(route('admin.login'))->assertSessionHasErrors('email');
    $this->assertGuest();
})->with([
    'no token' => 'http://a.test/admin/support/enter',
    'an empty token' => 'http://a.test/admin/support/enter?token=',
    'a token that is not text' => 'http://a.test/admin/support/enter?token[]=x',
]);

it('keeps the console\'s address off a customer\'s own domain: a refused link there goes to the website\'s sign-in page', function (): void {
    $owner = supportMember(1, 'owner');
    $token = supportToken(platformStaff('support'), $owner);
    DB::connection('pgsql_admin')->table('domains')->insert([
        'site_id' => 1, 'hostname' => 'congty-a.test', 'kind' => 'custom', 'is_primary' => false, 'is_redirect' => false,
        'verified_at' => now(), 'ssl_status' => 'active', 'created_at' => now(), 'updated_at' => now(),
    ]);

    foreach (['http://congty-a.test/admin/support/enter', 'http://congty-a.test/admin/support/enter?token=not-a-token'] as $url) {
        $this->get($url)->assertRedirect(route('admin.login'))->assertSessionHasErrors('email');
    }
    $this->assertGuest();
    // the link itself is untouched by this and still opens the session on the platform subdomain
    enterSupport($this, $token)->assertStatus(303);
});

it('ends a session on a customer\'s own domain with the website\'s sign-in page, never the console\'s address', function (): void {
    $owner = supportMember(1, 'owner');
    DB::connection('pgsql_admin')->table('domains')->insert([
        'site_id' => 1, 'hostname' => 'congty-a.test', 'kind' => 'custom', 'is_primary' => false, 'is_redirect' => false,
        'verified_at' => now(), 'ssl_status' => 'active', 'created_at' => now(), 'updated_at' => now(),
    ]);
    enterSupport($this, supportToken(platformStaff('support'), $owner, 15), host: 'congty-a.test')->assertStatus(303);

    $this->travel(16)->minutes();

    $this->get('http://congty-a.test/admin')->assertRedirect(route('admin.login'))
        ->assertSessionHas('status', __('admin.support.ended'));
    $this->assertGuest();
    expect(AuditLog::query()->where('action', 'support.session.ended')->sole()->meta)->toBe(['why' => 'expired']);
});

it('replaces a session the browser already had on the site host', function (): void {
    $owner = supportMember(1, 'owner');
    $viewer = supportMember(1, 'viewer');
    $staff = platformStaff('support');

    $this->actingAs($viewer);
    enterSupport($this, supportToken($staff, $owner))->assertStatus(303);

    $this->assertAuthenticatedAs($owner);
});

// ── who may issue, for whom ─────────────────────────────────────────────────────────

it('lets support and super_admin issue a link, not billing', function (string $role, bool $allowed): void {
    $owner = supportMember(1, 'owner');
    $staff = platformStaff($role);

    $issue = fn (): string => supportToken($staff, $owner);

    $allowed ? expect($issue())->toBeString()->toHaveLength(48)
        : expect($issue)->toThrow(AuthorizationException::class);
})->with([
    'support' => ['support', true],
    'super_admin' => ['super_admin', true],
    'billing' => ['billing', false],
]);

it('refuses a member who is the staff member, platform staff, or not on the site', function (string $case): void {
    $staff = platformStaff('support');
    $target = match ($case) {
        'themselves' => $staff,
        'platform staff' => tap(platformStaff('billing'), fn (User $u) => app(Tenancy::class)->enter(1, fn () => grantRole($u, 'owner', PermissionRegistry::TENANT_PERMISSIONS))),
        'another site' => supportMember(2, 'owner'),
        'no role' => User::factory()->create(),
    };
    app(TeamContext::class)->forget();

    expect(fn () => supportToken($staff, $target))->toThrow(ValidationException::class);
})->with(['themselves', 'platform staff', 'another site', 'no role']);

it('asks for a reason and one of the fixed durations', function (string $reason, int $minutes): void {
    $owner = supportMember(1, 'owner');
    $staff = platformStaff('support');

    expect(fn () => app(SupportSignIn::class)->issue($staff, siteA(), $owner, $reason, $minutes, SUPPORT_UA))
        ->toThrow(ValidationException::class);
})->with([
    'no reason' => ['  ', 30],
    'odd duration' => ['Sửa menu', 45],
]);

it('refuses a link while the owner has turned support sign-in off', function (): void {
    $owner = supportMember(1, 'owner');
    $staff = platformStaff('support');
    app(Tenancy::class)->enter(1, fn () => app(SupportAccess::class)->set($owner, false));

    expect(fn () => supportToken($staff, $owner))->toThrow(ValidationException::class);
});

it('refuses a link to a site that is not active', function (): void {
    $owner = supportMember(1, 'owner');
    $staff = platformStaff('support');
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => 'suspended']);

    expect(fn () => supportToken($staff, $owner))->toThrow(ValidationException::class);
});

// a website paused in the link's minute answers with its own paused page (site.active runs first)
it('sends a refused link back to the console, saying why', function (string $case, string $code): void {
    $owner = supportMember(1, 'owner');
    $editor = supportMember(1, 'editor');
    $staff = platformStaff('support');
    $token = supportToken($staff, $editor);

    match ($case) {
        'switched off' => app(Tenancy::class)->enter(1, fn () => app(SupportAccess::class)->set($owner, false)),
        'member removed' => app(Tenancy::class)->enter(1, fn () => $editor->roles()->detach()),
        'right lost' => (function () use ($staff): void {
            app(PlatformAccess::class)->onPlatform(fn () => $staff->removeRole('support'));
            app(PlatformAccess::class)->forgetMemo();
        })(),
    };
    app(TeamContext::class)->forget();

    enterSupport($this, $token)->assertRedirect(supportBack($code));
    $this->assertGuest();
    expect(AuditLog::query()->where('action', 'support.session.entered')->exists())->toBeFalse();
})->with([
    'switched off' => ['switched off', 'switched_off'],
    'member removed' => ['member removed', 'member_invalid'],
    'right lost' => ['right lost', 'link_invalid'],
]);

it('tells SupportSignIn::assertTarget\'s callers apart: the site is off, the owner switched it off, the member is wrong', function (): void {
    $owner = supportMember(1, 'owner');
    $staff = platformStaff('support');
    $signIn = app(SupportSignIn::class);
    $why = fn (User $member): ?string => app(Tenancy::class)->enter(1, fn () => $signIn->refusal($staff, $member));

    expect($why($owner))->toBeNull()
        ->and($why($staff))->toBe('member_invalid');

    app(Tenancy::class)->enter(1, fn () => app(SupportAccess::class)->set($owner, false));
    expect($why($owner))->toBe('switched_off');

    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => 'suspended']);
    expect($why($owner))->toBe('site_inactive');
});

// ── inside the session ──────────────────────────────────────────────────────────────

it('ends the session when its time is up, on pages and on Livewire updates', function (string $via): void {
    $owner = supportMember(1, 'owner');
    enterSupport($this, supportToken(platformStaff('support'), $owner, 15))->assertStatus(303);
    $this->get('http://a.test/admin')->assertOk();

    $this->travel(16)->minutes();

    $via === 'page'
        ? $this->get('http://a.test/admin')->assertRedirect(supportBack('ended'))
        : $this->withHeader('X-Livewire', '1')->post('http://a.test/livewire/update', [])->assertForbidden();

    $this->assertGuest();
    $ended = AuditLog::query()->where('action', 'support.session.ended')->sole();
    expect($ended->meta)->toBe(['why' => 'expired'])
        ->and($ended->support_session_ulid)->not->toBeNull()
        ->toBe(AuditLog::query()->where('action', 'support.session.entered')->sole()->support_session_ulid);
})->with(['page', 'livewire']);

it('ends the session in the page builder’s preview frame with the frame’s own page, which cannot follow a redirect', function (): void {
    $owner = supportMember(1, 'owner');
    enterSupport($this, supportToken(platformStaff('support'), $owner, 15))->assertStatus(303);

    $this->travel(16)->minutes();

    $html = (string) $this->withoutVite()->post('http://a.test/admin/content/01JZZZZZZZZZZZZZZZZZZZZZZZ/builder-preview', ['locale' => 'vi', 'blocks' => '[]', 'nonce' => str_repeat('ab', 16)])
        ->assertForbidden()->getContent();

    expect($html)->toContain('<meta name="bs-pb-error" content="403"')->toContain('<meta name="bs-pb" content="'.str_repeat('ab', 16).'">');
    $this->assertGuest();
});

it('ends the session at the next request once the owner turns support sign-in off', function (): void {
    $owner = supportMember(1, 'owner');
    enterSupport($this, supportToken(platformStaff('support'), $owner))->assertStatus(303);

    app(Tenancy::class)->enter(1, fn () => app(SettingsRepository::class)->put('support_access', 'config', ['enabled' => false]));

    $this->get('http://a.test/admin')->assertRedirect(supportBack('ended'));
    $this->assertGuest();
});

it('ends the session at the next request once the staff member loses the right', function (): void {
    $owner = supportMember(1, 'owner');
    $staff = platformStaff('support');
    enterSupport($this, supportToken($staff, $owner))->assertStatus(303);

    app(PlatformAccess::class)->onPlatform(fn () => $staff->removeRole('support'));
    app(PlatformAccess::class)->forgetMemo();

    $this->get('http://a.test/admin')->assertRedirect(supportBack('ended'));
    $this->assertGuest();
});

it('ends the session, on record, once the member is removed from the site, on pages and on Livewire updates', function (string $via, string $how): void {
    $owner = supportMember(1, 'owner');
    $editor = supportMember(1, 'editor');
    enterSupport($this, supportToken(platformStaff('support'), $editor))->assertStatus(303);
    $this->get('http://a.test/admin')->assertOk();

    // removed outright, or left only with a role that went to the trash or is another website's
    $admin = DB::connection('pgsql_admin');
    supportMember(2, 'owner');
    match ($how) {
        'removed' => app(Tenancy::class)->enter(1, fn () => $editor->roles()->detach()),
        'role in the trash' => $admin->table('roles')->where('site_id', 1)->where('name', 'editor')->update(['deleted_at' => now()]),
        'another website\'s role' => $admin->table('model_has_roles')->where(['site_id' => 1, 'model_id' => $editor->id])
            ->update(['role_id' => $admin->table('roles')->where('site_id', 2)->where('name', 'owner')->value('id')]),
    };
    app(TeamContext::class)->forget();

    $via === 'page'
        ? $this->get('http://a.test/admin')->assertRedirect(supportBack('ended'))
        : $this->withHeader('X-Livewire', '1')->post('http://a.test/livewire/update', [])->assertForbidden();

    $this->assertGuest();
    expect(AuditLog::query()->where('action', 'support.session.ended')->sole()->meta)->toBe(['why' => 'member_removed']);
})->with(['page', 'livewire'])->with(['removed', 'role in the trash', 'another website\'s role']);

it('fills the staff member into every audit row of the session, and nowhere else', function (): void {
    $owner = supportMember(1, 'owner');

    asMember($owner, true, fn () => Audit::record('cms.entry.updated'));
    asMember($owner, false, fn () => Audit::record('cms.entry.published'));

    $during = AuditLog::query()->where('action', 'cms.entry.updated')->sole();
    expect($during->actor_id)->toBe($owner->getKey())
        ->and($during->impersonator_label)->toBe('Staff support')
        ->and($during->impersonator_id)->not->toBeNull()
        ->and(AuditLog::query()->where('action', 'cms.entry.published')->value('impersonator_id'))->toBeNull();
});

it('keeps auditing where there is no session at all (queued jobs)', function (): void {
    Audit::record('media.variant.built');

    expect(AuditLog::query()->where('action', 'media.variant.built')->exists())->toBeTrue();
});

it('goes back to the console when the staff member leaves', function (): void {
    $owner = supportMember(1, 'owner');
    enterSupport($this, supportToken(platformStaff('support'), $owner))->assertStatus(303);

    $this->post('http://a.test/admin/support/leave')
        ->assertRedirect(route('platform.sites.show', ['ulid' => siteA()->ulid]));

    $this->assertGuest();
    expect(AuditLog::query()->where('action', 'support.session.ended')->value('meta'))->toBe(['why' => 'left']);
});

it('ends a live support session on record, on its own website, when the member is signed out from the user menu', function (): void {
    $owner = supportMember(1, 'owner');
    $staff = platformStaff('support');
    enterSupport($this, supportToken($staff, $owner))->assertStatus(303);
    $this->get('http://a.test/admin')->assertOk();
    // this device's entry, written for the support session
    $device = SignedInDevices::keyOf(session()->getId());
    expect(app(SignedInDevices::class)->exists($owner->getKey(), $device))->toBeTrue();

    $this->post('http://a.test/admin/logout')->assertRedirect(route('admin.login'));

    $this->assertGuest();
    expect(app(SignedInDevices::class)->exists($owner->getKey(), $device))->toBeFalse();
    $ended = AuditLog::query()->where('action', 'support.session.ended')->sole();
    expect($ended->meta)->toBe(['why' => 'logged_out'])
        ->and($ended->site_id)->toBe(1)
        ->and($ended->actor_id)->toBe($owner->getKey())
        ->and($ended->impersonator_id)->toBe($staff->getKey())
        ->and($ended->support_session_ulid)->not->toBeNull()
        ->toBe(AuditLog::query()->where('action', 'support.session.entered')->sole()->support_session_ulid);

    // the session is over: the admin asks for a sign-in again, and its end is not recorded twice
    $this->get('http://a.test/admin')->assertRedirect('http://a.test/admin/login');
    expect(AuditLog::query()->where('action', 'support.session.ended')->count())->toBe(1);
});

it('ties every row of one support session to one session code, from the link to the exit', function (): void {
    $owner = supportMember(1, 'owner');
    $staff = platformStaff('support');

    enterSupport($this, supportToken($staff, $owner))->assertStatus(303);
    $this->post('http://a.test/admin/support/leave');
    enterSupport($this, supportToken($staff, $owner))->assertStatus(303);

    $rows = AuditLog::query()->orderBy('id')->get(['action', 'support_session_ulid'])
        ->map(fn (AuditLog $row): array => [$row->action, $row->getAttribute('support_session_ulid')])->all();
    [$first, $second] = [$rows[0][1], $rows[3][1]];

    expect(array_column($rows, 0))->toBe(['support.session.issued', 'support.session.entered', 'support.session.ended', 'support.session.issued', 'support.session.entered'])
        ->and($first)->toMatch('/^[0-9A-HJKMNP-TV-Z]{26}$/')
        ->and(array_column(array_slice($rows, 0, 3), 1))->toBe([$first, $first, $first])
        ->and($second)->toMatch('/^[0-9A-HJKMNP-TV-Z]{26}$/')->not->toBe($first)
        ->and($rows[4][1])->toBe($second);
});

it('leaves the session code empty on rows written outside a support session', function (): void {
    $owner = supportMember(1, 'owner');

    asMember($owner, false, fn () => Audit::record('cms.entry.published'));
    Audit::record('media.variant.built');

    expect(AuditLog::query()->count())->toBe(2)
        ->and(AuditLog::query()->whereNotNull('support_session_ulid')->count())->toBe(0);
});

it('takes a session code from the caller only on the row that issues the link', function (): void {
    $owner = supportMember(1, 'owner');

    asMember($owner, false, fn () => Audit::record('cms.entry.published', ['support_session_ulid' => '01JBZ00000000000000000000A']));

    expect(AuditLog::query()->sole()->support_session_ulid)->toBeNull();
});

it('keeps the session\'s own code when a caller names another one inside a support session', function (): void {
    $owner = supportMember(1, 'owner');

    asMember($owner, true, fn () => Audit::record('cms.entry.published', ['support_session_ulid' => '01JBZ00000000000000000000A']), sessionUlid: '01JBZ00000000000000000000B');

    expect(AuditLog::query()->sole()->support_session_ulid)->toBe('01JBZ00000000000000000000B');
});

it('writes no session code, never an empty one, for a link issued before codes existed', function (): void {
    $owner = supportMember(1, 'owner');
    $token = supportToken(platformStaff('support'), $owner);
    $key = 'support-sign-in:'.hash('sha256', $token);
    $link = Cache::get($key);
    unset($link['session_ulid']);
    Cache::put($key, $link, SupportSignIn::TOKEN_TTL);

    enterSupport($this, $token)->assertStatus(303);

    expect(AuditLog::query()->where('action', 'support.session.entered')->sole()->getAttribute('support_session_ulid'))->toBeNull();
});

it('routes Livewire updates through the support-session check', function (): void {
    expect(Route::getRoutes()->getByName('livewire.update')->gatherMiddleware())
        ->toContain(EnforceSupportSession::class);
});

// ── locks ───────────────────────────────────────────────────────────────────────────

/** Run $action as $member of site 1 — inside a support session, or as the member themselves. */
function asMember(User $member, bool $support, Closure $action, int $site = 1, ?string $sessionUlid = null): mixed
{
    $session = app('session')->driver();
    $session->flush();
    request()->setLaravelSession($session);
    auth()->login($member);
    if ($support) {
        app(SupportSession::class)->start(platformStaff('support'), $member, $site, 'Kiểm tra', now()->addMinutes(30), $sessionUlid);
    }

    try {
        return app(Tenancy::class)->enter($site, $action);
    } finally {
        $session->flush();
        app(TeamContext::class)->forget();
    }
}

it('locks membership changes and the support switch during a support session', function (string $what): void {
    $owner = supportMember(1, 'owner');
    $editor = supportMember(1, 'editor');
    [$editorRole, $viewerRole] = app(Tenancy::class)->enter(1, fn (): array => [
        Role::findByName('editor', PermissionRegistry::GUARD),
        Role::findOrCreate('viewer', PermissionRegistry::GUARD),
    ]);

    $run = fn (bool $support): mixed => asMember($owner, $support, fn () => match ($what) {
        'invite a member' => app(InviteMember::class)->handle($owner, 'new@example.com', [$viewerRole]),
        'give a role' => app(AssignRole::class)->handle($owner, $editor, $editorRole),
        'take a role' => app(RevokeRole::class)->handle($owner, $editor, $editorRole),
        'the support switch' => app(SupportAccess::class)->set($owner, false),
    });

    expect(fn () => $run(true))->toThrow(AuthorizationException::class);
    expect(fn () => $run(false))->not->toThrow(Throwable::class);
})->with(['invite a member', 'give a role', 'take a role', 'the support switch']);

it('locks the social sign-in and mail sender screens during a support session', function (string $path): void {
    $owner = supportMember(1, 'owner');

    $this->actingAs($owner)->get("http://a.test{$path}")->assertOk();

    enterSupport($this, supportToken(platformStaff('support'), $owner))->assertStatus(303);
    $this->get("http://a.test{$path}")->assertForbidden();
})->with(['/admin/settings/social', '/admin/settings/email']);

it('opens the member\'s own account page read-only during a support session', function (): void {
    $owner = supportMember(1, 'owner');

    enterSupport($this, supportToken(platformStaff('support'), $owner))->assertStatus(303);
    $this->get('http://a.test/admin/account')->assertOk()
        ->assertSee('Không làm được việc này khi nhân viên hỗ trợ đang đăng nhập thay thành viên.');
});

it('switches only the session\'s language for support staff, never the member\'s saved one', function (): void {
    $owner = supportMember(1, 'owner');

    enterSupport($this, supportToken(platformStaff('support'), $owner))->assertStatus(303);
    $this->get('http://a.test/admin/locale?set=en', ['X-Livewire-Navigate' => '1'])->assertRedirect();

    expect($owner->fresh()->preferences['locale'] ?? null)->toBeNull()
        ->and(session('locale'))->toBe('en');
});

it('changes the look on the staff member\'s screen, never the member\'s saved one', function (): void {
    $this->withoutMiddleware(PreventRequestForgery::class);
    $owner = supportMember(1, 'owner');
    UserPreferences::set($owner, ['theme', 'contrast'], 'high');
    $stored = $owner->fresh()->preferences;
    enterSupport($this, supportToken(platformStaff('support'), $owner));

    $this->postJson('http://a.test/admin/theme-preference', ['scheme' => 'dark'])
        ->assertOk()->assertJsonPath('attributes.data-bs-theme', 'dark');
    $this->deleteJson('http://a.test/admin/theme-preference')
        ->assertOk()->assertJsonPath('attributes.data-contrast-auto', fn (mixed $auto): bool => $auto !== null);
    $this->postJson('http://a.test/admin/hint-preference', ['key' => FirstHints::KEYS[0]])->assertOk();

    expect(app(SupportSession::class)->active())->toBeTrue()
        ->and($owner->fresh()->preferences)->toBe($stored);
});

it('locks linking a sign-in account or connecting a sender through OAuth during a support session', function (string $purpose): void {
    $owner = supportMember(1, 'owner');
    enterSupport($this, supportToken(platformStaff('support'), $owner))->assertStatus(303);

    $this->get("http://a.test/admin/oauth/google/start?purpose={$purpose}")->assertForbidden();
})->with(['connect', 'email']);

it('locks accepting an invitation during a support session', function (): void {
    $owner = supportMember(1, 'owner');
    enterSupport($this, supportToken(platformStaff('support'), $owner))->assertStatus(303);

    $this->get('http://a.test/admin/invitations/'.str_repeat('a', 64))->assertForbidden();
});

it('locks custom roles and invitations at the action itself during a support session', function (string $what): void {
    $owner = supportMember(1, 'owner');
    $role = new Role;
    $invitation = new Invitation;

    $call = fn () => asMember($owner, true, fn () => match ($what) {
        'create a custom role' => app(CreateCustomRole::class)->handle($owner, 'Biên tập viên', 40, []),
        'edit a custom role' => app(UpdateCustomRole::class)->handle($owner, $role, 'Biên tập viên', 40, []),
        'delete a custom role' => app(DeleteCustomRole::class)->handle($owner, $role),
        'restore a custom role' => app(RestoreCustomRole::class)->handle($owner, $role),
        'revoke an invitation' => app(RevokeInvitation::class)->handle($owner, $invitation),
        'accept an invitation' => app(AcceptInvitationAction::class)->asSignedInUser(str_repeat('a', 64), $owner),
        'accept with a new account' => app(AcceptInvitationAction::class)->withNewAccount(str_repeat('a', 64), 'Tên', 'mat-khau-dai-du-12'),
    });

    expect($call)->toThrow(AuthorizationException::class, __('admin.support.locked'));
})->with(['create a custom role', 'edit a custom role', 'delete a custom role', 'restore a custom role', 'revoke an invitation', 'accept an invitation', 'accept with a new account']);

// ── review follow-ups ───────────────────────────────────────────────────────────────

it('keeps the staff member out of the rows of anyone else who signs in on that browser', function (): void {
    $owner = supportMember(1, 'owner');
    $viewer = supportMember(1, 'viewer');

    asMember($owner, true, function () use ($viewer): void {
        auth()->login($viewer);   // e.g. the real login form, which keeps session data across regenerate
        Audit::record('cms.entry.viewed');
    });

    expect(AuditLog::query()->where('action', 'cms.entry.viewed')->value('impersonator_id'))->toBeNull();
});

it('never mixes support and ordinary rows when requests from two sites interleave', function (): void {
    $ownerA = supportMember(1, 'owner');
    $ownerB = supportMember(2, 'owner');

    foreach ([1, 2, 1, 2, 1] as $site) {
        $site === 1
            ? asMember($ownerA, true, fn () => Audit::record('interleave.support'))
            : asMember($ownerB, false, fn () => Audit::record('interleave.plain'), 2);
    }

    expect(AuditLog::query()->where('action', 'interleave.support')->whereNull('impersonator_id')->count())->toBe(0)
        ->and(AuditLog::query()->where('action', 'interleave.plain')->whereNotNull('impersonator_id')->count())->toBe(0)
        ->and(AuditLog::query()->where('action', 'interleave.plain')->pluck('site_id')->unique()->all())->toBe([2]);
});

it('ends the session, on record, when the site is paused', function (): void {
    $owner = supportMember(1, 'owner');
    enterSupport($this, supportToken(platformStaff('support'), $owner))->assertStatus(303);

    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => 'suspended']);

    $this->get('http://a.test/admin')->assertRedirect(supportBack('ended'));
    $this->assertGuest();
    expect(AuditLog::query()->where('action', 'support.session.ended')->value('meta'))->toBe(['why' => 'site_inactive']);
});

it('records the end of a support session that a new link replaces', function (): void {
    $owner = supportMember(1, 'owner');
    $staff = platformStaff('support');
    enterSupport($this, supportToken($staff, $owner))->assertStatus(303);
    enterSupport($this, supportToken($staff, $owner))->assertStatus(303);

    $code = fn (string $action): array => AuditLog::query()->where('action', $action)->orderBy('id')->pluck('support_session_ulid')->all();
    [$old, $new] = $code('support.session.entered');

    expect(AuditLog::query()->where('action', 'support.session.ended')->value('meta'))->toBe(['why' => 'replaced'])
        ->and($old)->not->toBeNull()
        ->and($new)->not->toBeNull()->not->toBe($old)
        ->and($code('support.session.ended'))->toBe([$old]);
});

it('keeps names and reasons as plain text in the owner mail', function (): void {
    $owner = supportMember(1, 'owner');

    $html = (string) app(Tenancy::class)->enter(1, fn () => (new SupportSignInNotification('Staff', '[Bấm đây](https://evil.test)', '**gấp**', '30/09/2026 21:00'))
        ->forCurrentSite()->toMail($owner)->render());

    expect($html)->not->toContain('href="https://evil.test"')->not->toContain('<strong>gấp</strong>');
});

it('shows comparison signs and ampersands in the owner mail as they were typed', function (): void {
    $owner = supportMember(1, 'owner');

    $html = (string) app(Tenancy::class)->enter(1, fn () => (new SupportSignInNotification('Staff', 'Owner', 'price < 5 & stock > 0', '30/09/2026 21:00'))
        ->forCurrentSite()->toMail($owner)->render());

    expect($html)->toContain('price &lt; 5 &amp; stock &gt; 0')->not->toContain('&amp;lt;');
});

it('names a staff member without a name as support staff, never by their email', function (): void {
    $staff = User::factory()->create(['name' => '', 'email' => 'nv@platform.test']);

    expect(SupportSession::staffLabel($staff))->toBe(__('admin.support.staff'));
});

// ── the owner's switch on «Bảo mật & Nâng cao» ──────────────────────────────────────

it('lets only the website owner (or a platform operator) switch support sign-in, not every holder of settings.manage', function (): void {
    $admin = supportMember(1, 'admin');
    $owner = supportMember(1, 'owner');

    expect(app(Tenancy::class)->enter(1, fn (): bool => Gate::forUser($admin)->allows('settings.manage')))->toBeTrue();
    expect(fn () => app(Tenancy::class)->enter(1, fn () => app(SupportAccess::class)->set($admin, false)))
        ->toThrow(AuthorizationException::class);
    expect(app(Tenancy::class)->enter(1, fn (): bool => app(SupportAccess::class)->allowed()))->toBeTrue()
        ->and(supportAudit())->not->toContain('settings.support_access.changed');

    app(Tenancy::class)->enter(1, fn () => app(SupportAccess::class)->set($owner, false));
    app(Tenancy::class)->enter(1, fn () => app(SupportAccess::class)->set(platformStaff('super_admin'), true));
    expect(app(Tenancy::class)->enter(1, fn (): bool => app(SupportAccess::class)->allowed()))->toBeTrue();
});

it('locks the support switch and the passkey switch on «Bảo mật & Nâng cao» during a support session, even for the owner', function (): void {
    $owner = supportMember(1, 'owner');
    enterSupport($this, supportToken(platformStaff('support'), $owner))->assertStatus(303);

    $page = (string) $this->withHeader('User-Agent', SUPPORT_UA)->get('http://a.test/admin/settings/advanced')->assertOk()
        ->assertSee('Cho phép nhân viên hỗ trợ đăng nhập dưới tên thành viên')
        ->assertSee('Không làm được việc này khi nhân viên hỗ trợ đang đăng nhập thay thành viên.')
        ->assertSeeHtml('data-adv-support-locked')
        ->assertDontSeeHtml('wire:click="toggleSupport"')
        ->assertSeeHtml('data-passkey-switch')->assertDontSeeHtml('wire:click="togglePasskey"')
        ->assertSeeHtml('data-adv-app-locked')->assertDontSeeHtml('wire:click="toggleAuthenticator"')->assertDontSeeHtml('data-adv-app-own')
        ->getContent();

    // the action itself is refused too, whatever the page draws
    expect(preg_match('/wire:snapshot="([^"]*advanced-settings[^"]*)"/', $page, $m))->toBe(1);
    foreach (['toggleSupport', 'togglePasskey', 'allowPasskey', 'toggleAuthenticator', 'requireAuthenticator'] as $method) {
        $refused = $this->withHeader('User-Agent', SUPPORT_UA)->withHeader('X-Livewire', '1')->postJson('http://a.test/livewire/update', ['components' => [[
            'snapshot' => html_entity_decode($m[1]), 'updates' => [],
            'calls' => [['method' => $method, 'params' => [], 'metadata' => []]],
        ]]])->assertForbidden();
        // refused by the support lock itself, not by an ended session (which is a 403 too)
        expect($refused->exception?->getMessage())->toBe(__('admin.support.locked'), $method);
    }
    expect(fn () => asMember($owner, true, fn () => app(SupportAccess::class)->set($owner, false)))
        ->toThrow(AuthorizationException::class);
    expect(app(Tenancy::class)->enter(1, fn (): bool => app(SupportAccess::class)->allowed()))->toBeTrue()
        ->and(supportAudit())->not->toContain('settings.support_access.changed');
});

it('ends an open support session at its next request once the owner switches support sign-in off on the page', function (): void {
    $owner = supportMember(1, 'owner');
    $editor = supportMember(1, 'editor');
    enterSupport($this, supportToken(platformStaff('support'), $editor))->assertStatus(303);
    $this->get('http://a.test/admin')->assertOk();

    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($owner)->test(AdvancedSettings::class)
        ->call('toggleSupport')->call('save')->assertReturned(true));
    app('auth')->forgetGuards();

    $this->get('http://a.test/admin')->assertRedirect(supportBack('ended'));
    $this->assertGuest();
    expect(AuditLog::query()->where('action', 'support.session.ended')->sole()->meta)->toBe(['why' => 'switched_off'])
        ->and(AuditLog::query()->where('action', 'settings.support_access.changed')->sole()->meta)->toEqual(['enabled' => false, 'was' => true]);
});
