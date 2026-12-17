<?php

namespace App\Modules\Admin\Livewire;

use App\Modules\Admin\Livewire\Concerns\FocusesAuthField;
use App\Modules\Admin\Livewire\Concerns\PasskeySecondStep;
use App\Modules\Admin\Livewire\Concerns\SwitchesLocale;
use App\Modules\Admin\Support\AccountPasskeys;
use App\Modules\Admin\Support\AdminPlane;
use App\Modules\Admin\Support\EmailChange;
use App\Modules\Admin\Support\EmailOtp;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Support\Cast;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Step two of login for accounts WITHOUT an authenticator app: verify the one-time code
 * emailed by EmailOtp. The user is authenticated only once a valid, unexpired code is
 * entered; attempts are rate-limited and the code is single-use. A member with a passkey for this
 * host may use it instead (PasskeySecondStep); step one sent them no code then, and the code goes
 * out when they ask for it («Gửi mã 6 số tới …»), or at once when their browser has no passkeys.
 */
#[Layout('admin::layouts.auth')]
final class EmailOtpChallenge extends Component
{
    use FocusesAuthField;
    use PasskeySecondStep;
    use SwitchesLocale;

    /** Codes a member may try per DECAY seconds before the code is burned and the step waits. */
    private const int ATTEMPTS = 5;

    private const int DECAY = 600;

    public string $code = '';

    /** What the last "Gửi lại mã" did: 'sent' (said in a toast), 'wait' or '' (none). The view words the wait, so it follows a language switch. */
    public string $resent = '';

    /** Whether a code went out for this sign-in: step one sends none to a member with a passkey for this host. */
    #[Locked]
    public bool $codeSent = true;

    public function mount(): mixed
    {
        if (! session()->has('2fa.user_id')) {
            return $this->redirectRoute(AdminPlane::prefix().'.login', navigate: false);
        }
        if ($this->usesAuthenticator(User::find(session('2fa.user_id')))) {
            return $this->toAuthenticatorStep();
        }

        $this->preparePasskey();
        $this->codeSent = ! $this->hasPasskey();

        return null;
    }

    protected function codeByEmail(): bool
    {
        return true;
    }

    /** The code way of a passkey holder starts with «Gửi mã 6 số tới …» until a code went out. */
    protected function codeFocusId(): string
    {
        return $this->codeSent || ! $this->passkeyReady() ? 'code' : 'step2-send';
    }

    /** No passkey way here after all (a browser without passkeys, or none left): the code goes out now. */
    protected function passkeyGone(): void
    {
        if (! $this->codeSent) {
            $this->sendFirstCode(quiet: true);
        }
    }

    /** «Gửi mã 6 số tới …»: the first code of this sign-in, for a member with a passkey here. */
    public function sendCode(): mixed
    {
        return $this->sendFirstCode(quiet: false);
    }

    /**
     * Sends the first code of this sign-in. A code still outstanding (sent within the cooldown) is
     * the one to type; an hourly cap says wait. $quiet: sent because the passkey way closed, which
     * the screen's line already says, so no toast.
     */
    private function sendFirstCode(bool $quiet): mixed
    {
        if ($this->phase !== 'code' || $this->codeSent) {
            return null;
        }
        $user = User::find(session('2fa.user_id'));
        if (! $user instanceof User) {
            return $this->redirectRoute(AdminPlane::prefix().'.login', navigate: false);
        }
        if ($this->usesAuthenticator($user)) {
            return $this->toAuthenticatorStep();
        }

        $otp = app(EmailOtp::class);
        if (! $otp->canResend($user)) {
            $this->codeSent = true;
            $this->focusField('code');

            return null;
        }
        if (! $otp->send($user)) {
            $this->resent = 'wait';

            return null;
        }

        $this->codeSent = true;
        $this->resent = '';
        if (! $quiet) {
            $this->dispatch('bs-toast', text: __('auth.step2_sent_toast', ['email' => EmailChange::mask($user->email, '•••')]));
        }
        $this->focusField('code');

        return null;
    }

    /**
     * The emailed code stands in only for people without the authenticator app. Someone who turned
     * the app on is asked for it however they reached this step: a code mailed to the inbox must
     * never replace it (that inbox may be exactly what was taken, e.g. with a Google account).
     */
    private function usesAuthenticator(mixed $user): bool
    {
        return $user instanceof User && $user->two_factor_confirmed_at !== null;
    }

    private function toAuthenticatorStep(): mixed
    {
        return $this->redirectRoute(AdminPlane::prefix().'.two-factor.challenge', navigate: false);
    }

    public function verify(): mixed
    {
        if ($this->phase !== 'code') {
            return null;
        }
        // A new try: the last resend's notice no longer applies.
        $this->resent = '';
        // one message at a time: the last try's line goes
        $this->resetErrorBag();
        // a code that cannot be one is said so, and costs no try
        if (preg_match('/^\d{6}$/', (string) preg_replace('/\s+/', '', $this->code)) !== 1) {
            $this->addError('code', __('auth.step2_err_format'));
            $this->focusField('code');

            return null;
        }

        $user = User::find(session('2fa.user_id'));
        if (! $user instanceof User) {
            session()->forget('2fa.user_id');

            return $this->redirectRoute(AdminPlane::prefix().'.login', navigate: false);
        }
        if ($this->usesAuthenticator($user)) {
            return $this->toAuthenticatorStep();
        }

        // Defense in depth: never authenticate a non-operator on the platform plane, even if a
        // 2fa.user_id were somehow staged. The login gate already rejects them and host-only session
        // cookies isolate the planes; this enforces the operator-only rule at the point Auth::login
        // happens, so the invariant survives any future change to session-cookie scope.
        if (AdminPlane::isPlatform() && ! app(PlatformAccess::class)->isOperator($user)) {
            session()->forget('2fa.user_id');

            return $this->redirectRoute(AdminPlane::prefix().'.login', navigate: false);
        }

        // Each try is counted before its code is checked (an atomic increment), so codes sent side
        // by side get no more than ATTEMPTS checks between them; a right code clears the count.
        $rlKey = self::verifyKey($user);
        if (RateLimiter::hit($rlKey, self::DECAY) > self::ATTEMPTS) {
            // Hard cap: burn the code so it can't be brute-forced — a fresh one is required.
            app(EmailOtp::class)->invalidate($user);
            Audit::record('auth.otp.locked', [
                'actor_id' => $user->getAuthIdentifier(),
                'actor_label' => $user->email,
                'meta' => ['factor' => 'email_otp'],
            ]);
            // Say how long, and that a new code is needed (this one is burned): a fresh code sent
            // before the wait is over would be refused all the same.
            $this->addError('code', __('auth.otp_locked', ['seconds' => max(1, RateLimiter::availableIn($rlKey))]));
            $this->focusField('code');

            return null;
        }

        if (! app(EmailOtp::class)->verify($user, $this->code)) {
            $this->addError('code', __('auth.step2_err_email'));
            $this->focusField('code');

            return null;
        }

        RateLimiter::clear($rlKey);
        // A Google/Facebook sign-in that reached this step: the log says which one.
        $via = Cast::string(session()->pull('2fa.via'));
        session()->forget('2fa.user_id');
        Auth::login($user);
        session()->regenerate();
        Audit::record('auth.login.succeeded', [
            'actor_id' => $user->getAuthIdentifier(),
            'actor_label' => $user->email,
            'meta' => array_filter(['factor' => 'email_otp', 'provider' => $via]),
        ]);
        // A code just passed: the member may add a passkey here in the next minutes without typing
        // the password again (once; AccountPasskeys::optionsAfterSignIn), offered on this screen.
        AccountPasskeys::grantAfterSignIn($user);

        // The offer when it fits, else back to the page that sent the visitor to sign in (a
        // protected page, or an invitation link; the session's intended URL, set on this host
        // only), else the plane's first page.
        return $this->afterCodePassed($user);
    }

    public function resend(): void
    {
        if ($this->phase !== 'code') {
            return;
        }
        $user = User::find(session('2fa.user_id'));
        if ($this->usesAuthenticator($user)) {
            $this->toAuthenticatorStep();

            return;
        }

        // Locked out after too many wrong codes: a new code would be refused until the wait is over,
        // so none is sent; the wait stays on screen instead of a "sent" that cannot be used.
        if ($user instanceof User && RateLimiter::tooManyAttempts(self::verifyKey($user), self::ATTEMPTS)) {
            $this->resent = '';
            $this->resetErrorBag();
            $this->addError('code', __('auth.otp_locked', ['seconds' => max(1, RateLimiter::availableIn(self::verifyKey($user)))]));
            $this->focusField('code');

            return;
        }

        // canResend = the cooldown gate; send() returns false when an hourly abuse cap is hit. Either
        // way the user sees the same "wait" message (no signal about which limit stopped them).
        if ($user instanceof User && app(EmailOtp::class)->canResend($user) && app(EmailOtp::class)->send($user)) {
            // The old code no longer counts: empty the field and drop its error so only the new
            // code's notice shows, then put the cursor there for the code from the new email.
            $this->reset('code');
            $this->resetErrorBag();
            $this->resent = 'sent';
            $this->codeSent = true;
            $this->dispatch('bs-toast', text: __('auth.step2_resent_toast', ['email' => EmailChange::mask($user->email, '•••')]));
            $this->focusField('code');

            return;
        }

        // One message at a time: the wait replaces the last wrong-code line (the code stays, selected).
        $this->resetErrorBag();
        $this->resent = 'wait';
        $this->focusField('code');
    }

    private static function verifyKey(User $user): string
    {
        return 'email-otp-verify:'.Cast::int($user->getAuthIdentifier());
    }

    public function render(): View
    {
        $user = $this->phase === 'code' ? User::find(session('2fa.user_id')) : null;
        $view = view('admin::livewire.email-otp-challenge', $this->stepTwoView($user instanceof User ? $user : null));
        $view->title(__('auth.step2_title'));

        return $view;
    }
}
