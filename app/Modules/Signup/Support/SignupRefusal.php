<?php

declare(strict_types=1);

namespace App\Modules\Signup\Support;

/** Why a step of a sign-up waiting for its email code was refused (PendingSignups). */
enum SignupRefusal: string
{
    /** No such sign-up: never started, finished, or its waiting time ran out. */
    case Unknown = 'unknown';

    /** The email is not a valid address. */
    case InvalidEmail = 'invalid_email';

    /** A phone was given but is not a phone number. */
    case InvalidPhone = 'invalid_phone';

    /** This network address started too many sign-ups in the last hour. */
    case IpLimit = 'ip_limit';

    /** A code went out less than a minute ago. */
    case ResendTooSoon = 'resend_too_soon';

    /** This email was sent its five codes for the day. */
    case DailyMailCap = 'daily_mail_cap';

    /** This sign-up changed its email as many times as it may. */
    case ChangeLimit = 'change_limit';

    /** Five wrong codes: no code is checked or sent for 15 minutes. */
    case Locked = 'locked';

    /** No live code: it was never sent, was used, is older than 10 minutes, or had its five checks. */
    case Expired = 'expired';

    /** Not the code that was sent. */
    case WrongCode = 'wrong_code';
}
