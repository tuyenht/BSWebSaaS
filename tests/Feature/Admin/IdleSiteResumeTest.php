<?php

use App\Modules\Admin\Http\Middleware\RecordAdminVisit;
use App\Modules\Admin\Http\Middleware\ResumePausedSite;
use App\Modules\Admin\Livewire\EmailOtpChallenge;
use App\Modules\Admin\Livewire\Login;
use App\Modules\Admin\Notifications\EmailOtpNotification;
use App\Modules\Admin\Support\SupportSignIn;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Exceptions\SiteNotActive;
use App\Modules\Tenancy\Http\Middleware\EnsureSiteActive;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Support\AdminVisits;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/*
 * A free trial paused as idle (status `paused`) and the visits that keep one open:
 *  - a member opening the website's admin is noted in sites.last_admin_seen_at, at most once a day per
 *    website, never for a support session or platform staff;
 *  - the website's sign-in pages stay open while it is paused; its owner or an admin signing in opens it
 *    again (audited), everyone else meets the paused page and it stays paused;
 *  - a website staff suspended stays shut exactly as before, sign-in included;
 *  - the storefront of a paused website shows what a suspended one shows.
 */

const IDLE_UA = 'Mozilla/5.0 (support desk)';

beforeEach(function (): void {
    config(['tenancy.assert' => 'strict']);
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate site_notifications, users, site_settings, platform_settings, audit_logs restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    Cache::flush();
    Notification::fake();
    Mail::fake();
});

afterEach(function (): void {
    seedTenancy();
});

/** A fresh user holding the corporate role template $name on website $site. */
function idleMember(int $site, string $name): User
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

/** A platform operator holding $role (support · super_admin). */
function idleStaff(string $role): User
{
    $user = User::factory()->create(['name' => 'Staff '.$role]);
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
    app(PlatformAccess::class)->forgetMemo();

    return $user;
}

function idleStatus(int $site, string $status): void
{
    DB::connection('pgsql_admin')->table('sites')->where('id', $site)->update(['status' => $status]);
}

/** @return array{status: string, seen: string|null} */
function idleRow(int $site): array
{
    $row = DB::connection('pgsql_admin')->table('sites')->where('id', $site)->first(['status', 'last_admin_seen_at']);

    return ['status' => (string) $row?->status, 'seen' => $row?->last_admin_seen_at === null ? null : (string) $row->last_admin_seen_at];
}

/** @return list<string> the audit actions, oldest first */
function idleAudit(): array
{
    return AuditLog::query()->orderBy('id')->pluck('action')->all();
}

// ── the visit that keeps a trial open ──────────────────────────────────────────────────────────

it('notes a member\'s visit at most once a day per website, with one UPDATE and nothing on later visits', function (): void {
    $editor = idleMember(1, 'editor');
    $writes = [];
    DB::listen(function ($query) use (&$writes): void {
        if (str_starts_with($query->sql, 'update sites set last_admin_seen_at')) {
            $writes[] = $query->sql;
        }
    });

    $this->actingAs($editor)->get('http://a.test/admin')->assertOk();
    $first = idleRow(1)['seen'];
    expect($first)->not->toBeNull()
        ->and($writes)->toHaveCount(1)
        ->and(Cache::has(AdminVisits::key(1)))->toBeTrue();

    $this->travel(2)->hours();
    $this->actingAs($editor)->get('http://a.test/admin')->assertOk();
    $this->actingAs($editor)->get('http://a.test/admin/account')->assertOk();
    expect($writes)->toHaveCount(1)
        ->and(idleRow(1)['seen'])->toBe($first);

    // the next day's first visit writes again
    $this->travel(1)->days();
    $this->actingAs($editor)->get('http://a.test/admin')->assertOk();
    expect($writes)->toHaveCount(2)
        ->and(idleRow(1)['seen'])->not->toBe($first);
});

it('notes the visit on the website opened only', function (): void {
    $owner = idleMember(1, 'owner');
    idleMember(2, 'owner');

    $this->actingAs($owner)->get('http://a.test/admin')->assertOk();

    expect(idleRow(1)['seen'])->not->toBeNull()
        ->and(idleRow(2)['seen'])->toBeNull()
        ->and(Cache::has(AdminVisits::key(2)))->toBeFalse();
});

it('never notes a visit by platform staff', function (): void {
    $this->actingAs(idleStaff('super_admin'))->get('http://a.test/admin')->assertOk();

    expect(idleRow(1)['seen'])->toBeNull()
        ->and(Cache::has(AdminVisits::key(1)))->toBeFalse();
});

it('never notes a visit made in a support session, and a member\'s own visit later still counts', function (): void {
    $owner = idleMember(1, 'owner');
    $token = app(SupportSignIn::class)->issue(idleStaff('support'), Site::query()->findOrFail(1), $owner, 'Khách nhờ sửa trang chủ', 30, IDLE_UA);
    $this->withHeader('User-Agent', IDLE_UA)->get("http://a.test/admin/support/enter?token={$token}")->assertStatus(303);

    $this->withHeader('User-Agent', IDLE_UA)->get('http://a.test/admin')->assertOk();
    $this->assertAuthenticatedAs($owner);
    expect(idleRow(1)['seen'])->toBeNull()
        ->and(Cache::has(AdminVisits::key(1)))->toBeFalse();
});

// ── a paused trial ────────────────────────────────────────────────────────────────────────────

it('keeps the sign-in pages of a paused website open, and its invitation and support links shut', function (): void {
    idleStatus(1, 'paused');

    $this->get('http://a.test/admin/login')->assertOk();
    $this->get('http://a.test/admin/forgot-password')->assertOk();
    $this->get('http://a.test/admin/invitations/'.str_repeat('a', 64))->assertForbidden();
    $this->get('http://a.test/admin/support/enter?token=x')->assertForbidden();
    // a guest on the admin is sent to sign in
    $this->get('http://a.test/admin')->assertRedirect(route('admin.login'));
    expect(idleRow(1)['status'])->toBe('paused');
});

it('opens a paused website again when its owner or an admin signs in, on record', function (string $role): void {
    $member = idleMember(1, $role);
    idleStatus(1, 'paused');

    $this->actingAs($member)->get('http://a.test/admin')->assertOk();

    expect(idleRow(1)['status'])->toBe('active')
        ->and(idleRow(1)['seen'])->not->toBeNull()
        ->and(idleAudit())->toBe(['billing.site.resumed']);
    $row = AuditLog::query()->sole();
    expect($row->actor_id)->toBe($member->getKey())
        ->and($row->site_id)->toBe(1)
        ->and($row->impersonator_id)->toBeNull();
})->with(['owner', 'admin']);

it('opens a paused website when its owner signs in through the sign-in form and code, and not for an editor', function (string $role, bool $opens): void {
    $member = idleMember(1, $role);
    idleStatus(1, 'paused');

    // the sign-in page is open on the paused website; the form and the emailed code sign the member in
    $this->get('http://a.test/admin/login')->assertOk();
    $this->app->instance('request', Request::create('http://a.test/admin/login', 'GET'));
    Livewire::test(Login::class)->set('email', $member->email)->set('password', 'password')->call('login')
        ->assertHasNoErrors()->assertRedirectContains('/admin/otp/challenge');
    $code = null;
    Notification::assertSentTo($member, EmailOtpNotification::class, function (EmailOtpNotification $note) use (&$code): bool {
        $code = (new ReflectionProperty($note, 'code'))->getValue($note);

        return true;
    });
    $this->app->instance('request', Request::create('http://a.test/admin/otp/challenge', 'GET'));
    Livewire::test(EmailOtpChallenge::class)->set('pkSupported', false)->set('code', (string) $code)->call('verify')
        ->assertHasNoErrors();
    $this->assertAuthenticatedAs($member);
    expect(idleRow(1)['status'])->toBe('paused');

    // where the sign-in lands: the admin
    $response = $this->get('http://a.test/admin');

    if ($opens) {
        $response->assertOk();
        expect(idleRow(1)['status'])->toBe('active')
            ->and(idleAudit())->toContain('billing.site.resumed');
    } else {
        $response->assertForbidden();
        expect(idleRow(1))->toBe(['status' => 'paused', 'seen' => null])
            ->and(idleAudit())->not->toContain('billing.site.resumed');
    }
})->with(['owner' => ['owner', true], 'editor' => ['editor', false]]);

it('keeps a paused website paused for a role the website made itself under a built-in role\'s name', function (): void {
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, function () use ($user): void {
        $role = Role::findOrCreate('admin', PermissionRegistry::GUARD);
        $role->forceFill(['level' => 10, 'is_system' => false])->save();
        $role->syncPermissions(['entries.view']);
        $user->assignRole($role);
    });
    app(TeamContext::class)->forget();
    idleStatus(1, 'paused');

    $this->actingAs($user)->get('http://a.test/admin')->assertForbidden();

    expect(idleRow(1))->toBe(['status' => 'paused', 'seen' => null])
        ->and(idleAudit())->toBe([]);
});

it('keeps a paused website paused for any other member, and shows them the paused page', function (): void {
    $editor = idleMember(1, 'editor');
    idleStatus(1, 'paused');

    $html = $this->actingAs($editor)->get('http://a.test/admin')->assertForbidden()->getContent();

    expect($html)->toContain('data-te-page="paused-member"');

    expect(idleRow(1))->toBe(['status' => 'paused', 'seen' => null])
        ->and(idleAudit())->toBe([]);
});

it('lets a signed-in member sign out of a paused website without opening it, whatever their role', function (string $role): void {
    $member = idleMember(1, $role);
    idleStatus(1, 'paused');

    $this->actingAs($member)->post('http://a.test/admin/logout')->assertRedirect(route('admin.login'));

    $this->assertGuest();
    expect(idleRow(1))->toBe(['status' => 'paused', 'seen' => null])
        ->and(idleAudit())->not->toContain('billing.site.resumed');
    // signed out, the admin asks for a sign-in again
    $this->get('http://a.test/admin')->assertRedirect('http://a.test/admin/login');
})->with(['owner', 'editor']);

it('keeps a paused website paused for platform staff', function (): void {
    idleStatus(1, 'paused');

    $this->actingAs(idleStaff('super_admin'))->get('http://a.test/admin')->assertForbidden();

    expect(idleRow(1))->toBe(['status' => 'paused', 'seen' => null]);
});

it('keeps a paused website paused when the owner of another website comes, even one who works on it', function (): void {
    $other = idleMember(2, 'owner');
    app(Tenancy::class)->enter(1, fn () => grantRole($other, 'editor', ['entries.view']));
    app(TeamContext::class)->forget();
    idleStatus(1, 'paused');
    idleStatus(2, 'paused');

    // a member of A, but its owner only on B: no reopening of A
    $this->actingAs($other)->get('http://a.test/admin')->assertForbidden();
    expect(idleRow(1)['status'])->toBe('paused')
        ->and(idleRow(2)['status'])->toBe('paused');

    // on their own website they open theirs, and only theirs
    $this->actingAs($other)->get('http://b.test/admin')->assertOk();
    expect(idleRow(2)['status'])->toBe('active')
        ->and(idleRow(1)['status'])->toBe('paused')
        ->and(AuditLog::query()->pluck('site_id')->all())->toBe([2]);
});

it('never opens a paused website from a support session, even as its owner', function (): void {
    $owner = idleMember(1, 'owner');
    $token = app(SupportSignIn::class)->issue(idleStaff('support'), Site::query()->findOrFail(1), $owner, 'Khách nhờ sửa trang chủ', 30, IDLE_UA);
    $this->withHeader('User-Agent', IDLE_UA)->get("http://a.test/admin/support/enter?token={$token}")->assertStatus(303);
    idleStatus(1, 'paused');

    $this->withHeader('User-Agent', IDLE_UA)->get('http://a.test/admin');

    expect(idleRow(1)['status'])->toBe('paused')
        ->and(idleAudit())->not->toContain('billing.site.resumed');
    $this->assertGuest();
});

it('refuses to reopen a paused website for a request carrying a support session, should one reach it', function (): void {
    // EnforceSupportSession ends a support session on a website that is not open before this check
    // runs; the check itself refuses too, so the order of the two never decides it.
    $owner = idleMember(1, 'owner');
    idleStatus(1, 'paused');
    $request = Request::create('http://a.test/admin');
    $request->setLaravelSession(app('session.store'));
    $request->setUserResolver(fn () => $owner);
    $request->attributes->set(EnsureSiteActive::PAUSED, true);
    app()->instance('request', $request);
    $this->actingAs($owner);
    $request->session()->put('support_session', ['member_id' => $owner->getKey(), 'staff_id' => 1, 'site_id' => 1, 'expires_at' => now()->addHour()->getTimestamp()]);

    expect(fn () => app(Tenancy::class)->enter(1, fn () => app(ResumePausedSite::class)->handle($request, fn () => response('open'))))
        ->toThrow(SiteNotActive::class);
    expect(idleRow(1)['status'])->toBe('paused')
        ->and(idleAudit())->toBe([]);
});

// ── staff suspension is unchanged ────────────────────────────────────────────────────────────

it('keeps a suspended website shut to its owner, sign-in pages included, and never opens it', function (): void {
    $owner = idleMember(1, 'owner');
    idleStatus(1, 'suspended');

    $this->get('http://a.test/admin/login')->assertForbidden();
    $html = $this->actingAs($owner)->get('http://a.test/admin')->assertForbidden()->getContent();

    expect($html)->toContain('data-te-page="suspended"');

    expect(idleRow(1))->toBe(['status' => 'suspended', 'seen' => null])
        ->and(idleAudit())->toBe([]);
});

// ── the storefront ───────────────────────────────────────────────────────────────────────────

it('shows the storefront of a paused website as a suspended one, and refuses its other public addresses', function (): void {
    seedHomepage(1, 'An Vinh');
    idleStatus(1, 'suspended');
    $suspended = $this->get('http://a.test/');
    idleStatus(1, 'paused');
    $paused = $this->get('http://a.test/');

    expect($paused->getStatusCode())->toBe(503)
        ->and($paused->getStatusCode())->toBe($suspended->getStatusCode())
        ->and($paused->headers->get('Retry-After'))->toBe($suspended->headers->get('Retry-After'));
    $paused->assertSee(__('storefront.site_state.suspended_title'));

    $this->get('http://a.test/sitemap.xml')->assertForbidden();
    $this->post('http://a.test/_click', [])->assertForbidden();
});

// ── the routes ───────────────────────────────────────────────────────────────────────────────

it('lets a paused website through only to the sign-in pages and to the signed-in admin behind its reopening check', function (): void {
    $routes = collect(app('router')->getRoutes()->getRoutes())
        ->filter(fn (Route $route): bool => in_array('site.active:paused', $route->gatherMiddleware(), true));

    $signedIn = $routes->filter(fn (Route $route): bool => in_array('auth', $route->gatherMiddleware(), true));
    $unguarded = $signedIn->reject(function (Route $route): bool {
        $middleware = $route->gatherMiddleware();
        $member = array_search('tenant.member', $middleware, true);
        $resume = array_search(ResumePausedSite::class, $middleware, true);

        return $member !== false && $resume !== false && $resume > $member && in_array(RecordAdminVisit::class, $middleware, true);
    })->map(fn (Route $route): string => $route->uri())->values()->all();
    expect($signedIn)->not->toBeEmpty()
        ->and($unguarded)->toBe([]);

    // without `auth`: the sign-in pages, an exact list (a page added to the group is added here on purpose);
    // the account recovery pages ask nothing of the website's state (AccountRecoveryPagesTest)
    $open = $routes->reject(fn (Route $route): bool => in_array('auth', $route->gatherMiddleware(), true))
        ->reject(fn (Route $route): bool => in_array('site.active', $route->gatherMiddleware(), true))
        ->map(fn (Route $route): string => (string) $route->getName())->sort()->values()->all();
    expect($open)->toBe([
        'admin.locale',
        'admin.login',
        'admin.media.sources.return',
        'admin.oauth.finish',
        'admin.oauth.return',
        'admin.oauth.start',
        'admin.otp.challenge',
        'admin.password.request',
        'admin.session.expired',
        'admin.session.state',
        'admin.two-factor.challenge',
        'admin.verification.verify',
        'storefront.bot-check', // the background check of the sign-in and reset pages
    ]);
});
