<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Mail;

use RuntimeException;
use Throwable;

/**
 * Thrown while a queued mail of the platform's outbox is being built, when that outbox is stored but cannot
 * be used just now (its access could not be renewed, its secret not read). Nothing has left, so the queue
 * tries the mail again; the last try's failure is recorded by the notification's failed(). The fault behind
 * it, when there is one, is the previous exception: reported with this one, never by itself.
 */
final class PlatformOutboxNotReady extends RuntimeException
{
    public function __construct(?Throwable $fault = null)
    {
        parent::__construct('The platform outbox could not be used just now; the mail was not sent.', previous: $fault);
    }
}
