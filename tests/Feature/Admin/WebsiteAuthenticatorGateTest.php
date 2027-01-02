<?php

use App\Modules\Admin\Errors\OwnAuthenticatorNeeded;
use App\Modules\Admin\Http\Middleware\RequireWebsiteAuthenticator;
use App\Modules\Admin\Livewire\AcceptInvitation;
use App\Modules\Admin\Notifications\EmailOtpNotification;
use App\Modules\Admin\Support\AdminAddressLimit;
use App\Modules\Admin\Support\EmailOtp;
use App\Modules\Admin\Support\MemberAuthenticatorSwitch;
use App\Modules\Admin\Support\OAuthRoundTrip;
use App\Modules\Admin\Support\SettingsRepository;
use App\Modules\Admin\Support\SignedInDevices;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Actions\InviteMember;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Workflow\Actions\InstantiateWorkflow;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/*
 * A website may ask its members to have the authenticator app on. While it does, a signed-in member
 * without the app reaches only their own account page in its admin, where the app is turned on, and what
 * that page itself uses; every other page goes to that page's «Bảo mật» tab and every other request is
 * refused. It counts from a member's next sign-in: a session from before works on until it ends. Off until
 * turned on; other websites, the console, guests and a live support session are untouched.
 */

const WAG_ACCOUNT = 'http://a.test/admin/account?tab=security#ac-h-tfa';

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    fakePwnedVerifier();
    app()->setLocale('vi');
});

function wagMember(bool $app = false, string $role = 'owner', int $site = 1): User
{
    $user = blockLibraryUser($site, $role);
    $user->forceFill(['password' => Hash::make('wag-password-123'), 'two_factor_confirmed_at' => $app ? now() : null])->save();
    RateLimiter::clear('account-reauth:'.$user->id);

    return $user->fresh();
}

/** @param array<string, mixed> $value */
function wagStore(array $value = ['enabled' => true], int $site = 1): void
{
    app(Tenancy::class)->enter($site, fn () => app(SettingsRepository::class)->put('admin_access', 'require_authenticator', $value));
}

function wagSnapshot(string $html, string $name = 'admin.account'): string
{
    preg_match_all('/wire:snapshot="([^"]*)"/', $html, $found);
    foreach ($found[1] as $raw) {
        $json = html_entity_decode($raw, ENT_QUOTES);
        if ((json_decode($json, true)['memo']['name'] ?? null) === $name) {
            return $json;
        }
    }

    throw new RuntimeException("No component {$name} on the page.");
}

/**
 * @param  list<string>  $snapshots
 * @param  array<string, mixed>  $updates
 * @param  list<array{0: string, 1?: list<mixed>}>  $calls
 */
function wagUpdate(TestCase $test, User $user, array $snapshots, array $updates = [], array $calls = [], string $host = 'a.test'): TestResponse
{
    $response = $test->actingAs($user)->withHeader('X-Livewire', '1')
        ->postJson('http://'.$host.'/livewire/update', ['components' => array_map(fn (string $snapshot): array => [
            'snapshot' => $snapshot, 'updates' => $updates,
            'calls' => array_map(fn (array $call): array => ['method' => $call[0], 'params' => $call[1] ?? [], 'metadata' => []], $calls),
        ], $snapshots)]);
    $test->flushHeaders();

    return $response;
}

/** A posting route that answers with a whole page: a preview frame has a small page of its own. */
function wagPostedPage(): Route
{
    return collect(wagRoutes())->first(fn (Route $route): bool => $route->methods() === ['POST'] && ! str_ends_with($route->uri(), '/preview')
        && ! in_array($route->getName(), RequireWebsiteAuthenticator::OPEN_ROUTES, true));
}

/** @return array<string, Route> every route of a website's signed-in admin by name */
function wagRoutes(): array
{
    return collect(app('router')->getRoutes()->getRoutes())
        ->filter(fn (Route $route): bool => in_array('tenant.member', $route->gatherMiddleware(), true))
        ->keyBy(fn (Route $route): string => (string) $route->getName())->all();
}

function wagAddress(Route $route): string
{
    return 'http://a.test/'.preg_replace_callback('/\{(\w+)\??\}/', fn (array $found): string => match ($found[1]) {
        'token' => str_repeat('a', 40), 'code' => 'ABCDEF12', default => '01ARZ3NDEKTSV4RRFFQ69G5FAV',
    }, $route->uri());
}

function wagSupport(User $member, int $expiresAt, int $site = 1): array
{
    $staff = User::factory()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole('support'));
    app(PlatformAccess::class)->forgetMemo();

    return ['support_session' => [
        'staff_id' => $staff->getKey(), 'staff_label' => 'Hỗ trợ', 'member_id' => $member->getKey(), 'reason' => 'Kiểm tra',
        'site_id' => $site, 'expires_at' => $expiresAt, 'session_ulid' => null,
    ]];
}

// ── the switch ────────────────────────────────────────────────────────────────────────

it('is off until a stored true turns it on', function (?array $stored, bool $on): void {
    if ($stored !== null) {
        wagStore($stored);
    }
    $page = $this->actingAs(wagMember())->get('http://a.test/admin');

    $on ? $page->assertRedirect(WAG_ACCOUNT) : $page->assertOk();
    expect(app(Tenancy::class)->enter(1, fn (): bool => app(MemberAuthenticatorSwitch::class)->on()))->toBe($on);
})->with([
    'nothing stored' => [null, false],
    'an empty value' => [[], false],
    'false' => [['enabled' => false], false],
    'the text true' => [['enabled' => 'true'], false],
    'the number one' => [['enabled' => 1], false],
    'a list' => [['enabled' => [true]], false],
    'another key' => [['on' => true], false],
    'true' => [['enabled' => true], true],
]);

it('lets only the owner or a super admin of the platform turn it, on record once per change', function (): void {
    $owner = wagMember(app: true);
    $super = User::factory()->create(['two_factor_confirmed_at' => now()]);
    app(PlatformAccess::class)->onPlatform(fn () => $super->assignRole('super_admin'));
    app(PlatformAccess::class)->forgetMemo();
    $set = fn (User $actor, bool $on): bool => app(Tenancy::class)->enter(1, fn (): bool => app(MemberAuthenticatorSwitch::class)->set($actor->fresh(), $on));
    $on = fn (int $site = 1): bool => app(Tenancy::class)->enter($site, fn (): bool => app(MemberAuthenticatorSwitch::class)->on());

    expect(fn () => $set(wagMember(app: true, role: 'admin'), true))->toThrow(AuthorizationException::class)
        ->and(fn () => $set(wagMember(), true))->toThrow(OwnAuthenticatorNeeded::class)
        ->and($on())->toBeFalse()
        ->and($set($owner, false))->toBeFalse()
        ->and($set($owner, true))->toBeTrue()
        ->and($set($owner, true))->toBeFalse()
        ->and($on())->toBeTrue()
        ->and($on(2))->toBeFalse();

    app(Tenancy::class)->enter(1, function () use ($owner): void {
        request()->setLaravelSession(session()->driver());
        Auth::login($owner);
        app(SupportSession::class)->start(User::factory()->create(), $owner, 1, 'Kiểm tra', now()->addHour());
        expect(fn () => app(MemberAuthenticatorSwitch::class)->set($owner, false))->toThrow(AuthorizationException::class, __('admin.support.locked'));
        app(SupportSession::class)->end();
    });
    // turning it off asks for no app; the platform's super admin may too
    expect($on())->toBeTrue()
        ->and($set($super, false))->toBeTrue()
        ->and($on())->toBeFalse();

    $rows = DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'settings.require_authenticator.changed')->orderBy('id')->get();
    expect($rows->map(fn (object $row): array => [(int) $row->site_id, (int) $row->actor_id, json_decode($row->meta, true)])->all())->toEqual([
        [1, $owner->id, ['enabled' => true, 'was' => false]],
        [1, $super->id, ['enabled' => false, 'was' => true]],
    ]);
});

it('answers the value just written to the request that wrote it, and keeps none that was not saved', function (bool $keptBefore): void {
    $owner = wagMember(app: true);
    $switch = fn (): MemberAuthenticatorSwitch => app(MemberAuthenticatorSwitch::class);
    $on = fn (): bool => app(Tenancy::class)->enter(1, fn (): bool => $switch()->on());
    $write = function (?Throwable $fails = null) use ($owner, $switch, $keptBefore): void {
        app()->forgetScopedInstances();
        cache()->flush();
        app(Tenancy::class)->enter(1, function () use ($owner, $switch, $keptBefore, $fails): void {
            if ($keptBefore) {
                expect($switch()->on())->toBeFalse();
            }
            $switch()->set($owner, true);
            app(AdminAddressLimit::class)->addresses();   // reads the same settings, and hands this one over
            expect($switch()->on())->toBeTrue()->and($switch()->asks(now()->subHour()->getTimestamp()))->toBeFalse();
            if ($fails !== null) {
                throw $fails;
            }
        });
    };

    expect(fn () => $write(new RuntimeException('not saved')))->toThrow(RuntimeException::class, 'not saved');
    expect($on())->toBeFalse();
    app()->forgetScopedInstances();   // the next request
    expect($on())->toBeFalse();

    $write();
    expect($on())->toBeTrue();
    app()->forgetScopedInstances();
    expect($on())->toBeTrue();
})->with(['an answer was kept before' => [true], 'none was' => [false]]);

// ── the gate ──────────────────────────────────────────────────────────────────────────

it('refuses a member without the app every route of the signed-in admin that is not the account page or its own', function (): void {
    wagStore();
    $member = wagMember();
    $refused = array_diff_key(wagRoutes(), array_flip(RequireWebsiteAuthenticator::OPEN_ROUTES));
    expect(count($refused))->toBeGreaterThan(60)
        ->and(array_keys($refused))->toContain('admin.dashboard', 'admin.media.upload', 'admin.forms.export', 'admin.entries.preview');

    $let = [];
    foreach ($refused as $name => $route) {
        $method = $route->methods()[0];
        $answer = $this->actingAs($member)->call($method, wagAddress($route));
        if ($method === 'GET' ? $answer->headers->get('Location') !== WAG_ACCOUNT : $answer->status() !== 403) {
            $let[$name] = $answer->status();
        }
    }
    expect($let)->toBe([]);

    $this->actingAs($member)->call('HEAD', 'http://a.test/admin/content')->assertRedirect(WAG_ACCOUNT);
    $this->actingAs($member)->getJson('http://a.test/admin/content')->assertForbidden();
});

it('answers a header and footer preview with the small frame page for a super admin without the app', function (): void {
    wagStore();
    $super = wagMember();
    app(PlatformAccess::class)->onPlatform(fn () => $super->assignRole('super_admin'));
    app(PlatformAccess::class)->forgetMemo();

    $this->actingAs($super->fresh())->post('http://a.test/admin/settings/header-footer/preview')
        ->assertForbidden()->assertSeeHtml('bs-pb-error');
});

it('tells a member without the app nothing of the waiting work on an error page, whichever check refused them', function (): void {
    $member = wagMember(role: 'editor');
    app(Tenancy::class)->enter(1, function (): void {
        ContentSection::query()->firstOrCreate(['key' => 'posts'], ['label' => 'Tin tức', 'entry_type' => 'post']);
        app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true);
    });
    cache()->flush();
    $inbox = '/admin/content/review"';
    $unknown = fn (): string => (string) $this->actingAs($member)->get('http://a.test/admin/apple-touch-icon.png')->assertNotFound()->getContent();
    // a paused website is refused before the rule is reached
    $status = fn (string $status): int => DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => $status]);
    $paused = function () use ($status, $member): string {
        $status('paused');
        $html = (string) $this->actingAs($member)->get('http://a.test/admin')->assertForbidden()->assertSee('data-te-page="paused-member"', false)->getContent();
        $status('active');

        return $html;
    };
    expect($unknown())->toContain($inbox)->and($paused())->toContain($inbox);

    wagStore();
    $post = wagPostedPage();
    $page = (string) $this->actingAs($member)->post(wagAddress($post))->assertForbidden()->getContent();
    expect($unknown())->toContain('sidebar-label')->not->toContain($inbox)
        ->and($paused())->toContain('sidebar-label')->not->toContain($inbox)->not->toContain('data-bs-lazy="bsBell"')
        ->and($page)->toContain('sidebar-label')->not->toContain($inbox)
        // nor the bell, which no error page of a website draws
        ->and($unknown())->not->toContain('data-bs-lazy="bsBell"')->and($page)->not->toContain('data-bs-lazy="bsBell"');
});

it('keeps an exact list of what is open, and of what a website’s admin answers outside the gate', function (): void {
    expect(RequireWebsiteAuthenticator::OPEN_ROUTES)->toBe(['admin.account', 'admin.session.ping', 'admin.session.lock', 'admin.session.unlock', 'admin.theme.save', 'admin.theme.reset', 'admin.hint.dismiss', 'admin.websites.mine']);

    $tenant = collect(app('router')->getRoutes()->getRoutes())
        ->filter(fn (Route $route): bool => str_starts_with($route->uri().'/', config('admin.prefix', 'admin').'/') && $route->getDomain() === null);
    [$under, $outside] = $tenant->partition(fn (Route $route): bool => in_array(RequireWebsiteAuthenticator::class, $route->gatherMiddleware(), true));

    // a route added outside the gate is added here on purpose
    expect($outside->map(fn (Route $route): string => (string) $route->getName())->sort()->values()->all())->toBe([
        'admin.email.not-me', 'admin.invitations.accept', 'admin.locale', 'admin.login', 'admin.logout', 'admin.media.sources.return', 'admin.oauth.finish',
        'admin.oauth.return', 'admin.oauth.start', 'admin.otp.challenge', 'admin.password.request', 'admin.password.reset',
        'admin.session.expired', 'admin.session.state', 'admin.signup.enter', 'admin.support.enter',
        'admin.two-factor.challenge', 'admin.unknown', 'admin.verification.verify',
    ])->and($under->map(fn (Route $route): string => (string) $route->getName())->sort()->values()->all())
        ->toBe(collect(array_keys(wagRoutes()))->sort()->values()->all())
        ->and(app('router')->getRoutes()->getByName('livewire.update')->gatherMiddleware())->toContain(RequireWebsiteAuthenticator::class);
});

it('opens the account page, its updates, the session ping, own preferences, the language, the recovery pages and sign-out', function (): void {
    wagStore();
    $member = wagMember();

    $html = (string) $this->actingAs($member)->get('http://a.test/admin/account')->assertOk()->getContent();
    wagUpdate($this, $member, [wagSnapshot($html)], ['tab' => 'security'])->assertOk();
    $this->actingAs($member)->postJson('http://a.test/admin/session/ping')->assertSuccessful();
    foreach (['admin.theme.save', 'admin.theme.reset', 'admin.hint.dismiss'] as $name) {
        $route = wagRoutes()[$name];
        // an empty body may be refused as invalid, never by the gate
        expect($this->actingAs($member)->json($route->methods()[0], wagAddress($route))->status())->not->toBe(403);
    }
    $this->actingAs($member)->get('http://a.test/admin/locale?lang=en')->assertRedirect();
    $reset = (string) $this->actingAs($member)->get('http://a.test/admin/reset-password?token=abc&email=x@example.test')->assertOk()->getContent();
    wagUpdate($this, $member, [wagSnapshot($reset, 'admin.reset-password')], [], [['$refresh']])->assertOk();
    $this->actingAs($member)->post('http://a.test/admin/logout')->assertRedirect('http://a.test/admin/login');
    $this->assertGuest();
});

it('refuses another component\'s update, alone, batched or renamed', function (): void {
    $member = wagMember();
    // the page was open before the website asked for the app
    $dashboard = wagSnapshot((string) $this->actingAs($member)->get('http://a.test/admin')->assertOk()->getContent(), 'admin.dashboard');
    $account = wagSnapshot((string) $this->actingAs($member)->get('http://a.test/admin/account')->assertOk()->getContent());
    wagUpdate($this, $member, [$dashboard], [], [['$refresh']])->assertOk();

    wagStore();
    wagUpdate($this, $member, [$dashboard], [], [['$refresh']])->assertForbidden();
    wagUpdate($this, $member, [$account, $dashboard])->assertForbidden();
    wagUpdate($this, $member, [$dashboard, $account])->assertForbidden();
    wagUpdate($this, $member, [])->assertForbidden();

    // a renamed snapshot passes the gate but not Livewire's own checksum
    $renamed = json_decode($dashboard, true);
    $renamed['memo']['name'] = 'admin.account';
    $forged = wagUpdate($this, $member, [json_encode($renamed)], [], [['$refresh']]);
    expect($forged->status())->toBeIn([419, 500])
        ->and(json_decode((string) $forged->getContent(), true)['components'] ?? null)->toBeNull();
});

it('leaves a member with the app, another website and a guest alone', function (): void {
    wagStore();
    $this->actingAs(wagMember(app: true))->get('http://a.test/admin')->assertOk();

    $this->flushSession();
    $both = wagMember();
    app(Tenancy::class)->enter(2, fn () => grantRole($both, 'owner', ['entries.view']));
    app(TeamContext::class)->forget();
    $this->actingAs($both->fresh())->get('http://b.test/admin')->assertOk();
    $this->actingAs($both->fresh())->get('http://a.test/admin')->assertRedirect(WAG_ACCOUNT);

    Auth::logout();
    $this->flushSession();
    expect((string) $this->get('http://a.test/admin')->headers->get('Location'))->not->toContain('/admin/account');
    $this->get('http://a.test/admin/login')->assertOk();
});

it('never runs on the console, which has its own rule', function (): void {
    wagStore();
    $member = wagMember();
    $holds = fn (string $host): bool => app(Tenancy::class)->enter(1, function () use ($member, $host): bool {
        $request = Request::create('http://'.$host.'/admin');
        $request->setUserResolver(fn (): User => $member);

        return app(RequireWebsiteAuthenticator::class)->holds($request);
    });

    expect($holds('a.test'))->toBeTrue()
        ->and($holds((string) config('tenancy.platform_host')))->toBeFalse();
});

it('lets a live support session for this website through, and no other', function (): void {
    $this->freezeSecond();
    wagStore();
    $member = wagMember();

    $this->actingAs($member)->withSession(wagSupport($member, now()->getTimestamp() + 60))->get('http://a.test/admin')->assertOk();

    $live = function (int $expiresAt, int $site) use ($member): bool {
        request()->setLaravelSession(session()->driver());
        Auth::login($member);
        session()->put(wagSupport($member, $expiresAt, $site));

        return app(SupportSession::class)->liveOn(1);
    };
    expect($live(now()->getTimestamp() + 1, 1))->toBeTrue()
        ->and($live(now()->getTimestamp(), 1))->toBeFalse()
        ->and($live(now()->getTimestamp() + 60, 2))->toBeFalse();

    foreach ([[now()->getTimestamp(), 1], [now()->getTimestamp() + 60, 2]] as [$expiresAt, $site]) {
        $this->flushSession();
        expect($this->actingAs($member)->withSession(wagSupport($member, $expiresAt, $site))->get('http://a.test/admin')->status())->not->toBe(200);
    }
});

it('opens the admin at the next request once the app is turned on on the account page', function (): void {
    wagStore();
    $member = wagMember();
    $this->actingAs($member)->get('http://a.test/admin')->assertRedirect(WAG_ACCOUNT);

    $html = (string) $this->actingAs($member)->get('http://a.test/admin/account?tab=security')->assertOk()->getContent();
    $next = fn (TestResponse $response): string => (string) $response->assertOk()->json('components.0.snapshot');
    $snapshot = $next(wagUpdate($this, $member, [wagSnapshot($html)], [], [['openDialog', ['enable']]]));
    $snapshot = $next(wagUpdate($this, $member, [$snapshot], ['confirmPassword' => 'wag-password-123'], [['startTwoFactor']]));
    $snapshot = $next(wagUpdate($this, $member, [$snapshot], [], [['twoFactorNext']]));
    wagUpdate($this, $member, [$snapshot], ['tfaCode' => app(Google2FA::class)->getCurrentOtp((string) session('account.tfa_secret'))], [['confirmTwoFactor']])->assertOk();

    expect($member->fresh()->two_factor_confirmed_at)->not->toBeNull();
    $this->actingAs($member->fresh())->get('http://a.test/admin')->assertOk();
});

it('starts and finishes the connection of the website\'s mailbox only with the app', function (): void {
    $member = wagMember();
    $start = fn (string $purpose): string => (string) $this->actingAs($member)->get('http://a.test/admin/oauth/google/start?purpose='.$purpose)->headers->get('Location');
    $return = function () use ($member): ?string {
        $token = OAuthRoundTrip::hold([
            'purpose' => 'email', 'provider' => 'google', 'origin' => 'http://a.test', 'site' => 1, 'user_id' => $member->id,
            'account' => $member->signInFingerprint(), 'nonce' => hash('sha256', 'wag-nonce'), 'answer' => ['email' => 'shop@example.test', 'refresh' => 'r'],
        ]);
        $this->actingAs($member)->withCookie('oauth_login_nonce', 'wag-nonce')->get('http://a.test/admin/oauth/return?token='.$token)->assertRedirect();

        return app(Tenancy::class)->enter(1, fn (): ?string => app(SettingsRepository::class)->get('email')['oauth']['email'] ?? null);
    };

    wagStore();
    expect($start('email'))->toBe(WAG_ACCOUNT)
        ->and($start('connect'))->not->toBe(WAG_ACCOUNT)
        ->and($return())->toBeNull();

    wagStore(['enabled' => false]);
    expect($start('email'))->not->toBe(WAG_ACCOUNT)
        ->and($return())->toBe('shop@example.test');
});

// ── from the next sign-in ─────────────────────────────────────────────────────────────

/** Signs $user in as a sign-in page does, in a session of its own on the website's host. */
function wagSignIn(TestCase $test, User $user): void
{
    $test->flushSession();
    Auth::forgetGuards();
    $test->actingAs($user)->withSession([SignedInDevices::SIGNED_IN_AT => now()->getTimestamp()]);
}

it('leaves a session from before the switch free until it ends, and asks at the next sign-in', function (): void {
    $this->freezeSecond();
    $owner = wagMember(app: true);
    $member = wagMember();
    wagSignIn($this, $member);
    $dashboard = wagSnapshot((string) $this->get('http://a.test/admin')->assertOk()->getContent(), 'admin.dashboard');

    $this->travel(1)->seconds();
    app(Tenancy::class)->enter(1, fn () => app(MemberAuthenticatorSwitch::class)->set($owner, true));
    $this->travel(5)->minutes();
    $this->get('http://a.test/admin')->assertOk();
    wagUpdate($this, $member, [$dashboard], [], [['$refresh']])->assertOk();
    $this->get('http://a.test/admin/account')->assertOk()->assertDontSee(__('admin.account.tfa_site_need_title'));
    // a new session id, as after a password change, is still the same sign-in
    session()->regenerate(true);
    $this->get('http://a.test/admin')->assertOk();

    wagSignIn($this, $member);
    $this->get('http://a.test/admin')->assertRedirect(WAG_ACCOUNT);
    wagUpdate($this, $member, [$dashboard], [], [['$refresh']])->assertForbidden();
});

it('takes a member who came in by the emailed code straight to the account page, with no reminder whose buttons would be refused', function (bool $asks, bool $passkeys): void {
    Notification::fake();
    $member = wagMember();
    if ($asks) {
        wagStore(['enabled' => true, 'since' => now()->utc()->format('Y-m-d\TH:i:s\Z')]);
    }
    // a time left in the browser's session by an earlier sign-in, before the switch: the new one replaces it
    session([SignedInDevices::SIGNED_IN_AT => now()->subDay()->getTimestamp()]);
    stageSecondStep($member, 'a.test');
    app(Tenancy::class)->enter(1, fn () => app(EmailOtp::class)->send($member));
    $note = Notification::sent($member, EmailOtpNotification::class)->last();
    $code = (string) (new ReflectionProperty($note, 'code'))->getValue($note);
    $page = (string) $this->get('http://a.test/admin/otp/challenge')->assertOk()->getContent();

    $passed = $this->withHeader('X-Livewire', '1')->postJson('http://a.test/livewire/update', ['components' => [[
        'snapshot' => wagSnapshot($page, 'admin.otp-challenge'), 'updates' => ['pkSupported' => $passkeys, 'code' => $code],
        'calls' => [['method' => 'verify', 'params' => [], 'metadata' => []]],
    ]]])->assertOk();
    $this->flushHeaders();
    $this->assertAuthenticatedAs($member);

    if (! $asks) {
        // the reminder a website that asks for nothing shows here
        expect($passed->json('components.0.effects.redirect'))->toBeNull()
            ->and(json_decode((string) $passed->json('components.0.snapshot'), true)['data']['phase'])->toBe('offer');

        return;
    }
    $to = (string) $passed->json('components.0.effects.redirect');
    expect($to)->toStartWith('http://a.test/admin');
    $this->get($to)->assertRedirect(WAG_ACCOUNT);
    $this->get(WAG_ACCOUNT)->assertOk()->assertSee(__('admin.account.tfa_site_need_title'));
})->with(['the website asks' => true, 'it does not' => false])->with(['a browser with passkeys' => true, 'one without' => false]);

it('lets a signed-in person without the app accept an invitation to a website that asks for it', function (): void {
    Notification::fake();
    $owner = wagMember(app: true);
    $person = User::factory()->create(['email' => 'khach-moi@example.test']);
    $token = app(Tenancy::class)->enter(1, function () use ($owner): string {
        $roles = PermissionRegistry::tenantRoleTemplates('corporate');
        grantRole(User::factory()->create(), 'viewer', $roles['viewer']['permissions']);
        foreach (['owner', 'viewer'] as $name) {
            Role::findByName($name, PermissionRegistry::GUARD)->forceFill(['level' => $roles[$name]['level']])->save();
        }

        return app(InviteMember::class)->handle($owner->fresh(), 'khach-moi@example.test', [Role::findByName('viewer', PermissionRegistry::GUARD)])->token;
    });
    app(TeamContext::class)->forget();
    wagStore();

    $page = (string) $this->actingAs($person)->get('http://a.test/admin/invitations/'.$token)->assertOk()->getContent();
    $joined = wagUpdate($this, $person, [wagSnapshot($page, app('livewire.finder')->normalizeName(AcceptInvitation::class))], [], [['join']])->assertOk();
    expect($joined->json('components.0.effects.redirect'))->toBe('http://a.test/admin');
    $this->actingAs($person->fresh())->get('http://a.test/admin')->assertRedirect(WAG_ACCOUNT);
});

it('asks a member whose app was removed elsewhere at their next request, unless they signed in before the switch', function (): void {
    $this->freezeSecond();
    $member = wagMember(app: true);
    $remove = fn () => $member->forceFill(['two_factor_confirmed_at' => null])->save();
    wagStore(['enabled' => true, 'since' => now()->utc()->format('Y-m-d\TH:i:s\Z')]);
    wagSignIn($this, $member);
    $this->get('http://a.test/admin')->assertOk();
    $remove();
    $this->get('http://a.test/admin')->assertRedirect(WAG_ACCOUNT);

    $this->withSession([SignedInDevices::SIGNED_IN_AT => now()->subMinute()->getTimestamp()])->get('http://a.test/admin')->assertOk();
});

it('asks by the second, and asks whenever either time cannot be read', function (): void {
    $this->freezeSecond();
    $now = now()->getTimestamp();
    $asks = fn (array $stored, ?int $signedInAt): bool => app(Tenancy::class)->enter(1, function () use ($stored, $signedInAt): bool {
        app(SettingsRepository::class)->put('admin_access', 'require_authenticator', $stored);
        MemberAuthenticatorSwitch::keep(cache()->store(), 1, $stored);

        return app(MemberAuthenticatorSwitch::class)->asks($signedInAt);
    });
    $since = ['enabled' => true, 'since' => now()->utc()->format('Y-m-d\TH:i:s\Z')];

    expect($asks($since, $now - 1))->toBeFalse()
        ->and($asks($since, $now))->toBeTrue()
        ->and($asks($since, $now + 1))->toBeTrue()
        ->and($asks($since, null))->toBeTrue()
        ->and($asks(['enabled' => false, 'since' => $since['since']], $now))->toBeFalse();
    foreach ([null, '', 'yesterday', $now, ['x'], '2026-02-31T00:00:00Z', '2026-12-30 16:00:00', '2026-12-30T16:00:00+07:00'] as $bad) {
        expect($asks(['enabled' => true, 'since' => $bad], 1))->toBeTrue();
    }
    expect($asks(['enabled' => true], 1))->toBeTrue();
});

it('writes when it was turned on, keeps that time while it stays on, and moves it when turned on again', function (): void {
    $this->freezeSecond();
    $owner = wagMember(app: true);
    $set = fn (bool $on): bool => app(Tenancy::class)->enter(1, fn (): bool => app(MemberAuthenticatorSwitch::class)->set($owner, $on));
    $stored = fn (): ?array => app(Tenancy::class)->enter(1, fn (): ?array => app(SettingsRepository::class)->get('admin_access', 'require_authenticator'));
    $first = now()->utc()->format('Y-m-d\TH:i:s\Z');

    $set(true);
    expect($stored())->toEqual(['enabled' => true, 'since' => $first]);
    $this->travel(1)->hours();
    $set(true);
    expect($stored())->toEqual(['enabled' => true, 'since' => $first]);
    $set(false);
    expect($stored())->toEqual(['enabled' => false]);
    $set(true);
    expect($stored())->toEqual(['enabled' => true, 'since' => now()->utc()->format('Y-m-d\TH:i:s\Z')])->not->toEqual(['enabled' => true, 'since' => $first]);
});

it('stamps every sign-in with its time: whatever signs a person in raises the one event that does', function (): void {
    $this->freezeSecond();
    $member = wagMember();
    $request = Request::create('http://a.test/admin/login');
    $request->setLaravelSession(session()->driver());
    app()->instance('request', $request);
    Auth::login($member);
    expect(session(SignedInDevices::SIGNED_IN_AT))->toBe(now()->getTimestamp());

    // no other road into a session in the code: each would leave the time out
    $roads = [];
    foreach (File::allFiles(app_path()) as $file) {
        if (preg_match('/loginUsingId|onceUsingId|Auth::attempt|Auth::guard\([^)]*\)->(login|attempt)|quietLogin/', $file->getContents()) === 1) {
            $roads[] = $file->getRelativePathname();
        }
    }
    expect($roads)->toBe([]);
});

// ── the account page ──────────────────────────────────────────────────────────────────

it('says on the account page that the website asks for the app, and draws no other component there', function (): void {
    $member = wagMember();
    $title = __('admin.account.tfa_site_need_title');
    $this->actingAs($member)->get('http://a.test/admin/account')->assertOk()->assertDontSee($title);

    wagStore();
    $html = (string) $this->actingAs($member)->get('http://a.test/admin/account')->assertOk()
        ->assertSee($title)->assertDontSee(__('admin.account.tfa_plat_need_title'))->getContent();
    preg_match_all('/wire:snapshot="([^"]*)"/', $html, $found);
    $names = array_map(fn (string $raw): mixed => json_decode(html_entity_decode($raw, ENT_QUOTES), true)['memo']['name'] ?? null, $found[1]);
    expect(array_values(array_unique($names)))->toBe(['admin.account'])
        ->and($html)->toContain('data-bs-lazy="bsBell"');
});

it('keeps a member from turning the app off while the website asks for it, and says whose rule it is', function (): void {
    $member = wagMember(app: true);
    $open = fn (): string => (string) $this->actingAs($member->fresh())->get('http://a.test/admin/account?tab=security')->assertOk()->getContent();
    $dialog = wagUpdate($this, $member, [wagSnapshot($open())], [], [['openDialog', ['disable']]])->assertOk()->json('components.0.snapshot');
    expect(json_decode($dialog, true)['data']['dialog'])->toBe('disable');

    wagStore();
    // the dialog was open before the website asked for it
    wagUpdate($this, $member, [$dialog], ['confirmPassword' => 'wag-password-123'], [['disableTwoFactor']])->assertForbidden();
    expect($member->fresh()->two_factor_confirmed_at)->not->toBeNull();
    $html = $open();
    expect($html)->toContain(e(__('admin.account.tfa_site_rule')))->toContain(e(__('admin.account.tfa_site_chip')))
        ->not->toContain(e(__('admin.account.tfa_plat_rule')))->not->toContain(e(__('admin.account.tfa_plat_chip')))->not->toContain(e(__('admin.account.pk_plat_rule')));
    $refused = wagUpdate($this, $member, [wagSnapshot($html)], [], [['openDialog', ['disable']]])->assertOk()->json('components.0.snapshot');
    expect(json_decode($refused, true)['data']['dialog'])->not->toBe('disable');

    wagStore(['enabled' => false]);
    wagUpdate($this, $member, [$dialog], ['confirmPassword' => 'wag-password-123'], [['disableTwoFactor']])->assertOk();
    expect($member->fresh()->two_factor_confirmed_at)->toBeNull();
});

it('reads the switch without a query of its own once it is kept, and drops the kept answer with a write', function (): void {
    $member = wagMember();
    $asked = 0;
    DB::listen(function (QueryExecuted $query) use (&$asked): void {
        $asked += (int) in_array('require_authenticator', $query->bindings, true);
    });
    $this->actingAs($member)->get('http://a.test/admin')->assertOk();
    expect($asked)->toBe(1);
    $this->actingAs($member)->get('http://a.test/admin')->assertOk();
    expect($asked)->toBe(1);

    wagStore();
    $this->actingAs($member)->get('http://a.test/admin')->assertRedirect(WAG_ACCOUNT);
});

// ── what the refused member reads ─────────────────────────────────────────────────────

it('uses the words of the account page for what the website asks, and for the switch that cannot go off', function (): void {
    wagStore();
    $member = wagMember();
    $this->actingAs($member)->get('http://a.test/admin/account?tab=security')->assertOk()
        ->assertSee('Cần bật xác thực 2 lớp trước khi làm việc trên website này.')
        ->assertSee('Chủ website đã yêu cầu mọi thành viên bật ứng dụng xác thực. Làm theo 3 bước ở thẻ "Xác thực 2 lớp" bên dưới, mất khoảng 2 phút. Chưa bật xong thì chỉ mở được trang Tài khoản của tôi.');

    $member->forceFill(['two_factor_confirmed_at' => now()])->save();
    $this->actingAs($member->fresh())->get('http://a.test/admin/account?tab=security')->assertOk()
        ->assertSee('Bắt buộc trên website này')->assertSee('Website này bắt buộc thành viên dùng ứng dụng xác thực nên bạn không tắt được.');
});

it('says on the page of a refused form or update that the app is needed, with one way on', function (bool $password): void {
    $member = wagMember();
    $dashboard = wagSnapshot((string) $this->actingAs($member)->get('http://a.test/admin/users')->assertOk()->getContent(), 'admin.users.index');
    if (! $password) {
        DB::connection('pgsql_admin')->table('users')->where('id', $member->id)->update(['password' => '']);
        $this->flushSession();
    }
    wagStore();
    $post = wagPostedPage();

    foreach ([
        $this->actingAs($member->fresh())->post(wagAddress($post)),
        wagUpdate($this, $member->fresh(), [$dashboard], [], [['$refresh']]),
    ] as $answer) {
        $answer->assertForbidden()->assertSeeHtml('data-te-page="authenticator"')
            ->assertSee(__('admin.account.tfa_site_need_title'))
            ->assertSee(__($password ? 'errors.authenticator.line' : 'errors.authenticator.line_no_password'))
            ->assertSeeHtml('href="'.e(WAG_ACCOUNT).'"')->assertSee(__('admin.adv.app.open'))
            ->assertDontSee('bên dưới')->assertDontSee(__('errors.noperm.request'))->assertDontSee('không phải lỗi của máy bạn');
    }
})->with(['with a password' => true, 'without a password' => false]);

it('keeps the ordinary page for a member who lacks a role, whatever the website asks', function (): void {
    wagStore();
    $this->actingAs(wagMember(app: true, role: 'editor'))->get('http://a.test/admin/settings/advanced')->assertForbidden()
        ->assertSeeHtml('data-te-page="noperm"')->assertDontSee(__('admin.account.tfa_site_need_title'));
});

it('leaves the quick search out of the held account page, and in for everybody else', function (): void {
    $member = wagMember();
    $page = fn (): string => (string) $this->actingAs($member->fresh())->get('http://a.test/admin/account')->assertOk()->getContent();
    expect($page())->toContain('id="admin-search-trigger"', e(__('admin.search_placeholder')));

    wagStore();
    expect($page())->not->toContain('id="admin-search-trigger"')->not->toContain(e(__('admin.search_placeholder')));
});

it('lets a held member of several websites see the list and leave, with no offer of a page that would be refused', function (): void {
    $member = wagMember();
    app(Tenancy::class)->enter(2, fn () => grantRole($member, 'owner', []));
    wagStore();

    $answer = $this->actingAs($member->fresh())->getJson('http://a.test/admin/websites/mine')->assertOk();
    expect($answer->json('sites'))->toHaveCount(2)->and($answer->json('create'))->toBeNull();
});
