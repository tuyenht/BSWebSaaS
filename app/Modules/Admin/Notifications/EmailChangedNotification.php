<?php

declare(strict_types=1);

namespace App\Modules\Admin\Notifications;

use App\Modules\Admin\Errors\SupportChannels;
use App\Modules\Admin\Notifications\Concerns\QueuesTenantMail;
use App\Modules\Admin\Support\EmailChangeReversals;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Shared\Support\PlatformBrand;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Throwable;

/**
 * Security notice to the OLD address once the sign-in email changed: when, the new address
 * masked, and what to do if it was not the member: the «Không phải tôi» button, whose link lets this
 * address take the account back, and how to reach support. Mail only (no bell row) and sent on
 * demand to the old address, so no notification choice can turn it off and the account's new
 * address never receives it in the old one's place. Through the platform's outbox only: it is about
 * the account every website shares.
 *
 * Encrypted on the queue (ShouldBeEncrypted): sent on demand, its job carries the old address itself
 * and the link.
 */
final class EmailChangedNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;
    use QueuesTenantMail;

    public int $tries = 3;

    public ?int $actorId = null;

    /**
     * The link of the button, for this one change; null when the change gives no such right or no safe
     * host could carry the link: the mail then goes without the button, as it does while no platform
     * outbox is stored. Not a constructor argument, so
     * a job queued before it existed still reads as null.
     */
    public ?string $notMeUrl = null;

    public function __construct(
        private readonly string $changedAt,
        private readonly string $maskedNewEmail,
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
        Audit::record('identity.email.notice_failed', [
            'actor_id' => $this->actorId,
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
        // with no outbox stored the mail reaches nobody and may end in a log, where no link belongs
        $notMeUrl = $this->applyPlatformMailer() ? $this->notMeUrl : null;
        $support = SupportChannels::all();
        // the mailbox only when one is set for support: without it `email` is the sender's address, and a queue
        // worker still holds there the sender of the mail before, another website's own included
        $mailbox = app(PlatformBrand::class)->chosenSupportEmail() !== '' ? $support['email'] : '';
        $contact = implode(' · ', array_filter([$mailbox, $support['phone']], static fn (string $way): bool => $way !== ''));

        $mail = (new MailMessage)
            ->subject(__('notifications.mail.email_changed_subject'))
            ->greeting(__('rbac.invitation.mail_greeting'))
            ->line(__('notifications.mail.email_changed_intro', ['email' => $this->maskedNewEmail, 'at' => $this->changedAt]));
        if ($notMeUrl !== null) {
            $mail->error()
                ->line(__('notifications.mail.email_changed_not_me', ['hours' => EmailChangeReversals::TTL_HOURS]))
                ->action(__('notifications.mail.email_changed_not_me_button'), $notMeUrl);
        }
        $mail->line($contact !== ''
                ? __('notifications.mail.email_changed_action', ['contact' => $contact])
                : __('notifications.mail.email_changed_action_admin'));

        return $notMeUrl === null ? $mail : $mail->line(__('notifications.mail.email_changed_not_me_foot'));
    }
}
