<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Identity\Models\User;
use App\Modules\Identity\Passkeys\PasskeyCheck;
use App\Modules\Identity\Passkeys\PasskeyService;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Support\PlatformAccess;

/**
 * Step two of sign-in passed with a passkey instead of a typed code: one more way through the same
 * step, never a way around it. Login has already checked the password (or Google/Facebook) and the
 * member waits (PassedFirstStep); they are authenticated here only after one of THEIR passkeys for
 * THIS host signed the challenge this session was given.
 *
 * The guards are the app-code challenge's (TwoFactorChallenge::verify), kept in step with it:
 * - no staged member → back to sign-in;
 * - on the console, a member who is not platform staff is never signed in;
 * - each try is counted in SecondFactorGuesses BEFORE it is checked (one budget shared with app and
 *   recovery codes; an emailed code keeps its own count, and a passkey cannot be guessed), and a
 *   lock is on record;
 * - on success (SignInFinish): the count is cleared, the session id renewed, and `auth.login.succeeded` is
 *   recorded with factor `passkey` (and the Google/Facebook provider when that was step one);
 * - a passkey whose device checked the person may replace the password from then on (PasskeyService::verify()), and
 *   the member is told the first time (AccountPasskeys::tellSignsInAlone()); in a support session it passes and
 *   gains nothing, as the ways to sign in are never changed there;
 * - every refusal reads the same, except a passkey no member holds on this host (Unknown), which
 *   the browser may be told to forget; that try is counted like any other.
 *
 * Called by both second-step screens (Livewire\Concerns\PasskeySecondStep).
 */
final readonly class PasskeySignIn
{
    public function __construct(private PasskeyService $passkeys) {}

    /**
     * Whether $user, about to be staged at step two on this host, will be offered a passkey there:
     * they hold one for this host, and on the console they are platform staff. Step one sends no
     * emailed code then; the member asks for one on the emailed-code screen.
     */
    public function available(User $user): bool
    {
        if (AdminPlane::isPlatform() && ! app(PlatformAccess::class)->isOperator($user)) {
            return false;
        }

        return $this->passkeys->has($user, request()->getHost());
    }

    /**
     * The options for navigator.credentials.get(), or null when nobody is staged, they are not
     * staff on the console, or they hold no passkey here (no list of passkeys is handed out then).
     */
    public function options(): ?string
    {
        $user = PassedFirstStep::member();
        if ($user === null || (AdminPlane::isPlatform() && ! app(PlatformAccess::class)->isOperator($user))) {
            return null;
        }

        return $this->passkeys->assertionOptions($user, request()->getHost());
    }

    public function attempt(string $response): PasskeySignInResult
    {
        $user = PassedFirstStep::member();
        if ($user === null) {
            return PasskeySignInResult::NotStaged;
        }

        if (AdminPlane::isPlatform() && ! app(PlatformAccess::class)->isOperator($user)) {
            PassedFirstStep::end();

            return PasskeySignInResult::NotStaged;
        }

        if (! SecondFactorGuesses::take($user)) {
            SecondFactorGuesses::recordLocked($user, 'passkey');

            return PasskeySignInResult::Locked;
        }

        $proof = $this->passkeys->verify($user, request()->getHost(), $response, mayGain: ! app(SupportSession::class)->active());
        if ($proof->check !== PasskeyCheck::Passed) {
            return $proof->check === PasskeyCheck::Unknown ? PasskeySignInResult::Unknown : PasskeySignInResult::Refused;
        }
        if ($proof->raised !== null) {
            app(AccountPasskeys::class)->tellSignsInAlone($user, $proof->raised);
        }

        SignInFinish::complete($user, 'passkey');

        return PasskeySignInResult::SignedIn;
    }

    /**
     * The credential id (base64url) of an answer attempt() called Unknown, for the browser's
     * signalUnknownCredential(); read from the same answer, nothing is kept between requests.
     */
    public function unknownCredentialId(string $response): ?string
    {
        return $this->passkeys->credentialIdOf($response);
    }
}
