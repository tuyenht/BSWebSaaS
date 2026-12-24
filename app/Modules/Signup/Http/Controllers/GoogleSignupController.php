<?php

declare(strict_types=1);

namespace App\Modules\Signup\Http\Controllers;

use App\Modules\Admin\Support\SocialSignup;
use App\Modules\Billing\Support\TrialClaimKind;
use App\Modules\Billing\Support\TrialClaims;
use App\Modules\Identity\Models\SocialIdentity;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use App\Modules\Signup\Data\GoogleAccount;
use App\Modules\Signup\Support\DisposableEmail;
use App\Modules\Signup\Support\GoogleCards;
use App\Modules\Signup\Support\PendingSignups;
use App\Modules\Signup\Support\SignupRefusal;
use App\Modules\Tenancy\Support\EmailAddress;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Cookie;
use Throwable;

/**
 * «Tiếp tục với Google» at step 1 of the sign-up. Every address here answers with a redirect to the
 * sign-up page, which SignupController draws: the card «Hoàn tất đăng ký» (board 1h, 1i) or «Google chưa trả
 * về được» (1k).
 *
 * Which Google account and email a sign-up has comes from Google's answer kept on the server
 * (GoogleCards), never from a form. When Google runs the mailbox itself the email is proved and step 2
 * is passed; any other address gets a code like a typed one. The account is made at step 3 as for
 * everyone (CompleteSignup), and nobody is signed in here.
 *
 * Whether the email has an account is said on the way back only when Google runs the mailbox: whoever
 * holds it now asked. For any other address it is said once its code is proved, as for a typed one. A
 * Google account that is linked already is said at once: its holder asked.
 *
 * No bot check on this path: nothing is mailed to an address of the visitor's choosing, a person at
 * Google's screens stands in for it, and the limits per network address, per person and per minute are
 * those of the typed form. «Gửi lại mã» and «Đổi email» at step 2 keep theirs.
 */
final readonly class GoogleSignupController
{
    public function __construct(
        private SocialSignup $google,
        private GoogleCards $cards,
        private PendingSignups $signups,
        private DisposableEmail $disposable,
        private TrialClaims $claims,
    ) {}

    /** The button: to Google, unless this network started its sign-ups of the hour. */
    public function start(Request $request): RedirectResponse
    {
        if (! $this->signups->ipMayStart((string) $request->ip())) {
            return $this->page()->withErrors(['form' => __('signup.page.error.ip_limit')]);
        }

        return $this->google->begin($request) ?? $this->failed($request);
    }

    /**
     * Back from Google. The answer counts only in the browser that began, once. It gives the session a new
     * id: from here on it stands for the holder of that Google account, so a session someone else prepared
     * must not become it.
     */
    public function back(Request $request): RedirectResponse
    {
        ['answer' => $answer, 'cookie' => $cookie] = $this->google->take($request);
        $response = $answer === null ? $this->failed($request) : $this->received($request, $answer);

        return $cookie instanceof Cookie ? $response->withCookie($cookie) : $response;
    }

    /** «Tạo tài khoản» on the card. */
    public function complete(Request $request): RedirectResponse
    {
        $session = $request->session();
        $this->cards->resume($session);
        $card = $this->cards->current($session);
        if ($card === null) {
            // pressed twice: the first press's sign-up goes on. Otherwise the card's time ran out.
            $on = $session->has(SignupController::VERIFIED) || $session->has(SignupController::TOKEN) || $session->has(SignupWebsiteController::MADE);

            return $on ? $this->page() : $this->page()->withErrors(['form' => __('signup.page.error.gone')]);
        }

        $back = $this->page()->withInput(SignupController::kept($request, ['name', 'phone', 'terms', 'marketing']));
        $validator = Validator::make(
            $request->only(['name', 'phone', 'terms']),
            SignupController::personRules(),
            SignupController::personMessages(),
        );
        if ($validator->fails()) {
            return $back->withErrors($validator);
        }

        $ip = (string) $request->ip();
        if (! $this->signups->ipMayStart($ip) || (! $card->vouched && ! $this->signups->ipMayMail($ip))) {
            return $back->withErrors(['form' => __('signup.page.error.ip_limit')]);
        }

        $token = $this->signups->start(
            name: Cast::string($request->input('name')),
            email: $card->email,
            phone: Cast::string($request->input('phone')),
            password: null,
            plan: null,
            cycle: null,
            termsVersion: Cast::string(config('signup.terms_version')),
            marketingOptIn: $request->boolean('marketing'),
            ip: $ip,
            session: $session->getId(),
            google: $card,
        );
        if ($token instanceof SignupRefusal) {
            return $back->withErrors($token === SignupRefusal::InvalidPhone
                ? ['phone' => __('signup.page.error.phone')]
                : ['form' => __('signup.page.error.ip_limit')]);
        }

        // proved before the card is finished, so a second press that goes on from it finds the proof
        $proved = $this->signups->proveByGoogle($token, $session->getId());
        if (! $this->cards->finish($session, $token)) {
            // another press made its sign-up first: that one goes on
            $this->signups->forget($token);
            $this->cards->resume($session);

            return $this->page();
        }
        // step 3 for a proved one; else step 2, saying no code went out until one does
        $this->cards->resume($session);
        if ($proved) {
            return $this->page();
        }

        $refusal = $this->signups->sendCode($token, $ip);
        if ($refusal === null) {
            $session->forget(SignupController::UNSENT);
        }

        return $refusal === SignupRefusal::IpLimit
            ? $this->page()->withErrors(['form' => __('signup.page.error.ip_limit')])
            : $this->page();
    }

    /** «Dùng email khác»: the card is dropped and step 1 starts empty. */
    public function other(Request $request): RedirectResponse
    {
        $this->cards->drop($request->session());

        return $this->page();
    }

    /** @param  array{sub: string, email: string, name: string, vouched: bool}  $answer */
    private function received(Request $request, array $answer): RedirectResponse
    {
        $email = EmailAddress::normalize($answer['email']);
        if ($email === null || strlen($email) > 254) {
            return $this->failed($request);
        }
        $account = new GoogleAccount($answer['sub'], $email, $answer['vouched'], mb_substr(trim($answer['name']), 0, SignupController::MAX_NAME));

        try {
            $taken = SocialIdentity::query()->where('provider', SocialSignup::PROVIDER)->where('sub', $account->sub)->exists()
                || ($account->vouched && User::query()->where('email', $email)->exists());
            $trialUsed = ! $taken && $account->vouched && $this->claims->isClaimed(TrialClaimKind::Email, $email);
        } catch (Throwable $e) {
            // nothing is kept: the page offers Google again
            report($e);

            return $this->failed($request);
        }

        $session = $request->session();
        $session->regenerate(true);
        // whatever this browser was in the middle of gives way
        $this->cards->drop($session);
        $session->forget([SignupController::TOKEN, SignupController::VERIFIED, SignupController::UNSENT]);

        $typed = ['name' => $account->name, 'email' => $email];
        if ($taken) {
            $session->flash(SignupController::EMAIL_TAKEN, true);

            return $this->page()->withInput($typed);
        }
        if ($this->disposable->matches($email)) {
            return $this->page()->withInput($typed)->withErrors(['email' => __('signup.page.error.disposable')]);
        }
        if ($trialUsed) {
            $session->flash(SignupController::TRIAL_USED, SignupController::mask($email));
            $session->flash(SignupController::BY_GOOGLE, true);

            return $this->page();
        }
        $this->cards->open($session, $account);

        return $this->page();
    }

    private function failed(Request $request): RedirectResponse
    {
        $request->session()->flash(SignupController::GOOGLE_FAILED, true);

        return $this->page();
    }

    private function page(): RedirectResponse
    {
        return redirect()->route('signup.start', status: 303);
    }
}
