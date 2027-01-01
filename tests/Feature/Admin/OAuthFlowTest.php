<?php

use App\Modules\Admin\Support\OAuthError;
use App\Modules\Admin\Support\OAuthFlow;
use App\Modules\Admin\Support\OAuthState;
use App\Modules\Admin\Support\SecretCipher;
use App\Modules\Admin\Support\SettingsRepository;
use App\Modules\Admin\Support\SocialLinkGrant;
use App\Modules\Identity\Models\SocialIdentity;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\PermissionRegistrar;

/*
 * Centralized OAuth2 — social login + email-sender connect. ONE canonical redirect URI is
 * registered with each provider; start() stashes a single-use, PKCE-bound state and sends
 * the user to the provider; the central callback resolves the origin from that state.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    // The platform's shared sign-in apps live in platform_settings, which nothing rolls back.
    DB::connection('pgsql_admin')->statement('truncate platform_settings restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
});

it('redirects social-login start to the tenant login when the provider is not configured', function (): void {
    $this->get('http://a.test/admin/oauth/google/start?purpose=login')
        ->assertRedirectContains('/admin/login')
        ->assertSessionHasErrors('oauth');
});

it('requires authentication to start an email-sender connect', function (): void {
    $this->get('http://a.test/admin/oauth/google/start?purpose=email')
        ->assertRedirectContains('/admin/login');
});

it('requires authentication to start a social account connect', function (): void {
    $this->get('http://a.test/admin/oauth/google/start?purpose=connect')
        ->assertRedirectContains('/admin/login');
});

it('sends a configured social-login start to the provider with a PKCE-bound state', function (): void {
    // SecretCipher needs a dedicated key; the test env does not set one.
    config(['admin.encryption_key' => 'base64:'.base64_encode('0123456789abcdef0123456789abcdef')]);

    app(Tenancy::class)->enter(1, fn () => app(SettingsRepository::class)->put('oauth_social', 'google', [
        'client_id' => 'test-client-id',
        'client_secret' => SecretCipher::encrypt('test-secret'),
        'enabled' => true,
    ]));

    $this->get('http://a.test/admin/oauth/google/start?purpose=login')
        ->assertRedirectContains('accounts.google.com/o/oauth2/v2/auth')
        ->assertRedirectContains('client_id=test-client-id')
        ->assertRedirectContains('code_challenge=')
        ->assertRedirectContains('code_challenge_method=S256')
        ->assertRedirectContains('access_type=offline');
});

it('asks Google for lasting access where a mailbox is connected or a person signs in', function (string $purpose): void {
    $url = app(OAuthFlow::class)->authorizeUrl('google', $purpose, 'id', 'https://a.test/oauth/callback', 's');
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    expect($query)->toHaveKey('access_type', 'offline')->toHaveKey('prompt', 'consent');
})->with(['login', 'email', 'connect']);

it('rejects an OAuth callback carrying an unknown state', function (): void {
    $location = (string) $this->get('http://a.test/oauth/callback?state=bogus&code=whatever')->headers->get('Location');

    expect($location)->toBe(consoleSignIn('state_mismatch'));
});

// ── finish() browser-binding (login-CSRF / session-fixation) ──────────────────────
// The single-use login token alone is not enough: finish() also requires the HttpOnly nonce
// cookie set on the initiating browser at start(). A captured/replayed/forged token completing
// into a different browser has no matching cookie and is refused.

it('never sends the browser back to an origin that is not a verified domain of a site', function (string $origin): void {
    DB::connection('pgsql_admin')->table('domains')->insert([
        'site_id' => 1, 'hostname' => 'waiting.example', 'kind' => 'custom', 'is_primary' => false,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    Cache::put('oauth-state:the-state', [
        'origin' => $origin, 'provider' => 'google', 'purpose' => 'login',
        'verifier' => 'v', 'user_id' => null, 'nonce' => 'n',
    ], 600);

    $location = (string) $this->get('http://a.test/oauth/callback?code=the-code&state=the-state')->headers->get('Location');

    expect($location)->toBe(consoleSignIn('failed'))
        ->not->toContain((string) parse_url($origin, PHP_URL_HOST));
})->with([
    'attached but not verified' => ['https://waiting.example'],
    'not attached at all' => ['https://evil.example'],
]);

it('sets a browser-bound nonce cookie when starting social login', function (): void {
    config(['admin.encryption_key' => 'base64:'.base64_encode('0123456789abcdef0123456789abcdef')]);

    app(Tenancy::class)->enter(1, fn () => app(SettingsRepository::class)->put('oauth_social', 'google', [
        'client_id' => 'test-client-id',
        'client_secret' => SecretCipher::encrypt('test-secret'),
        'enabled' => true,
    ]));

    $response = $this->get('http://a.test/admin/oauth/google/start?purpose=login')
        ->assertRedirectContains('accounts.google.com')
        ->assertCookie('oauth_login_nonce');

    // The whole browser-binding defense rests on SameSite=lax (so the cookie survives the cross-site
    // top-level GET back from the callback domain) + HttpOnly. Pin both so a later edit that flips them
    // to 'strict' / non-HttpOnly cannot pass CI while silently breaking real logins in prod.
    $cookie = collect($response->headers->getCookies())
        ->first(fn ($c): bool => $c->getName() === 'oauth_login_nonce');
    expect($cookie)->not->toBeNull()
        ->and($cookie->getSameSite())->toBe('lax')
        ->and($cookie->isHttpOnly())->toBeTrue();
});

it('completes oauth finish when the browser nonce matches the login token', function (): void {
    $user = User::factory()->create();
    $nonce = 'the-initiating-browser-nonce';
    Cache::put('oauth-login:tok-ok', ['uid' => $user->getKey(), 'account' => $user->signInFingerprint(), 'nonce' => hash('sha256', $nonce), 'trusted' => true], 120);

    $this->withCookie('oauth_login_nonce', $nonce)
        ->get('http://a.test/admin/oauth/finish?token=tok-ok')
        ->assertRedirect('http://a.test/admin');

    $this->assertAuthenticatedAs($user->fresh());
    expect(session('signed_in_host'))->toBe('a.test');
});

it('asks a login token that does not vouch for the mailbox for the emailed code', function (): void {
    Notification::fake();
    $user = User::factory()->create();
    $nonce = 'the-initiating-browser-nonce';
    // no 'trusted' flag at all means no shortcut
    Cache::put('oauth-login:tok-plain', ['uid' => $user->getKey(), 'account' => $user->signInFingerprint(), 'nonce' => hash('sha256', $nonce), 'provider' => 'facebook'], 120);

    $this->withCookie('oauth_login_nonce', $nonce)
        ->get('http://a.test/admin/oauth/finish?token=tok-plain')
        ->assertRedirect(route('admin.otp.challenge'));

    $this->assertGuest();
    expect(session('2fa.user_id'))->toBe($user->getKey());
});

it('signs no platform staff in on a website\'s host, answering as for any failed sign-in', function (string $role, bool $withApp): void {
    Notification::fake();
    $user = User::factory()->create(['two_factor_confirmed_at' => $withApp ? now() : null]);
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
    app(PlatformAccess::class)->forgetMemo();
    app(TeamContext::class)->forget();
    $nonce = 'the-initiating-browser-nonce';
    Cache::put('oauth-login:tok-staff', ['uid' => $user->getKey(), 'account' => $user->signInFingerprint(), 'nonce' => hash('sha256', $nonce), 'provider' => 'google', 'trusted' => true], 120);

    $this->withCookie('oauth_login_nonce', $nonce)
        ->get('http://a.test/admin/oauth/finish?token=tok-staff')
        ->assertRedirect(route('admin.login'))
        ->assertSessionHasErrors(['email' => __('admin.oauth_failed')]);

    $this->assertGuest();
    expect(session('2fa.user_id'))->toBeNull();
    Notification::assertNothingSent(); // no sign-in code mailed
})->with([
    'super_admin without the app' => ['super_admin', false],
    'support without the app' => ['support', false],
    'super_admin with the app' => ['super_admin', true],
]);

it('signs in with a token once, also when another request still finds it', function (): void {
    $user = User::factory()->create();
    $kept = ['uid' => $user->getKey(), 'account' => $user->signInFingerprint(), 'nonce' => hash('sha256', 'the-nonce'), 'provider' => 'google', 'trusted' => true];
    Cache::put('oauth-login:tok-twice', $kept, 120);
    $this->withCookie('oauth_login_nonce', 'the-nonce')->get('http://a.test/admin/oauth/finish?token=tok-twice');
    $this->assertAuthenticatedAs($user);

    auth()->logout();
    Cache::put('oauth-login:tok-twice', $kept, 120);
    $this->withCookie('oauth_login_nonce', 'the-nonce')->get('http://a.test/admin/oauth/finish?token=tok-twice')
        ->assertRedirectContains('/admin/login');
    $this->assertGuest();
});

it('refuses oauth finish when the browser presents no nonce cookie', function (): void {
    $user = User::factory()->create();
    Cache::put('oauth-login:tok-nocookie', ['uid' => $user->getKey(), 'account' => $user->signInFingerprint(), 'nonce' => hash('sha256', 'real-nonce')], 120);

    // A replayed token in a browser that never began the flow — no nonce cookie.
    $this->get('http://a.test/admin/oauth/finish?token=tok-nocookie')
        ->assertRedirectContains('/admin/login');

    $this->assertGuest();
});

it('refuses oauth finish when the browser nonce does not match the token', function (): void {
    $user = User::factory()->create();
    Cache::put('oauth-login:tok-wrong', ['uid' => $user->getKey(), 'account' => $user->signInFingerprint(), 'nonce' => hash('sha256', 'real-nonce')], 120);

    $this->withCookie('oauth_login_nonce', 'a-different-nonce')
        ->get('http://a.test/admin/oauth/finish?token=tok-wrong')
        ->assertRedirectContains('/admin/login');

    $this->assertGuest();
});

// ── email-sender connect is a site setting ──────────────────────────────────────────
// Connecting a mailbox changes how the whole website sends mail — sign-in codes, invitations —
// so it takes the same right as the Email settings screen (settings.manage on THIS site), checked
// when the flow starts and again when the provider answers. Signing in on a site's host does not
// require membership, so "signed in" alone would let any account hijack another site's sender.

/** Site $site has its own mail OAuth app, so a connect can start there. */
function configureEmailOAuth(int $site): void
{
    config(['admin.encryption_key' => 'base64:'.base64_encode('0123456789abcdef0123456789abcdef')]);

    app(Tenancy::class)->enter($site, fn () => app(SettingsRepository::class)->put('email', 'config', [
        'method' => 'smtp_password',
        'oauth' => ['client_id' => 'mail-client', 'client_secret' => SecretCipher::encrypt('mail-secret')],
    ]));
}

/** @param  list<string>  $permissions */
function oauthMember(int $site, array $permissions): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter($site, fn () => grantRole($user, 'role-'.$user->getKey(), $permissions));
    app(TeamContext::class)->forget();

    return $user;
}

/** @return array<string, mixed> site $site's email settings */
function siteEmailConfig(int $site): array
{
    return app(Tenancy::class)->enter($site, fn (): array => app(SettingsRepository::class)->get('email') ?? []);
}

it('refuses an email-sender connect from a member who may not manage settings', function (): void {
    configureEmailOAuth(1);
    $viewer = oauthMember(1, ['entries.view']);

    $this->actingAs($viewer)->get('http://a.test/admin/oauth/google/start?purpose=email')
        ->assertForbidden();
});

it('refuses an email-sender connect from an account that is not a member of this site', function (): void {
    configureEmailOAuth(1);
    $otherSiteManager = oauthMember(2, ['settings.manage']);

    $this->actingAs($otherSiteManager)->get('http://a.test/admin/oauth/google/start?purpose=email')
        ->assertForbidden();
});

it('refuses an email-sender connect on a website paused as an idle trial, whose sign-in pages stay open', function (): void {
    configureEmailOAuth(1);
    $manager = oauthMember(1, ['settings.manage']);
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => 'paused']);

    $this->actingAs($manager)->get('http://a.test/admin/oauth/google/start?purpose=email')
        ->assertForbidden();
    expect(DB::connection('pgsql_admin')->table('sites')->where('id', 1)->value('status'))->toBe('paused');
});

it('sends a settings manager to the provider to connect the site sender', function (): void {
    configureEmailOAuth(1);
    $manager = oauthMember(1, ['settings.manage']);

    $this->actingAs($manager)->get('http://a.test/admin/oauth/google/start?purpose=email')
        ->assertRedirectContains('accounts.google.com')
        ->assertRedirectContains('client_id=mail-client');
});

it('connects the sender only if the person still manages settings when the provider answers', function (bool $keepsRight): void {
    configureEmailOAuth(1);
    $manager = oauthMember(1, ['settings.manage']);
    Http::fake([
        'oauth2.googleapis.com/*' => Http::response(['access_token' => 'at', 'refresh_token' => 'rt']),
        'openidconnect.googleapis.com/*' => Http::response(['sub' => '42', 'email' => 'box@example.com']),
    ]);

    $start = $this->actingAs($manager)->get('http://a.test/admin/oauth/google/start?purpose=email');
    parse_str((string) parse_url((string) $start->headers->get('Location'), PHP_URL_QUERY), $query);

    if (! $keepsRight) {
        app(Tenancy::class)->enter(1, fn () => $manager->roles()->detach());
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        app(TeamContext::class)->forget();
    }

    $back = $this->get('http://a.test/oauth/callback?code=the-code&state='.$query['state']);
    if ($keepsRight) {
        // nothing is stored on the callback's host: the website's own host finishes
        expect(siteEmailConfig(1)['method'] ?? null)->toBe('smtp_password');
        $back = $this->withCookie('oauth_login_nonce', (string) $start->getCookie('oauth_login_nonce')?->getValue())
            ->get((string) $back->headers->get('Location'));
    }
    $back->assertRedirectContains('/admin/settings/email');

    $email = siteEmailConfig(1);
    expect($email['method'] ?? null)->toBe($keepsRight ? 'oauth2' : 'smtp_password')
        ->and(isset($email['oauth']['refresh_token']))->toBe($keepsRight);
})->with(['still a manager' => [true], 'right removed meanwhile' => [false]]);

// ── A callback whose single-use state is gone (expired, already used, never ours) ──────────────
// The person goes back to the sign-in page of the website they started from when the state value
// carries a valid signature for a verified domain of a site; anything else lands on the console's
// own sign-in page, never on a host taken from the address.

/** The console host's sign-in page with an OAuth reason code — the dead-end-free fallback. */
function consoleSignIn(string $code): string
{
    return 'http://'.config('tenancy.platform_host').'/login?oauth_error='.$code;
}

function configureSocialGoogle(int $site): void
{
    config(['admin.encryption_key' => 'base64:'.base64_encode('0123456789abcdef0123456789abcdef')]);

    app(Tenancy::class)->enter($site, fn () => app(SettingsRepository::class)->put('oauth_social', 'google', [
        'client_id' => 'test-client-id',
        'client_secret' => SecretCipher::encrypt('test-secret'),
        'enabled' => true,
    ]));
}

/** Starts a social sign-in on the given origin and returns the state sent to the provider. */
function startSocialLogin(object $test, string $origin): string
{
    $location = (string) $test->get($origin.'/admin/oauth/google/start?purpose=login')->headers->get('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

    return (string) $query['state'];
}

it('sends a person whose sign-in state expired back to the sign-in page of their website', function (): void {
    configureSocialGoogle(1);
    $state = startSocialLogin($this, 'http://a.test');
    Cache::forget('oauth-state:'.$state);

    $this->get('http://'.config('tenancy.platform_host').'/oauth/callback?code=the-code&state='.urlencode($state))
        ->assertRedirect('http://a.test/admin/login?oauth_error=state_mismatch');
});

it('keeps the state single-use: a second visit to the callback signs nobody in', function (): void {
    configureSocialGoogle(1);
    Http::fake([
        'oauth2.googleapis.com/*' => Http::response(['access_token' => 'at']),
        'openidconnect.googleapis.com/*' => Http::response(['sub' => '42', 'email' => 'nobody@example.com', 'email_verified' => true]),
    ]);
    $state = startSocialLogin($this, 'http://a.test');
    $callback = 'http://'.config('tenancy.platform_host').'/oauth/callback?code=the-code&state='.urlencode($state);

    $this->get($callback)->assertRedirect('http://a.test/admin/login?oauth_error=no_account');
    Http::assertSentCount(2);

    $this->get($callback)->assertRedirect('http://a.test/admin/login?oauth_error=state_mismatch');
    Http::assertSentCount(2);
    expect(Cache::get('oauth-state:'.$state))->toBeNull();
});

it('never follows a state value that this app did not sign', function (string $state): void {
    $location = (string) $this->get('http://'.config('tenancy.platform_host').'/oauth/callback?code=the-code&state='.urlencode($state))
        ->headers->get('Location');

    // Every forged value names a host that IS a verified site domain: only the signature stops it.
    expect($location)->toBe(consoleSignIn('state_mismatch'))->not->toContain('b.test');
})->with([
    'garbage' => ['bogus'],
    'empty' => [''],
    'four empty parts' => ['...'],
    'signature changed' => [function (): string {
        [$random, $origin, $issued] = explode('.', OAuthState::mint('http://b.test'));

        return $random.'.'.$origin.'.'.$issued.'.'.rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }],
    'host swapped, signature kept' => [function (): string {
        [$random, , $issued, $signature] = explode('.', OAuthState::mint('http://a.test'));

        return $random.'.'.rtrim(strtr(base64_encode('http://b.test'), '+/', '-_'), '=').'.'.$issued.'.'.$signature;
    }],
    'issued time moved, signature kept' => [function (): string {
        [$random, $origin, $issued, $signature] = explode('.', OAuthState::mint('http://b.test'));

        return $random.'.'.$origin.'.'.((int) $issued - 1).'.'.$signature;   // still inside the hour: only the signature refuses it
    }],
    'signed with another key' => [function (): string {
        $random = 'r';
        $origin = rtrim(strtr(base64_encode('http://b.test'), '+/', '-_'), '=');
        $issued = (string) now()->getTimestamp();

        return $random.'.'.$origin.'.'.$issued.'.'.rtrim(strtr(base64_encode(hash_hmac('sha256', 'oauth-state|'.$random.'|'.$origin.'|'.$issued, 'not-the-app-key', true)), '+/', '-_'), '=');
    }],
]);

it('names no origin from a signed state older than an hour, or with no app key set', function (): void {
    $state = OAuthState::mint('http://b.test');
    expect(OAuthState::origin($state))->toBe('http://b.test');

    $this->travel(61)->minutes();
    expect(OAuthState::origin($state))->toBeNull();
    $this->travelBack();

    $this->travel(5)->minutes();
    $ahead = OAuthState::mint('http://b.test');
    $this->travelBack();
    expect(OAuthState::origin($ahead))->toBeNull();

    config(['app.key' => '']);
    expect(OAuthState::origin($state))->toBeNull();
});

it('lands on the console sign-in page for a signed state whose host is no verified site domain', function (string $origin, ?string $purpose): void {
    DB::connection('pgsql_admin')->table('domains')->insert([
        'site_id' => 1, 'hostname' => 'waiting.example', 'kind' => 'custom', 'is_primary' => false,
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $location = (string) $this->get('http://'.config('tenancy.platform_host').'/oauth/callback?state='.urlencode(OAuthState::mint($origin, $purpose)))
        ->headers->get('Location');

    expect($location)->toBe(consoleSignIn('state_mismatch'))
        ->not->toContain((string) parse_url($origin, PHP_URL_HOST));
})->with([
    'attached but not verified' => ['https://waiting.example'],
    'not attached at all' => ['https://evil.example'],
])->with(['a sign-in' => null, 'a pick of pictures' => 'drive_pick']);

it('reads back only a bare origin from a signed state value', function (string $origin, ?string $expected): void {
    [$plain, $pick] = [OAuthState::mint($origin), OAuthState::mint($origin, 'drive_pick')];
    expect([OAuthState::origin($plain), OAuthState::purpose($plain)])->toBe([$expected, null])
        ->and([OAuthState::origin($pick), OAuthState::purpose($pick)])->toBe([$expected, 'drive_pick'])
        ->and(OAuthState::purpose($pick.'x'))->toBeNull();
})->with([
    'plain host' => ['http://a.test', 'http://a.test'],
    'two padding chars' => ['https://ab.example', 'https://ab.example'],
    'with a port' => ['https://abc.example:8443', 'https://abc.example:8443'],
    'with a path' => ['http://a.test/admin', null],
    'another scheme' => ['javascript:alert(1)', null],
    'user info' => ['https://a.test@evil.example', null],
]);

it('reads nothing from a state value that is not a string or is too long', function (): void {
    expect(OAuthState::origin(['x']))->toBeNull()
        ->and(OAuthState::origin(null))->toBeNull()
        ->and(OAuthState::origin(str_repeat('a', 2000)))->toBeNull();
});

it('shows the expired-request sentence on the sign-in page it lands on', function (): void {
    app()->setLocale('vi');

    $this->get('http://a.test/admin/login?oauth_error=state_mismatch')
        ->assertOk()
        ->assertSee(__('admin.oauth_state_mismatch'));
    $this->get(consoleSignIn('state_mismatch'))
        ->assertOk()
        ->assertSee(__('admin.oauth_state_mismatch'));
});

it('holds each call to the provider to its own time', function (): void {
    $limits = [];
    Http::fake(function (Request $request, array $options) use (&$limits): PromiseInterface {
        $limits[] = [$options['connect_timeout'] ?? null, $options['timeout'] ?? null];

        return Http::response(['access_token' => 'at']);
    });
    $flow = app(OAuthFlow::class);
    $flow->exchangeCode('google', 'code', 'id', 'secret', 'https://console.test/oauth/callback');
    $flow->refreshToken('google', 'refresh', 'id', 'secret');
    $flow->userInfo('google', 'at');

    expect($limits)->toHaveCount(3)->each->toBe([OAuthFlow::CONNECT_SECONDS, OAuthFlow::CALL_SECONDS])
        ->and(2 * OAuthFlow::CALL_SECONDS)->toBeLessThan(config('octane.max_execution_time'));
});

it('keeps the address of a token call that got no answer out of the fault it reports', function (string $provider): void {
    Http::fake(fn (Request $request): PromiseInterface => throw new ConnectionException('cURL error 28: Operation timed out for '.$request->url()));

    $fault = null;
    try {
        app(OAuthFlow::class)->exchangeCode($provider, 'the-code', 'the-id', 'the-secret', 'https://console.test/oauth/callback');
    } catch (ConnectionException $e) {
        $fault = $e;
    }

    expect($fault)->not->toBeNull()
        ->and($fault->getMessage())->toContain($provider)->toContain('cURL error 28')->not->toContain('the-')
        ->and($fault->getPrevious())->toBeNull();
})->with(['google', 'facebook']);

it('says that the connection was not completed when the provider does not answer in time', function (string $purpose, string $silent): void {
    configureEmailOAuth(1);
    configureSocialGoogle(1);
    $manager = oauthMember(1, ['settings.manage']);
    Http::fake(fn (Request $request): PromiseInterface => str_contains($request->url(), $silent)
        ? throw new ConnectionException('cURL error 28: Operation timed out')
        : Http::response(['access_token' => 'at', 'refresh_token' => 'rt']));
    $before = siteEmailConfig(1);

    if ($purpose !== 'login') {
        $this->actingAs($manager)->withSession([SocialLinkGrant::KEY => ['user' => $manager->id, 'provider' => 'google', 'host' => 'a.test', 'until' => now()->getTimestamp() + 300]]);
    }
    $start = $this->get('http://a.test/admin/oauth/google/start?purpose='.$purpose);
    parse_str((string) parse_url((string) $start->headers->get('Location'), PHP_URL_QUERY), $query);
    $back = $this->get('http://a.test/oauth/callback?code=the-code&state='.$query['state']);

    $back->assertRedirectContains('oauth_error='.OAuthError::Failed->value);
    expect(OAuthError::Failed->message())->toBe(__('admin.oauth_failed'))
        ->and(siteEmailConfig(1))->toBe($before)
        ->and(SocialIdentity::query()->where('user_id', $manager->id)->exists())->toBeFalse();
    if ($purpose === 'login') {
        $this->assertGuest();
    }
})->with(['login', 'connect', 'email'])->with(['the code' => 'oauth2.googleapis.com', 'the person' => 'openidconnect.googleapis.com']);
