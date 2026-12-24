<?php

declare(strict_types=1);

namespace App\Modules\Signup\Notifications;

use App\Modules\Admin\Support\TenantMailer;
use App\Modules\Shared\Support\MailText;
use App\Modules\Signup\Support\AbuseReportDigestMark;
use App\Modules\Signup\Support\AbuseReportKind;
use App\Modules\Signup\Support\AbuseReports;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * The abuse reports that had no mail of their own, in one mail to the platform's support address (AbuseReports::mailbox())
 * (Signup\Console\SendAbuseReportDigest). The same outbox, queue and encryption as the mail of one report
 * (AbuseReportNotification), and the same care for what reporters typed: shown as typed, cut when long,
 * never a link, a picture or markup, never in the subject. No reporter's address is in it; a report's code
 * finds the stored row. When every try fails, the next run tells of the same reports again.
 */
final class AbuseReportDigestNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    /** Characters shown of one text. */
    private const int TEXT_LENGTH = 300;

    public int $tries = 3;

    /**
     * @param  list<array{website: string, kinds: array<string, int>, texts: list<array{code: string, kind: string, sent_at: string, text: string}>}>  $websites  the websites named
     * @param  int  $websiteCount  all of them, named or not
     * @param  int  $reports  the reports about all of them
     * @param  CarbonImmutable  $until  the moment the last day told of ended
     * @param  CarbonImmutable|null  $from  the moment the reports told of start; null = the first one ever
     */
    public function __construct(
        public readonly array $websites,
        public readonly int $websiteCount,
        public readonly int $reports,
        public readonly CarbonImmutable $until,
        public readonly ?CarbonImmutable $from = null,
    ) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 120];
    }

    public function failed(Throwable $e): void
    {
        // class only, never the message (it may carry SMTP detail)
        Log::error('The summary of the abuse reports could not be sent.', ['reports' => $this->reports, 'error' => $e::class]);
        rescue(fn () => app(AbuseReportDigestMark::class)->putBack($this->from));
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        if (! app(TenantMailer::class)->applyPlatform()) {
            throw new RuntimeException('The platform has no outbox set up; the summary of the abuse reports was not mailed.');
        }

        $total = ['count' => (string) $this->reports, 'date' => $this->until->subSecond()->setTimezone(AbuseReports::timezone())->format('d/m/Y')];
        $mail = (new MailMessage)
            ->subject(__('signup.report_digest.subject', $total))
            ->line(__('signup.report_digest.intro', $total));

        $told = 0;
        foreach ($this->websites as $website) {
            $count = array_sum($website['kinds']);
            $told += $count;
            $mail->line(__('signup.report_digest.website', [
                'website' => MailText::plain($website['website']),
                'count' => (string) $count,
                'kinds' => $this->kinds($website['kinds']),
            ]));
            foreach ($website['texts'] as $text) {
                $mail->line(implode(' · ', [
                    CarbonImmutable::parse($text['sent_at'])->setTimezone(AbuseReports::timezone())->format('H:i d/m/Y'),
                    AbuseReportKind::from($text['kind'])->label(),
                    $text['code'],
                ]).': '.MailText::plain(Str::limit($text['text'], self::TEXT_LENGTH, '…')));
            }
            $more = $count - count($website['texts']);
            if ($more > 0) {
                $mail->line(__('signup.report_digest.more', ['count' => (string) $more]));
            }
        }

        $others = $this->websiteCount - count($this->websites);

        return $others > 0
            ? $mail->line(__('signup.report_digest.more_websites', ['websites' => (string) $others, 'count' => (string) ($this->reports - $told)]))
            : $mail;
    }

    /** @param  array<string, int>  $counts */
    private function kinds(array $counts): string
    {
        $parts = [];
        foreach (AbuseReportKind::cases() as $kind) {
            if (isset($counts[$kind->value])) {
                $parts[] = $kind->label().': '.$counts[$kind->value];
            }
        }

        return implode(' · ', $parts);
    }
}
