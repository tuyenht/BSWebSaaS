<?php

declare(strict_types=1);

namespace App\Modules\Admin\Notifications\Concerns;

use App\Modules\Admin\Support\Mail\EndExpiredMail;
use App\Modules\Admin\Support\Mail\MailExpired;
use App\Modules\Admin\Support\Mail\MailSendContext;
use App\Modules\Admin\Support\Mail\PlatformOutboxNotReady;
use App\Modules\Admin\Support\TenantMailer;
use DateTimeInterface;

/**
 * What every queued mail that leaves only through the platform's shared outbox does before it is built:
 * it is not sent once its code or link has stopped working, and an outbox that cannot be used just now
 * fails the try, so the queue tries the mail again. Used by the account mails (QueuesTenantMail) and the
 * sign-up mails, which belong to no website yet.
 */
trait PlatformOutboxMail
{
    /**
     * When the code or link this mail carries stops working (Unix time): from then on the mail is not
     * sent (setUpPlatformOutbox()). Null for a mail that carries none, or one queued before it was noted.
     */
    public ?int $validUntil = null;

    /** Notes when the mail's code or link stops working. Fluent, for dispatch. */
    public function validUntil(DateTimeInterface $end): static
    {
        $this->validUntil = $end->getTimestamp();

        return $this;
    }

    /**
     * The job middleware that ends a mail past its end; none for a mail without one.
     *
     * @return list<EndExpiredMail>
     */
    protected function endMiddleware(): array
    {
        return $this->validUntil === null ? [] : [new EndExpiredMail];
    }

    /**
     * Sets up the platform's outbox for this try, before anything leaves. False when none is stored: a
     * retry would change nothing, so the mail decides what that means. The fault of a stored outbox is
     * not reported here but carried by the exception, so a mail that is tried again reports it once, when
     * its last try fails.
     *
     * @throws MailExpired
     * @throws PlatformOutboxNotReady
     */
    protected function setUpPlatformOutbox(): bool
    {
        if ($this->validUntil !== null && now()->getTimestamp() >= $this->validUntil) {
            throw new MailExpired;
        }

        $context = app(MailSendContext::class);
        $context->faultCarried = true;

        try {
            if (app(TenantMailer::class)->applyPlatform()) {
                return true;
            }
        } finally {
            $context->faultCarried = false;
        }

        if ($context->setUpFailed) {
            throw new PlatformOutboxNotReady($context->setUpFault);
        }

        return false;
    }
}
