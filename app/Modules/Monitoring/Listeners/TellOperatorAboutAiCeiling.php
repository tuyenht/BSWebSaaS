<?php

declare(strict_types=1);

namespace App\Modules\Monitoring\Listeners;

use App\Modules\Monitoring\Support\NoticeMailer;
use App\Modules\Shared\Events\AiDailyCeilingReached;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Mails the platform's operator, on the monitoring mailer, when an AI provider comes near its daily spending
 * ceiling and when it reaches it. The spending side sends each at most once a day for one ceiling (AiDailyCeilingReached).
 * Queued: the AI call that crossed the line may be a person's request, which never waits for the mail server.
 * Never throws.
 */
final readonly class TellOperatorAboutAiCeiling implements ShouldQueue
{
    public function __construct(private NoticeMailer $mailer) {}

    public function handle(AiDailyCeilingReached $event): void
    {
        if (! NoticeMailer::enabled()) {
            return;
        }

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
