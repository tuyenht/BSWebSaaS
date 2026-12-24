<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use Illuminate\Support\Facades\RateLimiter;

/**
 * One budget for guesses at a member's own second factor (a code of their authenticator app or
 * one of their recovery codes), wherever it is typed: the sign-in challenge and «Tài khoản của
 * tôi». ATTEMPTS wrong codes pause every place for DECAY seconds, so a stolen password cannot buy
 * extra guesses by switching between them; each refused try while paused is on record.
 *
 * Every place counts a guess with take() BEFORE checking it and clears the count only after a
 * right code, so guesses sent side by side cannot each pass a look at the count before any of
 * them is added to it.
 */
final class SecondFactorGuesses
{
    public const int ATTEMPTS = 5;

    public const int DECAY = 600;

    public static function key(User $user): string
    {
        return 'admin-2fa-verify:'.Cast::int($user->getAuthIdentifier());
    }

    /**
     * Count this guess before it is checked (an atomic increment); false when it is over the
     * budget, and then its code must not be checked. A right code clears the count afterwards.
     */
    public static function take(User $user): bool
    {
        return RateLimiter::hit(self::key($user), self::DECAY) <= self::ATTEMPTS;
    }

    /** Seconds until a paused member may guess again (never «0 giây»). */
    public static function retryIn(User $user): int
    {
        return max(1, RateLimiter::availableIn(self::key($user)));
    }

    /** A try refused because the budget is spent; $factor is 'totp', 'recovery', 'passkey' or 'passkey_primary'. */
    public static function recordLocked(User $user, string $factor): void
    {
        Audit::record('auth.2fa.locked', [
            'actor_id' => $user->getAuthIdentifier(),
            'actor_label' => $user->email,
            'meta' => ['factor' => $factor],
        ]);
    }
}
