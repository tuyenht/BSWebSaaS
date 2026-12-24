<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Support\Cast;

/**
 * The member who passed the first step (a right password, or a Google/Facebook sign-in) and waits at
 * the second one. Kept in the session, never signed in yet.
 *
 * It holds for `auth.second_step_timeout` seconds from the first step (using the page does not
 * lengthen it), on the host it was made on, and while the password is the one it was made under. On a
 * website's host it also ends when the person joins the platform's staff meanwhile: staff sign in on the
 * console only. Every way of the second step asks member() before it counts a try, mails a code or burns one, so a step
 * that has ended touches nothing of the account: the member signs in again, and the sign-in page says so.
 */
final class PassedFirstStep
{
    private const string KEY = '2fa';

    /** Session key: a step was stopped before the second one passed; the sign-in page says so once (stopped()). */
    private const string STOPPED = 'second_step_stopped';

    /** $provider: the Google/Facebook sign-in that was the first step; empty for a password. */
    public static function begin(User $user, string $provider = ''): void
    {
        self::end();
        session()->put(self::KEY, [
            'user_id' => $user->getAuthIdentifier(),
            'host' => request()->getHost(),
            'since' => now()->getTimestamp(),
            'password' => SignedInDevices::fingerprint($user),
            ...($provider === '' ? [] : ['via' => $provider]),
        ]);
    }

    /** The member waiting here; null when nobody is, or their step has ended (it is dropped then). */
    public static function member(): ?User
    {
        $step = session(self::KEY);
        if (! is_array($step)) {
            return null;
        }

        $age = now()->getTimestamp() - Cast::int($step['since'] ?? null);
        $user = ($step['host'] ?? null) === request()->getHost() && $age < Cast::int(config('auth.second_step_timeout', 900))
            ? User::find(Cast::int($step['user_id'] ?? null))
            : null;
        if (! $user instanceof User || ! hash_equals(SignedInDevices::fingerprint($user), Cast::string($step['password'] ?? null))
            || (! AdminPlane::isPlatform() && app(PlatformAccess::class)->isOperator($user))) {
            self::stop();

            return null;
        }

        return $user;
    }

    /**
     * No code went out for this step because an hourly cap is full: until when (EmailOtp::opensAt), so
     * the next screen says it; 0 once a code went out. Ends with the step.
     */
    public static function holdCode(int $until): void
    {
        if (session()->has(self::KEY)) {
            session()->put(self::KEY.'.code_held_until', $until);
        }
    }

    public static function codeHeldUntil(): int
    {
        return Cast::int(session(self::KEY.'.code_held_until'));
    }

    /** The second step passed: nobody waits any more. Returns the provider of the first step, for the log ('' for a password). */
    public static function finish(): string
    {
        $provider = Cast::string(session(self::KEY.'.via'));
        self::end();

        return $provider;
    }

    /** Ends a step the member did not finish. Kept until the sign-in page shows it, however many requests later. */
    public static function stop(): void
    {
        self::end();
        session()->put(self::STOPPED, true);
    }

    /** Whether a step was stopped since the last sign-in page; asking clears it. */
    public static function stopped(): bool
    {
        return session()->pull(self::STOPPED) === true;
    }

    public static function end(): void
    {
        session()->forget([self::KEY, self::STOPPED]);
    }
}
