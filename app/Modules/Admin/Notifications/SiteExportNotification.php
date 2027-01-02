<?php

declare(strict_types=1);

namespace App\Modules\Admin\Notifications;

use App\Modules\Admin\Models\SiteExport;
use App\Modules\Admin\Notifications\Concerns\QueuesTenantMail;
use App\Modules\Admin\Support\SiteExport\SiteExportAccess;
use App\Modules\Admin\Support\SiteExport\SiteExportOutcome;
use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\Context\SiteTime;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Throwable;

/**
 * The website export a member asked for is made, or could not be: the mail to them. It leads to the settings
 * screen, never to the file, which is handed out there after the rights are asked again. Asked again when
 * it leaves too: somebody who lost the rights meanwhile gets nothing.
 */
final class SiteExportNotification extends Notification implements ShouldQueue
{
    use Queueable;
    use QueuesTenantMail;

    public int $tries = 3;

    /** An asker whose account is gone by the time the job runs gets nothing, and no fault. */
    public bool $deleteWhenMissingModels = true;

    /** What the export holds. Not promoted: a mail queued without it reads this value. */
    public string $scope = SiteExport::CONTENT;

    /** How many items of the library are missing in a ready export. Not promoted, as above. */
    public int $leftOut = 0;

    /**
     * @param  string|null  $error  why it failed (SiteExportOutcome::CODES); null: the file is ready
     * @param  string|null  $keptUntil  when the file goes (ISO 8601)
     * @param  string|null  $url  the settings screen; null when nobody's request told the website's address
     */
    public function __construct(
        int $siteId,
        public readonly ?string $error,
        public readonly ?string $keptUntil = null,
        public readonly ?string $url = null,
        string $scope = SiteExport::CONTENT,
        int $leftOut = 0,
    ) {
        $this->tenantSiteId = $siteId;
        $this->scope = $scope;
        $this->leftOut = $leftOut;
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
        return ['mail'];
    }

    /** Read when the job runs, in the website's context. */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        return $notifiable instanceof User && app(SiteExportAccess::class)->allows($notifiable, $this->scope);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $this->applyTenantMailer();
        $time = app(SiteTime::class);
        $until = $this->keptUntil === null ? null : CarbonImmutable::parse($this->keptUntil);
        $ready = $this->error === null;
        $what = $this->scope === SiteExport::CONTENT ? '' : '_'.$this->scope;

        $mail = (new MailMessage)
            ->subject(__(($ready ? 'site_export.mail.ready_subject' : 'site_export.mail.failed_subject').$what))
            ->greeting(__('rbac.invitation.mail_greeting'));
        if ($ready) {
            $mail->line(__('site_export.mail.ready_line'.$what));
            if ($this->leftOut > 0) {
                $mail->line(__('site_export.mail.left_out', ['count' => $this->leftOut]));
            }
            $mail->line(__('site_export.mail.ready_until', ['time' => (string) $time->forDisplay($until)?->format('H:i'), 'day' => $time->day($until, app()->getLocale())]));
        } else {
            $mail->line(__('site_export.mail.failed_line'.$what))->line(SiteExportOutcome::sentence($this->error, $this->scope));
        }

        return $this->url === null
            ? $mail->line(__('site_export.mail.where'))
            : $mail->action(__('site_export.mail.open'), $this->url);
    }
}
