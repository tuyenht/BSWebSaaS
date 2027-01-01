<?php

use App\Modules\Admin\Livewire\EmailOtpChallenge;
use App\Modules\Admin\Livewire\Login;
use App\Modules\Admin\Livewire\TwoFactorChallenge;
use App\Modules\Admin\Notifications\EmailOtpNotification;
use App\Modules\Admin\Support\AccountPasskeys;
use App\Modules\Admin\Support\EmailOtp;
use App\Modules\Admin\Support\PassedFirstStep;
use App\Modules\Admin\Support\PasskeySignIn;
use App\Modules\Admin\Support\PasskeySignInResult;
use App\Modules\Admin\Support\SecondFactorGuesses;
use App\Modules\Identity\Models\Passkey;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\TwoFactor\TwoFactorService;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Rbac\Support\PlatformStaffRoster;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Fixtures\SoftPasskey;

/*
 * A passed first step (a right password, or a Google/Facebook sign-in) waits at the second step only
 * for a short fixed time, on the host it was made on, and while the password it was made under is
 * still the member's. After that the member signs in again: nothing is counted against the account, no
 * code is mailed, and a code mailed for another sign-in stays good.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate site_settings, platform_settings restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    Notification::fake();
    $this->freezeSecond();
});

function pfOnHost(string $host): void
{
    app()->instance('request', Request::create("http://{$host}/admin/login"));
}

/** @return array{0: User, 1: string} the member and their app's secret ('' without the app) */
function pfMember(bool $app): array
{
    $user = User::factory()->create(['password' => Hash::make('old-password-123')]);
    if (! $app) {
        return [$user, ''];
    }
    $secret = app(TwoFactorService::class)->generateSecret();
    app(TwoFactorService::class)->enable($user, $secret, totpCode($secret, -1));

    return [$user->fresh(), $secret];
}

/** Types the right password on $host. */
function pfPassPassword(User $user, string $host = 'a.test'): void
{
    pfOnHost($host);
    Livewire::test(Login::class)->set('email', $user->email)->set('password', 'old-password-123')->call('login')->assertHasNoErrors();
    expect(session('2fa.user_id'))->toBe($user->getKey());
}

function pfJoinStaff(User $user): void
{
    app(PlatformStaffRoster::class)->setRole($user, 'super_admin');
    app(PlatformAccess::class)->forgetMemo();
}

/** Makes the waiting step end in one of the ways it can. */
function pfEnd(string $how, User $user): void
{
    match ($how) {
        'its time is up' => test()->travel(15)->minutes(),
        'another host' => pfOnHost('b.test'),
        'the password changed' => $user->fresh()?->forceFill(['password' => Hash::make('new-password-456')])->save(),
        'they joined the staff' => pfJoinStaff($user),
    };
}

/** Gives the member a passkey for $host. */
function pfPasskey(User $user, string $host = 'a.test'): SoftPasskey
{
    pfOnHost($host);
    $key = new SoftPasskey($host);
    expect(app(AccountPasskeys::class)->add($user, $key->create((string) app(AccountPasskeys::class)->options($user, 'old-password-123')), 'Điện thoại'))->toBeInstanceOf(Passkey::class);
    Notification::fake();

    return $key;
}

function pfMailedCode(User $user): string
{
    $code = '';
    Notification::assertSentTo($user, EmailOtpNotification::class, function (EmailOtpNotification $note) use (&$code): bool {
        $code = (string) (new ReflectionProperty($note, 'code'))->getValue($note);

        return true;
    });

    return $code;
}

/** Types $code and presses the button in one request, as the browser sends them. */
function pfSubmit(Testable $page, string $code): Testable
{
    return $page->update([['method' => 'verify', 'params' => [], 'path' => '']], ['code' => $code]);
}

/** An open screen sends the member back to sign in; on another host Livewire already refuses the page's request (404). */
function pfSentBack(Testable $page, string $how): void
{
    $how === 'another host' ? $page->assertStatus(404) : $page->assertRedirectContains('/admin/login');
}

const PF_ENDS = ['its time is up', 'another host', 'the password changed', 'they joined the staff'];

it('sends the member back to the sign-in page once the step has ended', function (string $how, bool $app): void {
    [$user] = pfMember($app);
    pfPassPassword($user);
    pfEnd($how, $user);

    Livewire::test($app ? TwoFactorChallenge::class : EmailOtpChallenge::class)->assertRedirectContains('/admin/login');

    expect(session()->has('2fa.user_id'))->toBeFalse()
        ->and(Livewire::test(Login::class)->get('status'))->toBe(__('auth.step2_ended'))
        // said once
        ->and(Livewire::test(Login::class)->get('status'))->toBe('');
})->with(PF_ENDS)->with(['an app' => true, 'a mailed code' => false]);

it('counts no mailed-code try and keeps the live code once the step has ended', function (string $how): void {
    [$user] = pfMember(false);
    pfPassPassword($user);
    $page = Livewire::test(EmailOtpChallenge::class);
    pfEnd($how, $user);
    // the member signs in elsewhere and gets a fresh code
    Cache::forget('email-otp:'.$user->getKey());
    expect(app(EmailOtp::class)->send($user))->toBeTrue();
    $code = pfMailedCode($user);

    pfSentBack(pfSubmit($page, $code === '000000' ? '111111' : '000000'), $how);

    $this->assertGuest();
    expect(RateLimiter::attempts('email-otp-verify:'.$user->getKey()))->toBe(0)
        ->and(app(EmailOtp::class)->verify($user, $code))->toBeTrue();
})->with(PF_ENDS);

it('mails nothing once the step has ended', function (string $how, string $action): void {
    [$user] = pfMember(false);
    if ($action === 'sendCode') {
        pfPasskey($user);   // no code is mailed yet: the next screen offers the passkey first
    }
    pfPassPassword($user);
    $page = Livewire::test(EmailOtpChallenge::class);
    $sent = RateLimiter::attempts('email-otp-send:'.$user->getKey());
    pfEnd($how, $user);
    Cache::forget('email-otp:'.$user->getKey());   // no wait between two codes stands in the way

    Notification::fake();
    pfSentBack($page->call($action), $how);

    Notification::assertNothingSent();
    expect(RateLimiter::attempts('email-otp-send:'.$user->getKey()))->toBe($sent);
})->with(PF_ENDS)->with(['resend', 'sendCode']);

it('counts no app-code or recovery-code try once the step has ended, and takes no right code', function (string $how): void {
    [$user, $secret] = pfMember(true);
    pfPassPassword($user);
    $page = Livewire::test(TwoFactorChallenge::class);
    pfEnd($how, $user);

    pfSentBack(pfSubmit($page, totpCode($secret)), $how);

    $this->assertGuest();
    expect(RateLimiter::attempts(SecondFactorGuesses::key($user)))->toBe(0);
})->with(PF_ENDS);

it('hands out no passkey options and counts no passkey try once the step has ended', function (string $how): void {
    [$user] = pfMember(true);
    pfPassPassword($user);
    pfEnd($how, $user);

    expect(app(PasskeySignIn::class)->attempt('{}'))->toBe(PasskeySignInResult::NotStaged)
        ->and(app(PasskeySignIn::class)->options())->toBeNull()
        ->and(RateLimiter::attempts(SecondFactorGuesses::key($user)))->toBe(0);
})->with(PF_ENDS);

it('ends the step a Google sign-in passed in the same ways', function (string $how): void {
    [$user] = pfMember(true);
    Cache::put('oauth-login:tok', ['uid' => $user->getKey(), 'nonce' => hash('sha256', 'n'), 'account' => $user->signInFingerprint(), 'provider' => 'google', 'trusted' => true], 120);
    $this->withCookie('oauth_login_nonce', 'n')->get('http://a.test/admin/oauth/finish?token=tok')->assertRedirect('http://a.test/admin/two-factor/challenge');
    pfOnHost('a.test');
    Livewire::test(TwoFactorChallenge::class)->assertNoRedirect();
    pfEnd($how, $user);

    Livewire::test(TwoFactorChallenge::class)->assertRedirectContains('/admin/login');
    expect(session()->has('2fa.via'))->toBeFalse();
})->with(PF_ENDS);

it('waits long enough for a mailed code, and signs in on the host it began on', function (): void {
    [$user] = pfMember(false);
    pfPassPassword($user);
    $code = pfMailedCode($user);
    $this->travel(9)->minutes();

    Livewire::test(EmailOtpChallenge::class)->set('pkSupported', false)->set('code', $code)->call('verify')->assertHasNoErrors();

    $this->assertAuthenticatedAs($user);
    expect(session('signed_in_host'))->toBe('a.test')
        ->and(session()->has('2fa'))->toBeFalse();
});

it('signs in with an app code just before the step ends', function (): void {
    [$user, $secret] = pfMember(true);
    pfPassPassword($user);
    $this->travel(14)->minutes();

    Livewire::test(TwoFactorChallenge::class)->set('pkSupported', false)->set('code', totpCode($secret))->call('verify')->assertHasNoErrors();

    $this->assertAuthenticatedAs($user);
    expect(session('signed_in_host'))->toBe('a.test');
});

it('signs in with a passkey on the host it began on', function (): void {
    [$user] = pfMember(false);
    $key = pfPasskey($user);
    pfPassPassword($user);

    $options = (string) app(PasskeySignIn::class)->options();
    expect(app(PasskeySignIn::class)->attempt($key->get($options)))->toBe(PasskeySignInResult::SignedIn);

    $this->assertAuthenticatedAs($user);
    expect(session()->has('2fa'))->toBeFalse()
        ->and(session('signed_in_host'))->toBe('a.test');
});

it('leaves the emailed step at the first request after it ended, and says so on the sign-in page', function (): void {
    [$user] = pfMember(false);
    pfPassPassword($user);
    $page = Livewire::test(EmailOtpChallenge::class);
    $this->travel(15)->minutes();

    // not even a code that is checked no further (too short) keeps the member on a page that can pass nothing
    $page->set('code', '12345')->assertRedirectContains('/admin/login');
    $page->call('verify')->assertRedirectContains('/admin/login');

    Livewire::test(Login::class)->assertSet('status', __('auth.step2_ended'));
});

it('says so to a member whose app was turned off while they waited', function (): void {
    [$user] = pfMember(true);
    pfPassPassword($user);
    $page = Livewire::test(TwoFactorChallenge::class);
    $user->fresh()?->forceFill(['two_factor_confirmed_at' => null])->save();

    $page->set('code', '123456')->call('verify')->assertRedirectContains('/admin/login');

    Livewire::test(Login::class)->assertSet('status', __('auth.step2_ended'));
});

it('forgets that a step was stopped once a new one starts or the member signs in', function (Closure $next): void {
    [$user] = pfMember(false);
    pfPassPassword($user);
    $this->travel(15)->minutes();
    Livewire::test(EmailOtpChallenge::class)->assertRedirectContains('/admin/login');
    expect(session()->has('second_step_stopped'))->toBeTrue();

    $next($user);

    expect(PassedFirstStep::stopped())->toBeFalse();
})->with([
    'a new first step' => [fn (User $user) => PassedFirstStep::begin($user)],
    'the second step passed' => [fn () => PassedFirstStep::finish()],
    'a sign-in that asks for no second step' => [fn () => PassedFirstStep::end()],
]);

it('starts the time again when the password is typed again', function (): void {
    [$user] = pfMember(true);
    pfPassPassword($user);
    $this->travel(14)->minutes();
    pfPassPassword($user);
    $this->travel(14)->minutes();

    Livewire::test(TwoFactorChallenge::class)->assertNoRedirect();
});

it('keeps the waiting step behind one class, which every way of the second step asks', function (): void {
    $readers = [];
    foreach (File::allFiles(base_path('app')) as $file) {
        if ($file->getExtension() === 'php' && $file->getFilename() !== 'PassedFirstStep.php' && preg_match('/[\'"]2fa(\.\w+)?[\'"]/', $file->getContents()) === 1) {
            $readers[] = $file->getRelativePathname();
        }
    }

    expect($readers)->toBe([]);
});
