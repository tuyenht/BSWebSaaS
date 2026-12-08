<?php

namespace App\Modules\Admin\Livewire;

use App\Modules\Admin\Livewire\Concerns\FocusesAuthField;
use App\Modules\Admin\Livewire\Concerns\PasskeySecondStep;
use App\Modules\Admin\Livewire\Concerns\SwitchesLocale;
use App\Modules\Admin\Support\AccountPasskeys;
use App\Modules\Admin\Support\AdminPlane;
use App\Modules\Admin\Support\SecondFactorGuesses;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\TwoFactor\TwoFactorService;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Support\Cast;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Step two of email+password login: the TOTP (or recovery-code) challenge. The pending
 * user id is stashed in the session by Login; the user is only authenticated here once a
 * valid code is verified by TwoFactorService (an app code passes once: the same code again, here
 * or in any later check, reads as a wrong one), or one of their passkeys for this host signs
 * (PasskeySecondStep, the owner's board «Bước 2 khi đăng nhập»).
 */
#[Layout('admin::layouts.auth')]
final class TwoFactorChallenge extends Component
{
    use FocusesAuthField;
    use PasskeySecondStep;
    use SwitchesLocale;

    public string $code = '';

    public bool $useRecovery = false;

    public function mount(): mixed
    {
        if (! session()->has('2fa.user_id')) {
            return $this->redirectRoute(AdminPlane::prefix().'.login', navigate: false);
        }
        $this->preparePasskey();

        return null;
    }

    public function verify(): mixed
    {
        if ($this->phase !== 'code') {
            return null;
        }
        // one message at a time: the last try's line goes
        $this->resetErrorBag();
        // a code that cannot be one is said so, and costs no try
        $code = trim($this->code);
        if ($this->useRecovery ? ! TwoFactorService::looksLikeRecoveryCode($code) : preg_match('/^\d{6}$/', (string) preg_replace('/\s+/', '', $code)) !== 1) {
            $this->addError('code', __($this->useRecovery ? 'auth.step2_err_recovery_format' : 'auth.step2_err_format'));
            $this->focusField('code');

            return null;
        }

        $user = User::find(session('2fa.user_id'));

        if (! $user instanceof User || $user->two_factor_confirmed_at === null) {
            session()->forget('2fa.user_id');

            return $this->redirectRoute(AdminPlane::prefix().'.login', navigate: false);
        }

        // Defense in depth: never authenticate a non-operator on the platform plane, even if a
        // 2fa.user_id were somehow staged. The login gate already rejects them and host-only session
        // cookies isolate the planes; this enforces the operator-only rule at the point Auth::login
        // happens, so the invariant survives any future change to session-cookie scope.
        if (AdminPlane::isPlatform() && ! app(PlatformAccess::class)->isOperator($user)) {
            session()->forget('2fa.user_id');

            return $this->redirectRoute(AdminPlane::prefix().'.login', navigate: false);
        }

        // Bound TOTP/recovery guesses the same way the email OTP challenge is (parity): 5 wrong
        // codes lock the challenge for 10 minutes, so a stolen password can't be paired with an
        // online brute-force of the 6-digit code. The budget is shared with the codes typed on
        // «Tài khoản của tôi» (SecondFactorGuesses). Each try is counted before its code is
        // checked, so codes sent side by side get no more than the budget between them.
        if (! SecondFactorGuesses::take($user)) {
            SecondFactorGuesses::recordLocked($user, $this->useRecovery ? 'recovery' : 'totp');
            $this->addError('code', __('auth.too_many_attempts', ['seconds' => SecondFactorGuesses::retryIn($user)]));
            $this->focusField('code');

            return null;
        }

        $service = app(TwoFactorService::class);

        $ok = $this->useRecovery
            ? $service->consumeRecoveryCode($user, $code)
            : $service->verifyOnce($user, (string) preg_replace('/\s+/', '', $code));

        if (! $ok) {
            // an app code says what to type: a code just used is refused too, and the hint to take
            // the one showing now (it changes every 30 seconds) covers it
            $this->addError('code', __($this->useRecovery ? 'auth.two_factor_invalid' : 'auth.step2_err_app'));
            $this->focusField('code');

            return null;
        }

        RateLimiter::clear(SecondFactorGuesses::key($user));
        // A Google/Facebook sign-in that reached this step: the log says which one.
        $via = Cast::string(session()->pull('2fa.via'));
        session()->forget('2fa.user_id');
        Auth::login($user);
        session()->regenerate();
        Audit::record('auth.login.succeeded', [
            'actor_id' => $user->getAuthIdentifier(),
            'actor_label' => $user->email,
            'meta' => array_filter(['factor' => $this->useRecovery ? 'recovery' : 'totp', 'provider' => $via]),
        ]);
        // A code just passed: the member may add a passkey here in the next minutes without typing
        // the password again (once; AccountPasskeys::optionsAfterSignIn), offered on this screen.
        AccountPasskeys::grantAfterSignIn($user);

        // The offer when it fits, else back to the page that sent the visitor to sign in (a
        // protected page, or an invitation link; the session's intended URL, set on this host
        // only), else the plane's first page.
        return $this->afterCodePassed($user);
    }

    /**
     * Between the app's code and a recovery code: the other kind's text and error no longer
     * apply, so the field starts empty with the cursor in it. A lock covers both kinds, so its
     * wait stays on screen.
     */
    public function switchMode(): void
    {
        if ($this->phase !== 'code') {
            return;
        }
        $this->useRecovery = ! $this->useRecovery;
        $this->pkMsg = $this->lockedNow() ? 'locked' : '';
        $this->reset('code');
        $this->resetErrorBag();
        $user = User::find(session('2fa.user_id'));
        if ($user instanceof User && RateLimiter::tooManyAttempts(SecondFactorGuesses::key($user), SecondFactorGuesses::ATTEMPTS)) {
            $this->addError('code', __('auth.too_many_attempts', ['seconds' => SecondFactorGuesses::retryIn($user)]));
        }
        $this->focusField('code');
    }

    public function render(): View
    {
        $view = view('admin::livewire.two-factor-challenge', $this->stepTwoView(null));
        $view->title(__('auth.step2_title'));

        return $view;
    }
}
