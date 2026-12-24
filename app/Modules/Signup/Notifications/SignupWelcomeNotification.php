<?php

declare(strict_types=1);

namespace App\Modules\Signup\Notifications;

use App\Modules\Admin\Errors\SupportChannels;
use App\Modules\Admin\Notifications\Concerns\PlatformOutboxMail;
use App\Modules\Shared\Support\PlatformBrand;
use App\Modules\Signup\Support\MailSafeText;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use RuntimeException;

/**
 * The welcome mail to a new customer (sign-up board, mail 2k), sent once, when the account is made. The
 * website's own mail (WebsiteReadyNotification) follows when the website is ready. This one has no
 * button: each website has its own sign-in page, and the ready mail leads there. The footer points at the
 * dashboard's «Cần giúp?» card only when the platform has a support channel for that card to show.
 *
 * Sent only through the platform's own outbox, like the other sign-up mails; with none set up it fails
 * rather than pass as sent. Queued, with a few retries; the queued job is encrypted (it names the person).
 * The name comes from the sign-up form: one that could carry a link or markup is left out.
 */
final class SignupWelcomeNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use PlatformOutboxMail;
    use Queueable;

    public int $tries = 3;

    public function __construct(private readonly string $name) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 120];
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        // read before the outbox is set up: that sets the sender address, which stands in for a blank
        // support mailbox, and the dashboard's card reads it without an outbox
        $support = SupportChannels::all();
        if (! $this->setUpPlatformOutbox()) {
            throw new RuntimeException('The platform has no outbox set up; the welcome mail was not sent.');
        }

        $name = MailSafeText::of($this->name);
        $footer = $support['tel'] === '' && $support['zaloHref'] === '' && $support['mailto'] === ''
            ? 'signup.welcome_mail.footer'
            : 'signup.welcome_mail.footer_help';

        return (new MailMessage)
            ->subject(__('signup.welcome_mail.subject', ['brand' => app(PlatformBrand::class)->name()]))
            ->greeting($name === null ? __('signup.code_mail.greeting_plain') : __('signup.code_mail.greeting', ['name' => $name]))
            ->line(__('signup.welcome_mail.account'))
            ->line(__('signup.welcome_mail.website_follows'))
            ->line(__($footer));
    }
}
