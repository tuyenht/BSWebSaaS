<?php

declare(strict_types=1);

namespace App\Modules\Monitoring\Listeners;

use App\Modules\Monitoring\Jobs\SendErrorNotice;
use App\Modules\Monitoring\Support\NoticeMailer;
use App\Modules\Shared\Events\AiDailyCeilingReached;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Mails the platform's operator, on the monitoring mailer, when an AI provider comes near its daily spending
 * ceiling and when it reaches it. The spending side sends each at most once a day for one ceiling (AiDailyCeilingReached).
 * Queued beside the error notices: the AI call that crossed the line may be a person's request, which never waits for
 * the mail server. A mail that cannot be sent is tried again, as no other one follows that day; the last failure is
 * written to the log. Never throws, so a broken mail server is not reported by a mail of its own.
 */
final class TellOperatorAboutAiCeiling implements ShouldQueue
{
    use InteractsWithQueue;

    /** Seconds before the second and the third try. */
    private const array WAITS = [60, 600];

    public string $connection = SendErrorNotice::CONNECTION;

    public string $queue = SendErrorNotice::QUEUE;

    public int $tries = 3;

    public int $timeout = 30;

    public function __construct(private readonly NoticeMailer $mailer) {}

    public function shouldQueue(AiDailyCeilingReached $event): bool
    {
        return NoticeMailer::enabled();
    }

    public function handle(AiDailyCeilingReached $event): void
    {
        try {
            $replace = [
                'provider' => $event->provider,
                'day' => $event->day,
                'percent' => $this->mailer->number($event->ceilingMicroUsd > 0 ? intdiv($event->spentMicroUsd * 100, $event->ceilingMicroUsd) : 100),
                'ceiling' => $this->usd($event->ceilingMicroUsd),
            ];
            $this->mailer->sendPlain(
                $this->mailer->t("monitoring.ai_ceiling.subject.{$event->threshold}", $replace),
                $this->mailer->t("monitoring.ai_ceiling.body.{$event->threshold}", $replace),
            );
        } catch (Throwable $e) {
            $wait = self::WAITS[$this->attempts() - 1] ?? null;
            if ($wait !== null) {
                $this->release($wait);

                return;
            }
            Log::warning('monitoring: AI ceiling notice could not be sent', ['threshold' => $event->threshold, 'error' => $e::class]);
        }
    }

    /** The exact amount, never through a float. */
    private function usd(int $micro): string
    {
        $fraction = rtrim(str_pad((string) ($micro % 1_000_000), 6, '0', STR_PAD_LEFT), '0');
        $mark = in_array(config('monitoring.locale'), ['en', 'ja', 'zh'], true) ? '.' : ',';

        return $this->mailer->number(intdiv($micro, 1_000_000)).($fraction === '' ? '' : $mark.$fraction);
    }
}
