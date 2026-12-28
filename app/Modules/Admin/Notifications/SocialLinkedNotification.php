<?php

declare(strict_types=1);

namespace App\Modules\Admin\Notifications;

use App\Modules\Admin\Notifications\Concerns\QueuesTenantMail;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Notifications\Channels\SiteDatabaseChannel;
use App\Modules\Notifications\Contracts\ToSiteDatabase;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Throwable;

/**
 * Security notice: a Google/Facebook account was just linked to the member's account, one more way to
 * sign in. In the website's bell and by mail, under the locked kind `security.two_factor_disabled` that
 * the other changes to how the account signs in use (its `social_linked` sentence), so it cannot be
 * switched off. A link made on the console, which has no bell, is told by mail only. It names the
 * provider only, never the linked account's own address.
 *
 * Queued like the other tenant mails (WithinSite isolation). The mail leaves through the platform's
 * outbox only: it is about the account every website shares.
 */
final class SocialLinkedNotification extends Notification implements ShouldQueue, ToSiteDatabase
{
    use Queueable;
    use QueuesTenantMail;

    public int $tries = 3;

    /**
     * $provider: the provider's name as people know it («Google»). $signsIn: whether the linked account
     * signs this person in; false for platform staff, whose mail then only tells of the link.
     */
    public function __construct(
        private readonly string $provider,
        private readonly string $linkedAt,
        private readonly bool $signsIn = true,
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
        Audit::record('auth.social.notice_failed', [
            'meta' => ['site_id' => $this->tenantSiteId, 'error' => $e::class],
        ]);
        $this->recordMailFailure($e);
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return $this->tenantSiteId === null ? ['mail'] : [SiteDatabaseChannel::class, 'mail'];
    }

    public function toSiteDatabase(object $notifiable): array
    {
        return ['kind' => 'security.two_factor_disabled', 'data' => [
            'sentence' => 'social_linked',
            'at' => $this->linkedAt,
            'provider' => $this->provider,
        ]];
    }

    protected function platformOutboxOnly(): bool
    {
        return true;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $this->applyPlatformMailer();

        return (new MailMessage)
            ->subject(__('notifications.mail.social_linked_subject', ['provider' => $this->provider]))
            ->greeting(__('rbac.invitation.mail_greeting'))
            ->line(__($this->signsIn ? 'notifications.mail.social_linked_intro' : 'notifications.security.two_factor_disabled.social_linked', ['provider' => $this->provider, 'at' => $this->linkedAt]))
            ->line(__($this->signsIn ? 'notifications.mail.social_linked_action' : 'notifications.mail.social_linked_action_staff'));
    }
}
