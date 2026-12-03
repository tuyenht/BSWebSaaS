<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;

/**
 * One budget for guesses at a member's own second factor (a code of their authenticator app or
 * one of their recovery codes), wherever it is typed: the sign-in challenge and «Tài khoản của
 * tôi». ATTEMPTS wrong codes pause every place for DECAY seconds, so a stolen password cannot buy
 * extra guesses by switching between them; each refused try while paused is on record.
 */
final class SecondFactorGuesses
{
    public const int ATTEMPTS = 5;

    public const int DECAY = 600;

    public static function key(User $user): string
    {
        return 'admin-2fa-verify:'.Cast::int($user->getAuthIdentifier());
    }

    /** A try refused because the budget is spent; $factor is 'totp' or 'recovery'. */
    public static function recordLocked(User $user, string $factor): void
    {
        Audit::record('auth.2fa.locked', [
            'actor_id' => $user->getAuthIdentifier(),
            'actor_label' => $user->email,
            'meta' => ['factor' => $factor],
        ]);
    }
}
