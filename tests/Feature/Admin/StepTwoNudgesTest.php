<?php

use App\Modules\Admin\Livewire\EmailOtpChallenge;
use App\Modules\Admin\Livewire\TwoFactorChallenge;
use App\Modules\Admin\Notifications\EmailOtpNotification;
use App\Modules\Admin\Support\AccountPasskeys;
use App\Modules\Admin\Support\EmailOtp;
use App\Modules\Identity\Models\Passkey;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Passkeys\PasskeyService;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Identity\TwoFactor\TwoFactorService;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Encryption\Encrypter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * What the second step of sign-in says once a code passed, as the owner's board «Bước 2 khi đăng
 * nhập» draws it: ONE missing safety step, safest first (a passkey for this host › the authenticator
 * app instead of the emailed code › a new set of recovery codes when fewer than three are left).
 * «Để sau» keeps every reminder away from the member for seven days, kept in their own preferences.
 * Nothing shows before the step passed, and nothing stands between the member and the admin.
 */

beforeEach(function (): void {
    seedTenancy();
    DB::connection('pgsql_admin')->table('user_passkeys')->delete();
    app()->instance('request', Request::create('https://site-a.test/admin/two-factor-challenge'));
    Notification::fake();
});

/** A member with the authenticator app on, holding $codes unused recovery codes (null: the full set). @return array{User, string} */
function ndAppMember(?int $codes = null): array
{
    $user = User::factory()->create();
    $service = app(TwoFactorService::class);
    $secret = $service->generateSecret();
    $service->enable($user, $secret, totpCode($secret, -1));
    $user = $user->fresh();
    if ($codes !== null) {
        $user->forceFill(['two_factor_recovery_codes' => array_slice($service->generateRecoveryCodes(), 0, $codes)])->save();
    }

    return [$user->fresh(), $secret];
}

function ndStage(User $user): void
{
    Auth::logout();
    session()->forget(['passkey.assert', 'passkey.register', AccountPasskeys::FRESH_GRANT]);
    stageSecondStep($user);
}

/** Passes the app's step with the code $step steps away (each one passes once), in a browser without passkeys unless $pk. */
function ndPassApp(User $user, string $secret, int $step = 0, bool $pk = false): Testable
{
    ndStage($user);

    return Livewire::test(TwoFactorChallenge::class)
        ->set('pkSupported', $pk)
        ->set('code', totpCode($secret, $step))
        ->call('verify')
        ->assertHasNoErrors();
}

/** Passes the emailed step with a fresh code, in a browser without passkeys unless $pk. */
function ndPassEmail(User $user, bool $pk = false): Testable
{
    ndStage($user);

    return app(Tenancy::class)->enter(1, function () use ($user, $pk): Testable {
        app(EmailOtp::class)->send($user);
        $note = Notification::sent($user, EmailOtpNotification::class)->last();
        $code = (string) (new ReflectionProperty($note, 'code'))->getValue($note);

        return Livewire::test(EmailOtpChallenge::class)
            ->set('pkSupported', $pk)
            ->set('code', $code)
            ->call('verify')
            ->assertHasNoErrors();
    });
}

function ndLaterMark(User $user): mixed
{
    $prefs = json_decode((string) DB::connection('pgsql_admin')->table('users')->where('id', $user->id)->value('preferences'), true);

    return is_array($prefs) ? ($prefs['signin_nudge']['later_until'] ?? null) : null;
}

function ndAccountSecurity(): string
{
    return route('admin.account', ['tab' => 'security']).'#ac-h-tfa';
}

/** Makes $user a member of website 1 (one role there), as everyone who may open its admin is. */
function ndSiteMember(User $user): User
{
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'nd-member', []));

    return $user->fresh();
}

it('reminds a member who came in by the emailed code to turn on the authenticator app', function (): void {
    $user = ndSiteMember(User::factory()->create(['email' => 'nd'.Str::lower(Str::random(8)).'@anvinh.vn']));

    ndPassEmail($user)
        ->assertNoRedirect()
        ->assertSet('phase', 'offer')
        ->assertSet('offerKind', 'app')
        ->assertSee(__('auth.step2_done'))
        ->assertSee(__('auth.step2_nudge_app_title'))
        ->assertSee(__('auth.step2_nudge_app_line'))
        ->assertSee(__('auth.step2_nudge_app_btn'))
        ->assertSee(__('auth.step2_offer_later'))
        ->assertSee(__('auth.step2_offer_later_hint', ['days' => 7]))
        ->assertDontSee(__('auth.step2_offer_no_ask'))
        ->assertDontSeeHtml('id="code"')
        // «Bật ứng dụng xác thực» opens Tài khoản của tôi › Bảo mật, where turning it on asks for the password
        ->call('offerOpen')
        ->assertRedirect(ndAccountSecurity());
    $this->assertAuthenticatedAs($user);
    expect(session()->has(AccountPasskeys::FRESH_GRANT))->toBeFalse()
        ->and(session()->has(PasskeyService::REGISTER))->toBeFalse();
});

it('stops saying how to pass the step once the step is passed', function (string $by): void {
    [$user, $secret] = $by === 'app' ? ndAppMember(1) : [ndSiteMember(User::factory()->create()), ''];
    ndStage($user);
    // while the code is asked for, the line under the heading says which one
    Livewire::test($by === 'app' ? TwoFactorChallenge::class : EmailOtpChallenge::class)
        ->assertSet('phase', 'code')
        ->assertSeeHtml('class="auth-step-sub"');

    // passed: the reminder, then «opening the admin», both without a line that still asks for a code
    ($by === 'app' ? ndPassApp($user, $secret) : ndPassEmail($user))
        ->assertSet('phase', 'offer')
        ->assertSeeHtml('class="auth-step-ok auth-step-ok--tight" role="status"')
        ->assertSee(__('auth.step2_done'))
        ->assertDontSeeHtml('class="auth-step-sub"')
        ->call('offerLater')
        ->assertSet('phase', 'done')
        // the answer that leaves the page draws nothing: ask for the drawing itself
        ->call('$refresh')
        ->assertSee(__('auth.step2_opening'))
        ->assertDontSeeHtml('class="auth-step-sub"');
})->with(['app', 'email']);

it('goes back to the sign-in page when the emailed step is drawn after its first step ran out', function (): void {
    $user = ndSiteMember(User::factory()->create());
    ndStage($user);
    app(Tenancy::class)->enter(1, function (): void {
        $page = Livewire::test(EmailOtpChallenge::class)->assertSet('phase', 'code')->assertNoRedirect();
        $page->dispatch('auth-locale', code: 'vi')->assertNoRedirect();

        $this->travel(16)->minutes();

        // switching the language only draws the page again: there is no member left to name on it
        $page->dispatch('auth-locale', code: 'en')->assertRedirect(route('admin.login'))
            ->assertDontSeeHtml('class="auth-step-sub"');
        expect(session('locale'))->toBe('en');
    });
});

it('goes back to the console\'s own sign-in page when its emailed step is drawn after the first step ran out', function (): void {
    truncateRbac();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    $user = User::factory()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole('super_admin'));
    app()->instance('request', Request::create('http://platform.bswebsaas.test/otp/challenge'));
    ndStage($user);
    $page = Livewire::test(EmailOtpChallenge::class)->assertSet('phase', 'code')->assertNoRedirect();

    $this->travel(16)->minutes();

    $page->dispatch('auth-locale', code: 'en')->assertRedirect(route('platform.login'))
        ->assertDontSeeHtml('class="auth-step-sub"');
});

it('draws only the way back while the emailed step leaves for the sign-in page, for a member with a passkey too', function (bool $list): void {
    $user = ndSiteMember(User::factory()->create());
    Passkey::query()->create(['user_id' => $user->id, 'rp_id' => 'site-a.test', 'credential_id' => Str::random(22), 'credential' => [], 'name' => 'Khóa 1']);
    ndStage($user);
    app(Tenancy::class)->enter(1, function () use ($list): void {
        $page = Livewire::test(EmailOtpChallenge::class)->set('pkSupported', true)->assertSet('phase', 'code')->assertSeeHtml('id="step2-pk"');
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

it('hands the reminder that stays on screen the form token of the new session', function (string $by): void {
    session()->regenerateToken();
    $before = session()->token();
    [$user, $secret] = $by === 'app' ? ndAppMember(1) : [ndSiteMember(User::factory()->create()), ''];

    $page = $by === 'app' ? ndPassApp($user, $secret) : ndPassEmail($user);

    $page->assertNoRedirect()->assertSet('phase', 'offer')->assertSeeHtml('class="auth-glass" data-csrf="'.session()->token().'"');
    expect(session()->token())->toBeString()->not->toBe($before);
})->with(['app', 'email']);

it('reminds a member with fewer than three recovery codes to make a new set, louder as they run out', function (int $left, string $tone, string $title, string $line): void {
    [$user, $secret] = ndAppMember($left);
    $others = array_values(array_diff(['auth.step2_nudge_rc_line', 'auth.step2_nudge_rc_last_line', 'auth.step2_nudge_rc_none_line'], [$line]));

    $screen = ndPassApp($user, $secret)
        ->assertNoRedirect()
        ->assertSet('offerKind', 'rc')
        ->assertSet('offerCodesLeft', $left)
        // the level is said in words (its own title and line), the colour only follows it
        ->assertSeeHtml('class="auth-alert auth-alert--'.$tone.' auth-alert--icon"')
        ->assertSee($title === 'auth.step2_nudge_rc_title' ? trans_choice($title, $left, ['count' => $left]) : __($title))
        ->assertSee(__($line))
        ->assertDontSee(__($others[0]))
        ->assertDontSee(__($others[1]))
        ->assertSee(__('auth.step2_nudge_rc_btn'))
        ->assertSee(__('auth.step2_offer_later'))
        ->assertSee(__('auth.step2_offer_later_hint', ['days' => 7]))
        ->assertDontSee(__('auth.step2_offer_no_ask'));
    if ($left > 0) {
        $screen->assertDontSee(__('auth.step2_nudge_rc_none_title'));
    }
    $screen->call('offerOpen')
        ->assertRedirect(ndAccountSecurity());
})->with([
    'two left: a tip' => [2, 'info', 'auth.step2_nudge_rc_title', 'auth.step2_nudge_rc_line'],
    'the last one: a warning' => [1, 'warn', 'auth.step2_nudge_rc_title', 'auth.step2_nudge_rc_last_line'],
    'none left: an error' => [0, 'error', 'auth.step2_nudge_rc_none_title', 'auth.step2_nudge_rc_none_line'],
]);

it('keeps «Để sau» to seven days when no recovery code is left too', function (): void {
    $this->freezeSecond();
    [$user, $secret] = ndAppMember(0);

    ndPassApp($user, $secret, 0)
        ->assertSet('offerKind', 'rc')
        ->call('offerLater')
        ->assertRedirect(route('admin.dashboard'));
    $this->assertAuthenticatedAs($user);
    expect(ndLaterMark($user))->toBe(now()->addDays(7)->utc()->toIso8601ZuluString());

    ndPassApp($user->fresh(), $secret, 1)->assertSet('phase', 'done')->assertSet('offerKind', '')->assertRedirect(route('admin.dashboard'));
});

it('reads recovery codes that can no longer be decrypted as none left, and still lets the member in', function (): void {
    [$user, $secret] = ndAppMember();
    // the stored set was written under another app key: it is an empty set, never an error after sign-in
    $other = (new Encrypter(random_bytes(32), 'aes-256-cbc'))->encryptString((string) json_encode(['ABCD-2345']));
    DB::connection('pgsql_admin')->table('users')->where('id', $user->id)->update(['two_factor_recovery_codes' => $other]);

    ndPassApp($user->fresh(), $secret)
        ->assertNoRedirect()
        ->assertSet('offerKind', 'rc')
        ->assertSet('offerCodesLeft', 0)
        ->assertSeeHtml('class="auth-alert auth-alert--error auth-alert--icon"')
        ->assertSee(__('auth.step2_nudge_rc_none_title'));
    $this->assertAuthenticatedAs($user);
});

it('counts the recovery code just used to pass the step', function (): void {
    [$user] = ndAppMember(3);
    $code = $user->two_factor_recovery_codes[0];
    ndStage($user);

    Livewire::test(TwoFactorChallenge::class)
        ->set('pkSupported', false)
        ->call('useMethod', 'recovery')
        ->set('code', $code)
        ->call('verify')
        ->assertHasNoErrors()
        ->assertSet('offerKind', 'rc')
        ->assertSee(trans_choice('auth.step2_nudge_rc_title', 2, ['count' => 2]));
});

it('goes straight on when nothing is missing', function (?int $codes): void {
    [$user, $secret] = ndAppMember($codes);
    // the full set is the real batch size the account screen makes
    expect(count($user->two_factor_recovery_codes))->toBe($codes ?? count(app(TwoFactorService::class)->generateRecoveryCodes()));

    ndPassApp($user, $secret)
        ->assertSet('phase', 'done')
        ->assertSet('offerKind', '')
        ->assertRedirect(route('admin.dashboard'));
    $this->assertAuthenticatedAs($user);
})->with(['the full set' => [null], 'three left' => [3]]);

it('offers the passkey first, the safest, and the next reminder only when no passkey can be made', function (): void {
    [$user, $secret] = ndAppMember(2);
    ndPassApp($user, $secret, pk: true)->assertSet('offerKind', 'pk')
        ->assertSee(__('auth.step2_offer_title'))
        ->assertSee(__('auth.step2_offer_line', ['host' => 'site-a.test']))
        ->assertSee(__('auth.step2_offer_no_ask'))
        ->assertDontSee(__('auth.step2_nudge_rc_btn'));

    $email = User::factory()->create(['email' => 'nd'.Str::lower(Str::random(8)).'@anvinh.vn']);
    ndPassEmail($email, pk: true)->assertSet('offerKind', 'pk');

    // «Không hỏi lại trên máy này» is about passkeys: the next reminder still shows on that device
    [$other, $otherSecret] = ndAppMember(2);
    ndStage($other);
    Livewire::withCookie(TwoFactorChallenge::NO_OFFER_COOKIE, '1')->test(TwoFactorChallenge::class)
        ->set('code', totpCode($otherSecret))->call('verify')
        ->assertSet('offerKind', 'rc');
});

it('keeps every reminder away for seven days after «Để sau», for that member only', function (): void {
    $this->freezeSecond();
    [$user, $secret] = ndAppMember(2);
    [$other, $otherSecret] = ndAppMember(2);

    ndPassApp($user, $secret, 0)
        ->call('offerLater')
        ->assertRedirect(route('admin.dashboard'));
    expect(session('admin.notice'))->toBe(__('auth.step2_offer_later_toast', ['days' => 7]))
        ->and(ndLaterMark($user))->toBe(now()->addDays(7)->utc()->toIso8601ZuluString())
        ->and(ndLaterMark($other))->toBeNull();

    // the other member is still reminded
    ndPassApp($other, $otherSecret, 0)->assertSet('offerKind', 'rc');

    // a second before the seven days: straight on, the passkey offer included
    $this->travelTo(now()->addDays(7)->subSecond());
    ndPassApp($user, $secret, 1, pk: true)->assertSet('phase', 'done')->assertSet('offerKind', '')->assertRedirect(route('admin.dashboard'));

    // seven days on: the reminder is back
    $this->travelTo(now()->addSecond());
    ndPassApp($user, $secret, 2)->assertSet('phase', 'offer')->assertSet('offerKind', 'rc');
});

it('remembers «Để sau» for seven days after the passkey offer too, and «Không hỏi lại» on the device besides', function (bool $noAsk): void {
    $this->freezeSecond();
    [$user, $secret] = ndAppMember();

    ndPassApp($user, $secret, pk: true)->assertSet('offerKind', 'pk')
        ->set('offerNoAsk', $noAsk)
        ->call('offerLater')
        ->assertRedirect(route('admin.dashboard'));

    expect(ndLaterMark($user))->toBe(now()->addDays(7)->utc()->toIso8601ZuluString())
        ->and(Cookie::queued(TwoFactorChallenge::NO_OFFER_COOKIE) !== null)->toBe($noAsk)
        ->and(session('admin.notice'))->toBe($noAsk ? __('auth.step2_offer_no_ask_toast') : __('auth.step2_offer_later_toast', ['days' => 7]));
})->with(['ticked' => [true], 'not ticked' => [false]]);

it('shows nothing and writes nothing for someone who has not passed the step', function (): void {
    [$user, $secret] = ndAppMember(2);
    ndStage($user);

    $page = Livewire::test(TwoFactorChallenge::class)->set('pkSupported', false)
        ->assertDontSee(__('auth.step2_nudge_rc_btn'))
        ->assertDontSee(__('auth.step2_offer_later'))
        ->call('offerLater')->assertNoRedirect()
        ->call('offerOpen')->assertNoRedirect()
        ->assertSet('phase', 'code');
    expect(ndLaterMark($user))->toBeNull();
    $this->assertGuest();

    // a wrong code passes nothing either
    $page->set('code', '000000')->call('verify')->assertHasErrors('code')->assertSet('phase', 'code')
        ->assertDontSee(__('auth.step2_nudge_rc_btn'));
    $this->assertGuest();
});

it('lets the browser set neither the reminder nor its count', function (string $prop, mixed $value): void {
    [$user, $secret] = ndAppMember(2);

    expect(fn () => ndPassApp($user, $secret)->set($prop, $value))->toThrow(CannotUpdateLockedPropertyException::class);
})->with([
    'the kind' => ['offerKind', 'app'],
    'the count' => ['offerCodesLeft', 0],
]);

it('opens the account screen only from the app or recovery reminder', function (): void {
    [$user, $secret] = ndAppMember();

    // the passkey offer has its own button; offerOpen does nothing there
    ndPassApp($user, $secret, pk: true)->assertSet('offerKind', 'pk')
        ->call('offerOpen')
        ->assertNoRedirect()
        ->assertSet('phase', 'offer');
});

it('reminds console staff who came in by the emailed code of nothing: the console takes them to «Bảo mật» itself', function (): void {
    truncateRbac();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    $user = User::factory()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole('super_admin'));
    app()->instance('request', Request::create('http://platform.bswebsaas.test/otp/challenge'));

    // a browser that could make a passkey: still no offer, whose buttons the console would refuse
    ndPassEmail($user, pk: true)
        ->assertSet('phase', 'done')
        ->assertSet('offerKind', '')
        ->assertRedirect(route('platform.dashboard'));
    $this->assertAuthenticatedAs($user);
});

it('reminds no one in a support sign-in-as session', function (): void {
    [$user, $secret] = ndAppMember(2);
    ndStage($user);
    $session = app('session')->driver();
    request()->setLaravelSession($session);
    app(SupportSession::class)->start(User::factory()->create(), $user, 1, 'Kiểm tra', now()->addMinutes(30));
    app()->rebinding('request', function ($app, Request $request) use ($session): void {
        if (! $request->hasSession()) {
            $request->setLaravelSession($session);
        }
    });

    Livewire::test(TwoFactorChallenge::class)->set('pkSupported', false)->set('code', totpCode($secret))->call('verify')
        ->assertSet('phase', 'done')
        ->assertSet('offerKind', '')
        ->assertRedirect(route('admin.dashboard'));
});

it('reminds no one on the way to another page: they land there, the passkey offer aside', function (string $page): void {
    [$user, $secret] = ndAppMember(2);
    $intended = $page === 'invitation' ? route('admin.invitations.accept', ['token' => str_repeat('a', 64)]) : route('admin.entries.index');
    ndStage($user);
    session(['url.intended' => $intended]);

    Livewire::test(TwoFactorChallenge::class)->set('pkSupported', false)->set('code', totpCode($secret))->call('verify')
        ->assertHasNoErrors()
        ->assertSet('phase', 'done')
        ->assertSet('offerKind', '')
        ->assertDontSee(__('auth.step2_nudge_rc_btn'))
        ->assertRedirect($intended);
    $this->assertAuthenticatedAs($user);
})->with(['an invitation link' => ['invitation'], 'another admin page' => ['entries']]);

it('reminds no one the website would turn away from «Tài khoản của tôi › Bảo mật»', function (): void {
    // signed in on website 1, holding no role there: its admin answers 403
    $user = User::factory()->create(['email' => 'nd'.Str::lower(Str::random(8)).'@anvinh.vn']);

    ndPassEmail($user)
        ->assertSet('phase', 'done')
        ->assertSet('offerKind', '')
        ->assertDontSee(__('auth.step2_nudge_app_btn'))
        ->assertRedirect(route('admin.dashboard'));
    $this->assertAuthenticatedAs($user);
});

it('lands on the page the member came for after «Để sau» on the passkey offer', function (): void {
    [$user, $secret] = ndAppMember(2);
    $intended = route('admin.invitations.accept', ['token' => str_repeat('b', 64)]);
    ndStage($user);
    session(['url.intended' => $intended]);

    // the passkey offer's buttons never leave this screen but for the page asked for
    Livewire::test(TwoFactorChallenge::class)->set('pkSupported', true)->set('code', totpCode($secret))->call('verify')
        ->assertSet('offerKind', 'pk')
        ->call('offerLater')
        ->assertRedirect($intended);
    expect(session()->has('url.intended'))->toBeFalse();
});

it('takes the reminder to the first page that was asked for: «Để sau» on to it, the button to «Bảo mật»', function (string $button): void {
    [$user, $secret] = ndAppMember(2);
    ndStage($user);
    // a guest who opened /admin was sent to sign in with it as the page to come back to
    session(['url.intended' => route('admin.dashboard')]);

    Livewire::test(TwoFactorChallenge::class)->set('pkSupported', false)->set('code', totpCode($secret))->call('verify')
        ->assertSet('offerKind', 'rc')
        ->call($button)
        ->assertRedirect($button === 'offerLater' ? route('admin.dashboard') : ndAccountSecurity());
    // the page asked for is used up either way: it does not wait for the next sign-in
    expect(session()->has('url.intended'))->toBeFalse();
})->with(['«Để sau»' => ['offerLater'], '«Tạo lại mã khôi phục»' => ['offerOpen']]);

it('says one recovery code in the singular in English, the other languages having one form', function (): void {
    app()->setLocale('en');
    [$user, $secret] = ndAppMember(1);

    ndPassApp($user, $secret)->assertSet('offerKind', 'rc')
        ->assertSee('Only 1 recovery code left.')
        ->assertDontSee('Only 1 recovery codes left.');
    expect(trans_choice('auth.step2_nudge_rc_title', 2, ['count' => 2]))->toBe('Only 2 recovery codes left.')
        ->and(trans_choice('auth.step2_nudge_rc_title', 0, ['count' => 0]))->toBe('Only 0 recovery codes left.');
});
