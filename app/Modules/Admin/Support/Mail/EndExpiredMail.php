<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Mail;

use Closure;
use Illuminate\Notifications\SendQueuedNotifications;

/**
 * Job middleware of a queued mail whose code or link has an end (PlatformOutboxMail::endMiddleware()),
 * the outermost one: a mail past its end finishes there. It is recorded as failed once, by its
 * notification's own failed(), and the job ends normally: no try is left to change anything, and nothing
 * is broken, so no failed job is kept or told to the operator.
 */
final readonly class EndExpiredMail
{
    public function handle(object $job, Closure $next): mixed
    {
        try {
            return $next($job);
        } catch (MailExpired $e) {
            if (! $job instanceof SendQueuedNotifications) {
                throw $e;
            }

            $job->failed($e);

            return null;
        }
    }
}
