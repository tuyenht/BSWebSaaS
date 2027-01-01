<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Admin\Notifications\VerifyEmailLinkNotification;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\LimiterGiveBack;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * A fresh verification link for someone whose sign-in was right but whose email is not verified yet.
 * Capped per hour (the same ceiling against flooding an inbox as the emailed code), so a valid
 * credential on an unverified address cannot flood it.
 *
 * The link alone verifies the account (no session is asked), so on a website it points at the platform's
 * own address for the site, like the reset link (AdminPlane::accountSignedRoute).
 */
final class SignInVerificationMail
{
    private const int PER_HOUR = 6;

    /**
     * Queues the mail once the request commits (at once with no open transaction). The caller's usual
     * answer stands whatever becomes of the mail: a queue that refuses it is reported, not thrown. A mail
     * that was not queued, for that or because the request was rolled back, does not count toward the hour.
     */
    public static function send(User $user): void
    {
        $key = 'email-verify-send:'.Cast::int($user->getAuthIdentifier());
        // counted first, then compared: sign-ins at the same moment cannot all take the last mail
        $count = RateLimiter::hit($key, 3600);
        $endsBy = LimiterGiveBack::endsBy(3600);
        if ($count > self::PER_HOUR) {
            LimiterGiveBack::apply($key, 1, $endsBy);

            return;
        }
        LimiterGiveBack::onRollBack($key, $endsBy);

        try {
            $mail = self::mail($user);
        } catch (AccountHostMissing) {
            // No safe host for the link (logged where it was refused): the caller's usual answer stands.
            return;
        }

        DB::afterCommit(static function () use ($user, $mail, $key, $endsBy): void {
            try {
                $user->notify($mail);
            } catch (Throwable $e) {
                report($e);
                rescue(static fn () => LimiterGiveBack::apply($key, 1, $endsBy));
            }
        });
    }

    /**
     * The mail with its link, made in the request: the host, the website and the language of the screen
     * that asked are known only here.
     *
     * @throws AccountHostMissing
     */
    private static function mail(User $user): VerifyEmailLinkNotification
    {
        $end = now()->addMinutes(Cast::int(config('auth.verification.expire'), 60));
        $mail = (new VerifyEmailLinkNotification(AdminPlane::accountSignedRoute(
            'verification.verify',
            $end,
            ['id' => $user->ulid, 'hash' => sha1($user->getEmailForVerification())],
        )))->validUntil($end)->forCurrentSite();
        $mail->actorId = $user->id;

        return $mail->locale(app()->getLocale());
    }
}
