<?php

use App\Modules\Admin\Livewire\EmailOtpChallenge;
use App\Modules\Admin\Livewire\Login;
use App\Modules\Admin\Livewire\TwoFactorChallenge;
use App\Modules\Admin\Notifications\EmailOtpNotification;
use App\Modules\Admin\Support\EmailOtp;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\TwoFactor\TwoFactorService;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Http\Middleware\EnsurePlatformAccess;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * P0.8 — two-plane routing skeleton. Three planes with distinct middleware stacks:
 *   • storefront — public, tenant context
 *   • admin      — tenant context + auth (on the tenant's own domain, /admin)
 *   • platform   — operator host, auth + platform role
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
});

// ── Storefront ────────────────────────────────────────────────────────────────
it('serves the storefront on a tenant host within its context', function (): void {
    seedHomepage(1, 'A home');
    seedHomepage(2, 'B home');

    expect($this->get('http://a.test/')->assertOk()->getContent())->toContain('A home');
    expect($this->get('http://b.test/')->assertOk()->getContent())->toContain('B home');
});

it('404s the storefront on an unknown host', function (): void {
    $this->get('http://nope.test/')->assertNotFound();
});

it('refuses a suspended site: its state page for the storefront, 403 for its admin', function (): void {
    seedHomepage(1, 'A home');
    seedHomepage(2, 'B home');
    DB::connection('pgsql_admin')->table('sites')->where('id', 2)->update(['status' => 'suspended']);

    $this->get('http://a.test/')->assertOk();
    expect($this->get('http://b.test/')->assertStatus(503)->getContent())->not->toContain('B home');
    $this->get('http://b.test/admin/login')->assertForbidden();
});

// ── Tenant admin ────────────────────────────────────────────────────────────────
it('redirects an unauthenticated visitor on the admin plane to the tenant login', function (): void {
    $this->get('http://a.test/admin')->assertRedirect('http://a.test/admin/login');
});

it('serves the admin shell to a site member in tenant context', function (): void {
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'editor', ['entries.view']));

    $this->actingAs($user)->get('http://a.test/admin')
        ->assertOk()
        ->assertSee(__('admin.dashboard'));
});

// ── Platform ────────────────────────────────────────────────────────────────────
it('redirects an unauthenticated visitor on the platform plane to login', function (): void {
    // the host's front page is the public intro; the console behind it needs a sign-in
    $this->get('http://platform.bswebsaas.test/tenants')->assertRedirect('http://platform.bswebsaas.test/login');
});

it('forbids a non-operator on the platform plane', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)->getJson('http://platform.bswebsaas.test/tenants')->assertForbidden();
});

it('refuses a non-operator at login on the platform plane, before any session', function (): void {
    // A valid, verified tenant user (no platform role) submitting correct credentials on the
    // operator host is refused at login. The gate runs before 2FA is staged, so no authenticated
    // session is ever established on the platform plane — not merely blocked downstream.
    $user = User::factory()->create(); // random verified email, factory password 'password'
    $this->app->instance('request', Request::create('http://platform.bswebsaas.test/login', 'GET'));

    Livewire::test(Login::class)
        ->set('email', $user->email)
        ->set('password', 'password')
        ->call('login')
        ->assertHasErrors('email');

    $this->assertGuest();
    expect(session('2fa.user_id'))->toBeNull();
});

it('lets a platform operator through login to the mandatory second factor', function (): void {
    // Positive control: the gate must not over-block. A real operator with correct credentials
    // still reaches the mandatory 2FA challenge on the platform plane.
    $user = User::factory()->create(['two_factor_confirmed_at' => now()]);
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole('super_admin'));
    $this->app->instance('request', Request::create('http://platform.bswebsaas.test/login', 'GET'));

    Livewire::test(Login::class)
        ->set('email', $user->email)
        ->set('password', 'password')
        ->call('login')
        ->assertHasNoErrors()
        ->assertRedirect(route('platform.two-factor.challenge'));

    $this->assertGuest();
    expect(session('2fa.user_id'))->not->toBeNull();
});

it('guards every authenticated platform-host route with the platform middleware', function (): void {
    // Security invariant: any route on the operator host that requires auth must ALSO carry the
    // `platform` gate. Guest routes (login/forgot/reset/challenges) have no `auth` and are
    // excluded; the shared /livewire/update route is not on the platform domain. A new protected
    // platform route that forgot `platform` would be reachable by any authenticated tenant user.
    $platformHost = (string) config('tenancy.platform_host');

    $has = fn (Route $route, string $alias, string $class): bool => collect($route->gatherMiddleware())
        ->contains(fn (mixed $m): bool => $m === $alias || $m === $class || str_starts_with((string) $m, $alias.':'));

    $unguarded = collect(app('router')->getRoutes()->getRoutes())
        ->filter(fn (Route $route): bool => $route->getDomain() === $platformHost)
        ->filter(fn (Route $route): bool => $has($route, 'auth', Authenticate::class))
        ->reject(fn (Route $route): bool => $has($route, 'platform', EnsurePlatformAccess::class))
        // the one exception, named: signing out needs no role (one taken away while signed in still
        // leaves a session to end), and it only ends the caller's own session
        ->reject(fn (Route $route): bool => $route->getName() === 'platform.logout')
        ->map(fn (Route $route): string => $route->uri())
        ->values()
        ->all();

    expect($unguarded)->toBe([]);
    expect(app('router')->getRoutes()->getByName('platform.logout')?->methods())->toBe(['POST']);
});

it('keeps the console host\'s open (no sign-in) routes to an exact list', function (): void {
    // The test above only checks routes that DO carry `auth`; a console screen registered by mistake
    // in the guest group (no `auth` at all) would slip past it and be served to anyone. Every route
    // on the operator host without `auth` must be one of these, named; a new open page is added here
    // on purpose, never by accident.
    $platformHost = (string) config('tenancy.platform_host');

    $open = collect(app('router')->getRoutes()->getRoutes())
        ->filter(fn (Route $route): bool => $route->getDomain() === $platformHost)
        ->reject(fn (Route $route): bool => collect($route->gatherMiddleware())
            ->contains(fn (mixed $m): bool => $m === 'auth' || $m === Authenticate::class || str_starts_with((string) $m, 'auth:')))
        ->map(fn (Route $route): string => $route->getName() ?? $route->uri())
        ->sort()
        ->values()
        ->all();

    expect($open)->toBe([
        // what an application asks before anybody signs in; the consent page itself needs a sign-in. A call
        // to a website's MCP server (mcp.site, beside its two "method not allowed") proves itself by its token
        'mcp.metadata.resource',
        'mcp.metadata.server',
        'mcp.oauth.register',
        'mcp.oauth.token',
        'mcp.site',
        'mcp/sites/{ulid}',
        'mcp/sites/{ulid}',
        'platform.admin-address',
        'platform.admin-unknown',
        'platform.bot-check', // JSON only: a signed challenge for the page's own script, limited per visitor
        'platform.dashboard',
        'platform.email.not-me',
        'platform.locale',
        'platform.login',
        'platform.otp.challenge',
        'platform.password.request',
        'platform.password.reset',
        'platform.price-page',
        'platform.price-page.en',
        'platform.session.expired',
        'platform.session.state',
        'platform.staff.accept',   // the mailed invitation link, before the person has an account
        'platform.two-factor.challenge',
        'platform.unknown',
        'platform.verification.verify',
    ]);
});

it('throttles a valid non-operator on the platform plane exactly like a bad password (no oracle)', function (): void {
    // A valid tenant credential refused on the operator host must ACCUMULATE the per-email throttle
    // so it locks out at MAX_ATTEMPTS identically to a wrong password. Otherwise the throttle timing
    // is a credential-validity oracle ("never locked out" ⇒ valid non-operator account).
    $user = User::factory()->create();
    $this->app->instance('request', Request::create('http://platform.bswebsaas.test/login', 'GET'));
    $key = 'admin-login:'.sha1(Str::lower($user->email).'|'.(string) request()->ip());

    foreach (range(1, 5) as $ignored) {
        Livewire::test(Login::class)
            ->set('email', $user->email)->set('password', 'password')
            ->call('login')->assertHasErrors('email');
    }

    // Pre-fix this was false (clear() reset the counter every attempt); the gate must leave it tripped.
    expect(RateLimiter::tooManyAttempts($key, 5))->toBeTrue();
});

it('never authenticates a non-operator on the platform plane at the TOTP challenge', function (): void {
    // Defense in depth: even if a 2fa.user_id were somehow staged for a non-operator on the operator
    // host, the challenge must refuse to Auth::login them — the operator-only rule holds at the point
    // of session creation, not only at the login gate.
    $user = User::factory()->create(['two_factor_confirmed_at' => now()]);
    $this->app->instance('request', Request::create('http://platform.bswebsaas.test/two-factor/challenge', 'GET'));
    stageSecondStep($user);

    Livewire::test(TwoFactorChallenge::class)
        ->set('code', '000000')
        ->call('verify')
        ->assertRedirect('http://platform.bswebsaas.test/login');

    $this->assertGuest();
    expect(session('2fa.user_id'))->toBeNull();
});

it('never authenticates a non-operator on the platform plane at the email-OTP challenge', function (): void {
    $user = User::factory()->create();
    $this->app->instance('request', Request::create('http://platform.bswebsaas.test/otp/challenge', 'GET'));
    stageSecondStep($user);

    Livewire::test(EmailOtpChallenge::class)
        ->set('code', '000000')
        ->call('verify')
        ->assertRedirect('http://platform.bswebsaas.test/login');

    $this->assertGuest();
    expect(session('2fa.user_id'))->toBeNull();
});

it('sends an operator who passes a second-factor step on the console straight to the customer list', function (string $step): void {
    // Straight there: the host's «/» is the public front page now, so landing on it would cost one
    // more redirect.
    $user = User::factory()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole('super_admin'));
    Notification::fake();

    if ($step === 'app') {
        $secret = app(TwoFactorService::class)->generateSecret();
        app(TwoFactorService::class)->enable($user, $secret, totpCode($secret, -1));
        $this->app->instance('request', Request::create('http://platform.bswebsaas.test/two-factor/challenge', 'GET'));
        stageSecondStep($user);
        $page = Livewire::test(TwoFactorChallenge::class)->set('pkSupported', false)->set('code', totpCode($secret));
    } else {
        $this->app->instance('request', Request::create('http://platform.bswebsaas.test/otp/challenge', 'GET'));
        app(EmailOtp::class)->send($user);
        $code = null;
        Notification::assertSentTo($user, EmailOtpNotification::class, function (EmailOtpNotification $note) use (&$code): bool {
            $code = (new ReflectionProperty($note, 'code'))->getValue($note);

            return true;
        });
        stageSecondStep($user);
        $page = Livewire::test(EmailOtpChallenge::class)->set('pkSupported', false)->set('code', (string) $code);
    }

    $page->call('verify')->assertHasNoErrors()->assertRedirect(route('platform.tenants.index'));
    $this->assertAuthenticatedAs($user);
})->with(['authenticator app' => 'app', 'emailed code' => 'email']);

it('lands an authenticated platform operator on the Tenants console', function (): void {
    $user = User::factory()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole('super_admin'));

    // 2FA is enforced at login (TOTP or email-OTP), not by a console middleware gate; the
    // platform root now lands the operator on the Tenants list (S0 — the operator console's
    // home), replacing the earlier System-Email redirect.
    $this->actingAs($user)->get('http://platform.bswebsaas.test/')
        ->assertRedirect(route('platform.tenants.index'));
});

it('serves the System Email console to a super_admin operator', function (): void {
    $user = User::factory()->create(['two_factor_confirmed_at' => now()]);
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole('super_admin'));

    $this->actingAs($user)->get(route('platform.settings.email'))
        ->assertOk()
        ->assertSee(__('admin.system_email'));
});
