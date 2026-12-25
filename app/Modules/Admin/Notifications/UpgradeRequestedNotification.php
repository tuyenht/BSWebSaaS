<?php

declare(strict_types=1);

namespace App\Modules\Admin\Notifications;

use App\Modules\Admin\Notifications\Concerns\QueuesTenantMail;
use App\Modules\Admin\Support\Plans\AskToUpgrade;
use App\Modules\Identity\Models\User;
use App\Modules\Notifications\Models\SiteNotification;
use App\Modules\Notifications\Support\NotificationPreferences;
use App\Modules\Shared\Support\MailText;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Throwable;

/**
 * A member asks for a feature the website's plan does not have: the mail to a person who handles the
 * plan and chose to hear of it by mail, with the bell's own sentence (AskToUpgrade writes the bell
 * itself). It names who asks and the feature, never an address, and the plan page only to a reader who
 * can open it.
 */
final class UpgradeRequestedNotification extends Notification implements ShouldQueue
{
    use Queueable;
    use QueuesTenantMail;

    public int $tries = 3;

    /** @param  array{by_platform: bool|null, actor?: string}  $asker  as SitePersonName::actorFacts() kept them */
    public function __construct(
        public readonly array $asker,
        public readonly string $featureKey,
        /** Whether the reader could open the plan page when the member asked. */
        public readonly bool $opensPlanPage,
    ) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [5, 20];
    }

    /** A mail that failed for good is logged in the website's «Thư gần đây». */
    public function failed(Throwable $e): void
    {
        $this->recordMailFailure($e);
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return $notifiable instanceof User && NotificationPreferences::wants($notifiable, AskToUpgrade::KIND, 'mail') ? ['mail'] : [];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $this->applyTenantMailer();

        $notice = new SiteNotification(['kind' => AskToUpgrade::KIND, 'data' => [
            'by_platform' => $this->asker['by_platform'], 'actor' => MailText::plain($this->asker['actor'] ?? ''), 'feature_key' => $this->featureKey,
        ]]);

        $mail = (new MailMessage)
            ->subject(__('notifications.mail.upgrade_requested_subject'))
            ->greeting(__('rbac.invitation.mail_greeting'))
            ->line($notice->summary());

        return $this->opensPlanPage
            ? $mail->line(__('notifications.mail.upgrade_requested_action', ['page' => __('admin.pu.title')]))
            : $mail;
    }
}
