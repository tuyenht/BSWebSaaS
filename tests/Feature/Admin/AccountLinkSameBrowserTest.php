<?php

use App\Modules\Admin\Livewire\Account;
use App\Modules\Admin\Notifications\SocialLinkedNotification;
use App\Modules\Admin\Support\Mail\MailSendContext;
use App\Modules\Admin\Support\OAuthNonces;
use App\Modules\Admin\Support\PlatformSettings;
use App\Modules\Admin\Support\SecretCipher;
use App\Modules\Admin\Support\SettingsRepository;
use App\Modules\Admin\Support\SocialLinkGrant;
use App\Modules\Identity\Models\SocialIdentity;
use App\Modules\Identity\Models\User;
use App\Modules\Notifications\Models\SiteNotification;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpFoundation\Response;

/*
 * Linking a sign-in account, or connecting the website's mailbox, ends in the browser it began in and
 * for the signed-in member who began it, on the website's own host. Linking asks the member's password
 * first and tells the member afterwards.
 */

const AL_PASSWORD = 'mat-khau-dung-2026';

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate platform_settings, social_identities, audit_logs restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    config(['admin.encryption_key' => 'base64:'.base64_encode('0123456789abcdef0123456789abcdef')]);
    app(PlatformSettings::class)->put('oauth_social', 'google', ['client_id' => 'g-app', 'client_secret' => SecretCipher::encrypt('g-secret'), 'enabled' => true]);
    foreach ([1, 2] as $site) {
        app(Tenancy::class)->enter($site, fn () => app(SettingsRepository::class)->put('email', 'config', [
            'method' => 'smtp_password',
            'oauth' => ['client_id' => 'mail-client', 'client_secret' => SecretCipher::encrypt('mail-secret')],
        ]));
    }
    Http::fake([
        'oauth2.googleapis.com/*' => Http::response(['access_token' => 'at', 'refresh_token' => 'the-refresh-token']),
        'openidconnect.googleapis.com/*' => Http::response(['sub' => 'g-77', 'email' => 'box@example.com', 'email_verified' => true]),
    ]);
    Notification::fake();
});

afterEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate platform_settings restart identity cascade');
});

/** A member who manages the settings of websites 1 and 2. */
function alMember(): User
{
    $user = User::factory()->create(['password' => Hash::make(AL_PASSWORD)]);
    foreach ([1, 2] as $site) {
        app(Tenancy::class)->enter($site, fn () => grantRole($user, 'al-manager', ['settings.manage']));
    }
    app(TeamContext::class)->forget();
    RateLimiter::clear('confirm-identity:'.$user->id);

    return $user->fresh();
}

/** @return array<string, array<string, mixed>> what the account page leaves in the session once the password was right */
function alGrant(User $user, array $over = []): array
{
    return [SocialLinkGrant::KEY => [...['user' => $user->id, 'provider' => 'google', 'host' => 'a.test', 'until' => now()->getTimestamp() + 60], ...$over]];
}

/**
 * The member starts on a.test and the provider answers the callback.
 *
 * @return array{0: string, 1: string} the way back to the website, and the browser's nonce
 */
function alThroughProvider(object $test, User $user, string $purpose): array
{
    $start = $test->actingAs($user)->withSession(alGrant($user))->get('http://a.test/admin/oauth/google/start?purpose='.$purpose);
    parse_str((string) parse_url((string) $start->headers->get('Location'), PHP_URL_QUERY), $query);
    $return = (string) $test->get('http://a.test/oauth/callback?code=the-code&state='.$query['state'])->headers->get('Location');
    expect($return)->toStartWith('http://a.test/admin/oauth/return?for='.$purpose.'&token=');
    alNothingStored();

    return [$return, (string) $start->getCookie('oauth_login_nonce')?->getValue()];
}

/** @return array<string, mixed> */
function alMailbox(int $site = 1): array
{
    return app(Tenancy::class)->enter($site, fn (): array => app(SettingsRepository::class)->get('email') ?? []);
}

function alNothingStored(): void
{
    expect(SocialIdentity::query()->count())->toBe(0)
        ->and(DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'auth.social.linked')->count())->toBe(0);
    foreach ([1, 2] as $site) {
        expect(alMailbox($site)['method'] ?? null)->toBe('smtp_password')
            ->and(alMailbox($site)['oauth'])->not->toHaveKey('refresh_token');
    }
    Notification::assertNothingSent();
}

/** The screen a flow began on, with the plain sentence of a connection that was not completed. */
function alAssertFailedScreen(TestResponse $response, string $purpose, string $host = 'a.test'): void
{
    $response->assertRedirect("http://{$host}/admin/".['email' => 'settings/email?', 'connect' => 'account?tab=linked&', 'login' => 'login?'][$purpose].'oauth_error=failed');
}

function alAccount(User $user): Testable
{
    test()->actingAs($user);

    return Livewire::test(Account::class)->set('tab', 'linked');
}

it('links once in the browser and for the member that began, on record, and tells the member', function (): void {
    $member = alMember();
    [$return, $nonce] = alThroughProvider($this, $member, 'connect');

    $this->withCookie('oauth_login_nonce', $nonce)->get($return)
        ->assertRedirect('http://a.test/admin/account?tab=linked&oauth=connected')
        ->assertCookieExpired('oauth_login_nonce');
    // the same address again
    alAssertFailedScreen($this->withCookie('oauth_login_nonce', $nonce)->get($return), 'connect');

    $link = SocialIdentity::query()->sole();
    expect($link->user_id)->toBe($member->id)->and($link->sub)->toBe('g-77')->and($link->email)->toBe('box@example.com')
        ->and(DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'auth.social.linked')->count())->toBe(1);
    Notification::assertSentToTimes($member, SocialLinkedNotification::class, 1);
    Notification::assertSentTo($member, SocialLinkedNotification::class, fn (SocialLinkedNotification $notice, array $channels): bool => in_array('mail', $channels, true)
        && count($channels) === 2 && $notice->tenantSiteId === 1 && $notice->locale === 'vi');
    $back = $this->get('http://a.test/admin/account?tab=linked&oauth=connected')->assertOk();
    // read out politely: it is news, not an error
    expect((string) $back->getContent())->toMatch('/<div role="status"(?:(?!<\/div>).)*'.preg_quote(e(__('admin.account.linked_done')), '/').'/s');
    $back->assertSee(__('admin.account.linked_done'))->assertSee(__('admin.account.linked_intro'))->assertSee(__('admin.account.linked_auto'))
        ->assertDontSee(__('admin.account.linked_done_staff'));
});

it('connects the website\'s mailbox once, in the browser and for the member that began', function (): void {
    $member = alMember();
    [$return, $nonce] = alThroughProvider($this, $member, 'email');

    $this->withCookie('oauth_login_nonce', $nonce)->get($return)->assertRedirect('http://a.test/admin/settings/email?oauth=connected');
    $mailbox = alMailbox();
    expect($mailbox['method'])->toBe('oauth2')->and($mailbox['oauth']['email'])->toBe('box@example.com')
        ->and(SecretCipher::decrypt($mailbox['oauth']['refresh_token']))->toBe('the-refresh-token')
        ->and(alMailbox(2)['method'])->toBe('smtp_password');
    alAssertFailedScreen($this->withCookie('oauth_login_nonce', $nonce)->get($return), 'email');
});

it('keeps the provider\'s answer encrypted while it waits, under no key the address shows', function (): void {
    [$return] = alThroughProvider($this, alMember(), 'email');
    parse_str((string) parse_url($return, PHP_URL_QUERY), $query);

    $held = Cache::get('oauth-return:'.hash('sha256', $query['token']));
    expect($held)->toBeString()->not->toContain('the-refresh-token')->not->toContain('box@example.com')
        ->and(SecretCipher::decrypt($held))->toContain('the-refresh-token')
        ->and(Cache::get('oauth-return:'.$query['token']))->toBeNull();
    $this->travel(121)->seconds();
    expect(Cache::get('oauth-return:'.hash('sha256', $query['token'])))->toBeNull();
});

it('stores nothing when the way back is opened anywhere but where it began', function (string $purpose, Closure $open, ?string $screen = null, string $host = 'a.test'): void {
    $member = alMember();
    [$return, $nonce] = alThroughProvider($this, $member, $purpose);

    alAssertFailedScreen($open($this, $return, $nonce, $member), $screen ?? $purpose, $host);
    alNothingStored();
})->with(['link' => ['connect'], 'mailbox' => ['email']])->with([
    'a browser without the cookie' => [fn ($t, $return) => $t->get($return)],
    'another browser' => [fn ($t, $return) => $t->withCookie('oauth_login_nonce', str_repeat('x', 40))->get($return)],
    'another member' => [function ($t, $return, $nonce) {
        $other = alMember();
        $t->flushSession();

        return $t->actingAs($other)->withCookie('oauth_login_nonce', $nonce)->get($return);
    }],
    'a signed-out browser' => [function ($t, $return, $nonce) {
        Auth::logout();
        $t->flushSession();

        return $t->withCookie('oauth_login_nonce', $nonce)->get($return);
    }, 'login'],
    'a token past its time' => [function ($t, $return, $nonce) {
        $t->travel(121)->seconds();

        return $t->withCookie('oauth_login_nonce', $nonce)->get($return);
    }],
    'a token nobody made' => [fn ($t, $return, $nonce) => $t->withCookie('oauth_login_nonce', $nonce)->get(substr($return, 0, -48).str_repeat('A', 48))],
    'another website\'s host' => [function ($t, $return, $nonce, $member) {
        $t->flushSession();

        return $t->actingAs($member)->withCookie('oauth_login_nonce', $nonce)->get(str_replace('//a.test', '//b.test', $return));
    }, null, 'b.test'],
]);

it('writes nothing for a token it does not know', function (): void {
    [$return, $nonce] = alThroughProvider($this, alMember(), 'connect');
    alAssertFailedScreen($this->withCookie('oauth_login_nonce', $nonce)->get(substr($return, 0, -48).str_repeat('A', 48)), 'connect');

    expect(Cache::has('oauth-used:'.hash('sha256', 'oauth-return:'.hash('sha256', str_repeat('A', 48)))))->toBeFalse();
});

it('gives a token only to the first request that claims it', function (): void {
    [$return, $nonce] = alThroughProvider($this, alMember(), 'connect');
    // claimed by another request, which has not taken the answer yet
    Cache::add('oauth-used:'.hash('sha256', 'oauth-return:'.hash('sha256', substr($return, -48))), 1, 240);

    alAssertFailedScreen($this->withCookie('oauth_login_nonce', $nonce)->get($return), 'connect');
    alNothingStored();
});

it('says in plain words to wait when the way back is opened too often, and goes on after the wait', function (): void {
    [$return, $nonce] = alThroughProvider($this, alMember(), 'connect');
    foreach (range(1, 30) as $ignored) {
        alAssertFailedScreen($this->withCookie('oauth_login_nonce', $nonce)->get(substr($return, 0, -48).str_repeat('A', 48)), 'connect');
    }

    $this->withCookie('oauth_login_nonce', $nonce)->get($return)->assertTooManyRequests()->assertSee(__('errors.rate.title'));
    alNothingStored();
    $this->travel(61)->seconds();
    $this->withCookie('oauth_login_nonce', $nonce)->get($return)->assertRedirectContains('oauth=connected');
});

it('holds the browser\'s cookie to its one host wherever cookies go out over HTTPS only, for the whole host', function (): void {
    config(['session.secure' => true, 'session.path' => '/', 'session.domain' => null]);
    // whatever the application's other cookies are sent with
    Cookie::setDefaultPathAndDomain('/admin', '.a.test', false, 'lax');
    $member = alMember();
    $start = $this->actingAs($member)->withSession(alGrant($member))->get('http://a.test/admin/oauth/google/start?purpose=connect');
    $cookie = $start->getCookie('__Host-oauth_login_nonce');
    expect($cookie)->not->toBeNull()
        ->and($cookie->isSecure())->toBeTrue()->and($cookie->isHttpOnly())->toBeTrue()
        ->and($cookie->getPath())->toBe('/')->and($cookie->getDomain())->toBeNull()
        ->and($cookie->getSameSite())->toBe('lax')
        // it lasts longer than what the server keeps of the flow, and minutes, not days
        ->and($cookie->getExpiresTime() - now()->getTimestamp())->toBeGreaterThan(60)->toBeLessThan(3600);
    $start->assertCookieMissing('oauth_login_nonce');
    parse_str((string) parse_url((string) $start->headers->get('Location'), PHP_URL_QUERY), $query);
    $return = (string) $this->get('http://a.test/oauth/callback?code=the-code&state='.$query['state'])->headers->get('Location');

    $spent = $this->withCookie('__Host-oauth_login_nonce', $cookie->getValue())->get($return)
        ->assertRedirectContains('oauth=connected')->assertCookieExpired('__Host-oauth_login_nonce')->getCookie('__Host-oauth_login_nonce');
    // a browser takes the emptied cookie under this name only when it is sent the same way
    expect($spent->isSecure())->toBeTrue()->and($spent->getPath())->toBe('/')->and($spent->getDomain())->toBeNull();
});

it('keeps the cookie\'s plain name where cookies are not held to HTTPS and the whole host', function (array $session): void {
    config([...['session.secure' => true, 'session.path' => '/', 'session.domain' => null], ...$session]);

    expect(OAuthNonces::name())->toBe('oauth_login_nonce');
})->with([
    'not HTTPS only' => [['session.secure' => null]],
    'one path' => [['session.path' => '/admin']],
    'a domain' => [['session.domain' => '.a.test']],
]);

it('stores nothing in a support session, where staff are signed in as the member', function (string $purpose): void {
    $member = alMember();
    [$return, $nonce] = alThroughProvider($this, $member, $purpose);
    // a support session that may go on: its staff member holds the right, so the return itself answers
    $staff = User::factory()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole('support'));
    app(PlatformAccess::class)->forgetMemo();
    app(TeamContext::class)->forget();
    $this->withSession(['support_session' => [
        'staff_id' => $staff->id, 'staff_label' => 'S', 'member_id' => $member->id, 'reason' => 'r',
        'site_id' => 1, 'expires_at' => now()->addHour()->getTimestamp(), 'session_ulid' => null,
    ]]);

    alAssertFailedScreen($this->withCookie('oauth_login_nonce', $nonce)->get($return), $purpose);
    alNothingStored();
    expect(session()->has('support_session'))->toBeTrue()->and(Auth::id())->toBe($member->id);
})->with(['connect', 'email']);

it('stores no mailbox once the website was paused on the way back', function (): void {
    $member = alMember();
    [$return, $nonce] = alThroughProvider($this, $member, 'email');
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => 'paused']);

    alAssertFailedScreen($this->withCookie('oauth_login_nonce', $nonce)->get($return), 'email');
    alNothingStored();
    expect(DB::connection('pgsql_admin')->table('sites')->where('id', 1)->value('status'))->toBe('paused');
});

/** A flow started on a.test in a browser holding $cookie: the way back to the website, and the browser's cookie since. */
function alFlowBeside(object $test, string $purpose, string $cookie): array
{
    $start = $test->withCookie(OAuthNonces::COOKIE, $cookie)->get('http://a.test/admin/oauth/google/start?purpose='.$purpose);
    parse_str((string) parse_url((string) $start->headers->get('Location'), PHP_URL_QUERY), $query);
    $return = (string) $test->get('http://a.test/oauth/callback?code=the-code&state='.$query['state'])->headers->get('Location');

    return [$return, alNonceCookie($start)];
}

/** The nonce cookie an answer sets, with the attributes and lifetime every one of them has: that of the slowest flow, a pick of pictures. */
function alNonceCookie(TestResponse $response): string
{
    $cookie = $response->getCookie(OAuthNonces::COOKIE);
    expect($cookie)->not->toBeNull()
        ->and($cookie->isHttpOnly())->toBeTrue()->and($cookie->getSameSite())->toBe('lax')->and($cookie->getPath())->toBe('/')
        ->and($cookie->getExpiresTime() - now()->getTimestamp())->toBeGreaterThan(22 * 60)->toBeLessThanOrEqual(23 * 60);

    return (string) $cookie->getValue();
}

it('ends two flows begun in two tabs each on its own, whichever comes back first', function (bool $mailboxFirst): void {
    $member = alMember();
    $this->actingAs($member)->withSession(alGrant($member));
    [$mailbox, $cookie] = alFlowBeside($this, 'email', '');
    [$link, $cookie] = alFlowBeside($this, 'connect', $cookie);
    [$first, $second] = $mailboxFirst ? [$mailbox, $link] : [$link, $mailbox];

    // a return no flow here waits for takes nothing from the two that run
    alAssertFailedScreen($this->withCookie(OAuthNonces::COOKIE, $cookie)->get(substr($link, 0, -48).str_repeat('A', 48))->assertCookieMissing(OAuthNonces::COOKIE), 'connect');

    $left = alNonceCookie($this->withCookie(OAuthNonces::COOKIE, $cookie)->get($first)->assertRedirectContains('oauth=connected'));
    expect(explode('.', $cookie))->toHaveCount(2)->toContain($left);
    $this->withCookie(OAuthNonces::COOKIE, $left)->get($second)->assertRedirectContains('oauth=connected')->assertCookieExpired(OAuthNonces::COOKIE);

    expect(SocialIdentity::query()->sole()->user_id)->toBe($member->id)->and(alMailbox()['method'])->toBe('oauth2');
})->with(['the mailbox' => [true], 'the link' => [false]]);

it('keeps a flow of the website when a sign-in in another tab is refused, and the sign-in when the flow ends', function (): void {
    $member = alMember();
    [$return, $cookie] = alThroughProvider($this, $member, 'email');
    Cache::put('oauth-login:tok', ['uid' => $member->id, 'nonce' => hash('sha256', 'n'), 'provider' => 'google', 'trusted' => true], 120);

    $this->withCookie(OAuthNonces::COOKIE, $cookie)->get('http://a.test/admin/oauth/finish?token=tok')
        ->assertRedirect('http://a.test/admin/login')->assertCookieMissing(OAuthNonces::COOKIE);
    $left = alNonceCookie($this->withCookie(OAuthNonces::COOKIE, 'n.'.$cookie)->get($return)->assertRedirectContains('oauth=connected'));
    expect($left)->toBe('n');
});

it('keeps the nonces of the newest few flows only', function (): void {
    $this->actingAs(alMember());
    $returns = [];
    $cookie = '';
    foreach (range(0, OAuthNonces::MAX) as $i) {
        [$returns[$i], $cookie] = alFlowBeside($this, 'email', $cookie);
    }
    expect(explode('.', $cookie))->toHaveCount(OAuthNonces::MAX);

    // the oldest went; the next oldest still ends
    alAssertFailedScreen($this->withCookie(OAuthNonces::COOKIE, $cookie)->get($returns[0]), 'email');
    alNothingStored();
    $this->withCookie(OAuthNonces::COOKIE, $cookie)->get($returns[1])->assertRedirectContains('oauth=connected');
});

it('keeps the link when its notice cannot be queued, and puts that on record', function (): void {
    $member = alMember();
    [$return, $nonce] = alThroughProvider($this, $member, 'connect');
    Exceptions::fake();
    // the real sender on a queue that takes nothing
    Notification::swap(new ChannelManager(app()));
    config(['queue.default' => 'takes-nothing']);

    $this->withCookie('oauth_login_nonce', $nonce)->get($return)->assertRedirect('http://a.test/admin/account?tab=linked&oauth=connected');

    expect(SocialIdentity::query()->sole()->user_id)->toBe($member->id);
    $rows = DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'like', 'auth.social.%')->orderBy('id')->get();
    expect($rows->pluck('action')->all())->toBe(['auth.social.linked', 'auth.social.notice_failed'])
        ->and($rows[1]->actor_id)->toBe($member->id)
        // written after the commit, when the website is no longer set: the row names it in its details
        ->and($rows[1]->site_id)->toBeNull()
        ->and(json_decode($rows[1]->meta, true))->toBe(['error' => InvalidArgumentException::class, 'site_id' => 1]);
    Exceptions::assertReported(InvalidArgumentException::class);
});

it('tells nobody of a link whose request ends in a fault, and keeps no link', function (bool $fails): void {
    $member = alMember();
    [$return, $nonce] = alThroughProvider($this, $member, 'connect');
    $early = null;
    Route::aliasMiddleware('after-the-link', function (Request $request, Closure $next) use ($member, $fails, &$early): Response {
        $answer = $next($request);
        $early = [SocialIdentity::query()->count(), Notification::sent($member, SocialLinkedNotification::class)->count()];

        return $fails ? throw new RuntimeException('broken after the link') : $answer;
    });
    Route::getRoutes()->getByName('admin.oauth.return')?->middleware('after-the-link');

    $this->withCookie('oauth_login_nonce', $nonce)->get($return)->assertStatus($fails ? 500 : 302);

    expect($early)->toBe([1, 0]) // linked, and nobody told yet
        ->and(SocialIdentity::query()->count())->toBe($fails ? 0 : 1);
    Notification::assertSentToTimes($member, SocialLinkedNotification::class, $fails ? 0 : 1);
})->with(['fault' => [true], 'success' => [false]]);

it('tells an operator who links on a website of the link only, in the bell and by mail', function (): void {
    $operator = alMember();
    app(PlatformAccess::class)->onPlatform(fn () => $operator->assignRole('support'));
    app(PlatformAccess::class)->forgetMemo();
    app(TeamContext::class)->forget();
    [$return, $nonce] = alThroughProvider($this, $operator, 'connect');

    $this->withCookie('oauth_login_nonce', $nonce)->get($return)->assertRedirectContains('oauth=connected');

    Notification::assertSentTo($operator, SocialLinkedNotification::class, function (SocialLinkedNotification $notice, array $channels) use ($operator): bool {
        $lines = implode(' ', app(Tenancy::class)->enter(1, fn (): array => $notice->toMail($operator)->introLines));

        return count($channels) === 2 && ! str_contains($lines, 'đăng nhập') && str_contains($lines, 'đã được liên kết với tài khoản của bạn lúc');
    });
    $this->get('http://a.test/admin/account?tab=linked&oauth=connected')->assertOk()
        ->assertSee(__('admin.account.linked_done_staff'))->assertSee(__('admin.account.linked_intro_staff'))
        ->assertDontSee(__('admin.account.linked_done'))->assertDontSee(__('admin.account.linked_auto'));
});

it('stores no mailbox once the member lost the right to manage mail on the way back', function (): void {
    $member = alMember();
    [$return, $nonce] = alThroughProvider($this, $member, 'email');
    app(Tenancy::class)->enter(1, fn () => $member->roles()->detach());
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    app(TeamContext::class)->forget();
    $member->unsetRelations();

    alAssertFailedScreen($this->withCookie('oauth_login_nonce', $nonce)->get($return), 'email');
    alNothingStored();
});

it('stores nothing once the password changed on the way back', function (): void {
    $member = alMember();
    // a page first, so the session knows the password it was signed in with
    $this->actingAs($member)->get('http://a.test/admin/account')->assertOk();
    [$return, $nonce] = alThroughProvider($this, $member, 'connect');
    $member->forceFill(['password' => Hash::make('mat-khau-moi-2026')])->save();

    $this->withCookie('oauth_login_nonce', $nonce)->get($return)->assertRedirectContains('/admin/login');
    alNothingStored();
});

it('starts no link without the account page\'s confirmation, whatever address is opened', function (?array $over): void {
    $member = alMember();
    $session = $over === null ? [] : alGrant($member, $over);
    $session = isset($over['until']) ? alGrant($member, ['until' => now()->getTimestamp() - 1]) : $session;

    $this->actingAs($member)->withSession($session)->get('http://a.test/admin/oauth/google/start?purpose=connect')
        ->assertRedirect('http://a.test/admin/account?tab=linked')
        ->assertSessionHasErrors(['oauth' => __('admin.oauth_failed')]);
})->with([
    'none' => [null],
    'for another member' => [['user' => 0]],
    'for another provider' => [['provider' => 'facebook']],
    'for another host' => [['host' => 'b.test']],
    'past its time' => [['until' => 0]],
]);

it('spends the confirmation even when the start answers that the provider is not set up', function (string $provider): void {
    $member = alMember();

    $this->actingAs($member)->withSession(alGrant($member, ['provider' => $provider]))->get("http://a.test/admin/oauth/{$provider}/start?purpose=connect")
        ->assertRedirect('http://a.test/admin/account?tab=linked')
        ->assertSessionHasErrors(['oauth' => __('admin.oauth_provider_not_configured')])
        ->assertSessionMissing(SocialLinkGrant::KEY);
})->with(['no app here' => ['facebook'], 'no such provider' => ['nowhere']]);

it('spends the confirmation on one start', function (): void {
    $member = alMember();
    $this->actingAs($member)->withSession(alGrant($member))->get('http://a.test/admin/oauth/google/start?purpose=connect')->assertRedirectContains('accounts.google.com');
    $this->get('http://a.test/admin/oauth/google/start?purpose=connect')->assertRedirect('http://a.test/admin/account?tab=linked');
});

it('asks for the password on the account page before going to the provider', function (): void {
    $member = alMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        $page = alAccount($member)
            ->call('openDialog', 'link', 'facebook')->assertSet('dialogOpen', false) // not offered here
            ->call('linkProvider')->assertNoRedirect()
            ->call('openDialog', 'link', 'google')->assertSet('dialogOpen', true)
            ->assertSee(__('admin.account.dlg_link_title', ['provider' => 'Google']))
            ->assertSee(__('admin.account.dlg_link_body'));
        $page->call('linkProvider')->assertNoRedirect()->assertSee(__('admin.account.dlg_pw_required'));
        $page->set('confirmPassword', 'sai')->call('linkProvider')->assertNoRedirect()->assertSee(__('admin.account.dlg_pw_wrong'));
        expect(session()->has(SocialLinkGrant::KEY))->toBeFalse();

        $page->set('confirmPassword', AL_PASSWORD)->call('linkProvider')
            ->assertSet('dialogOpen', false)->assertSet('confirmPassword', '')
            ->assertRedirect(route('admin.oauth.start', ['provider' => 'google', 'purpose' => 'connect']));
        expect(session(SocialLinkGrant::KEY))->toMatchArray(['user' => $member->id, 'provider' => 'google']);
    });
});

it('stops checking passwords after five wrong ones', function (): void {
    $member = alMember();
    app(Tenancy::class)->enter(1, function () use ($member): void {
        $page = alAccount($member)->call('openDialog', 'link', 'google');
        foreach (range(1, 5) as $ignored) {
            $page->set('confirmPassword', 'sai')->call('linkProvider');
        }
        $page->set('confirmPassword', AL_PASSWORD)->call('linkProvider')->assertNoRedirect()->assertHasErrors('confirmPassword');
        expect(session()->has(SocialLinkGrant::KEY))->toBeFalse();
    });
    RateLimiter::clear('confirm-identity:'.$member->id);
});

it('sends the console\'s own form once the operator\'s password was right, and links nothing without it', function (): void {
    $operator = User::factory()->create(['password' => Hash::make(AL_PASSWORD), 'two_factor_confirmed_at' => now()]);
    app(PlatformAccess::class)->onPlatform(fn () => $operator->assignRole('super_admin'));
    app(PlatformAccess::class)->forgetMemo();
    app(TeamContext::class)->forget();
    $console = 'http://'.config('tenancy.platform_host');

    $this->actingAs($operator)->post($console.'/oauth/google/start')
        ->assertRedirect(route('platform.account', ['tab' => 'linked']))
        ->assertSessionHasErrors(['oauth' => __('admin.oauth_failed')]);

    $this->get($console.'/account?tab=linked')->assertOk()->assertSee('account-link-start', false);
});

it('mails the notice through the platform\'s outbox and words it in every language, in the bell too', function (): void {
    app(PlatformSettings::class)->put('email', 'config', [
        'method' => 'smtp_password', 'from_address' => 'no-reply@nen-tang.test',
        'smtp' => ['host' => 'smtp.nen-tang.test', 'port' => 587, 'encryption' => 'tls', 'username' => 'u', 'password' => SecretCipher::encrypt('p')],
    ]);
    $member = alMember();
    $notice = new SocialLinkedNotification('Google', '24/12/2026 09:00');

    app(Tenancy::class)->enter(1, function () use ($member, $notice): void {
        foreach (['vi', 'en', 'ja', 'zh'] as $locale) {
            app()->setLocale($locale);
            $mail = $notice->toMail($member);
            $lines = implode(' ', [$mail->subject, ...$mail->introLines]);
            expect($lines)->toContain('Google')->toContain('24/12/2026 09:00')->not->toContain('social_linked')->not->toContain(':provider');
            $row = new SiteNotification(['kind' => 'security.two_factor_disabled', 'data' => $notice->toSiteDatabase($member)['data']]);
            expect($row->summary())->toContain('Google')->toContain('24/12/2026 09:00')->not->toContain('social_linked');
        }
        expect(app(MailSendContext::class)->via)->toBe('platform');
    });
});

it('turns «Liên kết» off for a member with no password and says why, and refuses the link all the same', function (): void {
    $member = alMember();
    $opened = app(Tenancy::class)->enter(1, fn () => alAccount($member)
        ->assertSeeHtml("openDialog('link', 'google')")->assertDontSee(__('admin.account.pk_why_no_password'))
        ->call('openDialog', 'link', 'google')->assertSet('dialogOpen', true));

    // no password on record (written past the hashing cast): this account signs in by a provider only
    User::query()->whereKey($member->id)->update(['password' => '']);
    $member = $member->fresh();
    app(Tenancy::class)->enter(1, function () use ($member, $opened): void {
        $page = alAccount($member)
            ->assertSee(__('admin.account.pk_why_no_password'))
            ->assertDontSee(__('admin.account.linked_meta_no', ['provider' => 'Google']))
            ->assertDontSeeHtml("openDialog('link', 'google')");
        expect(preg_match('/<button(?=[^>]*\sdisabled)(?=[^>]*aria-describedby="ac-lk-google")[^>]*>/', $page->html()))->toBe(1);

        // a dialog that asks for a password this member does not have never opens
        $page->call('openDialog', 'link', 'google')->assertSet('dialogOpen', false)->assertSet('dialog', '');

        // one opened while there was a password is refused with the reason
        $opened->set('confirmPassword', 'gi-cung-duoc')->call('linkProvider')->assertNoRedirect()->assertHasErrors('confirmPassword');
        expect($opened->errors()->first('confirmPassword'))->toBe(__('admin.account.pk_why_no_password'))
            ->and(session()->has(SocialLinkGrant::KEY))->toBeFalse();
    });
});

it('says how long the wait is after too many wrong passwords, tied to the field', function (): void {
    $member = alMember();
    $this->freezeSecond();
    app(Tenancy::class)->enter(1, function () use ($member): void {
        $page = alAccount($member)->call('openDialog', 'link', 'google');
        foreach (range(1, 6) as $ignored) {
            $page->set('confirmPassword', 'sai')->call('linkProvider');
        }
        $page->assertSee(Str::before(__('admin.account.throttled'), ':seconds'))->assertDispatched('account-focus', id: 'ac-dlg-pw')
            ->assertSeeHtml('aria-invalid="true" aria-describedby="ac-dlg-h"')->assertSeeHtml('role="alert" id="ac-dlg-h"')
            // while a try is checked: the button says so, and neither the field nor «Hủy» can be used
            ->assertSee(__('admin.account.checking'));
        expect(preg_match_all('/<(?:input|button)(?=[^>]*wire:loading\.attr="disabled")(?=[^>]*wire:target="linkProvider")/', $page->html()))->toBe(3);
    });
    RateLimiter::clear('confirm-identity:'.$member->id);
});
