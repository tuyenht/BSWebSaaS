<?php

declare(strict_types=1);

namespace App\Modules\Signup\Support;

use RuntimeException;

/**
 * Many sign-up codes were mailed within one hour (PendingSignups::sendCode()). Reported, never thrown: the
 * staff look at who signs up, and can close sign-up (config signup.enabled) before the shared outbox
 * suffers. It names no email and no network.
 */
final class SignupMailSurge extends RuntimeException
{
    public function __construct(public readonly int $mailed)
    {
        parent::__construct("{$mailed} sign-up codes were mailed within one hour.");
    }
}
