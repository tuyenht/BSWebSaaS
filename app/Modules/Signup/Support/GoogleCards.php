<?php

declare(strict_types=1);

namespace App\Modules\Signup\Support;

use App\Modules\Signup\Data\GoogleAccount;
use App\Modules\Signup\Http\Controllers\SignupController;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Crypt;

/**
 * Google's answer while the person fills in the card «Hoàn tất đăng ký»: kept in the sign-up store for
 * MINUTES, found by an opaque random token the session holds. The page only shows it; what the card
 * posts never says which Google account or email it is.
 *
 * One answer makes one sign-up: finish() claims it with an atomic add that also names the sign-up made, so
 * of two presses of «Tạo tài khoản» one wins and the other goes on with the winner's (resume()).
 */
final readonly class GoogleCards
{
    /** The session's card (a token). */
    public const string KEY = 'signup.google';

    public const int MINUTES = 60;

    public function __construct(private PendingSignups $signups) {}

    public function open(Session $session, GoogleAccount $account): void
    {
        $token = bin2hex(random_bytes(20));
        SignupStore::repository()->put($this->key($token), $account->toArray(), now()->addMinutes(self::MINUTES));
        $session->put(self::KEY, $token);
    }

    /** The card open in this session; null when there is none, its time ran out or it was finished. */
    public function current(Session $session): ?GoogleAccount
    {
        $token = $session->get(self::KEY);
        if (! is_string($token) || $this->next($token) !== null) {
            return null;
        }

        return GoogleAccount::fromArray(SignupStore::repository()->get($this->key($token)));
    }

    /** Whether the card this session names ran out of time without being finished; told once, then forgotten. */
    public function ranOut(Session $session): bool
    {
        $token = $session->get(self::KEY);
        if (! is_string($token) || $this->next($token) !== null || $this->current($session) !== null) {
            return false;
        }
        $this->drop($session);

        return true;
    }

    public function drop(Session $session): void
    {
        $token = $session->pull(self::KEY);
        if (is_string($token)) {
            SignupStore::repository()->forget($this->key($token));
        }
    }

    /**
     * The card became the sign-up $signup. False when another press made one first: this one's is not to
     * be used.
     */
    public function finish(Session $session, string $signup): bool
    {
        $token = $session->get(self::KEY);

        return is_string($token)
            && SignupStore::repository()->add($this->doneKey($token), Crypt::encryptString($signup), now()->addMinutes(self::MINUTES));
    }

    /**
     * The session still names a card a press of it already finished: it goes on as the sign-up that press
     * made. At step 3 when that one is proved and the proof is this session's, else at step 2.
     */
    public function resume(Session $session): void
    {
        $token = $session->get(self::KEY);
        $signup = is_string($token) ? $this->next($token) : null;
        if (! is_string($token) || $signup === null) {
            return;
        }
        $this->drop($session);

        if ($this->signups->proved($signup) !== null) {
            if ($this->signups->holdsProof($signup, $session->getId())) {
                $session->put(SignupController::VERIFIED, $signup);
            }

            return;
        }
        if ($this->signups->find($signup) !== null) {
            $session->put(SignupController::TOKEN, $signup);
            if (! $this->signups->codeOut($signup)) {
                $session->put(SignupController::UNSENT, $signup);
            }
        }
    }

    private function next(string $token): ?string
    {
        $made = SignupStore::repository()->get($this->doneKey($token));
        try {
            return is_string($made) ? Crypt::decryptString($made) : null;
        } catch (DecryptException) {
            return null;
        }
    }

    private function key(string $token): string
    {
        return 'signup:google:'.hash('sha256', $token);
    }

    private function doneKey(string $token): string
    {
        return 'signup:google-done:'.hash('sha256', $token);
    }
}
