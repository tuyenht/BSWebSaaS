<?php

declare(strict_types=1);

namespace App\Modules\Admin\Notifications;

use App\Modules\Admin\Notifications\Concerns\QueuesTenantMail;
use App\Modules\Admin\Support\Mail\MailTemplateMail;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Shared\Support\Cast;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Throwable;

/**
 * Delivers the link that confirms an account's address, queued (ShouldQueue) so the sign-in that asked
 * for it never waits for a mail server. The link is made in the request (SignInVerificationMail): a
 * worker has no request host to build it for.
 *
 * Worker plumbing as ResetPasswordLinkNotification: WithinSite isolation + the platform's outbox, never
 * the website's own (the link confirms the account on every website) + bounded retries + a final failure
 * on record, in the website's mail log too.
 *
 * Encrypted on the queue (ShouldBeEncrypted): the link opens something, so it is never kept readable in Valkey.
 */
final class VerifyEmailLinkNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;
    use QueuesTenantMail;

    public int $tries = 3;

    /** Whose address it confirms, noted at dispatch: a worker-side failed() has no request/Auth to ask. */
    public ?int $actorId = null;

    public function __construct(private readonly string $verifyUrl) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [5, 20];
    }

    public function failed(Throwable $e): void
    {
        // Best-effort: the class only, never the message, which may carry SMTP detail (failed_jobs has it all).
        Audit::record('identity.email.verify_send_failed', [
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
        $this->applyPlatformMailer();

        // The platform's wording of «Xác minh địa chỉ email» when it has one.
        $templated = app(MailTemplateMail::class)->message('verify', [
            '{customer_name}' => Cast::string(data_get($notifiable, 'name')),
            '{customer_email}' => Cast::string(data_get($notifiable, 'email')),
            '{verify_url}' => $this->verifyUrl,
        ]);
        if ($templated !== null) {
            return $templated;
        }

        return (new MailMessage)
            ->subject(__('auth.verify_email_subject'))
            ->greeting(__('rbac.invitation.mail_greeting'))
            ->line(__('auth.verify_email_intro'))
            ->action(__('auth.verify_email_action'), $this->verifyUrl)
            ->line(__('auth.verify_email_outro'));
    }
}
