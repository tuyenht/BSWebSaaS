<?php

namespace App\Modules\Admin\Livewire;

use App\Modules\Admin\Livewire\Concerns\FocusesAuthField;
use App\Modules\Admin\Livewire\Concerns\SwitchesLocale;
use App\Modules\Admin\Support\AccountHostMissing;
use App\Modules\Admin\Support\AdminPlane;
use App\Modules\Admin\Support\EmailOtp;
use App\Modules\Admin\Support\LoginTurnstile;
use App\Modules\Admin\Support\PassedFirstStep;
use App\Modules\Admin\Support\PasskeySignIn;
use App\Modules\Admin\Support\SignInBotCheck;
use App\Modules\Admin\Support\TenantMailer;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\ClientAddress;
use App\Modules\Shared\Support\TurnstileVerifier;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Tenant admin login (session). Authenticates the global user against the peppered
 * Argon2id hasher; per-site authority is enforced downstream by EntryPolicy. Failed
 * attempts are rate-limited per email+IP to blunt brute-force / credential stuffing.
 * The second step is mandatory for every account (see the 2FA branch below).
 */
#[Layout('admin::layouts.auth')]
final class Login extends Component
{
    use FocusesAuthField;
    use SwitchesLocale;

    private const int MAX_ATTEMPTS = 5;         // per email+IP — targeted brute force

    private const int MAX_IP_ATTEMPTS = 30;     // failed attempts per IP across all emails — blunts spraying

    private const int DECAY_SECONDS = 60;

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

        $ip = (string) request()->ip();
        $key = 'admin-login:'.sha1(Str::lower($this->email).'|'.ClientAddress::bucket($ip));
        $ipKey = 'admin-login-ip:'.sha1(ClientAddress::bucket($ip));

        // A cheap local look before anything leaves the server: when either ceiling below is already
        // used up, this try would be refused there anyway, so it is refused here, the same way, without
        // asking Cloudflare (a flood of tries from one address must not hold workers on remote calls).
        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS) || RateLimiter::tooManyAttempts($ipKey, self::MAX_IP_ATTEMPTS)) {
            return $this->throttled(max(1, RateLimiter::availableIn($key), RateLimiter::availableIn($ipKey)));
        }

        $check = SignInBotCheck::observe($this->botCheck); // counted, never decides

        // Bot challenge next: a missing/failed Turnstile never reaches the credential check. Active
        // only when the CF keys are configured, the operator's system-wide toggle is on, and this host
        // is one the platform's widget serves (LoginTurnstile::active) — the widget renders on the same
        // signal, so login is never gated by a challenge the user cannot see. The token must have been
        // solved on this very host. Fail-open on a Cloudflare OUTAGE (not a bad token) so a CF blip
        // can't lock out every admin — password + 2FA + the per-IP throttle still gate.
        $turnstile = app(TurnstileVerifier::class);
        if (LoginTurnstile::active()
            && ! $turnstile->verify($this->turnstileToken, $ip, failOpenOnTransportError: true, hostname: LoginTurnstile::host())) {
            // An empty token means the page sent before the check answered; a refused one, Cloudflare said
            // no. Read it before refreshChallenge() clears it.
            $token = $this->turnstileToken === '' ? 'missing' : 'refused';
            $this->refreshChallenge();
            Audit::record('auth.login.captcha_failed', ['actor_label' => $this->email, 'meta' => ['token' => $token]]);
            $this->addError('email', __('auth.captcha_failed'));

            return null;
        }

        // Two ceilings: MAX_ATTEMPTS per email+IP (targeted) and MAX_IP_ATTEMPTS failed attempts per IP
        // across every email (spraying). Whichever trips first blocks the attempt. Each try is counted
        // before its password is checked (an atomic increment), so tries sent side by side get no more
        // checks between them than the ceilings allow. Only wrong passwords stay counted: a try refused
        // here was never checked, so the other ceiling gives it back, and a right password clears the
        // per-email count and gives its per-IP count back below.
        $overEmail = RateLimiter::hit($key, self::DECAY_SECONDS) > self::MAX_ATTEMPTS;
        $overIp = ! $overEmail && RateLimiter::hit($ipKey, self::DECAY_SECONDS) > self::MAX_IP_ATTEMPTS;
        // the window this try was counted in (its end, to the second), so a give-back below lands only there
        $ipWindowEnd = now()->getTimestamp() + RateLimiter::availableIn($ipKey);
        if ($overEmail || $overIp) {
            if ($overIp) {
                RateLimiter::decrement($key, self::DECAY_SECONDS);
            }

            return $this->throttled(max(1, RateLimiter::availableIn($key), RateLimiter::availableIn($ipKey)));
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
        // is refused on the platform plane still accumulates the counter and locks out at MAX_ATTEMPTS
        // identically to a wrong password (no throttle-timing oracle distinguishing a valid non-operator
        // from a bad password). The per-IP spray ceiling is never cleared — an attacker holding one
        // valid credential must not reset it between sprays; it decays on its own. It counts failures
        // only, so this try's own count (taken before the check) is given back — and only into the window
        // it was counted in: one that ran out or started over meanwhile has nothing of this try's to give.
        RateLimiter::clear($key);
        $sameWindow = now()->getTimestamp() + RateLimiter::availableIn($ipKey) === $ipWindowEnd;
        if ($sameWindow && Cast::int(RateLimiter::attempts($ipKey)) > 0) {
            RateLimiter::decrement($ipKey, self::DECAY_SECONDS);
        }

        // Email must be verified before an email+password login completes. Send a fresh verification
        // link, but cap it per hour (same anti email-bomb ceiling as the OTP send) so a valid
        // credential on an unverified address cannot flood the inbox.
        if (! $user->hasVerifiedEmail()) {
            $verifyKey = 'email-verify-send:'.Cast::int($user->getAuthIdentifier());
            if (! RateLimiter::tooManyAttempts($verifyKey, 6)) {
                RateLimiter::hit($verifyKey, 3600);
                app(TenantMailer::class)->applyPlatform();
                try {
                    $user->sendEmailVerificationNotification();
                } catch (AccountHostMissing) {
                    // No safe host for the link (logged where it was refused): the usual line below.
                }
            }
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
        $view = view('admin::livewire.login');
        $view->title(__('auth.welcome'));

        return $view;
    }
}
