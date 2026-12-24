<?php

declare(strict_types=1);

namespace App\Modules\Admin\Notifications;

use App\Modules\Admin\Notifications\Concerns\QueuesTenantMail;
use App\Modules\Admin\Support\Mail\MailTemplateMail;
use App\Modules\Admin\Support\MailBrand;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Rbac\Models\PlatformInvitation;
use App\Modules\Shared\Support\Cast;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * The link that lets an invited person join the platform's own staff. It speaks for the platform and
 * belongs to no website: worded by the platform (template `staff_invite`, never listed on a website's
 * mail screen) and sent through the platform's outbox only. The link gives a role on the console, so
 * the queued job is encrypted: it is never readable in the queue or in failed_jobs.
 *
 * Sent through PlatformStaffInvitationMail, which builds the link.
 */
final class PlatformStaffInvitationNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;
    use QueuesTenantMail;

    public int $tries = 3;

    public function __construct(
        private readonly int $invitationId,
        private readonly string $email,
        private readonly string $inviterName,
        private readonly string $role,
        #[SensitiveParameter] private readonly string $acceptUrl,
        private readonly string $expiresOn,
    ) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [5, 20];
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function failed(Throwable $e): void
    {
        // the class only: a mail server's message may carry the address or more
        Audit::record('platform.staff.invitation_send_failed', [
            'site_id' => null,
            'auditable_type' => PlatformInvitation::class,
            'auditable_id' => $this->invitationId,
            'meta' => ['email' => $this->email, 'error' => $e::class],
        ]);
        $this->recordMailFailure($e);
    }

    protected function platformOutboxOnly(): bool
    {
        return true;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $this->applyPlatformMailer();

        return app(MailTemplateMail::class)->message('staff_invite', [
            '{inviter_name}' => $this->inviterName,
            '{site_name}' => MailBrand::platformName(),
            '{roles}' => Cast::string(__('admin.customers_role_'.$this->role)),
            '{accept_url}' => $this->acceptUrl,
            '{expires_at}' => $this->expiresOn,
        ], orDefault: true) ?? throw new RuntimeException('The staff invitation has no wording.');
    }
}
