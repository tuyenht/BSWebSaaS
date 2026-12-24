<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Concerns;

use App\Modules\Admin\Errors\AdminErrorPages;
use App\Modules\Admin\Support\LoginTurnstile;
use App\Modules\Admin\Support\PasskeyFirstOutcome;
use App\Modules\Admin\Support\PasskeyFirstResult;
use App\Modules\Admin\Support\PasskeyFirstSignIn;
use App\Modules\Admin\Support\PasskeyFirstSwitch;
use App\Modules\Admin\Support\SignInCeilings;
use App\Modules\Audit\Facades\Audit;
use Illuminate\Support\Facades\Auth;

/**
 * The sign-in page's two calls for a passkey instead of the password (PasskeyFirstSignIn). Each answers
 * the browser with a PasskeyFirstOutcome and draws nothing: admin-passkey-first.js shows the line that
 * goes with it (partials/passkey-first-lines). Both ask the
 * switch (PasskeyFirstSwitch) themselves, and refuse before anything else while it is off.
 *
 * The answer goes through the password form's gates in its order: a look at both ceilings, the bot
 * check, then the try is counted before the passkey is checked. Only a try whose challenge is still good
 * is counted, and it takes that challenge first: with no challenge nothing can be checked, and of two
 * requests with the same one a single one gets to the check, counted. A session somebody is signed in on
 * is refused by both calls, uncounted: this way never puts another member in their place. The email
 * counted is the one kept with the challenge, never one sent along with the answer.
 */
trait PasskeyInsteadOfPassword
{
    /** Clears the spent bot check and asks the page for a fresh one (see Login). */
    abstract private function refreshChallenge(): void;

    /**
     * The options for navigator.credentials.get(). $email is what was typed, or null when the browser
     * offers its passkeys by itself. A text that is no email address reads as an ordinary refusal. No
     * passkey is checked here, so nothing is counted; used-up ceilings refuse it, off the record.
     *
     * @return array{result: string, options?: string, seconds?: int, rpId?: string, credentialId?: string}
     */
    public function passkeyFirstOptions(?string $email = null): array
    {
        $this->skipRender();
        if (! app(PasskeyFirstSwitch::class)->on()) {
            return (new PasskeyFirstOutcome(PasskeyFirstResult::SwitchedOff))->toArray();
        }

        if (Auth::check()) {
            return (new PasskeyFirstOutcome(PasskeyFirstResult::Refused))->toArray();
        }
        $email = trim((string) $email);
        if ($email !== '' && validator(['email' => $email], ['email' => 'email|max:255'])->fails()) {
            return (new PasskeyFirstOutcome(PasskeyFirstResult::Refused))->toArray();
        }
        $email = $email === '' ? null : $email;
        $wait = (new SignInCeilings($email))->usedUp();
        if ($wait !== null) {
            return (new PasskeyFirstOutcome(PasskeyFirstResult::TooManyTries, seconds: $wait))->toArray();
        }

        return (new PasskeyFirstOutcome(PasskeyFirstResult::Ready, options: app(PasskeyFirstSignIn::class)->options($email)))->toArray();
    }

    /**
     * The browser's answer (JSON). Signed in: the page goes where a right code would send it.
     *
     * @return array{result: string, options?: string, seconds?: int, rpId?: string, credentialId?: string}
     */
    public function passkeyFirstVerify(string $response): array
    {
        $this->skipRender();
        if (! app(PasskeyFirstSwitch::class)->on()) {
            return (new PasskeyFirstOutcome(PasskeyFirstResult::SwitchedOff))->toArray();
        }

        $outcome = $this->passkeyFirstOutcome($response);
        if ($outcome->result === PasskeyFirstResult::SignedIn) {
            $this->redirectIntended(AdminErrorPages::home(), navigate: false);
        } else {
            $this->refreshChallenge();
        }

        return $outcome->toArray();
    }

    private function passkeyFirstOutcome(string $response): PasskeyFirstOutcome
    {
        if (Auth::check()) {
            return new PasskeyFirstOutcome(PasskeyFirstResult::Refused);
        }

        $signIn = app(PasskeyFirstSignIn::class);
        $email = $signIn->typedEmail();
        $ceilings = new SignInCeilings($email);

        $wait = $ceilings->usedUp();
        if ($wait === null) {
            if (! LoginTurnstile::passes($this->turnstileToken, $email)) {
                return new PasskeyFirstOutcome(PasskeyFirstResult::BotCheck);
            }
            $challenge = $signIn->takeChallenge();
            if ($challenge === null) {
                return new PasskeyFirstOutcome(PasskeyFirstResult::Expired);
            }
            $wait = $ceilings->take();
            if ($wait === null) {
                return $signIn->attempt($challenge, $response, $email, $ceilings);
            }
        }
        Audit::record('auth.login.throttled', ['actor_label' => $email, 'meta' => ['available_in' => $wait]]);

        return new PasskeyFirstOutcome(PasskeyFirstResult::TooManyTries, seconds: $wait);
    }
}
