<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Mail;

use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;

/**
 * The `log` mailer everywhere but on a developer's machine: the mail goes nowhere and nothing of it is
 * written down, since a log is read by more people than the mail is for, and a mail may carry a link or
 * a code. That it was not sent, its kind and why are recorded by RecordTenantMail.
 */
final class UnsentTransport implements TransportInterface
{
    public function send(RawMessage $message, ?Envelope $envelope = null): SentMessage
    {
        return new SentMessage($message, $envelope ?? Envelope::create($message));
    }

    public function __toString(): string
    {
        return 'unsent';
    }
}
