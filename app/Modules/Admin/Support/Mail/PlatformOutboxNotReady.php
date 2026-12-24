<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Mail;

use RuntimeException;

/**
 * Thrown while a queued account mail is being built, when the platform's outbox is stored but cannot be
 * used just now (its access could not be renewed, its secret not read). Nothing has left, so the queue
 * tries the mail again; the last try's failure is recorded by the notification's failed().
 */
final class PlatformOutboxNotReady extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The platform outbox could not be used just now; the mail was not sent.');
    }
}
