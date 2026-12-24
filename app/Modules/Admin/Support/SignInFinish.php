<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;

/**
 * What a passkey sign-in ends with once every check passed, at step two and instead of the password
 * alike: nobody waits at step two any more, the member is signed in (no «remember me»), the session id is
 * renewed and `auth.login.succeeded` is recorded with the factor, and with the Google/Facebook provider
 * when that was step one.
 *
 * Only step two clears the count of wrong codes. A passkey used instead of the password leaves it, so
 * signing in that way never gives new guesses to somebody else who knows the password.
 */
final class SignInFinish
{
    /** @param  'passkey'|'passkey_primary'  $factor */
    public static function complete(User $user, string $factor): void
    {
        if ($factor === 'passkey') {
            RateLimiter::clear(SecondFactorGuesses::key($user));
        }
        $via = PassedFirstStep::finish();
        Auth::login($user);
        session()->regenerate();
        Audit::record('auth.login.succeeded', [
            'actor_id' => $user->getAuthIdentifier(),
            'actor_label' => $user->email,
            'meta' => array_filter(['factor' => $factor, 'provider' => $via]),
        ]);
    }
}
