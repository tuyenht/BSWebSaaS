<?php

declare(strict_types=1);

namespace App\Modules\Billing\Notifications;

use App\Modules\Billing\Support\RenewalNotice;
use App\Modules\Shared\Contracts\TenantMailConfigurator;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * «Gói sắp kết thúc»: the reminder RollPeriod sends RollPeriod::NOTICE_DAYS days before the day promised by
 * PlanPastDue (the day moved when it goes out later), to the same address, while the renewal is still unpaid:
 * the same facts, the day first. It names the day the customer has until, not the days staff have after it. Like
 * PaymentReceived: a platform mail, no website context, queued encrypted, in Vietnamese; the plain mail layout until
 * the owner designs the billing mails.
 */
final class PlanEnding extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public readonly RenewalNotice $notice)
    {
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
        $facts = $this->notice->facts();

        return (new MailMessage)
            ->subject(__('billing.mail.ending_subject', $facts))
            ->line(__('billing.mail.ending_until', $facts))
            ->line(__('billing.mail.owed_pay', $facts))
            ->line(__('billing.mail.owed_confirm'))
            ->line(__('billing.mail.owed_kept'))
            ->line(__('billing.mail.owed_ignore'));
    }
}
