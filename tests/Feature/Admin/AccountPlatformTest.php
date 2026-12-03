<?php

use App\Modules\Admin\Livewire\Account;
use App\Modules\Admin\Support\PlatformSettings;
use App\Modules\Admin\Support\SecretCipher;
use App\Modules\Identity\Models\SocialIdentity;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\TwoFactor\TwoFactorService;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;

/*
 * «Tài khoản của tôi» on the platform console (board 23, plane «Nền tảng»): the same page as a
 * website's, in the console's frame, for operators only. It names the console instead of a
 * website, reads no website, and every change is still the signed-in operator's own. The
 * notification choices give way to the board's note (the console has no notification store yet)
 * and the linked accounts list has no «Liên kết» button there (no link flow on the console host).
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
        ->not->toContain('class="ac-nt"')
        ->not->toContain('setNotification(')
        ->not->toContain(e(__('admin.account.ntf_zalo_later')))
        // the canvas's annotations are design notes, not UI
        ->not->toContain('Chờ backend')->not->toContain('Cần owner chốt');

    consoleAccountPage($operator)->call('setNotification', 'member.role_changed', 'in_app', false);
    expect($operator->fresh()->preferences['notifications'] ?? null)->toBeNull();
});

it('lists linked accounts with «Bỏ liên kết» on the console but no «Liên kết» button, which a website keeps', function (): void {
    // Google is ready at the platform tier, so both planes offer it.
    app(PlatformSettings::class)->put('oauth_social', 'google', ['client_id' => 'g-app', 'client_secret' => SecretCipher::encrypt('g-secret'), 'enabled' => true]);
    app(PlatformSettings::class)->put('oauth_social', 'facebook', ['client_id' => 'f-app', 'client_secret' => SecretCipher::encrypt('f-secret'), 'enabled' => true]);
    $operator = consoleOperator();
    SocialIdentity::query()->create(['user_id' => $operator->id, 'provider' => 'facebook', 'sub' => 'f-'.$operator->ulid, 'email' => $operator->email]);

    $console = (string) $this->actingAs($operator)->get(consoleUrl('/account?tab=linked'))->assertOk()->getContent();
    expect($console)->toContain('Google')->toContain('Facebook')
        ->toContain("openDialog('unlink', 'facebook')")
        ->not->toContain('/oauth/google/start');

    consoleAccountPage($operator)->set('tab', 'linked')
        ->call('openDialog', 'unlink', 'facebook')->assertSet('dialogProvider', 'facebook')
        ->call('unlinkProvider')->assertSet('dialogOpen', false);
    expect($operator->socialIdentities()->count())->toBe(0);

    $member = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($member, 'editor', ['entries.view']));
    $this->flushSession();
    $site = (string) $this->actingAs($member->fresh())->get('http://a.test/admin/account?tab=linked')->assertOk()->getContent();
    expect($site)->toContain('/oauth/google/start');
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

it('opens within a fixed query budget on the console and reads no website table', function (): void {
    $operator = consoleOperator();
    $read = function (string $tab) use ($operator): array {
        $this->flushSession();
        $sql = [];
        DB::listen(function ($query) use (&$sql): void {
            $sql[] = $query->sql;
        });
        $count = countQueries(fn () => $this->actingAs($operator)->get(consoleUrl('/account?tab='.$tab))->assertOk());

        return [$count, $sql];
    };

    // Every request reads the operator's linked accounts and the sign-in apps of the platform tier;
    // the first also asks the operator's platform roles and the host's domain row, which the test's
    // later requests find memoized.
    foreach (['profile' => 9, 'sessions' => 5, 'linked' => 5, 'prefs' => 5] as $tab => $budget) {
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
