<?php

use App\Modules\Admin\Support\EmailChangeReversals;
use App\Modules\Admin\Support\PlatformSettings;
use App\Modules\Admin\Support\SecretCipher;
use App\Modules\Admin\Support\SettingsRepository;
use App\Modules\Admin\Support\SocialLinkGrant;
use App\Modules\Identity\Models\SocialIdentity;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * A Google sign-in, link or sender connection already under way when a changed sign-in email is taken
 * back: the login token, the state and the way back to the website were made for the account as it was,
 * so none works for the account as it is now. The person gets the answer of any failed sign-in or link.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate platform_settings, social_identities, audit_logs restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    config(['admin.encryption_key' => 'base64:'.base64_encode('0123456789abcdef0123456789abcdef')]);
    app(PlatformSettings::class)->put('oauth_social', 'google', ['client_id' => 'g-app', 'client_secret' => SecretCipher::encrypt('g-secret'), 'enabled' => true]);
    Notification::fake();
});

afterEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate platform_settings restart identity cascade');
});

/**
 * A member of website 1 (an operator of the platform with $operator) whose sign-in email was just
 * changed, and the token that undoes it.
 *
 * @return array{0: User, 1: string}
 */
function sserMoved(bool $operator = false): array
{
    $user = User::factory()->create(['email' => 'sr-'.Str::lower(Str::random(12)).'@example.test', 'password' => Hash::make('old-password-123')]);
    if ($operator) {
        app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole('super_admin'));
        app(PlatformAccess::class)->forgetMemo();
        $user->forceFill(['two_factor_secret' => 'JBSWY3DPEHPK3PXP', 'two_factor_confirmed_at' => now()->subDays(100)])->save();
    } else {
        app(Tenancy::class)->enter(1, fn () => grantRole($user, 'sr-member', ['settings.manage']));
    }
    app(TeamContext::class)->forget();
    $token = DB::transaction(function () use ($user): string {
        $from = $user->email;
        $user->forceFill(['email' => 'sr-'.Str::lower(Str::random(12)).'@example.test'])->save();

        return app(EmailChangeReversals::class)->issue($user, $from, $user->email);
    });

    return [$user->fresh(), $token];
}

/** What Google answers: its account $sub with the verified address $email ($refresh: and a token to send with); $meanwhile happens before it does. */
function sserGoogle(string $sub, string $email, ?Closure $meanwhile = null, ?string $refresh = null): void
{
    Http::fake([
        'oauth2.googleapis.com/*' => function () use ($meanwhile, $refresh) {
            $meanwhile === null || $meanwhile();

            return Http::response(['access_token' => 'at', ...($refresh === null ? [] : ['refresh_token' => $refresh])]);
        },
        'openidconnect.googleapis.com/*' => Http::response(['sub' => $sub, 'email' => $email, 'email_verified' => true]),
    ]);
}

function sserTakeBack(string $token): void
{
    expect(app(EmailChangeReversals::class)->use($token))->not->toBeNull();
}

/**
 * The state of a flow started at $url by $user (nobody signed in when null; a link right after the
 * account page asked who they are), and the browser's nonce.
 *
 * @return array{0: string, 1: string}
 */
function sserStart(object $test, string $url, ?User $user = null): array
{
    if ($user !== null) {
        $test->withSession([SocialLinkGrant::KEY => [
            'user' => $user->id, 'provider' => 'google', 'host' => parse_url($url, PHP_URL_HOST), 'until' => now()->getTimestamp() + 60,
        ]]);
    }
    $start = match (true) {
        $user === null => $test->get($url),
        str_contains($url, '/admin/') => $test->actingAs($user)->get($url),
        default => $test->actingAs($user)->post($url), // the console's start
    };
    parse_str((string) parse_url((string) $start->headers->get('Location'), PHP_URL_QUERY), $query);
    expect($query['state'] ?? null)->toBeString();

    return [(string) $query['state'], (string) $start->getCookie('oauth_login_nonce')?->getValue()];
}

/**
 * The provider sends the browser that holds $nonce to $callback, and that goes on to the website it
 * began on when the flow is one of a website; $onTheWay happens in between.
 */
function sserEnd(object $test, string $callback, string $nonce, ?Closure $onTheWay = null): TestResponse
{
    $answer = $test->get($callback);
    $location = (string) $answer->headers->get('Location');
    if (! str_contains($location, '/admin/oauth/return?')) {
        return $answer;
    }
    $onTheWay === null || $onTheWay();

    return $test->withCookie('oauth_login_nonce', $nonce)->get($location);
}

/** Signed in again since the account was taken back: the session is a good one, only the flow is of before. */
function sserSignInAgain(object $test, User $user): void
{
    $test->flushSession();
    $test->actingAs($user->fresh());
}

function sserConsole(string $path): string
{
    return 'http://'.config('tenancy.platform_host').$path;
}

const SSER_LOGIN = 'http://a.test/admin/oauth/google/start?purpose=login';
const SSER_CONNECT = 'http://a.test/admin/oauth/google/start?purpose=connect';
const SSER_SENDER = 'http://a.test/admin/oauth/google/start?purpose=email';
const SSER_CALLBACK = '/oauth/callback?code=the-code&state=';

it('signs nobody in with a login token made before the account was taken back', function (bool $takenBack): void {
    [$user, $token] = sserMoved();
    // the mailbox the account was moved to: Google vouches for it, so no code would be asked for
    sserGoogle('g-other', $user->email);
    [$state, $nonce] = sserStart($this, SSER_LOGIN);
    $back = (string) $this->get('http://a.test'.SSER_CALLBACK.urlencode($state))->headers->get('Location');
    expect($back)->toContain('/admin/oauth/finish?token=');
    $takenBack && sserTakeBack($token);

    $finish = $this->withCookie('oauth_login_nonce', $nonce)->get($back);

    if (! $takenBack) {
        $finish->assertRedirect('http://a.test/admin');
        $this->assertAuthenticatedAs($user);

        return;
    }
    $finish->assertRedirect(route('admin.login'))->assertSessionHasErrors(['email' => __('admin.oauth_failed')]);
    $this->assertGuest();
    expect(session('2fa.user_id'))->toBeNull()
        ->and(SocialIdentity::query()->where('user_id', $user->id)->exists())->toBeFalse();
    Notification::assertNothingSent();
})->with(['taken back' => [true], 'not taken back' => [false]]);

it('refuses a login token that names no state of the account', function (): void {
    $user = User::factory()->create();
    foreach ([[], ['account' => ''], ['account' => null]] as $i => $account) {
        Cache::put('oauth-login:sr-'.$i, ['uid' => $user->id, 'nonce' => hash('sha256', 'n'), 'provider' => 'google', 'trusted' => true, ...$account], 120);
        $this->withCookie('oauth_login_nonce', 'n')->get('http://a.test/admin/oauth/finish?token=sr-'.$i)
            ->assertRedirect(route('admin.login'))->assertSessionHasErrors(['email' => __('admin.oauth_failed')]);
    }
    $this->assertGuest();
});

it('keeps no Google account for a sign-in whose account was taken back while Google was asked', function (): void {
    [$user, $token] = sserMoved();
    sserGoogle('g-other', $user->email);
    [$state] = sserStart($this, SSER_LOGIN);
    $came = justBeforeMemberLock(fn () => sserTakeBack($token));

    $this->get('http://a.test'.SSER_CALLBACK.urlencode($state))->assertRedirect('http://a.test/admin/login?oauth_error=failed');

    expect($came())->toBeTrue()
        ->and(SocialIdentity::query()->count())->toBe(0);
});

it('links nothing with a link started before the account was taken back', function (bool $console, string $when): void {
    [$user, $token] = sserMoved($console);
    $callback = $console ? sserConsole(SSER_CALLBACK) : 'http://a.test'.SSER_CALLBACK;
    $came = fn (): bool => true;
    sserGoogle('g-other', 'other@gmail.example', $when === 'while Google is asked' ? fn () => sserTakeBack($token) : null);
    [$state, $nonce] = sserStart($this, $console ? sserConsole('/oauth/google/start') : SSER_CONNECT, $user);
    if ($when === 'before the callback') {
        sserTakeBack($token);
    }
    sserSignInAgain($this, $user);
    if ($when === 'as the link is written') {
        $came = justBeforeMemberLock(fn () => sserTakeBack($token));
    }

    sserEnd($this, $callback.urlencode($state), $nonce, function () use ($when, $user, $token): void {
        $when === 'on the way back to the website' && sserTakeBack($token);
        $when === 'as the link is written' || sserSignInAgain($this, $user);
    })->assertRedirect($console
        ? route('platform.account', ['tab' => 'linked', 'oauth_error' => 'failed'])
        : 'http://a.test/admin/account?tab=linked&oauth_error=failed');

    expect($came())->toBeTrue()
        ->and(SocialIdentity::query()->count())->toBe(0)
        ->and(DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'identity.email.reversed')->count())->toBe(1)
        ->and(DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'auth.social.linked')->count())->toBe(0);
})->with([
    'on a website, before the callback' => [false, 'before the callback'],
    'on a website, while Google is asked' => [false, 'while Google is asked'],
    'on the way back to the website' => [false, 'on the way back to the website'],
    'on a website, as the link is written' => [false, 'as the link is written'],
    'on the console, before the callback' => [true, 'before the callback'],
    'on the console, while Google is asked' => [true, 'while Google is asked'],
    'on the console, as the link is written' => [true, 'as the link is written'],
]);

it('links an account whose email was changed and not taken back, and refuses a state that names no state of it', function (bool $console): void {
    [$user] = sserMoved($console);
    $callback = $console ? sserConsole(SSER_CALLBACK) : 'http://a.test'.SSER_CALLBACK;
    sserGoogle('g-own', 'own@gmail.example');
    $start = fn (): array => sserStart($this, $console ? sserConsole('/oauth/google/start') : SSER_CONNECT, $user);

    [$state, $nonce] = $start();
    $stored = (array) Cache::get('oauth-state:'.$state);
    expect($stored['account'])->toBe($user->signInFingerprint());
    unset($stored['account']);
    Cache::put('oauth-state:'.$state, $stored, 600);
    sserEnd($this, $callback.urlencode($state), $nonce)->assertRedirectContains('oauth_error=failed');
    expect(SocialIdentity::query()->count())->toBe(0);

    [$state, $nonce] = $start();
    sserEnd($this, $callback.urlencode($state), $nonce)->assertRedirectContains('oauth=connected');
    expect(SocialIdentity::query()->where('user_id', $user->id)->sole()->sub)->toBe('g-own');
})->with(['on a website' => [false], 'on the console' => [true]]);

/** Website 1 has its own Google app for the sender, and sends through SMTP until one is connected. */
function sserSenderApp(): void
{
    app(Tenancy::class)->enter(1, fn () => app(SettingsRepository::class)->put('email', 'config', [
        'method' => 'smtp_password',
        'oauth' => ['client_id' => 'mail-app', 'client_secret' => SecretCipher::encrypt('mail-secret')],
    ]));
}

/** @return array<string, mixed> website 1's sender as stored */
function sserSender(): array
{
    return app(Tenancy::class)->enter(1, fn (): array => app(SettingsRepository::class)->get('email') ?? []);
}

it('changes no website\'s sender with a connection started before the account was taken back', function (string $when): void {
    [$user, $token] = sserMoved();
    sserSenderApp();
    $before = sserSender();
    $came = fn (): bool => true;
    sserGoogle('g-box', 'box@gmail.example', $when === 'while Google is asked' ? fn () => sserTakeBack($token) : null, refresh: 'rt');
    [$state, $nonce] = sserStart($this, SSER_SENDER, $user);
    if ($when === 'before the callback') {
        sserTakeBack($token);
    }
    if ($when === 'as the sender is written') {
        $came = justBeforeMemberLock(fn () => sserTakeBack($token));
    }

    sserEnd($this, 'http://a.test'.SSER_CALLBACK.urlencode($state), $nonce, function () use ($when, $user, $token): void {
        $when === 'on the way back to the website' && sserTakeBack($token);
        $when === 'as the sender is written' || sserSignInAgain($this, $user);
    })->assertRedirect('http://a.test/admin/settings/email?oauth_error=failed');

    expect($came())->toBeTrue()
        ->and(sserSender())->toBe($before);
    if ($when === 'before the callback') {
        Http::assertNothingSent();
    }
})->with(['before the callback', 'while Google is asked', 'on the way back to the website', 'as the sender is written']);

it('connects the sender of an account that was not taken back, and refuses a state that names no state of it', function (): void {
    [$user] = sserMoved();
    sserSenderApp();
    sserGoogle('g-box', 'box@gmail.example', refresh: 'rt');

    [$state, $nonce] = sserStart($this, SSER_SENDER, $user);
    $stored = (array) Cache::get('oauth-state:'.$state);
    expect($stored['account'])->toBe($user->signInFingerprint());
    unset($stored['account']);
    Cache::put('oauth-state:'.$state, $stored, 600);
    sserEnd($this, 'http://a.test'.SSER_CALLBACK.urlencode($state), $nonce)->assertRedirect('http://a.test/admin/settings/email?oauth_error=failed');
    expect(sserSender()['method'])->toBe('smtp_password');

    [$state, $nonce] = sserStart($this, SSER_SENDER, $user);
    sserEnd($this, 'http://a.test'.SSER_CALLBACK.urlencode($state), $nonce)->assertRedirect('http://a.test/admin/settings/email?oauth=connected');
    expect(sserSender()['method'])->toBe('oauth2')
        ->and(sserSender()['oauth']['email'])->toBe('box@gmail.example');
});

it('makes a fingerprint that changes with the address and the password, and carries neither', function (): void {
    $user = User::factory()->create(['password' => Hash::make('old-password-123')])->fresh();
    $before = $user->signInFingerprint();

    expect($before)->toMatch('/\A[0-9a-f]{64}\z/')
        ->and($user->signsInAs($before))->toBeTrue()
        ->and($user->signsInAs(''))->toBeFalse()
        ->and($user->forceFill(['name' => 'Tên khác'])->signsInAs($before))->toBeTrue()
        ->and($user->fresh()->forceFill(['email' => 'x'.$user->email])->signsInAs($before))->toBeFalse()
        ->and($user->fresh()->forceFill(['password' => Hash::make('old-password-123')])->signsInAs($before))->toBeFalse()
        ->and(User::factory()->create()->signsInAs($before))->toBeFalse();
    config(['app.key' => 'another-key']);
    expect($user->fresh()->signsInAs($before))->toBeFalse();
});
