<?php

declare(strict_types=1);

namespace App\Modules\Admin\Notifications;

use App\Modules\Admin\Listeners\TellAiTopupAsker;
use App\Modules\Admin\Notifications\Concerns\QueuesTenantMail;
use App\Modules\Billing\Support\AiTopupKind;
use App\Modules\Identity\Models\User;
use App\Modules\Notifications\Support\NotificationPreferences;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\MailText;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Throwable;

/**
 * A request for more AI words or images is closed: the mail to whoever sent it, in their language, with the
 * line of result staff wrote as plain text (no link, image or bold type is made of it). Asked again when it
 * leaves: somebody taken off the website in the meantime gets nothing.
 *
 * It leaves through the website's own mailer, as the storage and domain notices do, and shows in its «Thư gần đây».
 */
final class AiTopupDoneNotification extends Notification implements ShouldQueue
{
    use Queueable;
    use QueuesTenantMail;

    public int $tries = 3;

    /** An asker whose account is gone by the time the job runs gets nothing, and no fault. */
    public bool $deleteWhenMissingModels = true;

    public function __construct(
        int $siteId,
        public readonly string $code,
        public readonly AiTopupKind $kind,
        public readonly string $result,
    ) {
        $this->tenantSiteId = $siteId;
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [5, 20];
    }

    /** A mail that failed for good is logged in the website's «Thư gần đây». */
    public function failed(Throwable $e): void
    {
        $this->recordMailFailure($e);
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return $notifiable instanceof User && NotificationPreferences::wants($notifiable, TellAiTopupAsker::KIND, 'mail') ? ['mail'] : [];
    }

    /** Read when the job runs, in the website's context. */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        // a worker lives on: the platform roles it remembers from an earlier job are asked anew
        app(PlatformAccess::class)->forgetMemo();

        return $notifiable instanceof User && TellAiTopupAsker::mayRead($notifiable, Cast::int($this->tenantSiteId));
    }

    public function toMail(object $notifiable): MailMessage
    {
        $this->applyTenantMailer();
        $images = $this->kind === AiTopupKind::Images;

        return (new MailMessage)
            ->subject(__($images ? 'notifications.mail.ai_topup_done_subject_images' : 'notifications.mail.ai_topup_done_subject'))
            ->greeting(__('rbac.invitation.mail_greeting'))
            ->line(__('notifications.'.TellAiTopupAsker::KIND.($images ? '.images' : ''), ['result' => MailText::plain($this->result)]))
            ->line(__('notifications.mail.ai_topup_done_code', ['code' => $this->code]))
            ->line(__('notifications.mail.ai_topup_done_more', ['page' => __('admin.pu.title')]));
    }
}
