<?php

declare(strict_types=1);

namespace App\Modules\Admin\Notifications;

use App\Modules\Admin\Notifications\Concerns\QueuesTenantMail;
use App\Modules\Cms\Support\SitePersonName;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\MailText;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Throwable;

/**
 * A member asks the account owner for a further website (AskForNewWebsite). It names who asks and the
 * website asked from, never an address of anyone's. It concerns the account, so it leaves only through the
 * platform's outbox and with no site: the owner's address is in no mail list a website's members read.
 */
final class NewWebsiteRequestedNotification extends Notification implements ShouldQueue
{
    use Queueable;
    use QueuesTenantMail;

    public int $tries = 3;

    /**
     * @param  array{by_platform: bool|null, actor?: string}  $asker  as SitePersonName::actorFacts() kept them
     * @param  ?string  $url  where the owner orders, when they can there
     */
    public function __construct(
        public readonly array $asker,
        public readonly string $website,
        public readonly ?string $url,
    ) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [5, 20];
    }

    /** Sent with no website: nothing is logged in one's «Thư gần đây». */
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
        $this->applyPlatformMailer();
        $name = SitePersonName::ofFacts($this->asker) ?? Cast::string($this->asker['actor'] ?? '');

        $mail = (new MailMessage)
            ->subject(__('notifications.mail.new_website_asked_subject'))
            ->greeting(__('rbac.invitation.mail_greeting'))
            ->line(__('notifications.mail.new_website_asked_intro', ['name' => MailText::plain($name), 'website' => MailText::plain($this->website)]));

        return $this->url === null
            ? $mail->line(__('notifications.mail.new_website_asked_elsewhere'))
            : $mail->action(__('notifications.mail.new_website_asked_button'), $this->url);
    }

    protected function platformOutboxOnly(): bool
    {
        return true;
    }
}
