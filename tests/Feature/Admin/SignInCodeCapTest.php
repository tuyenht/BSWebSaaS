<?php

use App\Modules\Admin\Livewire\EmailOtpChallenge;
use App\Modules\Admin\Livewire\Login;
use App\Modules\Admin\Notifications\EmailOtpNotification;
use App\Modules\Admin\Support\AccountPasskeys;
use App\Modules\Admin\Support\EmailOtp;
use App\Modules\Admin\Support\PassedFirstStep;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Shared\Support\ClientAddress;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Tests\Fixtures\SoftPasskey;

/*
 * The code screen says a code was mailed only when one was. While an hourly cap holds the code back it
 * says so, and from when a code can go out again, on arrival and on «Gửi lại mã», in the same words
 * whichever cap is full.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate site_settings, platform_settings restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    Notification::fake();
    app()->setLocale('vi');
    $this->travelTo('2026-12-24 03:00:00');
    ccOnHost();
});

afterEach(fn () => RateLimiter::clear(ccCapKey('address')));

function ccOnHost(): void
{
    app()->instance('request', Request::create('http://a.test/admin/login'));
}

function ccCapKey(string $cap, ?User $user = null): string
{
    return $cap === 'account' ? 'email-otp-send:'.$user?->id : 'email-otp-send-ip:'.sha1(ClientAddress::current());
}

/** An hourly cap filled up now: it lifts an hour from now. */
function ccFill(string $cap, User $user): void
{
    foreach (range(1, $cap === 'account' ? 6 : 20) as $ignored) {
        RateLimiter::hit(ccCapKey($cap, $user), 3600);
    }
}

function ccMember(): User
{
    return User::factory()->create(['password' => Hash::make('mat-khau-dung-2026')]);
}

/** A member with a passkey for this host, waiting at step two: no code goes out until they ask. The account's cap is full for ten minutes. */
function ccKeyHolder(): User
{
    app()->instance('request', Request::create('https://a.test/admin/otp/challenge'));
    $user = ccMember();
    $passkeys = app(AccountPasskeys::class);
    $made = (new SoftPasskey('a.test'))->create((string) $passkeys->options($user, 'mat-khau-dung-2026'));
    expect($passkeys->add($user, $made, 'Điện thoại'))->not->toBeNull();
    stageSecondStep($user);
    foreach (range(1, 6) as $ignored) {
        RateLimiter::hit(ccCapKey('account', $user), 600);
    }

    return $user;
}

function ccTries(User $user): int
{
    return RateLimiter::attempts('email-otp-verify:'.$user->id);
}

function ccPassPassword(User $user, string $password = 'mat-khau-dung-2026'): mixed
{
    return Livewire::test(Login::class)->set('email', $user->email)->set('password', $password)->call('login');
}

function ccText(string $key, string $time, int $minutes): string
{
    return __('auth.step2_cap_'.$key, ['time' => $time, 'minutes' => $minutes]);
}

it('says on arrival that no code went out, and from when one can', function (string $cap): void {
    $user = ccMember();
    ccFill($cap, $user);
    $this->travel(20)->minutes();

    ccPassPassword($user)->assertHasNoErrors();
    Notification::assertNothingSent();

    $page = Livewire::test(EmailOtpChallenge::class);
    $page->assertSee(ccText('none', '11:00', 40))
        ->assertDontSee('Nhập mã 6 số vừa gửi tới')
        // no mail to look for; the field reads the line that says why
        ->assertDontSee(__('auth.step2_hint_email'))->assertSeeHtml('aria-describedby="step2-cap"')->assertSeeHtml('id="step2-cap"');
    // opened again, and after a wrong code, it still says so
    Livewire::test(EmailOtpChallenge::class)->assertSee(ccText('none', '11:00', 40));
    $page->set('code', '000000')->call('verify')->assertHasErrors('code')->assertSee(ccText('none', '11:00', 40))
        ->assertSeeHtml('aria-describedby="step2-code-help"')->assertDontSee(__('auth.step2_hint_email'));
    // in the language just switched to
    app()->setLocale('en');
    Livewire::test(EmailOtpChallenge::class)->assertSee(ccText('none', '11:00', 40))->assertSee('Many codes were sent');
})->with(['account', 'address']);

it('says it on arrival after a Google sign-in too', function (): void {
    $user = ccMember();
    ccFill('account', $user);
    Cache::put('oauth-login:tok', ['uid' => $user->id, 'account' => $user->signInFingerprint(), 'nonce' => hash('sha256', 'n'), 'provider' => 'google', 'trusted' => false], 120);

    $this->withCookie('oauth_login_nonce', 'n')->get('http://a.test/admin/oauth/finish?token=tok')->assertRedirect('http://a.test/admin/otp/challenge');
    $this->get('http://a.test/admin/otp/challenge')->assertOk()->assertSee(ccText('none', '11:00', 60));
    Notification::assertNothingSent();
});

it('says on «Gửi lại mã» how long the wait is, and that a code already mailed still works', function (string $cap): void {
    $user = ccMember();
    ccPassPassword($user);
    Notification::assertSentToTimes($user, EmailOtpNotification::class, 1);
    $page = Livewire::test(EmailOtpChallenge::class)->assertSee('Nhập mã 6 số vừa gửi tới')->assertDontSee('trong một giờ qua');

    $this->travel(2)->minutes();
    RateLimiter::clear(ccCapKey($cap, $user));
    ccFill($cap, $user);
    $page->call('resend')->assertSet('resent', 'cap')->assertNotDispatched('bs-toast')
        ->assertSee(ccText('stands', '11:02', 60))->assertSee('Nhập mã 6 số vừa gửi tới')
        ->assertSee(__('auth.step2_hint_email'))->assertSeeHtml('aria-describedby="step2-code-help"');
    Notification::assertSentToTimes($user, EmailOtpNotification::class, 1);

    // that code's ten minutes are over: there is none to type any more
    $this->travel(9)->minutes();
    $page->call('resend')->assertSee(ccText('none', '11:02', 51))->assertDontSee('Nhập mã 6 số vừa gửi tới');

    // the hour is over: nothing holds a code back (the send itself is checked below)
    $this->travel(51)->minutes();
    expect(app(EmailOtp::class)->opensAt($user))->toBe(0);
})->with(['account', 'address']);

it('sends again once the cap lifted, and says so', function (): void {
    $user = ccMember();
    ccFill('account', $user);
    $this->travel(50)->minutes();
    ccPassPassword($user);
    $page = Livewire::test(EmailOtpChallenge::class)->assertSee(ccText('none', '11:00', 10));

    $this->travel(11)->minutes();
    $page->call('resend')->assertDispatched('bs-toast')->assertSet('capUntil', 0)
        ->assertSee('Nhập mã 6 số vừa gửi tới')->assertDontSee('trong một giờ qua');
    Notification::assertSentToTimes($user, EmailOtpNotification::class, 1);
    Livewire::test(EmailOtpChallenge::class)->assertDontSee('trong một giờ qua');
});

it('says that a code has to be asked for once the cap lifted and none went out', function (bool $openedBefore): void {
    $user = ccMember();
    ccFill('account', $user);
    $this->travel(50)->minutes();
    ccPassPassword($user);
    $page = Livewire::test(EmailOtpChallenge::class)->assertSee(ccText('none', '11:00', 10));

    $this->travel(11)->minutes();
    $page = $openedBefore ? $page->call('$refresh') : Livewire::test(EmailOtpChallenge::class)->assertSet('capUntil', 0)->assertSet('resent', '');
    $page->assertSee(__('auth.step2_hint_email_none'))->assertSeeHtml('aria-describedby="step2-code-help"')->assertSeeHtml('id="step2-code-help"')
        ->assertDontSee('Nhập mã 6 số vừa gửi tới')->assertDontSee(__('auth.step2_hint_email'))->assertDontSee('trong một giờ qua');

    $page->call('resend')->assertSee('Nhập mã 6 số vừa gửi tới')->assertSee(__('auth.step2_hint_email'))->assertDontSee(__('auth.step2_hint_email_none'));
    Notification::assertSentToTimes($user, EmailOtpNotification::class, 1);
})->with(['the page opened before' => [true], 'the page opened now' => [false]]);

it('still answers a resend within the minute with the short wait', function (): void {
    $user = ccMember();
    ccPassPassword($user);
    Livewire::test(EmailOtpChallenge::class)->call('resend')->assertSet('resent', 'wait')->assertSee(__('auth.otp_resend_wait'));
});

it('answers a wrong password the same whether the account\'s cap is full, free, or there is no account', function (): void {
    $capped = ccMember();
    ccFill('account', $capped);
    $nobody = new User(['email' => 'khong-co@example.test']);

    foreach ([$capped, ccMember(), $nobody] as $who) {
        ccPassPassword($who, 'sai-mat-khau')->assertHasErrors('email')
            ->assertSee(__('auth.invalid_credentials'))->assertDontSee('trong một giờ qua');
        expect(session()->has('2fa'))->toBeFalse();
    }
});

it('keeps the cap\'s line over a wrong code while a code already mailed still works', function (): void {
    $user = ccMember();
    ccPassPassword($user);
    $page = Livewire::test(EmailOtpChallenge::class);
    $this->travel(2)->minutes();
    ccFill('account', $user);

    // the hour runs from the first code, mailed at 10:00
    $page->call('resend')->assertSee(ccText('stands', '11:00', 58));
    $page->set('code', '000000')->call('verify')->assertSee(ccText('stands', '11:00', 58))->assertSee(__('auth.step2_err_email'));
});

it('tells someone who types nothing, with no code mailed, how to get one', function (bool $lifted): void {
    $user = ccMember();
    ccFill('account', $user);
    $this->travel(50)->minutes();
    ccPassPassword($user);
    $page = Livewire::test(EmailOtpChallenge::class);
    if ($lifted) {
        $this->travel(11)->minutes();
    }

    $page->set('code', '')->call('verify')->assertHasErrors('code')->assertSeeHtml('aria-invalid="true"');
    expect($page->errors()->first('code'))->toBe(__('auth.step2_hint_email_none'));
    // fewer than six digits are no code: the answer is the form of one
    $page->set('code', '12')->call('verify');
    expect($page->errors()->first('code'))->toBe(__('auth.step2_err_format'));
})->with(['the cap holds' => [false], 'the cap lifted' => [true]]);

it('asks for six digits as before when a code was mailed', function (): void {
    ccPassPassword(ccMember());
    $page = Livewire::test(EmailOtpChallenge::class)->set('code', '')->call('verify');
    expect($page->errors()->first('code'))->toBe(__('auth.step2_err_format'));
});

it('answers «Gửi lại mã» pressed under a full cap with the time as it is now', function (): void {
    $user = ccMember();
    ccFill('account', $user);
    ccPassPassword($user);
    $page = Livewire::test(EmailOtpChallenge::class)->assertSee(ccText('none', '11:00', 60));

    $this->travel(5)->minutes();
    $page->call('resend')->assertDispatched('bs-toast', text: ccText('none', '11:00', 55))->assertSee(ccText('none', '11:00', 55))
        ->assertDispatched('auth-focus', field: 'code');
    Notification::assertNothingSent();
});

it('sends a passkey holder back to the send button when a code went out elsewhere after the cap lifted', function (): void {
    $user = ccKeyHolder();
    $page = Livewire::test(EmailOtpChallenge::class)->call('useMethod', 'code')->call('sendCode')
        ->assertSet('codeSent', false)->assertSeeHtml('id="code"')->assertDontSeeHtml('id="step2-send"');

    // the cap lifts, and the same member asks for a code on another device
    $this->travel(11)->minutes();
    expect(app(EmailOtp::class)->send($user))->toBeTrue();

    $page->call('resend')->assertSet('resent', 'wait')->assertSee(__('auth.otp_resend_wait'))
        ->assertSeeHtml('id="step2-send"')->assertDontSeeHtml('id="code"')
        ->assertDispatched('auth-focus', field: 'step2-send')->assertNotDispatched('auth-focus', field: 'code');
    Notification::assertSentToTimes($user, EmailOtpNotification::class, 1);
});

it('keeps a passkey holder on the send button when the cap lifts while it refuses the code', function (): void {
    $user = ccKeyHolder();
    $page = Livewire::test(EmailOtpChallenge::class)->call('useMethod', 'code');
    // five seconds before the cap lifts; the refusal goes on record, and by then it has lifted
    $this->travel(595)->seconds();
    AuditLog::creating(function (AuditLog $row): void {
        if ($row->action === 'auth.otp.throttled') {
            $this->travel(10)->seconds();
        }
    });

    $page->call('sendCode')->assertSet('codeSent', false)->assertSet('capUntil', 0)->assertSet('resent', 'wait')
        ->assertSeeHtml('id="step2-send"')->assertDontSeeHtml('id="code"')
        ->assertDispatched('auth-focus', field: 'step2-send')->assertNotDispatched('auth-focus', field: 'code');
    Notification::assertNotSentTo($user, EmailOtpNotification::class);
});

it('answers six digits with how to get a code, and counts no try, while none exists', function (bool $lifted): void {
    $user = ccMember();
    ccFill('account', $user);
    $this->travel(50)->minutes();
    ccPassPassword($user);
    $page = Livewire::test(EmailOtpChallenge::class);
    if ($lifted) {
        $this->travel(11)->minutes();
    }

    foreach (range(1, 6) as $ignored) {
        $page->set('code', '123 456')->call('verify')->assertNoRedirect()->assertDispatched('auth-focus', field: 'code');
        expect($page->errors()->first('code'))->toBe(__('auth.step2_hint_email_none'));
    }
    expect(ccTries($user))->toBe(0);
    $this->assertGuest();
})->with(['the cap holds' => [false], 'the cap lifted' => [true]]);

it('counts every try while a code exists, under a full cap too', function (): void {
    $user = ccMember();
    ccPassPassword($user);
    $page = Livewire::test(EmailOtpChallenge::class);
    $this->travel(2)->minutes();
    ccFill('account', $user);
    $page->call('resend')->assertSet('resent', 'cap');

    foreach (range(1, 5) as $try) {
        $page->set('code', '000000')->call('verify');
        expect($page->errors()->first('code'))->toBe(__('auth.step2_err_email'))->and(ccTries($user))->toBe($try);
    }
    // the sixth burns the code; with none left the wait still stands, not the way to a new code
    foreach (range(1, 2) as $ignored) {
        $page->set('code', '000000')->call('verify');
        expect($page->errors()->first('code'))->toBe(__('auth.otp_locked', ['seconds' => 600]))
            ->and(app(EmailOtp::class)->outstanding($user))->toBeFalse();
    }
});

it('says nothing of codes to someone whose first step is over', function (): void {
    $user = ccMember();
    ccFill('account', $user);
    ccPassPassword($user);
    $page = Livewire::test(EmailOtpChallenge::class);

    PassedFirstStep::end();
    $page->set('code', '123456')->call('verify')->assertHasNoErrors()->assertRedirect(route('admin.login'));
});
