<?php

declare(strict_types=1);

namespace App\Modules\Signup\Notifications;

use App\Modules\Admin\Support\TenantMailer;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\MailText;
use App\Modules\Signup\Support\AbuseReportKind;
use App\Modules\Signup\Support\AbuseReports;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * One abuse report, whole, to the platform's support address (AbuseReports::mailbox()). Sent only through the platform's own
 * outbox and from its own address; with none set up it fails rather than pass as sent. Queued, with a few
 * retries; the queued job is encrypted (it may name the reporter). The report itself is stored already, and
 * when every try fails it is kept as one with no mail of its own, for the next morning's mail.
 *
 * What the reporter typed is shown as typed: never a link, a picture or markup of the mail, and never in
 * the subject. Their address, when left, is the Reply-To (as on the other mails to this mailbox), never
 * the From.
 */
final class AbuseReportNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(
        public readonly string $code,
        public readonly string $website,
        public readonly AbuseReportKind $kind,
        public readonly ?string $description,
        public readonly ?string $email,
        public readonly CarbonImmutable $sentAt,
        public readonly bool $last,
    ) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 120];
    }

    public function failed(Throwable $e): void
    {
        // class only, never the message (it may carry SMTP detail); the code finds the stored report
        Log::error('An abuse report is stored but its mail could not be sent.', ['report' => $this->code, 'error' => $e::class]);
        rescue(fn () => app(AbuseReports::class)->keepAsUnmailed($this->code));
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        if (! app(TenantMailer::class)->applyPlatform()) {
            throw new RuntimeException('The platform has no outbox set up; the abuse report was not mailed.');
        }

        $kind = $this->kind->label();
        $sentAt = $this->sentAt->setTimezone(Cast::string(config('monitoring.timezone')) ?: 'Asia/Ho_Chi_Minh')->format('H:i d/m/Y');

        $mail = (new MailMessage)
            ->subject(__('signup.report_mail.subject', ['website' => $this->website, 'kind' => $kind]))
            ->line(__('signup.report_mail.website', ['website' => MailText::plain($this->website)]))
            ->line(__('signup.report_mail.kind', ['kind' => $kind]))
            ->line(__('signup.report_mail.sent_at', ['time' => $sentAt]))
            ->line($this->email === null
                ? __('signup.report_mail.no_email')
                : __('signup.report_mail.email', ['email' => MailText::plain($this->email)]))
            ->line(__('signup.report_mail.code', ['code' => $this->code]));
        if ($this->email !== null) {
            $mail->replyTo($this->email);
        }

        $written = $this->paragraphs();
        $mail->line($written === [] ? __('signup.report_mail.no_description') : __('signup.report_mail.description'));
        foreach ($written as $paragraph) {
            $mail->line(MailText::plain($paragraph));
        }

        return $this->last ? $mail->line(__('signup.report_mail.last')) : $mail;
    }

    /** @return list<string> the description's lines, blank ones left out */
    private function paragraphs(): array
    {
        return array_values(array_filter(
            array_map(trim(...), explode("\n", $this->description ?? '')),
            static fn (string $line): bool => $line !== '',
        ));
    }
}
