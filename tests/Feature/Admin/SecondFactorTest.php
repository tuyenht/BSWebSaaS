<?php

use App\Modules\Admin\Livewire\EmailOtpChallenge;
use App\Modules\Admin\Livewire\TwoFactorChallenge;
use App\Modules\Admin\Notifications\EmailOtpNotification;
use App\Modules\Admin\Support\EmailOtp;
use App\Modules\Admin\Support\SecondFactorGuesses;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\TwoFactor\TwoFactorService;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Cache\Events\RetrievingKey;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
 * P0.2 — the mandatory second factor after email+password. A user with TOTP enrolled is
 * sent to the authenticator challenge; everyone else gets an emailed one-time code. The
 * user is authenticated ONLY once the challenge passes; the pending id lives in the session.
 */

beforeEach(function (): void {
    // Keep tenant + platform settings clean between order-independent runs so no leftover SMTP
    // ciphertext (encrypted under another test's key) can trip a later mailer resolve.
    DB::connection('pgsql_admin')->statement('truncate site_settings, platform_settings restart identity cascade');
});

// ── Email OTP challenge ──────────────────────────────────────────────────────────────
it('redirects the OTP challenge to login without a pending 2FA session', function (): void {
    Livewire::test(EmailOtpChallenge::class)->assertRedirect(route('admin.login'));
});

it('rejects a wrong OTP and stays guest', function (): void {
    $user = User::factory()->create();
    session(['2fa.user_id' => $user->getAuthIdentifier()]);

    Livewire::test(EmailOtpChallenge::class)
        ->set('code', '000000')
        ->call('verify')
        ->assertHasErrors('code');

    $this->assertGuest();
});

it('locks the OTP challenge out after too many failed attempts', function (): void {
    $user = User::factory()->create();
    session(['2fa.user_id' => $user->getAuthIdentifier()]);

    // No valid code is outstanding, so every attempt fails; the 6th trips the per-user cap.
    foreach (range(1, 6) as $ignored) {
        Livewire::test(EmailOtpChallenge::class)->set('code', '000000')->call('verify')->assertHasErrors('code');
    }

    $this->assertGuest();
});

it('caps OTP sends per account per hour (anti email-bomb)', function (): void {
    seedTenancy();
    Notification::fake();
    $user = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($user): void {
        $otp = app(EmailOtp::class);
        foreach (range(1, 6) as $ignored) {
            expect($otp->send($user))->toBeTrue();
        }
        expect($otp->send($user))->toBeFalse(); // the 7th within the hour is dropped, not emailed
    });
});

it('does not accept one user email OTP for another user (no cross-user 2FA bypass)', function (): void {
    seedTenancy();
    Notification::fake();
    $userA = User::factory()->create();
    $userB = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($userA, $userB): void {
        $otp = app(EmailOtp::class);
        $otp->send($userA);

        // The plaintext code A was emailed only lives in the notification — pull it out to replay.
        $code = null;
        Notification::assertSentTo($userA, EmailOtpNotification::class, function (EmailOtpNotification $note) use (&$code): bool {
            $code = (new ReflectionProperty($note, 'code'))->getValue($note);

            return true;
        });

        // Regression: every account once shared the cache slot 'email-otp:' (Cast::string dropped the
        // integer id), so ONE user's code logged in ANY account. Each user now has its own slot.
        expect($otp->verify($userB, (string) $code))->toBeFalse(); // A's code must NOT verify B
        expect($otp->verify($userA, (string) $code))->toBeTrue();  // A's own code still works
    });
});

it('gives each user its own OTP send cooldown (fixes only-one-email)', function (): void {
    seedTenancy();
    Notification::fake();
    $userA = User::factory()->create();
    $userB = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($userA, $userB): void {
        $otp = app(EmailOtp::class);
        $otp->send($userA);

        // Before the fix A's send sat in the shared slot, so B's login found the cooldown active and
        // skipped emailing B a code. Independent slots mean B still gets its own.
        expect($otp->canResend($userB))->toBeTrue();
    });
});

// ── TOTP (authenticator app) ───────────────────────────────────────────────────────
it('redirects the TOTP challenge to login without a pending 2FA session', function (): void {
    Livewire::test(TwoFactorChallenge::class)->assertRedirect(route('admin.login'));
});

it('logs the user in after a valid TOTP code', function (): void {
    $service = app(TwoFactorService::class);
    $secret = $service->generateSecret();
    $user = User::factory()->create();
    $service->enable($user, $secret, totpCode($secret, -1));
    session(['2fa.user_id' => $user->getAuthIdentifier()]);

    // a browser without passkeys: no offer to make one, straight on
    Livewire::test(TwoFactorChallenge::class)
        ->set('pkSupported', false)
        ->set('code', (new Google2FA)->getCurrentOtp($secret))
        ->call('verify')
        ->assertHasNoErrors()
        ->assertRedirect(route('admin.dashboard'));

    $this->assertAuthenticatedAs($user);
    expect(session('2fa.user_id'))->toBeNull();
});

it('logs the user in with a single-use recovery code', function (): void {
    $service = app(TwoFactorService::class);
    $secret = $service->generateSecret();
    $user = User::factory()->create();
    $service->enable($user, $secret, totpCode($secret, -1));
    $recovery = $user->refresh()->two_factor_recovery_codes[0];
    session(['2fa.user_id' => $user->getAuthIdentifier()]);

    Livewire::test(TwoFactorChallenge::class)
        ->set('pkSupported', false)
        ->call('useMethod', 'recovery')
        ->set('code', $recovery)
        ->call('verify')
        ->assertHasNoErrors()
        ->assertRedirect(route('admin.dashboard'));

    $this->assertAuthenticatedAs($user);
});

it('logs the user in with a recovery code typed in small letters, as the email change step takes it', function (): void {
    $service = app(TwoFactorService::class);
    $secret = $service->generateSecret();
    $user = User::factory()->create();
    $service->enable($user, $secret, totpCode($secret, -1));
    $recovery = $user->refresh()->two_factor_recovery_codes[0];
    session(['2fa.user_id' => $user->getAuthIdentifier()]);

    Livewire::test(TwoFactorChallenge::class)
        ->set('pkSupported', false)
        ->call('useMethod', 'recovery')
        ->set('code', strtolower($recovery))
        ->call('verify')
        ->assertHasNoErrors()
        ->assertRedirect(route('admin.dashboard'));

    $this->assertAuthenticatedAs($user);
});

it('logs the user in with a recovery code issued earlier as 10 small letters and digits, once', function (): void {
    $service = app(TwoFactorService::class);
    $secret = $service->generateSecret();
    $user = User::factory()->create();
    $service->enable($user, $secret, totpCode($secret, -1));
    $user->forceFill(['two_factor_recovery_codes' => ['abcde-12345', 'fghij-67890']])->save();
    session(['2fa.user_id' => $user->getAuthIdentifier()]);

    Livewire::test(TwoFactorChallenge::class)
        ->set('pkSupported', false)
        ->call('useMethod', 'recovery')
        ->set('code', 'ABCDE 12345')
        ->call('verify')
        ->assertHasNoErrors()
        // signed in with one code left: the step reminds them to make a new set (StepTwoNudgesTest)
        ->assertSet('offerKind', 'rc');

    $this->assertAuthenticatedAs($user);
    expect($user->fresh()->two_factor_recovery_codes)->toBe(['fghij-67890']);
});

it('rejects an invalid TOTP code and stays guest', function (): void {
    $service = app(TwoFactorService::class);
    $secret = $service->generateSecret();
    $user = User::factory()->create();
    $service->enable($user, $secret, totpCode($secret, -1));
    session(['2fa.user_id' => $user->getAuthIdentifier()]);

    Livewire::test(TwoFactorChallenge::class)
        ->set('code', '000000')
        ->call('verify')
        ->assertHasErrors('code')
        ->assertSee(__('auth.step2_err_app'));

    $this->assertGuest();
});

it('words a wrong recovery code without the app hint', function (): void {
    $service = app(TwoFactorService::class);
    $secret = $service->generateSecret();
    $user = User::factory()->create();
    $service->enable($user, $secret, totpCode($secret, -1));
    session(['2fa.user_id' => $user->getAuthIdentifier()]);

    Livewire::test(TwoFactorChallenge::class)
        ->set('pkSupported', false)
        ->call('useMethod', 'recovery')
        ->set('code', 'aaaaa-bbbbb')
        ->call('verify')
        ->assertHasErrors('code')
        ->assertSee(__('auth.two_factor_invalid'))
        ->assertDontSee(__('auth.step2_err_app'));

    $this->assertGuest();
});

// ── The cursor goes where the next keystroke belongs ─────────────────────────────────
it('empties the code, drops its error and puts the cursor back after a new code is sent', function (): void {
    seedTenancy();
    Notification::fake();
    $user = User::factory()->create();
    session(['2fa.user_id' => $user->getAuthIdentifier()]);

    app(Tenancy::class)->enter(1, function (): void {
        Livewire::test(EmailOtpChallenge::class)
            ->set('code', '158668')
            ->call('verify')
            ->assertHasErrors('code')
            ->assertDispatched('auth-focus', field: 'code')
            ->call('resend')
            ->assertSet('code', '')
            ->assertHasNoErrors()
            ->assertSet('resent', 'sent')
            ->assertDispatched('auth-focus', field: 'code')
            ->set('code', '000000')
            ->call('verify')
            ->assertSet('resent', '')
            ->assertHasErrors('code');
    });
});

it('starts an empty code with the cursor in it when switching to or from a recovery code', function (): void {
    $user = User::factory()->create(['two_factor_secret' => 'JBSWY3DPEHPK3PXP', 'two_factor_confirmed_at' => now()]);
    session(['2fa.user_id' => $user->getAuthIdentifier()]);

    Livewire::test(TwoFactorChallenge::class)
        ->set('code', '000000')
        ->call('verify')
        ->assertHasErrors('code')
        ->call('useMethod', 'recovery')
        ->assertSet('method', 'recovery')
        ->assertSet('code', '')
        ->assertHasNoErrors()
        ->assertDispatched('auth-focus', field: 'code')
        ->call('useMethod', 'code')
        ->assertSet('method', 'code');
});

it('sends no new code while the code is locked, and keeps saying how long to wait', function (): void {
    $this->freezeSecond();
    seedTenancy();
    Notification::fake();
    $user = User::factory()->create();
    session(['2fa.user_id' => $user->getAuthIdentifier()]);

    app(Tenancy::class)->enter(1, function () use ($user): void {
        $page = Livewire::test(EmailOtpChallenge::class);
        foreach (range(1, 6) as $ignored) {
            $page->set('code', '000000')->call('verify');
        }
        expect($page->errors()->first('code'))->toBe(__('auth.otp_locked', ['seconds' => RateLimiter::availableIn('email-otp-verify:'.$user->id)]));

        $page->call('resend')
            ->assertHasErrors('code')
            ->assertSet('resent', '')
            ->assertDispatched('auth-focus', field: 'code');
        Notification::assertNothingSentTo($user);
    });
});

it('shows "please wait" for a resend too soon as a refusal, not as good news', function (): void {
    seedTenancy();
    Notification::fake();
    $user = User::factory()->create();
    session(['2fa.user_id' => $user->getAuthIdentifier()]);

    app(Tenancy::class)->enter(1, function (): void {
        Livewire::test(EmailOtpChallenge::class)
            ->call('resend')
            ->assertDispatched('bs-toast')
            ->set('code', '000000')
            ->call('verify')
            ->assertHasErrors('code')
            ->call('resend')
            ->assertSet('resent', 'wait')
            ->assertHasNoErrors()
            ->assertSet('code', '000000')
            ->assertSeeHtml('auth-alert auth-alert--error')
            ->assertDontSeeHtml('auth-alert auth-alert--success');
    });
});

it('keeps the wait on screen when switching code kind while locked', function (): void {
    $user = User::factory()->create(['two_factor_secret' => 'JBSWY3DPEHPK3PXP', 'two_factor_confirmed_at' => now()]);
    session(['2fa.user_id' => $user->getAuthIdentifier()]);

    $page = Livewire::test(TwoFactorChallenge::class);
    foreach (range(1, 6) as $ignored) {
        $page->set('code', '000000')->call('verify');
    }
    // the lock line says the wait once, the recovery field closed under its own hint
    $page->call('useMethod', 'recovery')->assertSet('method', 'recovery')->assertSet('code', '')
        ->assertSet('pkMsg', 'locked')
        ->assertSee(__('auth.step2_pk_locked'))
        ->assertSee(__('auth.step2_hint_recovery'))
        ->assertHasNoErrors('code')
        ->assertDispatched('auth-focus', field: 'step2-msg');
    expect($page->html())->toMatch('/<input id="code"[^>]*\sdisabled/');
});

it('says a resent code in a toast, and words a resend too soon in the language just switched to', function (): void {
    seedTenancy();
    Notification::fake();
    $user = User::factory()->create(['email' => 'hoa@anvinh.vn']);
    session(['2fa.user_id' => $user->getAuthIdentifier()]);

    app(Tenancy::class)->enter(1, function (): void {
        $page = Livewire::test(EmailOtpChallenge::class)->call('resend')
            ->assertDispatched('bs-toast', text: __('auth.step2_resent_toast', ['email' => 'h•••@anvinh.vn']))
            ->call('resend')->assertSet('resent', 'wait')
            ->call('switchLocale', 'en');
        $page->assertSee(trans('auth.otp_resend_wait', [], 'en'), false)->assertSeeHtml('auth-alert auth-alert--error');
    });
});

it('accepts an emailed code pasted or typed with spaces in it', function (): void {
    seedTenancy();
    Notification::fake();
    $user = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($user): void {
        $otp = app(EmailOtp::class);
        $otp->send($user);
        $code = null;
        Notification::assertSentTo($user, EmailOtpNotification::class, function (EmailOtpNotification $note) use (&$code): bool {
            $code = (new ReflectionProperty($note, 'code'))->getValue($note);

            return true;
        });

        expect($otp->verify($user, ' '.substr((string) $code, 0, 3).' '.substr((string) $code, 3)."\t"))->toBeTrue();
    });
});

// ── the authenticator app, once on, is the only second factor ─────────────────────────
// The emailed code is the fallback for people WITHOUT the app. Someone who reached the code step
// for an account that has the app on (from a password or a Google/Facebook sign-in) must not
// trade it for a code mailed to the inbox — that inbox may be exactly what was stolen.

it('sends a person with the authenticator app on from the emailed-code step to the app step', function (): void {
    $user = User::factory()->create(['two_factor_secret' => 'JBSWY3DPEHPK3PXP', 'two_factor_confirmed_at' => now()]);
    session(['2fa.user_id' => $user->getAuthIdentifier()]);

    Livewire::test(EmailOtpChallenge::class)->assertRedirect(route('admin.two-factor.challenge'));

    expect(session('2fa.user_id'))->toBe($user->getAuthIdentifier());
});

it('never signs a person with the authenticator app on in with an emailed code, nor mails one', function (): void {
    seedTenancy();
    Notification::fake();
    $user = User::factory()->create();

    // A valid emailed code is outstanding and the code step is open...
    $code = app(Tenancy::class)->enter(1, function () use ($user): string {
        app(EmailOtp::class)->send($user);
        $code = null;
        Notification::assertSentTo($user, EmailOtpNotification::class, function (EmailOtpNotification $note) use (&$code): bool {
            $code = (new ReflectionProperty($note, 'code'))->getValue($note);

            return true;
        });

        return (string) $code;
    });
    session(['2fa.user_id' => $user->getAuthIdentifier()]);
    $page = Livewire::test(EmailOtpChallenge::class)->assertNoRedirect();

    // ...when the account turns the authenticator app on (in another tab, or a crafted request
    // that never went through the opening redirect). Neither the code nor a new one may count now.
    $user->forceFill(['two_factor_secret' => 'JBSWY3DPEHPK3PXP', 'two_factor_confirmed_at' => now()])->save();
    Notification::fake();

    $page->set('code', $code)->call('verify')->assertRedirect(route('admin.two-factor.challenge'));
    $this->assertGuest();

    // No code outstanding any more (so no resend cooldown): only the authenticator rule can stop a new one.
    app(EmailOtp::class)->invalidate($user);
    app(Tenancy::class)->enter(1, fn () => $page->call('resend')->assertRedirect(route('admin.two-factor.challenge')));

    $this->assertGuest();
    Notification::assertNothingSent();
});

// ── each try is counted before its code is checked ───────────────────────────────────
// A count looked at first and raised only after a wrong code lets tries sent side by side each
// pass the look before any of them is counted, so a stolen password could buy far more than five
// guesses. The probes below read the count at the moment the code itself is looked at.

/** The member's own audit rows of $action (the shared test database keeps older runs' rows). */
function secondFactorAudits(User $user, string $action): int
{
    return DB::connection('pgsql_admin')->table('audit_logs')->where('action', $action)->where('actor_id', $user->id)->count();
}

/**
 * Notes the count of $limiterKey each time the cache key $codeKey (or one starting with it, when
 * $prefix) is read: that read is where the code itself is checked.
 *
 * @param  list<int>  $seen
 */
function countWhenCodeIsRead(string $codeKey, string $limiterKey, array &$seen, bool $prefix = false): void
{
    Event::listen(RetrievingKey::class, function (RetrievingKey $event) use ($codeKey, $limiterKey, &$seen, $prefix): void {
        if ($prefix ? str_starts_with($event->key, $codeKey) : $event->key === $codeKey) {
            $seen[] = (int) RateLimiter::attempts($limiterKey);
        }
    });
}

it('counts each app code at sign-in before checking it, and refuses the sixth unchecked, even a right one', function (): void {
    $this->freezeSecond();
    $service = app(TwoFactorService::class);
    $secret = $service->generateSecret();
    $user = User::factory()->create();
    $service->enable($user, $secret, totpCode($secret, -1));
    session(['2fa.user_id' => $user->getAuthIdentifier()]);
    $seen = [];
    countWhenCodeIsRead('two-factor:last-step:'.$user->id.':', SecondFactorGuesses::key($user), $seen, prefix: true);

    $page = Livewire::test(TwoFactorChallenge::class);
    foreach (range(1, 5) as $try) {
        $page->set('code', '000000')->call('verify')->assertHasErrors('code');
    }
    expect($seen)->toBe([1, 2, 3, 4, 5])->and(secondFactorAudits($user, 'auth.2fa.locked'))->toBe(0);

    $page->set('code', totpCode($secret))->call('verify')->assertHasErrors('code')->assertNoRedirect();

    expect($seen)->toHaveCount(5)
        ->and($page->errors()->first('code'))->toBe(__('auth.too_many_attempts', ['seconds' => 600]))
        ->and(secondFactorAudits($user, 'auth.2fa.locked'))->toBe(1);
    $this->assertGuest();
});

it('counts each recovery code at sign-in before checking it, and clears the count once one is right', function (): void {
    $service = app(TwoFactorService::class);
    $secret = $service->generateSecret();
    $user = User::factory()->create();
    $service->enable($user, $secret, totpCode($secret, -1));
    $recovery = $user->refresh()->two_factor_recovery_codes[0];
    session(['2fa.user_id' => $user->getAuthIdentifier()]);
    $key = SecondFactorGuesses::key($user);
    $seen = [];
    // a recovery code is checked on the member's row, read again under a row lock
    DB::listen(function (QueryExecuted $query) use ($key, &$seen): void {
        if (str_contains($query->sql, '"users"') && str_contains($query->sql, 'for update')) {
            $seen[] = (int) RateLimiter::attempts($key);
        }
    });

    $page = Livewire::test(TwoFactorChallenge::class)->set('pkSupported', false)->call('useMethod', 'recovery');
    $page->set('code', 'ZZZZ-ZZZZ')->call('verify')->assertHasErrors('code');
    $page->set('code', $recovery)->call('verify')->assertHasNoErrors()->assertRedirect(route('admin.dashboard'));

    expect($seen)->toBe([1, 2])->and(RateLimiter::attempts($key))->toBe(0);
    $this->assertAuthenticatedAs($user);
});

it('counts each emailed code before checking it, burns the code on the sixth try, and clears the count once one is right', function (): void {
    seedTenancy();
    Notification::fake();
    $user = User::factory()->create();
    session(['2fa.user_id' => $user->getAuthIdentifier()]);
    $key = 'email-otp-verify:'.$user->id;
    $seen = [];
    countWhenCodeIsRead('email-otp:'.$user->id, $key, $seen);

    app(Tenancy::class)->enter(1, function () use ($user, $key, &$seen): void {
        $code = function () use ($user): string {
            Notification::fake(); // only this code's mail is read below
            app(EmailOtp::class)->send($user);
            $sent = null;
            Notification::assertSentTo($user, EmailOtpNotification::class, function (EmailOtpNotification $note) use (&$sent): bool {
                $sent = (new ReflectionProperty($note, 'code'))->getValue($note);

                return true;
            });

            return (string) $sent;
        };

        // one wrong code, then the right one: both looked at only after being counted
        $right = $code();
        $seen = [];
        // a browser without passkeys: no offer to make one; signed in by the emailed code, the step
        // reminds them of the authenticator app (StepTwoNudgesTest)
        $page = Livewire::test(EmailOtpChallenge::class)->set('pkSupported', false);
        $page->set('code', '000000')->call('verify')->assertHasErrors('code');
        $page->set('code', $right)->call('verify')->assertHasNoErrors()->assertSet('phase', 'offer')->assertSet('offerKind', 'app');
        expect($seen)->toBe([1, 2])->and(RateLimiter::attempts($key))->toBe(0);

        // five wrong codes, then the sixth try is refused before the code is looked at, even a
        // right one, and the code is burned
        auth()->logout();
        session(['2fa.user_id' => $user->getAuthIdentifier()]);
        app(EmailOtp::class)->invalidate($user);
        $right = $code();
        $seen = [];
        $page = Livewire::test(EmailOtpChallenge::class);
        foreach (range(1, 5) as $try) {
            $page->set('code', '000000')->call('verify')->assertHasErrors('code');
        }
        expect($seen)->toBe([1, 2, 3, 4, 5]);

        $page->set('code', $right)->call('verify')->assertHasErrors('code')->assertNoRedirect();
        expect($seen)->toHaveCount(5)->and(app(EmailOtp::class)->verify($user, $right))->toBeFalse();
    });
    // read once the website's transaction has ended
    expect(secondFactorAudits($user, 'auth.otp.locked'))->toBe(1);
    $this->assertGuest();
});
