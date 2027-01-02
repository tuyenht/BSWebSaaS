<?php

use App\Modules\Admin\Livewire\EmailOtpChallenge;
use App\Modules\Admin\Livewire\Login;
use App\Modules\Admin\Livewire\TwoFactorChallenge;
use App\Modules\Admin\Notifications\EmailOtpNotification;
use App\Modules\Admin\Support\AccountPasskeys;
use App\Modules\Admin\Support\EmailChange;
use App\Modules\Admin\Support\EmailOtp;
use App\Modules\Admin\Support\SecondFactorGuesses;
use App\Modules\Identity\Models\Passkey;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Passkeys\PasskeyService;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Identity\TwoFactor\TwoFactorService;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\Fixtures\SoftPasskey;

/*
 * The two second-step screens as the owner's board «Bước 2 khi đăng nhập» draws them: the passkey
 * button (only with a passkey for this host and a browser that can use it), what each answer from
 * the browser leads to, the emailed code a passkey holder asks for, and the offer to make a passkey
 * after a code passed. The browser's side is admin-passkey.js; here the screen gets its answers
 * from a software authenticator (Tests\Fixtures\SoftPasskey) signing with a real key.
 */

beforeEach(function (): void {
    seedTenancy();
    DB::connection('pgsql_admin')->table('user_passkeys')->delete();
    s2OnHost('site-a.test');
});

function s2OnHost(string $host): void
{
    app()->instance('request', Request::create('https://'.$host.'/admin/two-factor-challenge'));
}

/** A member waiting at step two: with the authenticator app ($app) or the emailed code. @return array{User, ?string} */
function s2Member(bool $app): array
{
    $user = User::factory()->create(['email' => 'hoa'.Str::lower(Str::random(6)).'@anvinh.vn']);
    $secret = null;
    if ($app) {
        $service = app(TwoFactorService::class);
        $secret = $service->generateSecret();
        $service->enable($user, $secret, totpCode($secret, -1));
    }

    return [$user->fresh(), $secret];
}

/** A passkey for $user on the current host, added through the account side. */
function s2Key(User $user): SoftPasskey
{
    $key = new SoftPasskey(request()->getHost());
    $options = app(AccountPasskeys::class)->options($user, 'password');
    expect(app(AccountPasskeys::class)->add($user, $key->create((string) $options), 'Điện thoại'))->not->toBeNull();

    return $key;
}

function s2Stage(User $user): void
{
    Auth::logout();
    session()->forget(['passkey.assert', 'passkey.register', AccountPasskeys::FRESH_GRANT]);
    stageSecondStep($user);
}

/** The screen for $user's way through the step. */
function s2Screen(bool $app): string
{
    return $app ? TwoFactorChallenge::class : EmailOtpChallenge::class;
}

/** The last code mailed to $user. */
function s2MailedCode(User $user): string
{
    $note = Notification::sent($user, EmailOtpNotification::class)->last();
    expect($note)->not->toBeNull();

    return (string) (new ReflectionProperty($note, 'code'))->getValue($note);
}

/** Fills the shared second-step budget, as five wrong codes would. */
function s2SpendBudget(User $user): void
{
    foreach (range(1, SecondFactorGuesses::ATTEMPTS) as $ignored) {
        RateLimiter::hit(SecondFactorGuesses::key($user), SecondFactorGuesses::DECAY);
    }
}

/** Runs $test inside website 1 (site-a.test), where the emailed code is sent from. */
function s2InSite(Closure $test): mixed
{
    return app(Tenancy::class)->enter(1, $test);
}

// ── the passkey button ────────────────────────────────────────────────────────────────

it('shows the passkey button only to a member with a passkey for this host, in a browser that can use it', function (bool $app): void {
    Notification::fake();
    [$holder] = s2Member($app);
    s2Key($holder);
    [$plain] = s2Member($app);

    s2InSite(function () use ($app, $holder, $plain): void {
        s2Stage($holder);
        Livewire::test(s2Screen($app))
            ->assertSee(__('auth.step2_title'))
            ->assertSee(__('auth.step2_pk_use'))
            ->assertSee(__('auth.step2_pk_hint'))
            ->assertSee(__('auth.step2_sub_pk'))
            // one way at a time: the code waits in «Dùng cách khác»
            ->assertDontSee(__('auth.step2_pk_retry'))
            ->assertDontSeeHtml('id="code"')
            ->assertSee(__('auth.step2_other'))
            ->assertDontSee(__('auth.step2_pk_unsupported'))
            // the browser said it has no passkeys: the button goes, and the screen says why
            ->set('pkSupported', false)
            ->assertDontSee(__('auth.step2_pk_use'))
            ->assertSee(__('auth.step2_pk_unsupported'))
            ->assertSeeHtml('id="code"');

        s2Stage($plain);
        Livewire::test(s2Screen($app))
            ->assertSet('pkOptions', '')
            ->assertDontSee(__('auth.step2_pk_use'))
            ->assertDontSee(__('auth.step2_pk_unsupported'))
            ->assertSee($app ? __('auth.step2_sub_app') : __('auth.step2_sub_email', ['email' => s2Masked($plain)]))
            ->assertSeeHtml('id="code"');
    });
})->with(['app code' => [true], 'emailed code' => [false]]);

it('never opens the passkey prompt by itself, and takes no answer it did not ask for', function (bool $app): void {
    [$user] = s2Member($app);
    $key = s2Key($user);
    s2Stage($user);

    s2InSite(function () use ($app, $user, $key): void {
        $page = Livewire::test(s2Screen($app))
            ->assertNotDispatched('step2-passkey-get')
            ->assertSet('pkState', '');
        $page->call('passkeyAnswer', $key->get($page->get('pkOptions')))
            ->assertNoRedirect()
            ->assertSet('phase', 'code');
        expect(RateLimiter::attempts(SecondFactorGuesses::key($user)))->toBe(0);
        $this->assertGuest();

        expect(fn () => $page->set('pkState', 'wait'))->toThrow(CannotUpdateLockedPropertyException::class)
            ->and(fn () => $page->set('phase', 'offer'))->toThrow(CannotUpdateLockedPropertyException::class);
    });
})->with(['app code' => [true], 'emailed code' => [false]]);

it('signs the member in with their passkey and goes on to the admin', function (bool $app): void {
    [$user] = s2Member($app);
    $key = s2Key($user);
    s2Stage($user);

    s2InSite(function () use ($app, $user, $key): void {
        $page = Livewire::test(s2Screen($app))->call('passkeyBegin')
            ->assertSet('pkState', 'wait')
            ->assertSee(__('auth.step2_waiting'))
            ->assertSee(__('auth.step2_pk_hint_wait'))
            ->assertSee(__('auth.step2_pk_cancel'));
        $page->call('passkeyAnswer', $key->get($page->get('pkOptions')))
            ->assertRedirect(route('admin.dashboard'));

        $this->assertAuthenticatedAs($user);
        // a passkey sign-in is offered no passkey
        expect(session()->has(AccountPasskeys::FRESH_GRANT))->toBeFalse();
    });
})->with(['app code' => [true], 'emailed code' => [false]]);

it('fetches fresh options when the button is pressed after the old ones ran out', function (): void {
    [$user] = s2Member(true);
    $key = s2Key($user);
    s2Stage($user);

    $page = Livewire::test(TwoFactorChallenge::class);
    $first = $page->get('pkOptions');
    $page->call('passkeyStart')->assertSet('pkState', 'wait');
    $fresh = $page->get('pkOptions');
    expect($fresh)->not->toBe($first);
    $page->assertDispatched('step2-passkey-get', options: $fresh)
        ->call('passkeyAnswer', $key->get($fresh))
        ->assertRedirect(route('admin.dashboard'));
    $this->assertAuthenticatedAs($user);
});

it('says a passkey that is not this member’s cannot be used here, and keeps the code way open', function (bool $app): void {
    [$user] = s2Member($app);
    s2Key($user);
    [$other] = s2Member($app);
    $otherKey = s2Key($other);
    s2Stage($user);

    s2InSite(function () use ($app, $otherKey, $user): void {
        $page = Livewire::test(s2Screen($app))->call('passkeyBegin');
        $before = $page->get('pkOptions');
        $page->call('passkeyAnswer', $otherKey->get($before))
            ->assertNoRedirect()
            ->assertSet('pkMsg', 'refused')
            ->assertSet('pkState', '')
            ->assertSee(__('auth.step2_pk_refused', ['host' => 'site-a.test']))
            ->assertNotDispatched('step2-passkey-unknown')
            ->assertSee(__('auth.step2_pk_retry'))
            // the next way opens right under the line
            ->assertSet('pkFallback', true)
            ->assertSeeHtml('class="auth-step-or"');
        if ($app) {
            $page->assertSeeHtml('id="code"');
        } else {
            $page->assertSee(__('auth.step2_send', ['email' => s2Masked($user)]));
        }
        // the challenge was used: the next click has new options
        expect($page->get('pkOptions'))->not->toBe($before)->not->toBe('');
    });
    $this->assertGuest();
})->with(['app code' => [true], 'emailed code' => [false]]);

it('tells the browser which passkey this host no longer knows, so it can forget it', function (bool $app): void {
    [$user] = s2Member($app);
    s2Key($user);
    $stranger = new SoftPasskey('site-a.test');
    $stranger->create((string) app(PasskeyService::class)->registrationOptions($user, 'site-a.test'));
    s2Stage($user);

    s2InSite(function () use ($app, $stranger): void {
        $page = Livewire::test(s2Screen($app))->call('passkeyBegin');
        $page->call('passkeyAnswer', $stranger->get($page->get('pkOptions')))
            ->assertSet('pkMsg', 'refused')
            ->assertSee(__('auth.step2_pk_refused', ['host' => 'site-a.test']))
            ->assertDispatched('step2-passkey-unknown', rpId: 'site-a.test', credentialId: $stranger->id());
    });
    $this->assertGuest();
})->with(['app code' => [true], 'emailed code' => [false]]);

it('sends the emailed code and puts the cursor in its field when the refused key was the last one', function (): void {
    Notification::fake();
    [$user] = s2Member(false);
    $key = s2Key($user);
    s2Stage($user);

    s2InSite(function () use ($user, $key): void {
        $page = Livewire::test(s2Screen(false))->call('passkeyBegin');
        $answer = $key->get($page->get('pkOptions'));
        DB::connection('pgsql_admin')->table('user_passkeys')->where('user_id', $user->id)->delete();
        $page->call('passkeyAnswer', $answer)
            ->assertDispatched('auth-focus', field: 'code')
            ->assertNotDispatched('auth-focus', field: 'step2-send');
    });
    Notification::assertSentTo($user, EmailOtpNotification::class);
    $this->assertGuest();
});

it('pauses step two once the shared budget is spent, closing the code field too', function (bool $app): void {
    Notification::fake();
    [$user] = s2Member($app);
    $key = s2Key($user);
    s2Stage($user);

    s2InSite(function () use ($app, $user, $key): void {
        $page = Livewire::test(s2Screen($app));
        if (! $app) {
            $page->call('sendCode');
        }
        $page->call('passkeyBegin');
        $options = $page->get('pkOptions');
        s2SpendBudget($user);

        $page->call('passkeyAnswer', $key->get($options))
            ->assertNoRedirect()
            ->assertSet('pkMsg', 'locked')
            ->assertSee(__('auth.step2_pk_locked'))
            ->assertSeeHtml('aria-disabled="true"')
            ->assertDispatched('step2-passkey-locked')
            ->assertDontSeeHtml('id="code"')
            ->assertDontSee(__('auth.step2_pk_retry'));
        // another way keeps the line once, with its field closed under its own hint, the cursor on the line
        $page->call('useMethod', 'code')->assertSet('pkMsg', 'locked')->assertSee(__('auth.step2_pk_locked'))
            ->assertHasNoErrors('code')
            ->assertSee($app ? __('auth.step2_hint_app') : __('auth.step2_hint_email'))
            ->assertDontSee(__('auth.too_many_attempts', ['seconds' => SecondFactorGuesses::retryIn($user)]))
            ->assertDispatched('auth-focus', field: 'step2-msg')
            ->assertSeeHtml('id="step2-msg" tabindex="-1"');
        expect($page->html())->toMatch('/<input id="code"[^>]*\sdisabled/')
            ->and(substr_count($page->html(), e(__('auth.step2_pk_locked'))))->toBe(1);
        $page->call('useMethod', 'pk');

        // a new click while locked opens no prompt
        $page->call('passkeyBegin')->assertSet('pkState', '')->assertDispatched('step2-passkey-abort');
        $page->call('passkeyStart')->assertSet('pkState', '')->assertNotDispatched('step2-passkey-get');
    });
    $this->assertGuest();
})->with(['app code' => [true], 'emailed code' => [false]]);

it('sends the cursor to the lock line when the emailed code is picked before any code went out', function (): void {
    Notification::fake();
    [$user] = s2Member(false);
    $key = s2Key($user);
    s2Stage($user);

    s2InSite(function () use ($user, $key): void {
        $page = Livewire::test(EmailOtpChallenge::class)->call('passkeyBegin');
        $options = $page->get('pkOptions');
        s2SpendBudget($user);
        $page->call('passkeyAnswer', $key->get($options))->assertSet('pkMsg', 'locked');

        // «Gửi mã 6 số tới …» is not drawn while locked: the cursor goes to the line that is
        $page->call('useMethod', 'code')
            ->assertSet('codeSent', false)
            ->assertDontSeeHtml('id="step2-send"')
            ->assertSeeHtml('id="step2-msg"')
            ->assertDispatched('auth-focus', field: 'step2-msg')
            ->assertNotDispatched('auth-focus', field: 'step2-send');
    });
    Notification::assertNotSentTo($user, EmailOtpNotification::class);
});

it('closes a list opened while the prompt was open when the key is refused, so the line and the code show', function (bool $app): void {
    [$user] = s2Member($app);
    s2Key($user);
    [$other] = s2Member($app);
    $otherKey = s2Key($other);
    s2Stage($user);

    s2InSite(function () use ($app, $otherKey): void {
        $page = Livewire::test(s2Screen($app))->call('passkeyBegin')->call('openMethods')->assertSet('methodsOpen', true);
        $page->call('passkeyAnswer', $otherKey->get($page->get('pkOptions')))
            ->assertSet('methodsOpen', false)
            ->assertSet('pkMsg', 'refused')
            ->assertSee(__('auth.step2_pk_refused', ['host' => 'site-a.test']))
            ->assertSee(__('auth.step2_pk_retry'))
            ->assertDontSeeHtml('class="auth-step-list"');
    });
    $this->assertGuest();
})->with(['app code' => [true], 'emailed code' => [false]]);

it('closes a list opened while the prompt was open when the prompt is cancelled, so the line and the code show', function (bool $app): void {
    [$user] = s2Member($app);
    s2Key($user);
    s2Stage($user);

    s2InSite(function () use ($app): void {
        Livewire::test(s2Screen($app))->call('passkeyBegin')->call('openMethods')->assertSet('methodsOpen', true)
            ->call('passkeyFailed', 'cancel')
            ->assertSet('methodsOpen', false)
            ->assertSet('pkMsg', 'cancel')
            ->assertSee(__('auth.step2_pk_retry'))
            ->assertDontSeeHtml('class="auth-step-list"')
            ->assertDispatched('auth-focus', field: $app ? 'code' : 'step2-send');
    });
    $this->assertGuest();
})->with(['app code' => [true], 'emailed code' => [false]]);

it('closes a list opened while the prompt was open when the answer comes back locked, so the lock line shows', function (bool $app): void {
    [$user] = s2Member($app);
    $key = s2Key($user);
    s2Stage($user);

    s2InSite(function () use ($app, $user, $key): void {
        $page = Livewire::test(s2Screen($app))->call('passkeyBegin')->call('openMethods')->assertSet('methodsOpen', true);
        $options = $page->get('pkOptions');
        s2SpendBudget($user);
        $page->call('passkeyAnswer', $key->get($options))
            ->assertNoRedirect()
            ->assertSet('methodsOpen', false)
            ->assertSet('pkMsg', 'locked')
            ->assertSee(__('auth.step2_pk_locked'))
            ->assertDontSeeHtml('class="auth-step-list"');
    });
    $this->assertGuest();
})->with(['app code' => [true], 'emailed code' => [false]]);

it('sends back to sign-in when nobody waits at step two any more', function (bool $app): void {
    [$user] = s2Member($app);
    $key = s2Key($user);
    s2Stage($user);

    s2InSite(function () use ($app, $key): void {
        $page = Livewire::test(s2Screen($app))->call('passkeyBegin');
        $options = $page->get('pkOptions');
        session()->forget('2fa.user_id');
        $page->call('passkeyAnswer', $key->get($options))->assertRedirect(route('admin.login'));
    });
    $this->assertGuest();
})->with(['app code' => [true], 'emailed code' => [false]]);

it('says a closed or timed-out prompt plainly with the code right under it, and «Hủy, dùng mã thay thế» opens the code', function (bool $app): void {
    Notification::fake();
    [$user] = s2Member($app);
    s2Key($user);
    s2Stage($user);

    s2InSite(function () use ($app, $user): void {
        $codeWay = $app ? 'id="code"' : 'id="step2-send"';
        Livewire::test(s2Screen($app))->call('passkeyBegin')
            ->assertSet('pkFallback', false)
            ->assertDontSeeHtml($codeWay)
            ->call('passkeyFailed', 'cancel')
            ->assertSet('pkMsg', 'cancel')
            ->assertSet('pkState', '')
            ->assertSet('pkFallback', true)
            ->assertSee(__('auth.step2_pk_cancelled'))
            ->assertSee(__('auth.step2_pk_retry'))
            ->assertSeeHtml($codeWay)
            ->call('passkeyBegin')
            ->assertSet('pkMsg', '')
            ->assertSet('pkFallback', false)
            ->assertDontSeeHtml($codeWay)
            ->call('passkeyCancel')
            ->assertSet('pkState', '')
            ->assertSet('pkFallback', true)
            ->assertSeeHtml($codeWay)
            ->assertDispatched('step2-passkey-abort')
            ->assertDispatched('auth-focus', field: $app ? 'code' : 'step2-send');
        Notification::assertNotSentTo($user, EmailOtpNotification::class);
    });
    $this->assertGuest();
})->with(['app code' => [true], 'emailed code' => [false]]);

it('puts the code first once the passkey did not work, with the passkey waiting at the bottom as a retry', function (bool $app, bool $refused): void {
    Notification::fake();
    [$user] = s2Member($app);
    s2Key($user);
    [$other] = s2Member($app);
    $otherKey = s2Key($other);
    s2Stage($user);

    s2InSite(function () use ($app, $refused, $otherKey): void {
        $page = Livewire::test(s2Screen($app))->call('passkeyBegin');
        if ($refused) {
            $page->call('passkeyAnswer', $otherKey->get($page->get('pkOptions')))->assertSet('pkMsg', 'refused');
        } else {
            $page->call('passkeyFailed', 'cancel')->assertSet('pkMsg', 'cancel');
        }
        $codeWay = $app ? 'id="code"' : 'id="step2-send"';
        $page->assertSet('pkFallback', true)
            // the line under the title now says how to get in
            ->assertSee($app ? __('auth.step2_sub_pk_fallback_app') : __('auth.step2_sub_pk_fallback_email'))
            ->assertSee($app ? 'Enter the 6-digit code from your authenticator app to sign in.' : 'Get a 6-digit code by email to sign in.')
            ->assertDontSee(__('auth.step2_sub_pk'))
            ->assertSee($refused
                ? __('auth.step2_pk_refused', ['host' => 'site-a.test'])
                : 'Could not confirm with a passkey. This device may not have a passkey for this account yet, or you cancelled.')
            // the big passkey button and «Cách nhanh và an toàn nhất» are gone; the retry waits below
            ->assertDontSee(__('auth.step2_pk_use'))
            ->assertDontSee(__('auth.step2_pk_hint'))
            ->assertDontSeeHtml('auth-submit--big')
            ->assertSee('Try the passkey again')
            ->assertSee('A passkey works only on the device that made it, or on a device signed in to the same Google or Apple account that syncs passkeys.')
            // the cursor goes to the code field (or the send button) the way it does after «Hủy, dùng mã thay thế»
            ->assertDispatched('auth-focus', field: $app ? 'code' : 'step2-send');

        $html = $page->html();
        // order as drawn: the line, the code way, «hoặc», the retry with its hint, the other links
        $at = fn (string $needle): int|false => strpos($html, $needle);
        expect($at('id="step2-msg"'))->toBeInt()
            ->and($at($codeWay))->toBeGreaterThan($at('id="step2-msg"'))
            ->and($at('class="auth-step-or">'.e(__('auth.step2_or')).'</div>'))->toBeGreaterThan($at($codeWay))
            ->and($at('id="step2-pk"'))->toBeGreaterThan($at('class="auth-step-or"'))
            ->and($at('id="step2-pk-hint"'))->toBeGreaterThan($at('id="step2-pk"'))
            ->and($at('id="step2-other"'))->toBeGreaterThan($at('id="step2-pk-hint"'))
            // the line is said once (role="alert"); no second live region repeats it
            ->and(substr_count($html, 'role="alert"'))->toBe(1);
        // the code's button is the main one now; the passkey is the secondary one
        expect($html)->toMatch('/<button type="button" id="step2-pk" class="auth-submit auth-submit--secondary"/')
            ->and($html)->toContain('aria-describedby="step2-pk-hint"');
        if ($app) {
            expect($html)->toMatch('/<button type="submit" class="auth-submit"\s/');
        } else {
            expect($html)->toMatch('/<button type="button" id="step2-send" class="auth-submit auth-step-send"\s/');
        }

        // «Thử lại khóa truy cập» brings the first look back: the big button, its hint, no code
        $page->call('passkeyBegin')
            ->assertSet('pkFallback', false)
            ->assertSee(__('auth.step2_sub_pk'))
            ->assertDontSee('Try the passkey again')
            ->assertDontSeeHtml($codeWay);
    });
    $this->assertGuest();
})->with(['app code' => [true], 'emailed code' => [false]])->with(['cancelled' => [false], 'key not on this account' => [true]]);

it('keeps the first look before any passkey try: the big button and its hint, no code, no retry', function (bool $app): void {
    Notification::fake();
    [$user] = s2Member($app);
    s2Key($user);
    s2Stage($user);

    s2InSite(function () use ($app): void {
        $page = Livewire::test(s2Screen($app))
            ->assertSee(__('auth.step2_sub_pk'))
            ->assertSee(__('auth.step2_pk_use'))
            ->assertSee(__('auth.step2_pk_hint'))
            ->assertDontSee('Try the passkey again')
            ->assertDontSeeHtml('class="auth-step-or"')
            ->assertDontSeeHtml('role="alert"')
            ->assertDontSeeHtml($app ? 'id="code"' : 'id="step2-send"')
            ->assertNotDispatched('auth-focus');
        expect($page->html())->toMatch('/<button type="button" id="step2-pk" class="auth-submit auth-submit--big"/');
    });
})->with(['app code' => [true], 'emailed code' => [false]]);

it('falls back to the code when the browser turns out to have no passkeys', function (bool $app): void {
    Notification::fake();
    [$user] = s2Member($app);
    s2Key($user);
    s2Stage($user);

    s2InSite(function () use ($app, $user): void {
        $page = Livewire::test(s2Screen($app))->call('passkeyBegin')
            ->call('passkeyFailed', 'unsupported')
            ->assertSet('pkSupported', false)
            ->assertSee(__('auth.step2_pk_unsupported'))
            ->assertDontSee(__('auth.step2_pk_use'))
            ->assertSeeHtml('id="code"');
        if (! $app) {
            // never a dead end: the code goes out at once, without a toast (the line says it)
            Notification::assertSentToTimes($user, EmailOtpNotification::class, 1);
            $page->assertSet('codeSent', true)->assertNotDispatched('bs-toast')
                ->assertSee(__('auth.step2_sub_email', ['email' => s2Masked($user)]));
        }
    });
})->with(['app code' => [true], 'emailed code' => [false]]);

it('hands out no passkey on the console to someone who is not platform staff', function (): void {
    $console = (string) config('tenancy.platform_host');
    s2OnHost($console);
    [$user] = s2Member(true);
    $key = s2Key($user);
    s2Stage($user);
    $options = (string) app(PasskeyService::class)->assertionOptions($user, $console);

    Livewire::test(TwoFactorChallenge::class)
        ->assertSet('pkOptions', '')
        ->assertDontSee(__('auth.step2_pk_use'))
        ->call('passkeyBegin')->assertSet('pkState', '')
        ->call('passkeyStart')->assertNotDispatched('step2-passkey-get')
        ->call('passkeyAnswer', $key->get($options))
        ->assertNoRedirect();
    $this->assertGuest();
});

// ── the emailed code for a member with a passkey ──────────────────────────────────────

it('mails a passkey holder no code at sign-in, while a member without one gets it at once', function (): void {
    Notification::fake();
    [$holder] = s2Member(false);
    s2Key($holder);
    [$plain] = s2Member(false);

    s2InSite(function () use ($holder, $plain): void {
        foreach ([$holder, $plain] as $user) {
            Auth::logout();
            Livewire::test(Login::class)->set('email', $user->email)->set('password', 'password')
                ->call('login')->assertHasNoErrors()->assertRedirect(route('admin.otp.challenge'));
        }
    });

    Notification::assertNotSentTo($holder, EmailOtpNotification::class);
    Notification::assertSentToTimes($plain, EmailOtpNotification::class, 1);
});

it('sends a passkey holder the code when they ask, said in a toast, once within the wait', function (): void {
    Notification::fake();
    [$user] = s2Member(false);
    s2Key($user);
    s2Stage($user);
    $masked = s2Masked($user);

    s2InSite(function () use ($user, $masked): void {
        $page = Livewire::test(EmailOtpChallenge::class)
            ->assertSet('codeSent', false)
            ->assertDontSee(__('auth.step2_send', ['email' => $masked]))
            ->call('useMethod', 'code')
            ->assertDispatched('auth-focus', field: 'step2-send')
            ->assertSee(__('auth.step2_sub_email_ask', ['email' => $masked]))
            ->assertSee(__('auth.step2_send', ['email' => $masked]))
            ->assertSee(__('auth.step2_send_hint'))
            ->assertDontSeeHtml('id="code"');
        Notification::assertNotSentTo($user, EmailOtpNotification::class);

        $page->call('sendCode')
            ->assertSet('codeSent', true)
            ->assertDispatched('bs-toast', text: __('auth.step2_sent_toast', ['email' => $masked]))
            ->assertDispatched('auth-focus', field: 'code')
            ->assertSeeHtml('id="code"')
            ->assertSee(__('auth.step2_hint_email'))
            ->assertSee(__('auth.otp_resend'))
            ->assertDontSee(__('auth.step2_pk_use'));
        $page->call('sendCode');
        Notification::assertSentToTimes($user, EmailOtpNotification::class, 1);

        // signed in by the emailed code, holding no role on this website: no reminder (StepTwoNudgesTest), straight on
        $page->set('pkSupported', false)->set('code', s2MailedCode($user))->call('verify')->assertHasNoErrors()
            ->assertRedirect(route('admin.dashboard'));
    });
    $this->assertAuthenticatedAs($user);
});

it('draws only the way back while the emailed step leaves for the sign-in page, for a member with a passkey too', function (bool $list): void {
    [$user] = s2Member(false);
    s2Key($user);
    s2Stage($user);

    s2InSite(function () use ($list): void {
        $page = Livewire::test(EmailOtpChallenge::class)->assertSet('phase', 'code')->assertSeeHtml('id="step2-pk"');
        $list
            ? $page->call('openMethods')->assertSeeHtml('class="auth-step-list"')
            : $page->call('useMethod', 'code')->assertSeeHtml('id="step2-send"');

        $this->travel(16)->minutes();

        // no address is left: nothing offers to send a code to one, or lists the ways of the step
        $page->dispatch('auth-locale', code: 'vi')->assertRedirect(route('admin.login'))
            ->assertDontSeeHtml('id="step2-send"')
            ->assertDontSeeHtml('class="auth-step-list"')
            ->assertDontSeeHtml('id="step2-pk"')
            ->assertDontSeeHtml('id="code"')
            ->assertSeeHtml('href="'.route('admin.login').'"');
    });
})->with(['the code\'s button' => false, 'the list of ways' => true]);

it('does not mail a second code while the last one is still within its wait', function (): void {
    Notification::fake();
    [$user] = s2Member(false);
    s2Key($user);
    s2Stage($user);

    s2InSite(function () use ($user): void {
        expect(app(EmailOtp::class)->send($user))->toBeTrue();
        Livewire::test(EmailOtpChallenge::class)->call('useMethod', 'code')->call('sendCode')
            ->assertSet('codeSent', true)
            ->assertNotDispatched('bs-toast')
            ->assertSeeHtml('id="code"');
    });
    Notification::assertSentToTimes($user, EmailOtpNotification::class, 1);
});

it('says a code that cannot be one, without spending a try', function (bool $app, bool $recovery, string $typed, string $key): void {
    [$user] = s2Member($app);
    s2Stage($user);

    s2InSite(function () use ($app, $recovery, $typed, $key, $user): void {
        $page = Livewire::test(s2Screen($app));
        if ($recovery) {
            $page->call('useMethod', 'recovery');
        }
        $page->set('code', $typed)->call('verify')->assertHasErrors('code')->assertSee(__($key));
        expect(RateLimiter::attempts(SecondFactorGuesses::key($user)))->toBe(0)
            ->and(RateLimiter::attempts('email-otp-verify:'.$user->id))->toBe(0);
    });
})->with([
    'app code' => [true, false, '12345', 'auth.step2_err_format'],
    'recovery code' => [true, true, 'ABC-12', 'auth.step2_err_recovery_format'],
    'emailed code' => [false, false, '12a456', 'auth.step2_err_format'],
]);

// ── the offer after a code ────────────────────────────────────────────────────────────

it('offers a passkey for this host after a right code, signed in already', function (bool $app): void {
    Notification::fake();
    [$user, $secret] = s2Member($app);
    s2Stage($user);

    s2InSite(function () use ($app, $user, $secret): void {
        if (! $app) {
            app(EmailOtp::class)->send($user);
        }
        $page = Livewire::test(s2Screen($app))
            ->set('code', $app ? totpCode((string) $secret) : s2MailedCode($user))
            ->call('verify')
            ->assertHasNoErrors()
            ->assertNoRedirect()
            ->assertSet('phase', 'offer')
            ->assertSee(__('auth.step2_done'))
            ->assertSee(__('auth.step2_offer_line', ['host' => 'site-a.test']))
            ->assertSee(__('auth.step2_offer_create'))
            ->assertSee(__('auth.step2_offer_later'))
            ->assertSee(__('auth.step2_offer_no_ask'))
            ->assertDontSeeHtml('id="code"');
        expect($page->get('offerOptions'))->not->toBe('');
    });
    $this->assertAuthenticatedAs($user);
})->with(['app code' => [true], 'emailed code' => [false]]);

it('goes straight on after a code when the offer does not fit', function (string $why): void {
    [$user, $secret] = s2Member(true);
    if ($why === 'a passkey here') {
        s2Key($user);
    }
    if ($why === 'ten passkeys here') {
        foreach (range(1, PasskeyService::MAX_PER_HOST) as $n) {
            Passkey::query()->create(['user_id' => $user->id, 'rp_id' => 'site-a.test', 'credential_id' => Str::random(22), 'credential' => [], 'name' => 'Khóa '.$n]);
        }
    }
    s2Stage($user);
    if ($why === 'a support session') {
        // staff signed in as the member («đăng nhập thay»): what StartSession gives each request
        $session = app('session')->driver();
        request()->setLaravelSession($session);
        app(SupportSession::class)->start(User::factory()->create(), $user, 1, 'Kiểm tra', now()->addMinutes(30));
        app()->rebinding('request', function ($app, Request $request) use ($session): void {
            if (! $request->hasSession()) {
                $request->setLaravelSession($session);
            }
        });
    }

    $page = $why === 'this device said no'
        ? Livewire::withCookie(TwoFactorChallenge::NO_OFFER_COOKIE, '1')->test(TwoFactorChallenge::class)
        : Livewire::test(TwoFactorChallenge::class);
    if ($why === 'a browser without passkeys') {
        $page->set('pkSupported', false);
    }
    $page->set('code', totpCode((string) $secret))->call('verify')
        ->assertHasNoErrors()
        ->assertSet('phase', 'done')
        ->assertRedirect(route('admin.dashboard'));
    $this->assertAuthenticatedAs($user);
    expect(session()->has(AccountPasskeys::FRESH_GRANT))->toBeFalse()
        ->and(session()->has(PasskeyService::REGISTER))->toBeFalse();
})->with(['a passkey here', 'ten passkeys here', 'a browser without passkeys', 'a support session', 'this device said no']);

it('makes the offered passkey without the password, says so, and goes on', function (): void {
    [$user, $secret] = s2Member(true);
    s2Stage($user);

    $page = Livewire::test(TwoFactorChallenge::class)->set('code', totpCode((string) $secret))->call('verify')->assertSet('phase', 'offer');
    $response = (new SoftPasskey('site-a.test'))->create($page->get('offerOptions'));

    // an answer the screen did not wait for is not taken
    $page->call('offerCreated', $response)->assertSet('phase', 'offer')->assertNoRedirect();
    expect(Passkey::query()->where('user_id', $user->id)->count())->toBe(0);

    $page->call('offerBegin')->assertSet('offerBusy', true)->assertSee(__('auth.step2_waiting'))
        ->call('offerCreated', $response)
        ->assertRedirect(route('admin.dashboard'));

    $passkey = Passkey::query()->where('user_id', $user->id)->sole();
    expect($passkey->rp_id)->toBe('site-a.test')
        ->and(pkStepAudit('auth.passkey.added', $user, 'context', 'after_sign_in'))->toBe(1)
        ->and(session('admin.notice'))->toBe(__('auth.step2_offer_created', ['name' => $passkey->name]))
        ->and(session()->has(AccountPasskeys::FRESH_GRANT))->toBeFalse()
        ->and(session()->has(PasskeyService::REGISTER))->toBeFalse();
});

it('says the offer’s prompt ended without a passkey, and lets the member try again', function (): void {
    [$user, $secret] = s2Member(true);
    s2Stage($user);

    $page = Livewire::test(TwoFactorChallenge::class)->set('code', totpCode((string) $secret))->call('verify');
    $options = $page->get('offerOptions');
    $page->call('offerBegin')->call('offerFailed', 'cancel')
        ->assertSet('offerBusy', false)
        ->assertSet('offerError', 'cancel')
        ->assertSee(__('auth.step2_offer_error'))
        ->assertNoRedirect();

    // the browser's own failure is not the member's cancel
    $page->call('offerBegin')->call('offerFailed', 'something-else')->assertSet('offerError', 'failed')
        ->assertSee(__('auth.step2_offer_failed'))
        ->assertDontSee(__('auth.step2_offer_error'))
        ->assertSeeHtml("\$dispatch('step2-offer-create')");

    $page->call('offerBegin')->assertSet('offerError', '')
        ->call('offerCreated', (new SoftPasskey('site-a.test'))->create($options))
        ->assertRedirect(route('admin.dashboard'));
    expect(Passkey::query()->where('user_id', $user->id)->count())->toBe(1);
});

it('says an offered passkey was not kept when its answer is empty, and keeps none', function (): void {
    [$user, $secret] = s2Member(true);
    s2Stage($user);

    Livewire::test(TwoFactorChallenge::class)->set('code', totpCode((string) $secret))->call('verify')->assertSet('phase', 'offer')
        ->call('offerBegin')->call('offerCreated', '{}')
        ->assertSet('phase', 'offer')->assertSet('offerError', 'refused')->assertSee(__('auth.step2_offer_refused'));

    expect(Passkey::query()->where('user_id', $user->id)->count())->toBe(0);
});

it('says an offered passkey was not kept when the account got another password or its answer came too late', function (bool $late): void {
    [$user, $secret] = s2Member(true);
    s2Stage($user);

    $page = Livewire::test(TwoFactorChallenge::class)->set('code', totpCode((string) $secret))->call('verify')->assertSet('phase', 'offer');
    $response = (new SoftPasskey('site-a.test'))->create($page->get('offerOptions'));
    $page->call('offerBegin');
    $came = $late ? fn (): bool => true : justBeforeMemberLock(fn () => DB::table('users')->where('id', $user->id)->update(['password' => Hash::make('mua-ca-phe-luc-7-gio')]));
    if ($late) {
        $this->travel(PasskeyService::TTL + 1)->seconds();
    }

    $page->call('offerCreated', $response)
        ->assertSet('phase', 'offer')
        ->assertSee(__('auth.step2_offer_refused'))
        ->assertSeeHtml('id="step2-offer-refused" tabindex="-1" role="alert"')
        ->assertDispatched('auth-focus', field: 'step2-offer-refused')
        // the member did confirm, and a second press here could make nothing
        ->assertDontSee(__('auth.step2_offer_error'))
        ->assertDontSee(__('auth.step2_offer_title'))
        ->assertDontSeeHtml("\$dispatch('step2-offer-create')")
        ->assertSeeHtml('wire:click="offerLater"')
        ->assertNoRedirect();

    expect($came())->toBeTrue()
        ->and(Passkey::query()->where('user_id', $user->id)->count())->toBe(0);
})->with(['another password' => false, 'too late' => true]);

it('goes on when the offer’s options are spent', function (): void {
    [$user, $secret] = s2Member(true);
    s2Stage($user);

    Livewire::test(TwoFactorChallenge::class)->set('code', totpCode((string) $secret))->call('verify')
        ->call('offerCreate')
        ->assertRedirect(route('admin.dashboard'));
    expect(Passkey::query()->where('user_id', $user->id)->count())->toBe(0)
        ->and(session()->has(AccountPasskeys::FRESH_GRANT))->toBeFalse()
        ->and(session()->has(PasskeyService::REGISTER))->toBeFalse();
});

it('goes on with «Để sau», and remembers «Không hỏi lại» on this device with nothing personal in it', function (bool $noAsk): void {
    $this->freezeSecond();
    [$user, $secret] = s2Member(true);
    s2Stage($user);

    Livewire::test(TwoFactorChallenge::class)->set('code', totpCode((string) $secret))->call('verify')
        ->set('offerNoAsk', $noAsk)
        ->call('offerLater')
        ->assertRedirect(route('admin.dashboard'));

    $cookie = Cookie::queued(TwoFactorChallenge::NO_OFFER_COOKIE);
    if (! $noAsk) {
        // «Để sau» alone: the member is reminded again in seven days (StepTwoNudgesTest)
        expect($cookie)->toBeNull()->and(session('admin.notice'))->toBe(__('auth.step2_offer_later_toast', ['days' => 7]));

        return;
    }
    expect($cookie)->not->toBeNull()
        ->and($cookie->getValue())->toBe('1')
        ->and($cookie->isSecure())->toBeTrue()
        ->and($cookie->isHttpOnly())->toBeTrue()
        ->and($cookie->getSameSite())->toBe('lax')
        ->and($cookie->getDomain())->toBeNull()
        ->and($cookie->getPath())->toBe('/')
        ->and($cookie->getExpiresTime())->toBe(now()->addDays(400)->getTimestamp())
        ->and(session('admin.notice'))->toBe(__('auth.step2_offer_no_ask_toast'));
})->with(['ticked' => [true], 'not ticked' => [false]]);

/** The masked address the board shows (h•••@anvinh.vn). */
function s2Masked(User $user): string
{
    return EmailChange::mask($user->email, '•••');
}

function pkStepAudit(string $action, User $user, string $key, string $value): int
{
    return DB::connection('pgsql_admin')->table('audit_logs')
        ->where('action', $action)->where('actor_id', $user->id)
        ->whereRaw('meta->>? = ?', [$key, $value])
        ->count();
}

it('ends the offer challenge with «Để sau», so a replayed offer cannot add a passkey afterwards', function (): void {
    [$user, $secret] = s2Member(true);
    s2Stage($user);

    $page = Livewire::test(TwoFactorChallenge::class)->set('code', totpCode((string) $secret))->call('verify')->assertSet('phase', 'offer');
    $response = (new SoftPasskey('site-a.test'))->create($page->get('offerOptions'));
    $page->call('offerLater');

    expect(session()->has(PasskeyService::REGISTER))->toBeFalse()
        ->and(app(AccountPasskeys::class)->add($user, $response, afterSignIn: true))->toBeNull()
        ->and(Passkey::query()->where('user_id', $user->id)->count())->toBe(0);
});

it('keeps the offer challenge and the account screen challenge apart', function (): void {
    [$user] = s2Member(true);
    $accounts = app(AccountPasskeys::class);

    // the offer's challenge finished from the account screen: refused, and spent
    AccountPasskeys::grantAfterSignIn($user);
    $offered = (new SoftPasskey('site-a.test'))->create((string) $accounts->optionsAfterSignIn($user));
    expect($accounts->add($user, $offered))->toBeNull()
        ->and(session()->has(PasskeyService::REGISTER))->toBeFalse();

    // the account screen's challenge (after the password) finished as the offer: refused too
    $asked = (new SoftPasskey('site-a.test'))->create((string) $accounts->options($user, 'password'));
    expect($accounts->add($user, $asked, afterSignIn: true))->toBeNull()
        ->and(Passkey::query()->where('user_id', $user->id)->count())->toBe(0);
});

it('takes the send button away when an hourly cap refuses a passkey holder\'s code, and gives the field with the reason', function (): void {
    Notification::fake();
    app()->setLocale('vi');
    $this->travelTo('2026-12-24 03:00:00');
    [$user] = s2Member(false);
    s2Key($user);
    s2Stage($user);
    foreach (range(1, 6) as $ignored) {
        RateLimiter::hit('email-otp-send:'.$user->id, 3600);
    }
    $line = __('auth.step2_cap_none', ['time' => '11:00', 'minutes' => 60]);

    s2InSite(function () use ($user, $line): void {
        $page = Livewire::test(EmailOtpChallenge::class)->assertDontSee('trong một giờ qua')
            ->call('useMethod', 'code')->assertSeeHtml('id="step2-send"')
            ->call('sendCode')
            ->assertDontSeeHtml('id="step2-send"')->assertDontSee(__('auth.step2_send_hint'))
            ->assertSee($line)->assertSeeHtml('id="code"')->assertSeeHtml('aria-describedby="step2-cap"')
            ->assertSee(__('auth.otp_resend'))
            ->assertDispatched('auth-focus', field: 'code');
        Notification::assertNotSentTo($user, EmailOtpNotification::class);

        // the passkey's own screen says nothing of the mail, and coming back lands in the field
        $page->call('useMethod', 'pk')->assertDontSee($line)->assertSee(__('auth.step2_pk_use'));
        $page->call('useMethod', 'code')->assertSee($line)->assertDispatched('auth-focus', field: 'code');
    });
});

it('puts the cap\'s line in the place of the passkey\'s', function (): void {
    Notification::fake();
    app()->setLocale('vi');
    [$user] = s2Member(false);
    s2Key($user);
    s2Stage($user);
    foreach (range(1, 6) as $ignored) {
        RateLimiter::hit('email-otp-send:'.$user->id, 3600);
    }

    s2InSite(function (): void {
        // a browser without passkeys: the code is asked for at once, and the cap stops it
        Livewire::test(EmailOtpChallenge::class)->set('pkSupported', false)
            ->assertSee('trong một giờ qua')->assertDontSee(__('auth.step2_pk_unsupported'))
            ->assertSeeHtml('id="code"')->assertSee(__('auth.otp_resend'));
    });
});
