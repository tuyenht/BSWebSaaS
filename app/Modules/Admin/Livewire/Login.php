<?php

namespace App\Modules\Admin\Livewire;

use App\Modules\Admin\Livewire\Concerns\FocusesAuthField;
use App\Modules\Admin\Livewire\Concerns\PasskeyInsteadOfPassword;
use App\Modules\Admin\Livewire\Concerns\SwitchesLocale;
use App\Modules\Admin\Support\AdminPlane;
use App\Modules\Admin\Support\EmailOtp;
use App\Modules\Admin\Support\LoginTurnstile;
use App\Modules\Admin\Support\PassedFirstStep;
use App\Modules\Admin\Support\PasskeyFirstSwitch;
use App\Modules\Admin\Support\PasskeySignIn;
use App\Modules\Admin\Support\SignInBotCheck;
use App\Modules\Admin\Support\SignInCeilings;
use App\Modules\Admin\Support\SignInVerificationMail;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Support\PlatformAccess;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Tenant admin login (session). Authenticates the global user against the peppered
 * Argon2id hasher; per-site authority is enforced downstream by EntryPolicy. Failed
 * attempts are rate-limited per email+IP to blunt brute-force / credential stuffing.
 * The second step is mandatory for every account (see the 2FA branch below). A passkey may stand in for
 * both where its switch is on (PasskeyInsteadOfPassword; off by default, and the page then shows nothing of it).
 */
#[Layout('admin::layouts.auth')]
final class Login extends Component
{
    use FocusesAuthField;
    use PasskeyInsteadOfPassword;
    use SwitchesLocale;

    public string $email = '';

    /**
     * The one-shot confirmation flashed by the step that led here (password reset, email verified), or
     * the line that an earlier sign-in was stopped at its second step (PassedFirstStep),
     * kept for the life of this page: the flash is gone by the first re-render (a wrong password), and
     * the notice box would otherwise fall back to another notice's words.
     */
    #[Locked]
    public string $status = '';

    public function mount(): void
    {
        $stopped = PassedFirstStep::stopped() ? __('auth.step2_ended') : '';
        $status = session('status');
        $this->status = is_string($status) ? $status : $stopped;
    }

    public string $password = '';

    /** Cloudflare Turnstile token, sent with the login call through a hidden wire:model field (see turnstile-field). */
    public string $turnstileToken = '';

    /** The background check's answer, sent through a hidden wire:model field (send-check partial): only counted. */
    public ?string $botCheck = '';

    /**
     * Cloudflare Turnstile tokens are single-use: a successful verify consumes the token, and a
     * duplicate/expired one is rejected. So on ANY rejected attempt — the challenge itself or a later
     * check — clear the spent token and tell the widget to issue a fresh one, else the user's
     * corrected retry is refused as a duplicate (a ~5-min self-lockout on a mistyped password).
     * No-op when Turnstile is dormant (no widget listens for the event).
     */
    private function refreshChallenge(): void
    {
        $this->turnstileToken = '';
        $this->botCheck = '';
        $this->dispatch('bs-turnstile-reset');
    }

    /** A try refused by a used-up ceiling: one line saying how long to wait, recorded once. */
    private function throttled(int $seconds): null
    {
        Audit::record('auth.login.throttled', [
            'actor_label' => $this->email,
            'meta' => ['available_in' => $seconds],
        ]);
        $this->refreshChallenge();
        $this->addError('email', __('auth.too_many_attempts', ['seconds' => $seconds]));

        return null;
    }

    public function login(): mixed
    {
        // The field is labelled "Account", not "Email": name it the same way in its error message.
        $this->validateOrFocus([
            'email' => 'required|email',
            'password' => 'required',
        ], ['email' => Str::lower(__('auth.email_label'))]);

        $ceilings = new SignInCeilings($this->email);

        // A cheap local look before anything leaves the server: when either ceiling below is already
        // used up, this try would be refused there anyway, so it is refused here, the same way, without
        // asking Cloudflare (a flood of tries from one address must not hold workers on remote calls).
        $wait = $ceilings->usedUp();
        if ($wait !== null) {
            return $this->throttled($wait);
        }

        $check = SignInBotCheck::observe($this->botCheck); // counted, never decides

        // Bot challenge next: a missing/failed Turnstile never reaches the credential check. Active
        // only when the CF keys are configured, the operator's system-wide toggle is on, and this host
        // is one the platform's widget serves (LoginTurnstile::active) — the widget renders on the same
        // signal, so login is never gated by a challenge the user cannot see. The token must have been
        // solved on this very host. Fail-open on a Cloudflare OUTAGE (not a bad token) so a CF blip
        // can't lock out every admin — password + 2FA + the per-IP throttle still gate.
        if (! LoginTurnstile::passes($this->turnstileToken, $this->email)) {
            $this->refreshChallenge();
            $this->addError('email', __('auth.captcha_failed'));

            return null;
        }

        // Two ceilings, per email+IP and per IP (SignInCeilings). Each try is counted before its password
        // is checked. Only wrong passwords stay counted: a right one gives its counts back below.
        $wait = $ceilings->take();
        if ($wait !== null) {
            return $this->throttled($wait);
        }

        $credentials = ['email' => $this->email, 'password' => $this->password];

        if (! Auth::validate($credentials)) {
            Audit::record('auth.login.failed', [
                'actor_label' => $this->email,
                'meta' => ['reason' => 'invalid_credentials'],
            ]);
            $this->refreshChallenge();
            $this->addError('email', __('auth.invalid_credentials'));
            $this->focusField('password');

            return null;
        }

        $user = Auth::getProvider()->retrieveByCredentials($credentials);

        if (! $user instanceof User) {
            $this->refreshChallenge();
            $this->addError('email', __('auth.invalid_credentials'));
            $this->focusField('password');

            return null;
        }

        // The platform (Bảo Sơn operator) plane is operator-only. A valid credential that is not a
        // platform operator (super_admin / support / billing) is refused right here — before any
        // session, 2FA email, or verification link — so a tenant user can never establish an
        // authenticated session on the operator host. The response is identical to a bad credential
        // (no operator-host user enumeration) and counts against the throttle so the operator login
        // cannot be probed. EnsurePlatformAccess stays the authoritative gate on protected routes.
        if (AdminPlane::isPlatform() && ! app(PlatformAccess::class)->isOperator($user)) {
            Audit::record('auth.login.platform_denied', [
                'actor_label' => $this->email,
                'meta' => ['user_id' => $user->getAuthIdentifier()],
            ]);
            $this->refreshChallenge();
            $this->addError('email', __('auth.invalid_credentials'));
            $this->focusField('password');

            return null;
        }

        // The other way round: a platform operator signs in on the console only. Off the console (a
        // website's own host, where a customer domain may ask no bot check) an operator's right password
        // is answered exactly like a wrong one — the same line, the same audit action, both counters kept
        // — so a website's sign-in page can neither be used to guess an operator's password nor
        // confirm one, and the console's check cannot be side-stepped. Equal timing rests on Argon2id's
        // cost: Auth::validate() keeps a wrong password inside a 200 ms Timebox but returns at once on a
        // right one. A verify at the configured cost (about 280 ms measured) already outlasts the box, so
        // a right and a wrong password both take one verify and differ only by the queries above (about
        // 1 ms). Lowering ARGON_* until a verify fits inside 200 ms would make an operator's right
        // password answer measurably faster here than a wrong one.
        if (! AdminPlane::isPlatform() && app(PlatformAccess::class)->isOperator($user)) {
            Audit::record('auth.login.failed', [
                'actor_label' => $this->email,
                'meta' => ['reason' => 'invalid_credentials'],
            ]);
            $this->refreshChallenge();
            $this->addError('email', __('auth.invalid_credentials'));
            $this->focusField('password');

            return null;
        }

        // Clear the per-email counter only now — AFTER the operator gate — so a valid credential that
        // is refused on the platform plane still accumulates the counter and locks out at the ceiling
        // identically to a wrong password (no throttle-timing oracle distinguishing a valid non-operator
        // from a bad password). The per-IP ceiling only gets this try's own count back.
        $ceilings->passed();

        // Email must be verified before an email+password login completes. Send a fresh verification
        // link, but cap it per hour (same anti email-bomb ceiling as the OTP send) so a valid
        // credential on an unverified address cannot flood the inbox.
        if (! $user->hasVerifiedEmail()) {
            SignInVerificationMail::send($user);
            $this->refreshChallenge();
            $this->addError('email', __('auth.email_unverified'));

            return null;
        }

        // Second factor is mandatory: the authenticator app when enrolled, otherwise a
        // one-time code emailed to the (verified) address. The user is NOT authenticated
        // here — Auth::login happens only after the challenge passes.
        PassedFirstStep::begin($user);
        SignInBotCheck::passed($check);

        if ($user->two_factor_confirmed_at !== null) {
            return $this->redirectRoute(AdminPlane::prefix().'.two-factor.challenge', navigate: false);
        }

        // Only (re)send a code when one isn't already outstanding — a valid credential check
        // must not flood the address with OTP emails (cost / nuisance vector). The existing
        // code stays usable; the cooldown bounds sends per identity regardless of source IP.
        // A member with a passkey for this host gets no mail yet: the next screen offers the
        // passkey first and sends the code when they ask for it (or their browser has no passkeys).
        if (! app(PasskeySignIn::class)->available($user) && app(EmailOtp::class)->canResend($user)) {
            $otp = app(EmailOtp::class);
            PassedFirstStep::holdCode($otp->send($user) ? 0 : $otp->opensAt($user));
        }

        return $this->redirectRoute(AdminPlane::prefix().'.otp.challenge', navigate: false);
    }

    public function render(): View
    {
        $view = view('admin::livewire.login', ['passkeyFirst' => app(PasskeyFirstSwitch::class)->on()]);
        $view->title(__('auth.welcome'));

        return $view;
    }
}
