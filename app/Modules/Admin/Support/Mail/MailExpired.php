<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Mail;

use RuntimeException;

/**
 * Thrown while a queued account mail is being built, when the code or link it carries has stopped
 * working since it was made (PlatformOutboxMail::$validUntil): it is not sent, and ends there, recorded
 * as failed once (EndExpiredMail).
 */
final class MailExpired extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The code or link of this mail is past its time; the mail was not sent.');
    }
}
