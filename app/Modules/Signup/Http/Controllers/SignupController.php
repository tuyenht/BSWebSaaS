<?php

declare(strict_types=1);

namespace App\Modules\Signup\Http\Controllers;

use App\Modules\Admin\Support\SignInRules;
use App\Modules\Admin\Support\Sites\SiteWizard;
use App\Modules\Admin\Support\SocialSignup;
use App\Modules\Admin\Theme\AdminBrandColor;
use App\Modules\Billing\Support\TrialClaimKind;
use App\Modules\Billing\Support\TrialClaims;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\NewPassword;
use App\Modules\Shared\Support\PlatformBrand;
use App\Modules\Shared\Support\SafeLink;
use App\Modules\Signup\Actions\ReopenSignup;
use App\Modules\Signup\Http\Middleware\GuardSignupHost;
use App\Modules\Signup\Support\DisposableEmail;
use App\Modules\Signup\Support\GoogleCards;
use App\Modules\Signup\Support\PendingSignup;
use App\Modules\Signup\Support\PendingSignups;
use App\Modules\Signup\Support\SignupMade;
use App\Modules\Signup\Support\SignupRefusal;
use App\Modules\Signup\Support\SignupTurnstile;
use App\Modules\Tenancy\Support\ContactPhone;
use App\Modules\Tenancy\Support\EmailAddress;
use Closure;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\HtmlString;
use Throwable;

/**
 * The customer sign-up pages on the sign-up host: step 1 «Tạo tài khoản», step 2 «Xác minh email»
 * and the form of step 3 «Website đầu tiên» of the owner's sign-up board, drawn on the server (plain
 * forms, post → redirect → get), so they work under the host's strict content policy and with no
 * script at all. Step 3 is sent to SignupWebsiteController, and once the account is made this
 * address leads to its progress (step 4).
 *
 * The only state kept in the session is the opaque token of the sign-up waiting for its code
 * (PendingSignups holds the rest, in the shared cache), and, once its code is proved, the token of
 * the proved sign-up. Nothing is written to the database here: the account is made from a proved
 * sign-up by the step that follows (SignupWebsiteController::complete, CompleteSignup), which also
 * refuses an address that got an account in the meantime.
 *
 * «Tiếp tục với Google» is GoogleSignupController's; its card, and why there is none
 * (GOOGLE_STOPPED), are drawn here.
 *
 * What a new and an already-used email are answered at step 1 is the same (a code is mailed either
 * way), so the form tells nobody whether an address has an account. Only whoever proves the code —
 * the owner of the mailbox — learns it, at step 2: they are told so, or, when the account's first website was
 * never opened, step 4 opens again for it (ReopenSignup): the password typed this time is the account's from
 * then on, and the rest that was typed is dropped. Unless the email was proved again since, elsewhere: then
 * they are told so too.
 *
 * Every step here that mails a code (step 1, «Gửi lại mã» and «Gửi mã tới email mới») passes the bot check
 * first, failing closed (SignupTurnstile); Google's card mails its first code without one
 * (GoogleSignupController says why). Each code, the card's included, is counted per network address
 * (PendingSignups), and every form post is throttled per network address (ThrottleSignupPosts) before any
 * of that runs.
 *
 * Pressing «Tiếp tục» twice, or going Back and sending the form again, within the resend wait goes on
 * with the sign-up whose code was mailed (the first form's details are kept, and step 2 says so),
 * because the second press mails no code. «Đổi email» opens a card in place of the code form
 * (?doi-email=1, a plain address: opening it and going back change nothing); once the new email passes
 * the checks of step 1 and a code is mailed there, the sign-up goes on under a new token. It says the same
 * for an email with an account as for any other, like step 1. The forms of step 2 carry the sign-up they were drawn for,
 * so a page left open in another tab cannot check, resend or drop a newer sign-up of the session.
 */
final readonly class SignupController
{
    /** The sign-up waiting for its code (a PendingSignups token). */
    public const string TOKEN = 'signup.token';

    /** A sign-up whose code was proved: the step that makes the account starts from it. */
    public const string VERIFIED = 'signup.verified';

    /** Flashed (the email, masked) when the proved email already had a website on the free trial. */
    public const string TRIAL_USED = 'signup.trial_used';

    /**
     * Flashed when the way through Google opened no card: why (a GOOGLE_* below) and, for the two that name
     * it, the email Google gave (array{why: string, email?: string}).
     */
    public const string GOOGLE_STOPPED = 'signup.google_stopped';

    /** The window was closed, or Google named no verified email (board 1k). */
    public const string GOOGLE_FAILED = 'failed';

    /** That Google account signs in to an account under another email (1l). Said on the way back from Google only. */
    public const string GOOGLE_LINKED = 'linked';

    /** The email has an account (1m). */
    public const string GOOGLE_TAKEN = 'taken';

    /** The platform's Google app is off, or Google did not answer (1o). */
    public const string GOOGLE_UNREADY = 'unready';

    /** The card's hour ran out (1p). */
    public const string GOOGLE_EXPIRED = 'expired';

    /** The email had its free trial (1q). */
    public const string GOOGLE_TRIAL = 'trial';

    /** Flashed when the proved email got an account meanwhile: step 1 says so (step 3 sets it too). */
    public const string EMAIL_TAKEN = 'signup.email_taken';

    private const string SENT = 'signup.sent';

    /** Step 1 sent again within the resend wait: the sign-up whose code was mailed goes on. */
    private const string KEPT = 'signup.kept';

    /** The sign-up (its token) that was started without a code: a limit refused one. */
    public const string UNSENT = 'signup.unsent';

    /** The field on step 2's forms naming the sign-up they were drawn for (formKey()). */
    public const string FORM_KEY = 'pending';

    /** On step 2's address: draw the «Đổi email» card in place of the code form. */
    public const string CHANGING = 'doi-email';

    public const int MAX_NAME = 100;

    private const int MAX_PASSWORD = 200;

    public function __construct(
        private PendingSignups $signups,
        private SignupTurnstile $turnstile,
        private DisposableEmail $disposable,
        private TrialClaims $claims,
        private SiteWizard $wizard,
        private GoogleCards $cards,
        private SocialSignup $google,
        private ReopenSignup $reopen,
        private SignInRules $signIn,
    ) {}

    public function show(Request $request): Response|RedirectResponse
    {
        $session = $request->session();
        $this->cards->resume($session);

        $verified = $session->get(self::VERIFIED);
        $proved = is_string($verified) ? $this->signups->find($verified) : null;
        if ($proved !== null) {
            return $this->page('website', ['types' => $this->wizard->types(), 'base' => SiteWizard::base()]);
        }

        // the account was made in this browser: its website's progress (a pair that no longer holds,
        // SignupMade::held(), is dropped, and the sign-up starts again)
        $made = SignupMade::read($session);
        if ($made !== null) {
            if (SignupMade::customerOf($made) !== null) {
                return redirect()->route('signup.progress', status: 303);
            }
            $session->forget(SignupMade::KEY);
        }

        $stopped = $session->get(self::GOOGLE_STOPPED);
        if (is_array($stopped)) {
            return $this->googleStopped($request, Cast::string($stopped['why'] ?? null), Cast::string($stopped['email'] ?? null));
        }

        $card = $this->cards->current($session);
        if ($card !== null) {
            return $this->page('google', ['account' => $card]);
        }

        $trialUsed = $session->get(self::TRIAL_USED);
        if (is_string($trialUsed)) {
            return $this->page('verify', ['masked' => $trialUsed, 'trialUsed' => true]);
        }

        $token = $this->current($session);
        $pending = is_string($token) ? $this->signups->find($token) : null;
        if (is_string($token) && $pending !== null) {
            $proved = $this->signups->proved($token) !== null;
            // the card shows the email in full, so never for a proved sign-up: a copy of the session from
            // before the renewal still names it
            if (! $proved && $request->query->has(self::CHANGING)) {
                return $this->page('change-email', ['current' => $pending->email, 'formKey' => self::formKey($token)]);
            }
            $locked = $this->signups->lockedFor($token);

            return $this->page('verify', [
                'masked' => self::mask($pending->email),
                'resendIn' => $this->signups->resendIn($token),
                'lockedMinutes' => (int) ceil($locked / 60),
                'triesLeft' => $this->signups->triesLeft($token),
                'proved' => $proved,
                // a proved sign-up needs no code any more
                'mailsUsedUp' => ! $proved && $this->signups->mailsUsedUp($token),
                'codeOut' => $this->signups->codeOut($token),
                'sent' => $session->get(self::SENT) === true,
                'kept' => $session->get(self::KEPT) === true,
                'unsent' => $session->get(self::UNSENT) === $token,
                'formKey' => self::formKey($token),
            ]);
        }

        $gone = $token !== null;
        if ($gone) {
            $session->forget(self::TOKEN);
        }
        if ($this->cards->ranOut($session) && ! $gone) {
            return $this->googleStopped($request, self::GOOGLE_EXPIRED);
        }

        return $this->page('account', [
            'gone' => $gone,
            'emailTaken' => $session->get(self::EMAIL_TAKEN) === true,
            'passwordMin' => $this->signIn->sharedPasswordMin(),
        ] + $this->googleButton($request));
    }

    /** The page that says why the way through Google opened no card, and what to do instead. */
    private function googleStopped(Request $request, string $why, string $email = ''): Response
    {
        $button = in_array($why, [self::GOOGLE_FAILED, self::GOOGLE_EXPIRED], true) ? $this->googleButton($request) : ['googleReady' => false];
        // «Hãy tiếp tục với Google lần nữa» only while the page can offer it
        if ($why === self::GOOGLE_EXPIRED && ! $button['googleReady']) {
            $why = self::GOOGLE_UNREADY;
        }

        return $this->page('google-stopped', ['why' => $why, 'email' => $email] + $button);
    }

    /**
     * Whether the page may offer Google. When it does, the page's content policy lets its form lead there
     * (GuardSignupHost); every other page of the host keeps the strict one.
     *
     * @return array{googleReady: bool}
     */
    private function googleButton(Request $request): array
    {
        $ready = $this->google->ready();
        if ($ready) {
            $request->attributes->set(GuardSignupHost::FORM_TARGETS, SocialSignup::formTargets());
        }

        return ['googleReady' => $ready];
    }

    /**
     * What every way to sign up asks of the person: a name, a phone and the terms.
     *
     * @return array<string, list<mixed>>
     */
    public static function personRules(): array
    {
        return [
            'name' => ['bail', 'required', 'string', 'max:'.self::MAX_NAME, self::name()],
            'phone' => ['bail', 'required', 'string', 'max:40', self::phone()],
            'terms' => ['accepted'],
        ];
    }

    /** @return array<string, string> */
    public static function personMessages(): array
    {
        return [
            'name.required' => __('signup.page.error.name'),
            'name.string' => __('signup.page.error.name'),
            'name.max' => __('signup.page.error.name_long', ['max' => self::MAX_NAME]),
            'phone.required' => __('signup.page.error.phone'),
            'phone.string' => __('signup.page.error.phone'),
            'phone.max' => __('signup.page.error.phone'),
            'terms.accepted' => __('signup.page.error.terms'),
        ];
    }

    public function start(Request $request): RedirectResponse
    {
        // the form of step 1 was chosen over a card left open in another tab
        $this->cards->drop($request->session());

        $min = $this->signIn->sharedPasswordMin();
        $validator = Validator::make($request->all(), self::personRules() + [
            'email' => ['bail', 'required', 'string', 'max:254', $this->email()],
            'password' => ['bail', 'required', 'string', 'min:'.$min, 'max:'.self::MAX_PASSWORD],
        ], self::personMessages() + [
            'email.required' => __('signup.page.error.email'),
            'email.max' => __('signup.page.error.email'),
            'password.required' => __('signup.page.error.password', ['min' => $min]),
            'password.min' => __('signup.page.error.password', ['min' => $min]),
            'password.max' => __('signup.page.error.password_long', ['max' => self::MAX_PASSWORD]),
        ]);
        if ($validator->fails()) {
            return self::backToForm($request)->withErrors($validator);
        }

        $ip = (string) $request->ip();
        // a network over its hourly caps is told so before Cloudflare is asked anything
        if (! $this->signups->ipMayStart($ip) || ! $this->signups->ipMayMail($ip)) {
            return self::backToForm($request)->withErrors(['form' => __('signup.page.error.ip_limit')]);
        }
        if (! $this->turnstile->passes(self::text($request, 'cf-turnstile-response'), $ip)) {
            return self::backToForm($request)->withErrors(['bot' => __('signup.page.error.bot')]);
        }
        // asked last: it calls an outside service, which nobody but a person may make this server do
        $leaked = NewPassword::leaked(self::text($request, 'password'));
        if ($leaked !== null) {
            return self::backToForm($request)->withErrors(['password' => $leaked]);
        }

        $session = $request->session();
        $token = $this->signups->start(
            name: self::text($request, 'name'),
            email: self::text($request, 'email'),
            phone: self::text($request, 'phone'),
            password: self::text($request, 'password'),
            plan: null,
            cycle: null,
            termsVersion: Cast::string(config('signup.terms_version')),
            marketingOptIn: $request->boolean('marketing'),
            ip: $ip,
            session: $session->getId(),
        );
        if ($token instanceof SignupRefusal) {
            return self::backToForm($request)->withErrors(match ($token) {
                SignupRefusal::InvalidEmail => ['email' => __('signup.page.error.email')],
                SignupRefusal::InvalidPhone => ['phone' => __('signup.page.error.phone')],
                default => ['form' => __('signup.page.error.ip_limit')],
            });
        }

        $refusal = $this->signups->sendCode($token, $ip);
        $this->drop($session);

        // No code went out because this person had one less than a minute ago. When this session
        // started that sign-up (a second press, Back and send again, another tab), it goes on, so the
        // code in the mail works; its details are the first form's, and step 2 says so.
        $kept = $refusal === SignupRefusal::ResendTooSoon ? $this->signups->sibling($token, $session->getId()) : null;
        if ($kept !== null) {
            $this->signups->forget($token);
            $session->put(self::TOKEN, $kept);
            $session->flash(self::KEPT, true);

            return redirect()->route('signup.start');
        }

        $session->put(self::TOKEN, $token);
        if ($refusal !== null) {
            // step 2 then says no code was sent, until «Gửi lại mã» mails one
            $session->put(self::UNSENT, $token);
        }

        return $this->afterSend($refusal, $session, resend: false);
    }

    public function verify(Request $request): RedirectResponse
    {
        $session = $request->session();
        $token = $this->held($session);
        if ($token === null) {
            return $this->gone($session);
        }
        if (! self::drawnFor($request, $token)) {
            return $this->stale();
        }

        $digits = self::digits($request->input('code'));
        $back = redirect()->route('signup.start');
        // fewer than six digits is not a guess: it costs none of the five tries
        if (strlen($digits) !== 6) {
            return $back->withInput(['code' => $digits])->withErrors(['code' => __('signup.page.error.code_short')]);
        }

        $result = $this->signups->verify($token, $digits);
        // The code was proved already. Only the session the proof was handed to goes on from it (pressed
        // again after a read below failed). Any other session holding this sign-up cannot be told from a
        // copy someone else holds of the session from before the renewal, so it loses the sign-up and
        // sets no cookie. Two real presses at once usually leave the browser on the second one's answer,
        // sent with the old id, so it starts again at step 1; the once-guard on the form
        // (resources/js/signup.js) keeps a second press from being sent.
        $proved = $result === SignupRefusal::Expired ? $this->signups->proved($token) : null;
        if ($proved !== null) {
            if (! $this->signups->holdsProof($token, $session->getId())) {
                return $this->gone($session);
            }
            $result = $proved;
        }

        if ($result instanceof SignupRefusal) {
            return match ($result) {
                SignupRefusal::Unknown => $this->over($session, $token),
                SignupRefusal::Locked => $back,
                SignupRefusal::WrongCode => $back->withInput(['code' => $digits])->withErrors([
                    'code' => __('signup.page.error.code_wrong', ['count' => $this->signups->triesLeft($token)]),
                ]),
                // a change of email running right now took the sign-up over: its page is drawn, for the new code
                default => $this->held($session) !== $token ? $this->over($session, $token)
                    // «Gửi lại mã» is not there once the five codes of the day are sent
                    : $back->withErrors(['code' => __($this->signups->mailsUsedUp($token) ? 'signup.page.error.code_unusable_last' : 'signup.page.error.code_unusable')]),
            };
        }

        // The mailbox is proved: a new session id from here on, the old one destroyed, and the proof handed
        // to the new id alone. A session that started on this page with someone else's id cannot carry
        // the proved sign-up on, even while the reads below fail (once proved, a code is no longer
        // checked). A request sent with the old id at the same moment may still save a copy of the old
        // session, sign-up and all, after this one destroyed it; that copy does not hold the proof, so
        // it goes on from nothing (above).
        $session->regenerate(true);
        $this->signups->holdProof($token, $session->getId());

        // Where the proved sign-up goes is read next. When a read fails (the database, or the
        // trial-claim key), the session still holds the sign-up and its proof is kept
        // (PendingSignups::proved), so pressing «Xác minh» again finishes it; nothing has to be redone.
        try {
            $taken = User::query()->where('email', $result->email)->exists();
            // when this code was mailed: before this press, and long before one that follows a failed read
            $provedAt = $this->signups->provedAt($token) ?? 0;
            $account = $taken ? $this->reopen->handle($result->email, ReopenSignup::BY_CODE, $provedAt, $result->password(), $result->google) : null;
            $trialUsed = ! $taken && $this->claims->isClaimed(TrialClaimKind::Email, $result->email);
        } catch (Throwable $e) {
            report($e);

            return $back->withInput(['code' => $digits])->withErrors(['code' => __('signup.page.error.check_failed')])->with('su_soft_error', true);
        }

        $session->forget([self::TOKEN, self::UNSENT]);

        if ($account !== null) {
            $this->signups->forget($token);
            $session->forget(self::VERIFIED);
            SignupMade::keepReturned($session, $account, $provedAt);

            return redirect()->route('signup.progress', status: 303);
        }

        if ($taken) {
            $this->signups->forget($token);
            $session->flash(self::EMAIL_TAKEN, true);

            return $back->withInput(self::formValues($result));
        }

        if ($trialUsed) {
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
        $token = $this->held($session);
        if ($token === null) {
            return $this->gone($session);
        }
        if ($this->signups->find($token) === null) {
            return $this->over($session, $token);
        }
        if (! self::drawnFor($request, $token)) {
            return $this->stale();
        }
        // the code was proved but the reads after it failed («check_failed»): no new code is needed,
        // and none can be sent; «Xác minh» again finishes the sign-up, so step 2 says so again
        if ($this->signups->proved($token) !== null) {
            return redirect()->route('signup.start')->withErrors(['code' => __('signup.page.error.check_failed')])->with('su_soft_error', true);
        }

        $ip = (string) $request->ip();
        if (! $this->signups->ipMayMail($ip)) {
            return redirect()->route('signup.start')->withErrors(['form' => __('signup.page.error.ip_limit')]);
        }
        if (! $this->turnstile->passes(self::text($request, 'cf-turnstile-response'), $ip)) {
            return redirect()->route('signup.start')->withErrors(['form' => __('signup.page.error.bot_resend')]);
        }

        $refusal = $this->signups->sendCode($token, $ip);

        return $refusal === SignupRefusal::Unknown ? $this->over($session, $token) : $this->afterSend($refusal, $session, resend: true);
    }

    /**
     * «Gửi mã tới email mới»: the sign-up goes on with the new email and a code mailed there; everything
     * else the person entered stays, the password included. Refused, the card is drawn again saying why,
     * and the sign-up and its code stay as they were. The email the sign-up already has is refused before
     * any limit or the bot check is spent on it: a new code there is what «Gửi lại mã» is for.
     *
     * A sign-up already proved is not changed: the session its proof was handed to (the reads after the
     * proof failed) drops it and goes back to step 1, filled in again.
     */
    public function changeEmail(Request $request): RedirectResponse
    {
        $session = $request->session();
        $typed = self::text($request, 'email');
        $token = $this->held($session);
        if ($token === null) {
            return $this->gone($session);
        }
        $step2 = redirect()->route('signup.start', status: 303);
        if (! self::drawnFor($request, $token)) {
            // pressed twice: the first press changed it, and its code is out
            return $this->changedTo($token, $typed) ? $step2 : $this->stale();
        }

        $proved = $this->signups->proved($token);
        if ($proved !== null) {
            // A copy of the session from before the renewal still names the sign-up, but must neither drop it
            // (the renewed session would lose step 3) nor read its details back.
            if (! $this->signups->holdsProof($token, $session->getId())) {
                return $this->gone($session);
            }
            $this->signups->forget($token);
            $session->forget([self::TOKEN, self::UNSENT]);

            return $step2->withInput(($typed === '' ? [] : self::kept($request, ['email'])) + self::formValues($proved));
        }
        $pending = $this->signups->find($token);
        if ($pending === null) {
            return $this->changedMeanwhile($session, $token, $typed) ?? $this->gone($session);
        }

        $validator = Validator::make(['email' => $request->input('email')], [
            'email' => ['bail', 'required', 'string', 'max:254', $this->email()],
        ], [
            'email.required' => __('signup.page.error.email'),
            'email.string' => __('signup.page.error.email'),
            'email.max' => __('signup.page.error.email'),
        ]);
        $card = redirect()->route('signup.start', [self::CHANGING => 1], 303)->withInput(self::kept($request, ['email']));
        if ($validator->fails()) {
            return $card->withErrors($validator);
        }
        if (EmailAddress::normalize($typed) === $pending->email) {
            return $card->withErrors(['email' => __('signup.page.error.change_same')]);
        }

        $ip = (string) $request->ip();
        if (! $this->signups->ipMayStart($ip) || ! $this->signups->ipMayMail($ip)) {
            return $card->withErrors(['form' => __('signup.page.error.ip_limit')]);
        }
        if (! $this->turnstile->passes(self::text($request, 'cf-turnstile-response'), $ip)) {
            // another press may have made this very change while this one's check was running; nothing is
            // sent or changed for this one
            $latest = $this->held($session);

            return $latest !== null && $this->changedTo($latest, $typed) ? $step2 : $card->withErrors(['bot' => __('signup.page.error.bot')]);
        }

        $next = $this->signups->changeEmail($token, $typed, $ip, $session->getId());
        if (is_string($next)) {
            $session->put(self::TOKEN, $next);
            $session->forget(self::UNSENT);

            return $step2;
        }

        // another press at the same moment changed it first: that one is this one's answer too
        return $this->changedMeanwhile($session, $token, $typed) ?? match ($next) {
            SignupRefusal::InvalidEmail => $card->withErrors(['email' => __('signup.page.error.email')]),
            SignupRefusal::ResendTooSoon => $card->withErrors(['email' => __('signup.page.error.change_wait')]),
            SignupRefusal::Locked => $card->withErrors(['email' => __('signup.page.error.change_locked', ['minutes' => PendingSignups::LOCK_MINUTES])]),
            SignupRefusal::DailyMailCap => $card->withErrors(['email' => __('signup.page.error.mail_cap', ['change' => __('signup.page.verify.change_email_inline')])]),
            SignupRefusal::IpLimit => $card->withErrors(['form' => __('signup.page.error.ip_limit')]),
            SignupRefusal::ChangeLimit => $card->withErrors(['form' => __('signup.page.error.change_limit', ['count' => PendingSignups::EMAIL_CHANGES])]),
            default => $this->gone($session),
        };
    }

    /**
     * «Đăng ký lại từ đầu»: the session's sign-up is dropped, its code and Google's card with it, and step 1
     * opens empty. Only what this session holds: another browser's sign-up for the same email goes on. No
     * account exists yet, so nothing is asked first; the limits (network, codes of the day, the lock) stay
     * as counted. A second press finds nothing left and lands on step 1 too.
     *
     * As with the other forms of step 2, one drawn for another sign-up drops nothing, and a proved sign-up is
     * dropped only by the session its proof was handed to: a copy of the session from before the renewal just
     * lets go of it. One that is at step 3 already goes on there.
     */
    public function restart(Request $request): RedirectResponse
    {
        $session = $request->session();
        $start = redirect()->route('signup.start', status: 303);
        // a card another press finished names a sign-up of this session too
        $this->cards->resume($session);
        $verified = $session->get(self::VERIFIED);
        if (is_string($verified) && $this->signups->find($verified) !== null) {
            return $start;
        }

        $token = $this->current($session);
        if ($token !== null && $this->signups->find($token) !== null) {
            if (! self::drawnFor($request, $token)) {
                return $this->stale();
            }
            if ($this->signups->proved($token) === null || $this->signups->holdsProof($token, $session->getId())) {
                $this->signups->forget($token);
            }
        } elseif (self::text($request, self::FORM_KEY) !== '' && $this->cards->current($session) !== null) {
            // the sign-up this form was drawn for is over, and Google has answered for a new one since
            return $start;
        }
        $this->cards->drop($session);
        $this->drop($session);

        return $start;
    }

    /**
     * The answer to a change of email that found the sign-up $token already changed by another request of
     * this browser: step 2 when it was changed to $typed, else the page drawn again. Null when it was not.
     */
    private function changedMeanwhile(Session $session, string $token, string $typed): ?RedirectResponse
    {
        $latest = $this->held($session);
        if ($latest === null || $latest === $token) {
            return null;
        }

        return $this->changedTo($latest, $typed) ? redirect()->route('signup.start', status: 303) : $this->stale();
    }

    /** Whether the session's sign-up is already the one $typed asks for, with its code out. */
    private function changedTo(string $token, string $typed): bool
    {
        $email = EmailAddress::normalize($typed);

        return $email !== null && $this->signups->find($token)?->email === $email && $this->signups->codeOut($token);
    }

    /** Where a request that mailed a code (or was refused one) goes: step 2, saying what happened. */
    private function afterSend(?SignupRefusal $refusal, Session $session, bool $resend): RedirectResponse
    {
        $back = redirect()->route('signup.start');

        return match ($refusal) {
            // step 2 itself says a code went out; only a new one is said again
            null => $resend ? tap($back, function () use ($session): void {
                $session->forget(self::UNSENT);
                $session->flash(self::SENT, true);
            }) : $back,
            // the wait shows on the page (resend timer, lock), and the code sent before still works
            // (so do the five codes of the day)
            SignupRefusal::ResendTooSoon, SignupRefusal::Locked, SignupRefusal::DailyMailCap => $back,
            SignupRefusal::IpLimit => $back->withErrors(['form' => __('signup.page.error.ip_limit')]),
            default => $this->gone($session),
        };
    }

    /**
     * The sign-up $token ended while a request for it was running. When another request of this browser
     * changed its email, it goes on as the sign-up that change made: the page is drawn again for that one,
     * and nothing is dropped. Otherwise it is gone.
     */
    private function over(Session $session, string $token): RedirectResponse
    {
        $latest = $this->held($session);

        return $latest !== null && $latest !== $token ? $this->stale() : $this->gone($session);
    }

    /**
     * The sign-up waiting for its code is gone (finished, or its hour ran out): start again. A sign-up
     * already proved in this session stays as it is: a step-2 form sent again after the proof (Back,
     * a second press) lands on it, not on step 1.
     *
     * A session with no sign-up at all is most often the late second press of «Xác minh», sent with
     * the session id the first press replaced. This answer leaves the browser's session cookie alone
     * (GuardSignupHost sends none back on a post that kept its id), so the page it leads to is read
     * with the newer cookie: the proved sign-up, or this message when there really is none.
     */
    private function gone(Session $session): RedirectResponse
    {
        $back = redirect()->route('signup.start', status: 303);
        $verified = $session->get(self::VERIFIED);
        if (is_string($verified) && $this->signups->find($verified) !== null) {
            $session->forget([self::TOKEN, self::UNSENT]);

            return $back;
        }
        $this->drop($session);

        return $back->withErrors(['form' => __('signup.page.error.gone')]);
    }

    /**
     * Step 1 drawn again with what was typed (never the password). Only text is kept: a field sent as
     * a list (name[]=…) is refused by the rules and must not reach the page, where it cannot be drawn.
     */
    private static function backToForm(Request $request): RedirectResponse
    {
        $typed = self::kept($request, ['name', 'email', 'phone', 'terms', 'marketing']);

        return redirect()->route('signup.start')->withInput($typed);
    }

    /** A step-2 form drawn for another sign-up than the session's (a tab left open): drawn again, untouched. */
    private function stale(): RedirectResponse
    {
        return redirect()->route('signup.start')->withErrors(['form' => __('signup.page.error.stale')]);
    }

    private function drop(Session $session): void
    {
        $session->forget([self::TOKEN, self::VERIFIED, self::UNSENT]);
    }

    /**
     * The session's sign-up waiting for its code, or, when that one has no code out and was not proved,
     * the sign-up of the same person from this session that holds the mailed code (two presses of
     * «Tiếp tục» whose answers came back in the other order).
     */
    private function current(Session $session): ?string
    {
        $token = $this->held($session);
        if ($token === null) {
            return null;
        }
        $kept = $this->signups->sibling($token, $session->getId());
        if ($kept === null) {
            return $token;
        }
        $this->signups->forget($token);
        $session->put(self::TOKEN, $kept);
        $session->forget(self::UNSENT);

        return $kept;
    }

    /**
     * The token of the session's sign-up waiting for its code. When its email was changed by a request
     * this session's copy did not see (two presses at once), the sign-up it goes on as; when that change
     * came to nothing (its code could not be mailed), the sign-up it came from.
     */
    private function held(Session $session): ?string
    {
        $token = $session->get(self::TOKEN);
        if (! is_string($token)) {
            return null;
        }
        $latest = $this->signups->latest($token, $session->getId());
        if ($latest !== $token) {
            $session->put(self::TOKEN, $latest);
            $session->forget(self::UNSENT);
        }

        return $latest;
    }

    /** What step 2's forms carry to name their sign-up: a short hash of its token, never the token. */
    public static function formKey(string $token): string
    {
        return substr(hash('sha256', 'signup-form|'.$token), 0, 20);
    }

    private static function drawnFor(Request $request, string $token): bool
    {
        return hash_equals(self::formKey($token), self::text($request, self::FORM_KEY));
    }

    /**
     * A page of steps 1 to 3. It may show what was typed (the email, after an error) or the email masked,
     * so no browser or cache keeps it.
     *
     * @param  'account'|'google'|'google-stopped'|'verify'|'change-email'|'website'  $step
     * @param  array<string, mixed>  $values
     */
    private function page(string $step, array $values): Response
    {
        $page = response()->view('signup::'.$step, $values + [
            'brand' => app(PlatformBrand::class)->name(),
            'brandTokens' => AdminBrandColor::cssVariables(app(PlatformBrand::class)->color()),
            'turnstileKey' => $this->turnstile->active() ? Cast::string(config('services.turnstile.site_key')) : null,
            'signInUrl' => self::url('signup.sign_in_url'),
            'resetUrl' => self::url('signup.password_reset_url'),
            'termsUrl' => self::url('oauth.legal.terms_url'),
            'privacyUrl' => self::url('oauth.legal.privacy_url'),
        ]);
        $page->headers->set('Cache-Control', 'no-store, private');

        return $page;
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

    /**
     * A person's name: words of letters (any script, with their accents), each may end in a dot, with
     * spaces between them, and inside a word an apostrophe (' ’ ‘), a hyphen or en dash (- –) or a
     * middle dot (· ・, as in Chinese and Japanese renderings of foreign names). No digits, markup,
     * control or invisible characters, and nothing shaped like a web or email address ("an.vn",
     * "a@b"), which mail apps turn into links.
     */
    private static function name(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            // A word starts with a letter and its last letter may carry marks (Vietnamese typed as base
            // letters and marks ends in one: "Ha\u{0300}"); a mark is never a word on its own.
            $letter = '\p{L}\p{M}*';
            $word = $letter.'(?:[\p{L}\p{M}\'\x{2019}\x{2018}\x{2013}\x{00B7}\x{30FB}-]*'.$letter.')?\.?';
            // Hangul fillers, the variation selectors FE00–FE0F, the combining grapheme joiner, the Khmer
            // inherent vowels and the Braille blank print as nothing. The Mongolian vowel separator
            // (180E, a space to the pattern) and the ideographic variation selectors (E0100–E01EF) are
            // real spelling, in traditional Mongolian and in Japanese names, and stay allowed.
            $blank = '/[\x{115F}\x{1160}\x{3164}\x{FFA0}\x{FE00}-\x{FE0F}\x{034F}\x{17B4}\x{17B5}\x{2800}]/u';
            $name = Cast::string($value);
            if (preg_match($blank, $name) === 1 || preg_match('/\A'.$word.'(?:\h+'.$word.')*\z/u', $name) !== 1) {
                $fail(__('signup.page.error.name_chars'));
            }
        };
    }

    private static function phone(): Closure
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

    /**
     * The typed values that go back into a sign-up form after a refusal: these fields only, text only, each cut to
     * $max characters (twice the longest of the sign-up fields unless the form says otherwise).
     *
     * @param  list<string>  $keys
     * @return array<string, string>
     */
    public static function kept(Request $request, array $keys, int $max = 508): array
    {
        $kept = [];
        foreach ($keys as $key) {
            $value = $request->input($key);
            if (is_string($value)) {
                $kept[$key] = mb_substr($value, 0, $max);
            }
        }

        return $kept;
    }

    /**
     * A message as a page draws it: escaped, and where it names «gọi hỗ trợ» (:support), a link that calls
     * the support phone, or the words alone when none is set.
     */
    public static function withSupport(string $message): HtmlString
    {
        $words = e(Cast::string(__('signup.page.support_call')));
        $tel = SafeLink::tel(config('signup.support_phone'));

        return new HtmlString(str_replace(':support', $tel === null ? $words : '<a class="su-lk" href="'.e($tel).'">'.$words.'</a>', e($message)));
    }

    /**
     * A link from the settings, only when it is a web address (http or https, with a host); anything
     * else (blank, `javascript:`, no scheme, a path) is null, and the words show without a link.
     */
    public static function url(string $key): ?string
    {
        return SafeLink::web(config($key));
    }
}
