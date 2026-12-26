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
 * An account owner who orders a further website asks for a quote of services (NewWebsiteServices). Goes to
 * the support mailbox on the platform's own mail account: it is sent with no site. A reply reaches the one
 * who asked.
 */
final class ServiceQuoteRequestedNotification extends Notification implements ShouldQueue
{
    use Queueable;
    use QueuesTenantMail;

    public int $tries = 3;

    /** @param  list<string>  $services  their names */
    public function __construct(
        public readonly string $memberName,
        public readonly string $memberEmail,
        public readonly string $website,
        public readonly string $address,
        public readonly array $services,
    ) {
        // read by the support team, not by the member who asked
        $this->locale = self::language();
    }

    /** The language the support team reads. */
    public static function language(): string
    {
        return Cast::string(config('monitoring.locale')) ?: Cast::string(config('app.fallback_locale'));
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
        $raw = ['name' => $this->memberName, 'email' => $this->memberEmail, 'website' => $this->website, 'address' => $this->address];
        // typed by people: never a link or an image in the mail's Markdown lines (the subject is plain text)
        $facts = array_map(MailText::plain(...), $raw);

        $mail = (new MailMessage)
            ->subject(__('notifications.mail.service_quote_subject', $raw))
            ->line(__('notifications.mail.service_quote_intro', $facts));
        if ($this->memberEmail !== '') {
            $mail->replyTo($this->memberEmail, $this->memberName);
        }
        foreach ($this->services as $service) {
            $mail->line('· '.MailText::plain($service));
        }

        return $mail->line(__('notifications.mail.service_quote_action', $facts));
    }
}
