<?php

declare(strict_types=1);

namespace App\Modules\Signup\Http\Controllers;

use App\Modules\Admin\Theme\AdminBrandColor;
use App\Modules\Billing\Support\TrialClaimKind;
use App\Modules\Billing\Support\TrialClaims;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use App\Modules\Signup\Support\DisposableEmail;
use App\Modules\Signup\Support\PendingSignup;
use App\Modules\Signup\Support\PendingSignups;
use App\Modules\Signup\Support\SignupRefusal;
use App\Modules\Signup\Support\SignupTurnstile;
use App\Modules\Tenancy\Support\ContactPhone;
use App\Modules\Tenancy\Support\EmailAddress;
use Closure;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * The customer sign-up pages on the sign-up host: step 1 «Tạo tài khoản» and step 2 «Xác minh
 * email» of the owner's sign-up board, drawn on the server (plain forms, post → redirect → get), so
 * they work under the host's strict content policy and with no script at all.
 *
 * The only state kept in the session is the opaque token of the sign-up waiting for its code
 * (PendingSignups holds the rest, in the shared cache), and, once its code is proved, the token of
 * the proved sign-up. Nothing is written to the database here: the account is made from a proved
 * sign-up by the step that follows (not built yet), which also refuses an address that got an
 * account in the meantime.
 *
 * What a new and an already-used email are answered at step 1 is the same (a code is mailed either
 * way), so the form tells nobody whether an address has an account. Only whoever proves the code —
 * the owner of the mailbox — learns it, at step 2.
 *
 * Every step that mails a code (step 1 and «Gửi lại mã») passes the bot check first, failing closed
 * (SignupTurnstile), and is counted per network address (PendingSignups).
 */
final readonly class SignupController
{
    /** The sign-up waiting for its code (a PendingSignups token). */
    public const string TOKEN = 'signup.token';

    /** A sign-up whose code was proved: the step that makes the account starts from it. */
    public const string VERIFIED = 'signup.verified';

    private const string TRIAL_USED = 'signup.trial_used';

    private const string EMAIL_TAKEN = 'signup.email_taken';

    private const string SENT = 'signup.sent';

    private const int MAX_NAME = 100;

    private const int MIN_PASSWORD = 10;

    private const int MAX_PASSWORD = 200;

    public function __construct(
        private PendingSignups $signups,
        private SignupTurnstile $turnstile,
        private DisposableEmail $disposable,
        private TrialClaims $claims,
    ) {}

    public function show(Request $request): View
    {
        $session = $request->session();

        $verified = $session->get(self::VERIFIED);
        $proved = is_string($verified) ? $this->signups->find($verified) : null;
        if ($proved !== null) {
            return $this->page('verify', ['masked' => self::mask($proved->email), 'proved' => true]);
        }

        $trialUsed = $session->get(self::TRIAL_USED);
        if (is_string($trialUsed)) {
            return $this->page('verify', ['masked' => $trialUsed, 'trialUsed' => true]);
        }

        $token = $session->get(self::TOKEN);
        $pending = is_string($token) ? $this->signups->find($token) : null;
        if (is_string($token) && $pending !== null) {
            $locked = $this->signups->lockedFor($token);

            return $this->page('verify', [
                'masked' => self::mask($pending->email),
                'resendIn' => $this->signups->resendIn($token),
                'lockedMinutes' => (int) ceil($locked / 60),
                'triesLeft' => $this->signups->triesLeft($token),
                'sent' => $session->get(self::SENT) === true,
            ]);
        }

        $gone = $token !== null;
        if ($gone) {
            $session->forget(self::TOKEN);
        }

        return $this->page('account', [
            'gone' => $gone,
            'emailTaken' => $session->get(self::EMAIL_TAKEN) === true,
        ]);
    }

    public function start(Request $request): RedirectResponse
    {
        $back = redirect()->route('signup.start')->withInput($request->only(['name', 'email', 'phone', 'terms', 'marketing']));

        $validator = Validator::make($request->all(), [
            'name' => ['bail', 'required', 'string', 'max:'.self::MAX_NAME],
            'email' => ['bail', 'required', 'string', 'max:254', $this->email()],
            'phone' => ['bail', 'required', 'string', 'max:40', $this->phone()],
            'password' => ['bail', 'required', 'string', 'min:'.self::MIN_PASSWORD, 'max:'.self::MAX_PASSWORD],
            'terms' => ['accepted'],
        ], [
            'name.required' => __('signup.page.error.name'),
            'name.max' => __('signup.page.error.name_long', ['max' => self::MAX_NAME]),
            'email.required' => __('signup.page.error.email'),
            'email.max' => __('signup.page.error.email'),
            'phone.required' => __('signup.page.error.phone'),
            'phone.max' => __('signup.page.error.phone'),
            'password.required' => __('signup.page.error.password', ['min' => self::MIN_PASSWORD]),
            'password.min' => __('signup.page.error.password', ['min' => self::MIN_PASSWORD]),
            'password.max' => __('signup.page.error.password_long', ['max' => self::MAX_PASSWORD]),
            'terms.accepted' => __('signup.page.error.terms'),
        ]);
        if ($validator->fails()) {
            return $back->withErrors($validator);
        }

        if (! $this->turnstile->passes(self::text($request, 'cf-turnstile-response'), $request->ip())) {
            return $back->withErrors(['form' => __('signup.page.error.bot')]);
        }

        $token = $this->signups->start(
            name: self::text($request, 'name'),
            email: self::text($request, 'email'),
            phone: self::text($request, 'phone'),
            password: self::text($request, 'password'),
            plan: null,
            cycle: null,
            termsVersion: Cast::string(config('signup.terms_version')),
            marketingOptIn: $request->boolean('marketing'),
            ip: (string) $request->ip(),
        );
        if ($token instanceof SignupRefusal) {
            return $back->withErrors(match ($token) {
                SignupRefusal::InvalidEmail => ['email' => __('signup.page.error.email')],
                SignupRefusal::InvalidPhone => ['phone' => __('signup.page.error.phone')],
                default => ['form' => __('signup.page.error.ip_limit')],
            });
        }

        $session = $request->session();
        $this->drop($session);
        $session->put(self::TOKEN, $token);

        return $this->afterSend($this->signups->sendCode($token, (string) $request->ip()), $session, resend: false);
    }

    public function verify(Request $request): RedirectResponse
    {
        $session = $request->session();
        $token = $session->get(self::TOKEN);
        if (! is_string($token)) {
            return $this->gone($session);
        }

        $digits = self::digits($request->input('code'));
        $back = redirect()->route('signup.start');
        // fewer than six digits is not a guess: it costs none of the five tries
        if (strlen($digits) !== 6) {
            return $back->withInput(['code' => $digits])->withErrors(['code' => __('signup.page.error.code_short')]);
        }

        $result = $this->signups->verify($token, $digits);

        if ($result instanceof SignupRefusal) {
            return match ($result) {
                SignupRefusal::Unknown => $this->gone($session),
                SignupRefusal::Locked => $back,
                SignupRefusal::WrongCode => $back->withInput(['code' => $digits])->withErrors([
                    'code' => __('signup.page.error.code_wrong', ['count' => $this->signups->triesLeft($token)]),
                ]),
                default => $back->withErrors(['code' => __('signup.page.error.code_unusable')]),
            };
        }

        // The mailbox is proved: a new session id from here on, so the session that started on this
        // page with someone else's id cannot carry the proved sign-up on.
        $session->forget(self::TOKEN);
        $session->regenerate();

        if (User::query()->where('email', $result->email)->exists()) {
            $this->signups->forget($token);
            $session->flash(self::EMAIL_TAKEN, true);

            return $back->withInput(self::formValues($result));
        }

        if ($this->claims->isClaimed(TrialClaimKind::Email, $result->email)) {
            $this->signups->forget($token);
            $session->flash(self::TRIAL_USED, self::mask($result->email));

            return $back;
        }

        $session->put(self::VERIFIED, $token);

        return $back;
    }

    public function resend(Request $request): RedirectResponse
    {
        $session = $request->session();
        $token = $session->get(self::TOKEN);
        if (! is_string($token) || $this->signups->find($token) === null) {
            return $this->gone($session);
        }

        if (! $this->turnstile->passes(self::text($request, 'cf-turnstile-response'), $request->ip())) {
            return redirect()->route('signup.start')->withErrors(['form' => __('signup.page.error.bot_resend')]);
        }

        return $this->afterSend($this->signups->sendCode($token, (string) $request->ip()), $session, resend: true);
    }

    /** «Đổi email»: drops the sign-up waiting for its code and goes back to step 1, filled in again. */
    public function changeEmail(Request $request): RedirectResponse
    {
        $session = $request->session();
        $token = $session->get(self::TOKEN);
        $pending = is_string($token) ? $this->signups->find($token) : null;
        if (is_string($token)) {
            $this->signups->forget($token);
        }
        $session->forget(self::TOKEN);

        $back = redirect()->route('signup.start');

        return $pending === null ? $back : $back->withInput(self::formValues($pending));
    }

    /** Where a request that mailed a code (or was refused one) goes: step 2, saying what happened. */
    private function afterSend(?SignupRefusal $refusal, Session $session, bool $resend): RedirectResponse
    {
        $back = redirect()->route('signup.start');

        return match ($refusal) {
            // step 2 itself says a code went out; only a new one is said again
            null => $resend ? tap($back, fn () => $session->flash(self::SENT, true)) : $back,
            // the wait shows on the page (resend timer, lock), and the code sent before still works
            SignupRefusal::ResendTooSoon, SignupRefusal::Locked => $back,
            SignupRefusal::DailyMailCap => $back->withErrors(['form' => __('signup.page.error.mail_cap')]),
            SignupRefusal::IpLimit => $back->withErrors(['form' => __('signup.page.error.ip_limit')]),
            default => $this->gone($session),
        };
    }

    /** The sign-up waiting for its code is gone (finished, or its hour ran out): start again. */
    private function gone(Session $session): RedirectResponse
    {
        $this->drop($session);

        return redirect()->route('signup.start')->withErrors(['form' => __('signup.page.error.gone')]);
    }

    private function drop(Session $session): void
    {
        $session->forget([self::TOKEN, self::VERIFIED]);
    }

    /**
     * @param  'account'|'verify'  $step
     * @param  array<string, mixed>  $values
     */
    private function page(string $step, array $values): View
    {
        return view($step === 'account' ? 'signup::account' : 'signup::verify', $values + [
            'brand' => Cast::string(config('admin.brand.name')),
            'brandTokens' => AdminBrandColor::cssVariables(config('admin.brand.color')),
            'turnstileKey' => $this->turnstile->active() ? Cast::string(config('services.turnstile.site_key')) : null,
            'signInUrl' => self::url('signup.sign_in_url'),
            'resetUrl' => self::url('signup.password_reset_url'),
            'termsUrl' => self::url('oauth.legal.terms_url'),
            'privacyUrl' => self::url('oauth.legal.privacy_url'),
        ]);
    }

    private function email(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $typed = Cast::string($value);
            if (EmailAddress::normalize($typed) === null) {
                $fail(__('signup.page.error.email'));
            } elseif ($this->disposable->matches($typed)) {
                $fail(__('signup.page.error.disposable'));
            }
        };
    }

    private function phone(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            if (ContactPhone::normalize(Cast::string($value)) === null) {
                $fail(__('signup.page.error.phone'));
            }
        };
    }

    /** @return array{name: string, email: string, phone: string, marketing: bool} */
    private static function formValues(PendingSignup $signup): array
    {
        return [
            'name' => $signup->name,
            'email' => $signup->email,
            'phone' => $signup->phone === null ? '' : ContactPhone::display($signup->phone),
            'marketing' => $signup->marketingOptIn,
        ];
    }

    /**
     * The address as step 2 shows it: the first two characters of the name part (one when it is that
     * short), then «•••», then the domain — "an•••@cokhitanphat.vn".
     */
    public static function mask(string $email): string
    {
        $at = strrpos($email, '@');
        if ($at === false) {
            return '•••';
        }
        $local = substr($email, 0, $at);
        $keep = mb_strlen($local) > 2 ? 2 : 1;

        return mb_substr($local, 0, $keep).'•••'.substr($email, $at);
    }

    /** The six boxes, or one pasted value: their digits, at most 6 of them (the store checks the rest). */
    private static function digits(mixed $code): string
    {
        $parts = is_array($code) ? $code : [$code];
        $text = '';
        foreach (array_slice($parts, 0, 6) as $part) {
            $text .= is_string($part) ? $part : '';
        }

        return substr((string) preg_replace('/\D/', '', $text), 0, 6);
    }

    private static function text(Request $request, string $key): string
    {
        $value = $request->input($key);

        return is_string($value) ? $value : '';
    }

    private static function url(string $key): ?string
    {
        $url = config($key);

        return is_string($url) && $url !== '' ? $url : null;
    }
}
