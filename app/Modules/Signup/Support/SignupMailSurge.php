<?php

declare(strict_types=1);

namespace App\Modules\Signup\Support;

use RuntimeException;

/**
 * The sign-up codes mailed in a one-hour window reached config signup.mail_alert_per_hour
 * (PendingSignups::sendCode()). Reported, never thrown: the staff get an error notice the first time in
 * 24 hours, later windows are counted in the morning summary (Monitoring\ErrorReporter). They can close
 * sign-up (config signup.enabled) before the shared outbox suffers. It names no email and no network.
 */
final class SignupMailSurge extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Many sign-up codes were mailed within one hour.');
    }
}
