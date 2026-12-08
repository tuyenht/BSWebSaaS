<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Passkeys\PasskeyCheck;
use App\Modules\Identity\Passkeys\PasskeyService;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Support\Cast;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Step two of sign-in passed with a passkey instead of a typed code: one more way through the same
 * step, never a way around it. Login has already checked the password (or Google/Facebook) and
 * staged `2fa.user_id`; the member is authenticated here only after one of THEIR passkeys for THIS
 * host signed the challenge this session was given.
 *
 * The guards are the app-code challenge's (TwoFactorChallenge::verify), kept in step with it:
 * - no staged member → back to sign-in;
 * - on the console, a member who is not platform staff is never signed in;
 * - each try is counted in SecondFactorGuesses BEFORE it is checked (one budget shared with app and
 *   recovery codes; an emailed code keeps its own count, and a passkey cannot be guessed), and a
 *   lock is on record;
 * - on success: the count is cleared, the session id renewed, and `auth.login.succeeded` is
 *   recorded with factor `passkey` (and the Google/Facebook provider when that was step one);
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
        $user = $this->staged();
        if ($user === null || (AdminPlane::isPlatform() && ! app(PlatformAccess::class)->isOperator($user))) {
            return null;
        }

        return $this->passkeys->assertionOptions($user, request()->getHost());
    }

    public function attempt(string $response): PasskeySignInResult
    {
        $user = $this->staged();
        if ($user === null) {
            session()->forget('2fa.user_id');

            return PasskeySignInResult::NotStaged;
        }

        if (AdminPlane::isPlatform() && ! app(PlatformAccess::class)->isOperator($user)) {
            session()->forget('2fa.user_id');

            return PasskeySignInResult::NotStaged;
        }

        if (! SecondFactorGuesses::take($user)) {
            SecondFactorGuesses::recordLocked($user, 'passkey');

            return PasskeySignInResult::Locked;
        }

        $check = $this->passkeys->verify($user, request()->getHost(), $response);
        if ($check !== PasskeyCheck::Passed) {
            return $check === PasskeyCheck::Unknown ? PasskeySignInResult::Unknown : PasskeySignInResult::Refused;
        }

        RateLimiter::clear(SecondFactorGuesses::key($user));
        $via = Cast::string(session()->pull('2fa.via'));
        session()->forget('2fa.user_id');
        Auth::login($user);
        session()->regenerate();
        Audit::record('auth.login.succeeded', [
            'actor_id' => $user->getAuthIdentifier(),
            'actor_label' => $user->email,
            'meta' => array_filter(['factor' => 'passkey', 'provider' => $via]),
        ]);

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

    private function staged(): ?User
    {
        $id = session('2fa.user_id');
        $user = $id === null ? null : User::find($id);

        return $user instanceof User ? $user : null;
    }
}
