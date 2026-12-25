<?php

declare(strict_types=1);

namespace App\Modules\Billing\Notifications;

use App\Modules\Shared\Contracts\TenantMailConfigurator;
use App\Modules\Shared\Support\MailText;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * «Hóa đơn điện tử»: the mail to the address on an issued invoice, once it is issued (and again when staff
 * fill in a lookup code or link left out, or correct what they typed), sent after the commit. Like
 * PaymentReceived: a platform mail, no website context, queued encrypted, in Vietnamese; the plain mail layout until
 * the owner designs the billing mails.
 */
final class InvoiceIssued extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(
        public readonly string $code,
        public readonly string $series,
        public readonly int $number,
        public readonly ?string $lookupCode,
        public readonly ?string $lookupUrl,
        public readonly bool $corrected = false,
    ) {
        $this->locale = 'vi';
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [5, 20];
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        app(TenantMailConfigurator::class)->apply();
        $facts = ['code' => MailText::plain($this->code), 'series' => MailText::plain($this->series), 'number' => (string) $this->number];

        $mail = (new MailMessage)
            ->subject(__('billing.mail.invoice_subject', $facts))
            ->line(__($this->corrected ? 'billing.mail.invoice_corrected' : 'billing.mail.invoice_issued', $facts));
        if ($this->lookupUrl !== null) {
            $mail->action(__('billing.mail.invoice_lookup_button'), $this->lookupUrl);
        }
        if ($this->lookupCode !== null) {
            $mail->line(__('billing.mail.invoice_lookup_code', ['lookup' => MailText::plain($this->lookupCode)]));
        }
        if ($this->lookupUrl === null || $this->lookupCode === null) {
            $mail->line(__('billing.mail.invoice_lookup_later'));
        }

        return $mail->line(__('billing.mail.paid_thanks'));
    }
}
