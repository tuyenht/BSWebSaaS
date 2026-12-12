<?php

declare(strict_types=1);

namespace App\Modules\Admin\Notifications;

use App\Modules\Admin\Notifications\Concerns\QueuesTenantMail;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Shared\Support\MailText;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Throwable;

/**
 * The invitation «Tạo website» sends the owner account it made (board 04, #tao-website: «Hệ thống gửi
 * lời mời tới email này. Chủ website tự đặt mật khẩu khi nhận lời mời»): a set-password link on the
 * website's admin, made by the owner invitation broker (Identity\Passwords\OwnerInvites).
 *
 * Laid out as the password-reset mail is (greeting, a line, the button, the lines under it), and sent
 * the same way: queued, inside the website (WithinSite), with the website's sender name, through the
 * platform's outbox only, since the link sets the password of an account that may later open other
 * websites too (TenantMailer::applyPlatform()). The link is composed where the invitation is made: a
 * worker has no request to build it from. It sets a password for days, so the queued job is encrypted:
 * the link is never kept readable in the queue or in failed_jobs.
 */
final class SiteOwnerInvitationNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;
    use QueuesTenantMail;

    public int $tries = 3;

    public function __construct(
        private readonly string $setPasswordUrl,
        private readonly string $siteName,
        private readonly string $expiresOn,
    ) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [5, 20];
    }

    public function failed(Throwable $e): void
    {
        // Class only, never the message: the full exception lands in failed_jobs, and SMTP detail
        // must not leak into the audit trail.
        Audit::record('provisioning.site.owner_invite_failed', [
            'meta' => ['site_id' => $this->tenantSiteId, 'error' => $e::class],
        ]);
        $this->recordMailFailure($e);
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    protected function platformOutboxOnly(): bool
    {
        return true;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $this->applyPlatformMailer();

        return (new MailMessage)
            ->subject(__('auth.owner_invite_subject', ['site' => $this->siteName]))
            ->greeting(__('rbac.invitation.mail_greeting'))
            ->line(__('auth.owner_invite_intro', ['site' => MailText::plain($this->siteName)]))
            ->action(__('auth.owner_invite_action'), $this->setPasswordUrl)
            ->line(__('auth.owner_invite_expiry', ['date' => $this->expiresOn]))
            ->line(__('auth.owner_invite_outro'));
    }
}
