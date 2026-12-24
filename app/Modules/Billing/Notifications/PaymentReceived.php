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
 * «Đã nhận tiền»: the mail to the address the customer's invoices go to, once staff have confirmed a
 * transfer and the payment was applied (ConfirmPayment, after the commit). A mail of the platform to its
 * customer, not a website's mail: no website context, sent from the platform's outbox, not counted in any
 * website's mail log. Queued encrypted (it is about what a customer pays); in Vietnamese, the language the customer bought in (the account keeps no
 * other). Its look is the plain mail layout until the owner designs the billing mails.
 */
final class PaymentReceived extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(
        public readonly string $code,
        public readonly int $receivedVnd,
        public readonly bool $invoiceRequested,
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
        // no website here: the platform's own outbox (a warmed worker never keeps a website's)
        app(TenantMailConfigurator::class)->apply();
        $facts = ['code' => MailText::plain($this->code), 'amount' => self::vnd($this->receivedVnd)];

        return (new MailMessage)
            ->subject(__('billing.mail.paid_subject', $facts))
            ->line(__('billing.mail.paid_received', $facts))
            ->line(__($this->invoiceRequested ? 'billing.mail.paid_invoice' : 'billing.mail.paid_invoice_later'))
            ->line(__('billing.mail.paid_thanks'));
    }

    /** An amount of đồng as Vietnamese write it: 1.100.000 ₫. */
    public static function vnd(int $amount): string
    {
        return number_format($amount, 0, ',', '.').' ₫';
    }
}
