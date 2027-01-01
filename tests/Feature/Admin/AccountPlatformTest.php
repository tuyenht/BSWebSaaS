<?php

use App\Modules\Admin\Livewire\Account;
use App\Modules\Admin\Notifications\SocialLinkedNotification;
use App\Modules\Admin\Support\OAuthState;
use App\Modules\Admin\Support\PlatformSettings;
use App\Modules\Admin\Support\SecretCipher;
use App\Modules\Admin\Support\SettingsRepository;
use App\Modules\Admin\Support\SocialLinkGrant;
use App\Modules\Identity\Models\Passkey;
use App\Modules\Identity\Models\SocialIdentity;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\TwoFactor\TwoFactorService;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * «Tài khoản của tôi» on the platform console (board 23, plane «Nền tảng»): the same page as a
 * website's, in the console's frame, for operators only. It names the console instead of a
 * website, reads no website, and every change is still the signed-in operator's own. The
 * notification choices give way to the board's note (its notices offer no choice per kind yet).
 * «Liên kết» links Google/Facebook to the operator's own account through the console's own start,
 * which only ever links, on the platform's shared app, and comes back to /account?tab=linked.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    fakePwnedVerifier();
    app()->setLocale('vi');
    config(['admin.encryption_key' => 'base64:'.base64_encode('0123456789abcdef0123456789abcdef')]);
    DB::connection('pgsql_admin')->statement('truncate platform_settings, social_identities restart identity cascade');
});

afterEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate platform_settings restart identity cascade');
});

function consoleUrl(string $path = ''): string
{
    return 'http://'.config('tenancy.platform_host').$path;
}

/** An operator; staff are expected to use an authenticator app, so one is on unless $twoFactor is false. */
function consoleOperator(string $role = 'super_admin', array $attributes = [], bool $twoFactor = true): User
{
    $user = User::factory()->create(['password' => Hash::make('old-password-123'), ...$attributes]);
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
    app(PlatformAccess::class)->forgetMemo();
    RateLimiter::clear('account-reauth:'.$user->id);
    if ($twoFactor) {
        $service = app(TwoFactorService::class);
        $secret = $service->generateSecret();
        $service->enable($user, $secret, totpCode($secret, -1));
    }

    return $user->fresh();
}

/** The account page as a Livewire test, its requests on the console host. */
function consoleAccountPage(User $user): mixed
{
    app()->instance('request', Request::create(consoleUrl('/account')));

    return Livewire::actingAs($user)->test(Account::class);
}

it('opens at /account on the console, in the console\'s frame, naming the console', function (): void {
    $operator = consoleOperator();

    $html = (string) $this->actingAs($operator)->get(consoleUrl('/account'))->assertOk()
        ->assertSee('Tài khoản của tôi')
        ->assertSee('Hồ sơ')->assertSee('Bảo mật')->assertSee('Phiên đăng nhập')->assertSee('Tài khoản liên kết')->assertSee('Tùy chọn')
        ->getContent();

    expect($html)->toContain('id="platform-sidebar"')->not->toContain('id="admin-sidebar"')
        // header chips (board 23): the operator's role and the console, never a website
        ->toContain('<span class="ac-chip" data-t="brand">')
        ->toContain('Quản trị nền tảng</span>')
        ->toContain(e(__('admin.account.plane_platform', ['name' => config('admin.brand.name')])))
        ->not->toContain('Website: ')
        // the trail names the page
        ->toContain('Tài khoản của tôi');
    expect(route('platform.account', absolute: false))->toBe('/account');
});

it('names a support operator by their own role', function (): void {
    $this->actingAs(consoleOperator('support'))->get(consoleUrl('/account'))->assertOk()
        ->assertSee('Nhân viên hỗ trợ</span>', false)
        ->assertDontSee('Quản trị nền tảng</span>', false);
});

it('refuses a member who is no operator, the page and every Livewire request', function (): void {
    $member = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($member, 'owner', ['users.manage']));
    $member = $member->fresh();

    $this->actingAs($member)->get(consoleUrl('/account'))->assertForbidden();
    consoleAccountPage($member)->assertStatus(403);
});

it('saves profile, password and appearance on the console as the signed-in operator\'s own', function (): void {
    $operator = consoleOperator();
    $other = consoleOperator();

    consoleAccountPage($operator)
        ->set('profileName', 'Trần Minh Quân')->set('profileTitle', 'Trưởng nhóm vận hành')->set('profilePhone', '0912345678')
        ->call('saveProfile')->assertHasNoErrors()
        ->set('current_password', 'old-password-123')->set('password', 'a-new-password-456')->set('password_confirmation', 'a-new-password-456')
        ->call('changePassword')->assertHasNoErrors()->assertSet('passwordChanged', true)
        ->call('setScheme', 'dark')->assertDispatched('admin-chrome-changed')
        ->call('setTextSize', 'xl');

    $mine = $operator->fresh();
    $theirs = $other->fresh();
    expect($mine->name)->toBe('Trần Minh Quân')
        ->and($mine->job_title)->toBe('Trưởng nhóm vận hành')
        ->and($mine->phone)->toBe('+84912345678')
        ->and(Hash::check('a-new-password-456', $mine->password))->toBeTrue()
        ->and($mine->preferences['theme'])->toMatchArray(['scheme' => 'dark', 'text_size' => 'xl'])
        ->and($theirs->name)->toBe($other->name)
        ->and(Hash::check('old-password-123', $theirs->password))->toBeTrue()
        ->and($theirs->preferences['theme'] ?? null)->toBeNull();
});

it('reloads in the new language on the console\'s own page', function (): void {
    $operator = consoleOperator();

    consoleAccountPage($operator)->call('setLocale', 'en')->assertRedirect(route('platform.account', ['tab' => 'prefs']));

    expect($operator->fresh()->preferences['locale'] ?? null)->toBe('en');
});

it('shows the console\'s note in place of the notification table, and refuses a choice there', function (): void {
    $operator = consoleOperator();

    $html = (string) $this->actingAs($operator)->get(consoleUrl('/account?tab=prefs'))->assertOk()->getContent();
    expect($html)->toContain('id="ac-h-ntf"')
        ->toContain('<div class="ac-al" data-k="info" role="note">')
        ->toContain(e(__('admin.account.ntf_platform')))
        ->not->toContain('chưa có thông báo riêng') // the console has notices: only the choice per kind is missing
        ->not->toContain('class="ac-nt"')
        ->not->toContain('setNotification(')
        ->not->toContain(e(__('admin.account.ntf_zalo_later')))
        // the canvas's annotations are design notes, not UI
        ->not->toContain('Chờ backend')->not->toContain('Cần owner chốt');

    consoleAccountPage($operator)->call('setNotification', 'member.role_changed', 'in_app', false);
    expect($operator->fresh()->preferences['notifications'] ?? null)->toBeNull();
});

it('lists linked accounts on the console with «Bỏ liên kết» and a «Liên kết» that starts the console\'s own link', function (): void {
    // Google is ready at the platform tier, so both planes offer it.
    app(PlatformSettings::class)->put('oauth_social', 'google', ['client_id' => 'g-app', 'client_secret' => SecretCipher::encrypt('g-secret'), 'enabled' => true]);
    app(PlatformSettings::class)->put('oauth_social', 'facebook', ['client_id' => 'f-app', 'client_secret' => SecretCipher::encrypt('f-secret'), 'enabled' => true]);
    $operator = consoleOperator();
    SocialIdentity::query()->create(['user_id' => $operator->id, 'provider' => 'facebook', 'sub' => 'f-'.$operator->ulid, 'email' => $operator->email]);

    $console = (string) $this->actingAs($operator)->get(consoleUrl('/account?tab=linked'))->assertOk()->getContent();
    expect($console)->toContain('Google')->toContain('Facebook')
        ->toContain("openDialog('unlink', 'facebook')")
        ->toContain('action="'.route('platform.oauth.start', ['provider' => 'google']).'"')
        // never the website's start, which is not on this host
        ->not->toContain('/admin/oauth/')
        // a linked provider offers «Bỏ liên kết» only
        ->not->toContain(route('platform.oauth.start', ['provider' => 'facebook']));

    consoleAccountPage($operator)->set('tab', 'linked')
        ->call('openDialog', 'unlink', 'facebook')->assertSet('dialogProvider', 'facebook')
        ->call('unlinkProvider')->assertSet('dialogOpen', false);
    expect($operator->socialIdentities()->count())->toBe(0);

    $member = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($member, 'editor', ['entries.view']));
    $this->flushSession();
    $site = (string) $this->actingAs($member->fresh())->get('http://a.test/admin/account?tab=linked')->assertOk()->getContent();
    expect($site)->toContain("openDialog('link', 'google')")
        // the start is reached through the password only, never by a plain link
        ->not->toContain('/oauth/google/start');
});

it('puts «Tài khoản của tôi» in the console\'s user menu and «Tùy chọn thông báo» on its notifications page', function (): void {
    $operator = consoleOperator();

    $this->actingAs($operator)->get(consoleUrl('/tenants'))->assertOk()
        ->assertSee('href="'.route('platform.account').'"', false)
        ->assertSee(__('admin.settings_account'))
        ->assertDontSee(route('admin.account', absolute: false), false);

    $this->actingAs($operator)->get(consoleUrl('/notifications'))->assertOk()
        ->assertSee('Tùy chọn thông báo')
        ->assertSee('href="'.e(route('platform.account', ['tab' => 'prefs']).'#ac-h-ntf').'"', false);
});

it('reminds an operator in the console\'s user menu, with a passkey on the console\'s own address only', function (): void {
    DB::connection('pgsql_admin')->table('user_passkeys')->delete();
    $operator = consoleOperator();
    // a passkey made on a website does not work on the console's address
    Passkey::query()->create(['user_id' => $operator->id, 'rp_id' => 'a.test', 'credential_id' => Str::random(22), 'credential' => [], 'name' => 'Máy']);

    $html = (string) $this->actingAs($operator)->get(consoleUrl('/tenants'))->assertOk()->getContent();
    expect($html)->toContain('data-sec-dot="info"')
        ->toContain('data-sec-row')
        ->toContain('href="'.e(route('platform.account', ['tab' => 'security']).'#ac-h-pk').'"')
        ->toContain('@account-security-changed.window')
        ->not->toContain(route('admin.account', absolute: false).'?tab=security');

    Passkey::query()->create(['user_id' => $operator->id, 'rp_id' => config('tenancy.platform_host'), 'credential_id' => Str::random(22), 'credential' => [], 'name' => 'Máy']);

    expect((string) $this->actingAs($operator)->get(consoleUrl('/tenants'))->assertOk()->getContent())
        ->toContain('data-sec-dot="none"')
        ->not->toContain('data-sec-dot="info"');
});

it('opens within a fixed query budget on the console and reads no website table', function (): void {
    $operator = consoleOperator();
    $read = function (string $tab) use ($operator): array {
        $this->flushSession();
        $sql = [];
        warmIdleMinutes();
        DB::listen(function ($query) use (&$sql): void {
            $sql[] = $query->sql;
        });
        $count = countQueries(fn () => $this->actingAs($operator)->get(consoleUrl('/account?tab='.$tab))->assertOk());

        return [$count, $sql];
    };

    // Every request reads the operator's linked accounts and the sign-in apps of the platform tier;
    // the first also asks the operator's platform roles and the host's domain row, which the test's
    // later requests find memoized.
    foreach (['profile' => 11, 'sessions' => 7, 'linked' => 7, 'prefs' => 7] as $tab => $budget) { // the account menu's security reminder (one passkey lookup on this address) and the bell's unread count: one each
        [$count, $sql] = $read($tab);
        expect($count)->toBeLessThanOrEqual($budget, $tab);
        foreach ($sql as $statement) {
            expect($statement)->not->toContain('site_settings')->not->toContain('site_notifications');
        }
    }
});

it('opens on «Bảo mật» with the board\'s warning while an operator has no authenticator app', function (): void {
    $operator = consoleOperator(twoFactor: false);

    $html = (string) $this->actingAs($operator)->get(consoleUrl('/account'))->assertOk()->getContent();
    expect($html)->toContain(e(__('admin.account.tfa_plat_need_title')))
        ->toContain(e(__('admin.account.tfa_plat_chip')))
        ->toContain('id="ac-h-tfa"');
    consoleAccountPage($operator)->assertSet('tab', 'security');

    // a link to another tab (the notifications page's «Tùy chọn thông báo», the language reload) lands
    // there, still under the warning
    $prefs = (string) $this->actingAs($operator)->get(consoleUrl('/account?tab=prefs'))->assertOk()->getContent();
    expect($prefs)->toContain('id="ac-h-ntf"')->toContain(e(__('admin.account.tfa_plat_need_title')));
});

it('never offers or allows turning the authenticator app off on the console', function (): void {
    $operator = consoleOperator();

    $html = (string) $this->actingAs($operator)->get(consoleUrl('/account?tab=security'))->assertOk()->getContent();
    expect($html)->toContain(e(__('admin.account.tfa_plat_rule')))
        ->toContain(e(__('admin.account.tfa_plat_chip')))
        ->not->toContain("openDialog('disable')")
        ->not->toContain(e(__('admin.account.tfa_plat_need_title')));

    consoleAccountPage($operator)->call('openDialog', 'disable')->assertSet('dialogOpen', false)
        ->set('confirmPassword', 'old-password-123')->call('disableTwoFactor')->assertForbidden();
    expect($operator->fresh()->two_factor_confirmed_at)->not->toBeNull();
});

/** The account page as a Livewire test on website 1's host (a.test), inside its tenant context. */
function siteAccountPage(User $user, Closure $steps): void
{
    app()->instance('request', Request::create('http://a.test/admin/account'));
    app(Tenancy::class)->enter(1, fn () => $steps(Livewire::actingAs($user)->test(Account::class)));
}

it('keeps an operator\'s authenticator app on from a website they are also a member of', function (): void {
    Notification::fake();
    $operator = consoleOperator();
    app(Tenancy::class)->enter(1, fn () => grantRole($operator, 'editor', ['entries.view']));
    $operator = $operator->fresh();
    app(PlatformAccess::class)->forgetMemo();

    // the website's page shows what the console shows: the chip and the rule line, no off button
    $html = (string) $this->actingAs($operator)->get('http://a.test/admin/account?tab=security')->assertOk()->getContent();
    expect($html)->toContain(e(__('admin.account.tfa_plat_rule')))
        ->toContain(e(__('admin.account.tfa_plat_chip')))
        ->not->toContain("openDialog('disable')")
        ->not->toContain(e(__('admin.account.tfa_plat_need_title')));

    siteAccountPage($operator, fn ($page) => $page->call('openDialog', 'disable')->assertSet('dialogOpen', false));
    // a request sent straight to the endpoint, with the password, is refused all the same
    siteAccountPage($operator, fn ($page) => $page->set('confirmPassword', 'old-password-123')
        ->call('disableTwoFactor')->assertForbidden());

    $fresh = $operator->fresh();
    expect($fresh->two_factor_confirmed_at)->not->toBeNull()
        ->and($fresh->two_factor_secret)->not->toBeNull()
        ->and(DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'auth.2fa.disabled')->where('actor_id', $operator->id)->count())->toBe(0);
    Notification::assertNothingSentTo($operator);
});

it('refuses the off switch to a support operator too, and to a member who became an operator with the dialog open', function (): void {
    Notification::fake();
    // a lower platform role than super admin
    $support = consoleOperator('support');
    app(Tenancy::class)->enter(1, fn () => grantRole($support, 'editor', ['entries.view']));
    app(PlatformAccess::class)->forgetMemo();
    siteAccountPage($support->fresh(), fn ($page) => $page->set('confirmPassword', 'old-password-123')
        ->call('disableTwoFactor')->assertForbidden());

    // a plain member opens the dialog, is made platform staff meanwhile, then confirms
    $member = User::factory()->create(['password' => Hash::make('old-password-123')]);
    app(Tenancy::class)->enter(1, fn () => grantRole($member, 'editor', ['entries.view']));
    RateLimiter::clear('account-reauth:'.$member->id);
    $service = app(TwoFactorService::class);
    $secret = $service->generateSecret();
    $service->enable($member, $secret, totpCode($secret, -1));
    $member = $member->fresh();
    siteAccountPage($member, function ($page) use ($member): void {
        $page->call('openDialog', 'disable')->assertSet('dialogOpen', true);
        app(PlatformAccess::class)->onPlatform(fn () => $member->assignRole('support'));
        app(PlatformAccess::class)->forgetMemo();
        $page->set('confirmPassword', 'old-password-123')->call('disableTwoFactor')->assertForbidden();
    });

    expect($support->fresh()->two_factor_confirmed_at)->not->toBeNull()
        ->and($member->fresh()->two_factor_confirmed_at)->not->toBeNull();
    Notification::assertNothingSentTo([$support, $member]);
});

it('still lets a website member who is no operator turn the authenticator app off there', function (): void {
    $member = User::factory()->create(['password' => Hash::make('old-password-123')]);
    app(Tenancy::class)->enter(1, fn () => grantRole($member, 'editor', ['entries.view']));
    RateLimiter::clear('account-reauth:'.$member->id);
    $service = app(TwoFactorService::class);
    $secret = $service->generateSecret();
    $service->enable($member, $secret, totpCode($secret, -1));
    $member = $member->fresh();

    $html = (string) $this->actingAs($member)->get('http://a.test/admin/account?tab=security')->assertOk()->getContent();
    expect($html)->toContain("openDialog('disable')")
        ->not->toContain(e(__('admin.account.tfa_plat_rule')))
        ->not->toContain(e(__('admin.account.tfa_plat_chip')));

    siteAccountPage($member, fn ($page) => $page->call('openDialog', 'disable')->assertSet('dialogOpen', true)
        ->set('confirmPassword', 'old-password-123')->call('disableTwoFactor')
        ->assertHasNoErrors()->assertSet('dialogOpen', false));
    expect($member->fresh()->two_factor_confirmed_at)->toBeNull();
});
// ── «Liên kết» on the console: link a sign-in account to the operator's own account ─────────────
// The console's start only links (whatever the address asks), reads the platform's shared app only,
// and the shared callback brings the operator back to the console's /account?tab=linked, never to a
// host taken from the flow.

function consoleGoogleReady(): void
{
    app(PlatformSettings::class)->put('oauth_social', 'google', ['client_id' => 'g-app', 'client_secret' => SecretCipher::encrypt('g-secret'), 'enabled' => true]);
}

/** The grant the account page leaves in the session once the operator's password was right. */
function consoleLinkGrant(User $operator): array
{
    return [SocialLinkGrant::KEY => ['user' => $operator->id, 'provider' => 'google', 'host' => config('tenancy.platform_host'), 'until' => now()->getTimestamp() + 60]];
}

/** Starts a link on the console as $operator and returns the state sent to the provider. */
function consoleLinkStart(object $test, User $operator, string $query = ''): string
{
    $location = (string) $test->actingAs($operator)->withSession(consoleLinkGrant($operator))->post(consoleUrl('/oauth/google/start'.$query))->headers->get('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $params);

    return (string) ($params['state'] ?? '');
}

function consoleCallback(string $query): string
{
    return consoleUrl('/oauth/callback?'.$query);
}

function linkedAuditRows(User $user): int
{
    return DB::connection('pgsql_admin')->table('audit_logs')
        ->where('action', 'auth.social.linked')->where('actor_id', $user->getKey())->count();
}

it('starts a console link only for a signed-in operator, as a link, on the platform\'s shared app', function (): void {
    consoleGoogleReady();
    // A website's own app is never read on the console.
    app(Tenancy::class)->enter(1, fn () => app(SettingsRepository::class)->put('oauth_social', 'google', [
        'on' => true, 'own' => true, 'client_id' => 'site-own-app', 'client_secret' => SecretCipher::encrypt('own-secret'),
    ]));

    $this->post(consoleUrl('/oauth/google/start'))->assertRedirectContains('/login');

    $member = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($member, 'owner', ['users.manage']));
    $this->actingAs($member->fresh())->post(consoleUrl('/oauth/google/start'))->assertForbidden();
    $this->flushSession();

    $operator = consoleOperator();
    $this->actingAs($operator)->withSession(consoleLinkGrant($operator))->post(consoleUrl('/oauth/google/start?purpose=login'))
        ->assertRedirectContains('accounts.google.com/o/oauth2/v2/auth')
        ->assertRedirectContains('client_id=g-app')
        ->assertRedirectContains('code_challenge_method=S256');

    $state = consoleLinkStart($this, $operator, '?purpose=email');
    expect(Cache::get('oauth-state:'.$state))->toMatchArray([
        'origin' => consoleUrl(), 'provider' => 'google', 'purpose' => 'connect', 'user_id' => $operator->getKey(),
    ]);
});

it('says the provider is not set up when the platform has no shared app for it, as a website does', function (): void {
    $operator = consoleOperator();

    $this->actingAs($operator)->post(consoleUrl('/oauth/google/start'))
        ->assertRedirect(route('platform.account', ['tab' => 'linked']))
        ->assertSessionHasErrors(['oauth' => __('admin.oauth_provider_not_configured')]);

    $html = (string) $this->actingAs($operator)->get(consoleUrl('/account?tab=linked'))->assertOk()->getContent();
    expect($html)->toContain(e(__('admin.account.linked_none')))->not->toContain('/oauth/google/start');
});

it('links the account to the signed-in operator and comes back to the console\'s linked accounts', function (): void {
    consoleGoogleReady();
    app(Tenancy::class)->enter(1, fn () => app(SettingsRepository::class)->put('oauth_social', 'google', [
        'on' => true, 'own' => true, 'client_id' => 'site-own-app', 'client_secret' => SecretCipher::encrypt('own-secret'),
    ]));
    Http::fake([
        'oauth2.googleapis.com/*' => Http::response(['access_token' => 'at']),
        'openidconnect.googleapis.com/*' => Http::response(['sub' => 'g-op', 'email' => 'op@gmail.example', 'email_verified' => true]),
    ]);
    $operator = consoleOperator();
    $state = consoleLinkStart($this, $operator);

    $back = $this->get(consoleCallback('code=the-code&state='.urlencode($state)))
        ->assertRedirect(route('platform.account', ['tab' => 'linked', 'oauth' => 'connected']))
        ->headers->get('Location');

    expect(parse_url((string) $back, PHP_URL_HOST))->toBe(config('tenancy.platform_host'))
        ->and($operator->socialIdentities()->where('provider', 'google')->value('sub'))->toBe('g-op')
        ->and(linkedAuditRows($operator))->toBe(1);
    // the code was exchanged with the platform's shared app, never a website's own
    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'oauth2.googleapis.com')
        && $request['client_id'] === 'g-app' && $request['client_secret'] === 'g-secret');
    $this->actingAs($operator)->get((string) $back)->assertOk()
        ->assertSee(__('admin.account.linked_done_staff'))->assertDontSee(__('admin.account.linked_done'));
});

it('promises the operator no signing in by a linked account', function (): void {
    consoleGoogleReady();

    $this->actingAs(consoleOperator())->get(consoleUrl('/account?tab=linked'))->assertOk()
        ->assertSee(__('admin.account.linked_intro_staff'))->assertDontSee(__('admin.account.linked_intro'))
        ->assertSee(__('admin.account.linked_meta_no_staff', ['provider' => 'Google']))->assertDontSee(__('admin.account.linked_meta_no', ['provider' => 'Google']))
        ->assertDontSee(__('admin.account.linked_auto'));
});

it('starts the console\'s link once the operator\'s password was right, and promises a notice by email only', function (): void {
    consoleGoogleReady();
    $operator = consoleOperator();
    RateLimiter::clear('confirm-identity:'.$operator->id);

    $page = consoleAccountPage($operator)->set('tab', 'linked')->call('openDialog', 'link', 'google')
        ->assertSee(__('admin.account.dlg_link_body_console'))->assertDontSee(__('admin.account.dlg_link_body'));
    $page->set('confirmPassword', 'sai')->call('linkProvider')->assertNotDispatched('account-link-start');
    expect(session()->has(SocialLinkGrant::KEY))->toBeFalse();

    $page->set('confirmPassword', 'old-password-123')->call('linkProvider')
        ->assertDispatched('account-link-start', provider: 'google')->assertNoRedirect()->assertSet('dialogOpen', false);
    expect(session(SocialLinkGrant::KEY))->toMatchArray(['user' => $operator->id, 'provider' => 'google', 'host' => config('tenancy.platform_host')]);
});

it('tells the operator of a console link by mail only, with no word of signing in by it', function (): void {
    consoleGoogleReady();
    Http::fake([
        'oauth2.googleapis.com/*' => Http::response(['access_token' => 'at']),
        'openidconnect.googleapis.com/*' => Http::response(['sub' => 'g-op', 'email' => 'op@gmail.example', 'email_verified' => true]),
    ]);
    Notification::fake();
    $operator = consoleOperator();
    $state = consoleLinkStart($this, $operator);
    $this->get(consoleCallback('code=the-code&state='.urlencode($state)))->assertRedirectContains('oauth=connected');

    Notification::assertSentToTimes($operator, SocialLinkedNotification::class, 1);
    Notification::assertSentTo($operator, SocialLinkedNotification::class, function (SocialLinkedNotification $notice, array $channels) use ($operator): bool {
        foreach (['vi', 'en', 'ja', 'zh'] as $locale) {
            app()->setLocale($locale);
            [$told, $todo] = $notice->toMail($operator)->introLines;
            expect($told)->toContain('Google')->not->toContain('social_linked')->not->toContain(':at')
                ->and($todo)->toBe(__('notifications.mail.social_linked_action_staff'))->not->toContain('social_linked');
        }
        app()->setLocale('vi');
        expect($notice->toMail($operator)->introLines[0])->toContain('đã được liên kết với tài khoản của bạn lúc')->not->toContain('đăng nhập');

        return $channels === ['mail'] && $notice->tenantSiteId === null;
    });
});

it('links nothing when the consent comes back to someone other than the operator who started it', function (): void {
    consoleGoogleReady();
    Http::fake([
        'oauth2.googleapis.com/*' => Http::response(['access_token' => 'at']),
        'openidconnect.googleapis.com/*' => Http::response(['sub' => 'g-victim', 'email' => 'v@gmail.example', 'email_verified' => true]),
    ]);
    $operator = consoleOperator();

    // the consent page passed to another signed-in person
    $state = consoleLinkStart($this, $operator);
    $other = consoleOperator('support');
    $this->flushSession(); // their own browser session
    $this->actingAs($other)->get(consoleCallback('code=the-code&state='.urlencode($state)))
        ->assertRedirect(route('platform.account', ['tab' => 'linked', 'oauth_error' => 'failed']));

    // or finished by nobody signed in
    $this->flushSession();
    $state = consoleLinkStart($this, $operator);
    expect($state)->not->toBe('');
    auth()->logout();
    $this->get(consoleCallback('code=the-code&state='.urlencode($state)))
        ->assertRedirect(route('platform.account', ['tab' => 'linked', 'oauth_error' => 'failed']));

    expect(SocialIdentity::query()->where('sub', 'g-victim')->exists())->toBeFalse()
        ->and(linkedAuditRows($operator))->toBe(0)->and(linkedAuditRows($other))->toBe(0);
    Http::assertNothingSent();
});

it('starts a link only from the page\'s own form, and ends it when the password changed since', function (): void {
    consoleGoogleReady();
    Http::fake([
        'oauth2.googleapis.com/*' => Http::response(['access_token' => 'at']),
        'openidconnect.googleapis.com/*' => Http::response(['sub' => 'g-op', 'email' => 'op@gmail.example', 'email_verified' => true]),
    ]);
    $operator = consoleOperator();

    // a plain link from anywhere cannot start one; the page posts its form with the CSRF token
    $this->actingAs($operator)->get(consoleUrl('/oauth/google/start'))->assertNotFound();
    expect((string) $this->actingAs($operator)->get(consoleUrl('/account?tab=linked'))->getContent())
        ->toMatch('~<form method="POST" action="'.preg_quote(route('platform.oauth.start', ['provider' => 'google']), '~').'"[^>]*>\\s*<input type="hidden" name="_token"~');

    // the password changes (a stolen session is ended that way) before the consent comes back
    $state = consoleLinkStart($this, $operator);
    $operator->forceFill(['password' => Hash::make('a-new-password-2026')])->save();
    $this->get(consoleCallback('code=the-code&state='.urlencode($state)))->assertRedirect(route('platform.login'));

    expect($operator->socialIdentities()->count())->toBe(0)->and(linkedAuditRows($operator))->toBe(0)
        ->and(auth()->check())->toBeFalse();
    Http::assertNothingSent();
});

it('links nothing for an operator whose platform role was removed after the start', function (): void {
    consoleGoogleReady();
    Http::fake([
        'oauth2.googleapis.com/*' => Http::response(['access_token' => 'at']),
        'openidconnect.googleapis.com/*' => Http::response(['sub' => 'g-op', 'email' => 'op@gmail.example', 'email_verified' => true]),
    ]);
    $operator = consoleOperator('support');
    $state = consoleLinkStart($this, $operator);

    app(PlatformAccess::class)->onPlatform(fn () => $operator->removeRole('support'));
    app(PlatformAccess::class)->forgetMemo();
    $this->get(consoleCallback('code=the-code&state='.urlencode($state)))
        ->assertRedirect(route('platform.account', ['tab' => 'linked', 'oauth_error' => 'failed']));

    expect($operator->socialIdentities()->count())->toBe(0)->and(linkedAuditRows($operator))->toBe(0);
    Http::assertNothingSent();
});

it('refuses an identity that is already another account\'s, as a website does', function (): void {
    consoleGoogleReady();
    $other = User::factory()->create();
    SocialIdentity::query()->create(['user_id' => $other->id, 'provider' => 'google', 'sub' => 'g-taken', 'email' => $other->email]);
    Http::fake([
        'oauth2.googleapis.com/*' => Http::response(['access_token' => 'at']),
        'openidconnect.googleapis.com/*' => Http::response(['sub' => 'g-taken', 'email' => $other->email, 'email_verified' => true]),
    ]);
    $operator = consoleOperator();
    $state = consoleLinkStart($this, $operator);

    $this->get(consoleCallback('code=the-code&state='.urlencode($state)))
        ->assertRedirect(route('platform.account', ['tab' => 'linked', 'oauth_error' => 'already_linked']));

    expect($operator->socialIdentities()->count())->toBe(0)
        ->and(SocialIdentity::query()->where('sub', 'g-taken')->value('user_id'))->toBe($other->id)
        ->and(linkedAuditRows($operator))->toBe(0);
});

it('refuses a forged, reused or mismatched state, and links nothing', function (): void {
    consoleGoogleReady();
    Http::fake([
        'oauth2.googleapis.com/*' => Http::response(['access_token' => 'at']),
        'openidconnect.googleapis.com/*' => Http::response(['sub' => 'g-op', 'email' => 'op@gmail.example', 'email_verified' => true]),
    ]);
    $operator = consoleOperator();

    // never ours
    $this->get(consoleCallback('code=the-code&state=forged'))
        ->assertRedirect(consoleUrl('/login?oauth_error=state_mismatch'));

    // a console flow asking for anything but a link (only ever a link starts on the console)
    Cache::put('oauth-state:the-state', [
        'origin' => consoleUrl(), 'provider' => 'google', 'purpose' => 'login',
        'verifier' => 'v', 'user_id' => $operator->getKey(), 'nonce' => 'n',
    ], 600);
    $this->get(consoleCallback('code=the-code&state=the-state'))
        ->assertRedirect(consoleUrl('/login?oauth_error=failed'));
    // …also when the provider answered with an error
    Cache::put('oauth-state:another-state', [
        'origin' => consoleUrl(), 'provider' => 'google', 'purpose' => 'email',
        'verifier' => 'v', 'user_id' => $operator->getKey(), 'nonce' => 'n',
    ], 600);
    $this->get(consoleCallback('error=access_denied&state=another-state'))
        ->assertRedirect(consoleUrl('/login?oauth_error=failed'));
    Http::assertNothingSent();

    // used once, then again: the second visit links nothing and goes back to the linked accounts
    $state = consoleLinkStart($this, $operator);
    $this->get(consoleCallback('code=the-code&state='.urlencode($state)))->assertRedirectContains('oauth=connected');
    $operator->socialIdentities()->delete();
    $this->get(consoleCallback('code=the-code&state='.urlencode($state)))
        ->assertRedirect(route('platform.account', ['tab' => 'linked', 'oauth_error' => 'state_mismatch']));
    expect($operator->socialIdentities()->count())->toBe(0);

    // the provider said no
    $state = consoleLinkStart($this, $operator);
    $this->get(consoleCallback('error=access_denied&state='.urlencode($state)))
        ->assertRedirect(route('platform.account', ['tab' => 'linked', 'oauth_error' => 'failed']));
});

it('never sends a link back to a host that is not the console or a verified website', function (string $origin): void {
    consoleGoogleReady();
    $operator = consoleOperator();
    Cache::put('oauth-state:the-state', [
        'origin' => $origin, 'provider' => 'google', 'purpose' => 'connect',
        'verifier' => 'v', 'user_id' => $operator->getKey(), 'nonce' => 'n',
    ], 600);

    $location = (string) $this->get(consoleCallback('code=the-code&state=the-state'))->headers->get('Location');

    expect($location)->toBe(consoleUrl('/login?oauth_error=failed'))
        ->and($operator->socialIdentities()->count())->toBe(0);

    // the same host in a signed state whose single-use entry is gone
    $location = (string) $this->get(consoleCallback('state='.urlencode(OAuthState::mint($origin))))->headers->get('Location');
    expect($location)->toBe(consoleUrl('/login?oauth_error=state_mismatch'));
})->with([
    'another host' => ['https://evil.example'],
    'the console\'s name inside another host' => [fn (): string => 'https://'.config('tenancy.platform_host').'.evil.example'],
    'the console\'s name under another host' => [fn (): string => 'https://evil.'.config('tenancy.platform_host')],
]);
