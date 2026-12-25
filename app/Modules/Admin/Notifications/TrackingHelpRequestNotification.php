<?php

declare(strict_types=1);

namespace App\Modules\Admin\Notifications;

use App\Modules\Admin\Notifications\Concerns\QueuesTenantMail;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\MailText;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Throwable;

/**
 * A website owner asks the support team to set up and connect tracking for them («Tích hợp & Theo
 * dõi», «Nhờ cài giúp»). Goes to the support mailbox on the platform's own mail account: it is sent
 * with no site, so the worker never uses the customer's mail settings. It names the website and the
 * member who asked, never a tracking id or key; a reply reaches the member.
 */
final class TrackingHelpRequestNotification extends Notification implements ShouldQueue
{
    use Queueable;
    use QueuesTenantMail;

    public int $tries = 3;

    public function __construct(
        public readonly string $site,
        public readonly string $address,
        public readonly string $memberName,
        public readonly string $memberEmail,
    ) {
        // read by the support team, not by the member who asked
        $this->locale = Cast::string(config('monitoring.locale')) ?: Cast::string(config('app.fallback_locale'));
    }

    /** Sent with no website: nothing is logged (recordMailFailure() needs one). */
    public function failed(Throwable $e): void
    {
        $this->recordMailFailure($e);
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $this->applyTenantMailer();
        $raw = ['site' => $this->site, 'address' => $this->address, 'name' => $this->memberName, 'email' => $this->memberEmail];
        // typed by people: never a link or an image in the mail's Markdown lines (the subject is plain text)
        $facts = array_map(MailText::plain(...), $raw);

        return (new MailMessage)
            ->subject(__('notifications.mail.tracking_help_subject', $raw))
            ->replyTo($this->memberEmail, $this->memberName)
            ->line(__('notifications.mail.tracking_help_intro', $facts))
            ->line(__('notifications.mail.tracking_help_action', $facts));
    }
}
