<?php

declare(strict_types=1);

namespace App\Modules\Signup\Notifications;

use App\Modules\Admin\Notifications\Concerns\PlatformOutboxMail;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PlatformBrand;
use App\Modules\Signup\Support\MailSafeText;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use RuntimeException;

/**
 * «Website đã sẵn sàng»: the guide mail to a customer whose first website was just made at sign-up
 * (sign-up board, step 4b: "Đã gửi email hướng dẫn tới …"). It names the website's address, the first
 * things worth doing, and links to the website's sign-in page (never a sign-in link of its own: that
 * one-time hand-off belongs to the sign-up page only).
 *
 * Sent only through the platform's own outbox, like the code mail; with none set up it fails rather than
 * pass as sent. Queued, with a few retries; the queued job is encrypted (it names the person and the
 * address). The names come from the sign-up form: one that could carry a link or markup is left out.
 */
final class WebsiteReadyNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use PlatformOutboxMail;
    use Queueable;

    public int $tries = 3;

    public function __construct(
        private readonly string $name,
        private readonly string $siteName,
        private readonly string $hostname,
    ) {}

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
        if (! $this->setUpPlatformOutbox()) {
            throw new RuntimeException('The platform has no outbox set up; the website guide was not sent.');
        }

        $name = MailSafeText::of($this->name);
        $site = MailSafeText::of($this->siteName, 120);
        $brand = app(PlatformBrand::class)->name();

        return (new MailMessage)
            ->subject(__('signup.ready_mail.subject', ['brand' => $brand]))
            ->greeting($name === null ? __('signup.code_mail.greeting_plain') : __('signup.code_mail.greeting', ['name' => $name]))
            ->line($site === null ? __('signup.ready_mail.ready_plain', ['host' => $this->hostname]) : __('signup.ready_mail.ready', ['site' => $site, 'host' => $this->hostname]))
            ->line(__('signup.ready_mail.first_steps'))
            ->action(__('signup.ready_mail.action'), $this->signInUrl())
            ->line(__('signup.ready_mail.action_note'));
    }

    /** The website's admin sign-in page, on its own address. */
    public function signInUrl(): string
    {
        return 'https://'.$this->hostname.'/'.trim(Cast::string(config('admin.prefix', 'admin')), '/').'/login';
    }
}
