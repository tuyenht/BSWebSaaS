<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use Illuminate\Support\Facades\RateLimiter;

/**
 * A fresh verification link for someone whose sign-in was right but whose email is not verified yet.
 * Capped per hour (the same ceiling against flooding an inbox as the emailed code), so a valid
 * credential on an unverified address cannot flood it.
 */
final class SignInVerificationMail
{
    private const int PER_HOUR = 6;

    public static function send(User $user): void
    {
        $key = 'email-verify-send:'.Cast::int($user->getAuthIdentifier());
        if (RateLimiter::tooManyAttempts($key, self::PER_HOUR)) {
            return;
        }

        RateLimiter::hit($key, 3600);
        app(TenantMailer::class)->applyPlatform();
        try {
            $user->sendEmailVerificationNotification();
        } catch (AccountHostMissing) {
            // No safe host for the link (logged where it was refused): the caller's usual answer stands.
        }
    }
}
