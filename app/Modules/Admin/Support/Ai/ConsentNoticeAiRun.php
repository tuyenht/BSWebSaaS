<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use App\Modules\Admin\Support\Locales;
use App\Modules\Admin\Support\Settings\ConsentNoticeWords;
use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiReserve;
use App\Modules\Shared\Ai\AiSlot;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * «Dịch từ <ngôn ngữ mặc định> (AI)» of the cookie notice (Cài đặt › Tích hợp, board c-dong-y-cookie
 * 5/5b): the editor's words of the default language, translated into ONE other language, for the parts
 * of that language that are still blank (a part the member wrote is never replaced). Nothing is
 * published: the words go into the form, as the member's own typing would.
 *
 * The words are held and charged as AiSeoRun's are (AiTask::Translate, one slot per language as a job):
 *  - refused with nothing sent and nothing charged: AI off, nothing to translate, more characters than
 *    the block's fields hold (MAX_CHARS), fewer words left (the month's and the paid ones) than the call sends, paused after
 *    repeated failures, every slot taken or the same language already running;
 *  - the source words sent are held (AiGateway::reserve) and the words of the texts that came back
 *    are charged (never more than were held) in a savepoint of the request's transaction; a call that
 *    brings nothing back charges nothing, is recorded with its cost and counts toward the pause;
 *  - a real rollback of the request's transaction takes the charge back (DB::afterRollBack), as
 *    AiSeoRun's does.
 *
 * The caller authorizes first. Runs in the current site's tenant context. Holds no state.
 *
 * @phpstan-type Result array{texts: array<string, string>, failed: bool, message: string, left: int|null}
 */
final readonly class ConsentNoticeAiRun
{
    /**
     * The most characters one call sends: what the block's five fields hold together (60 + 280 + 3 × 20,
     * ConsentNoticeSettings::FIELDS), so a caller that skipped their lengths still sends no more.
     */
    public const int MAX_CHARS = 400;

    public function __construct(private AiGateway $ai, private AiWordQuota $quota) {}

    /**
     * The sentence for a month with too few AI words left: only a member who may buy more
     * (AiWordsShort::mayBuy(), or the caller's own answer to it) is told to; anyone else is told whom to ask.
     */
    public static function outMessage(?bool $mayBuy = null): string
    {
        return Cast::string(__($mayBuy ?? AiWordsShort::mayBuy() ? 'admin.int.cn.ai_out' : 'admin.int.cn.ai_out_ask'));
    }

    /**
     * @param  array<string, string>  $source  the default language's words to translate, by part (none blank)
     * @return Result the translated words by part when `failed` is false and `texts` is not empty
     */
    public function run(array $source, string $from, string $to): array
    {
        if (! AiGateway::enabled(AiTask::Translate)) {
            return self::refuse(__('admin.int.cn.ai_off', ['lang' => Cast::string(Locales::label($to))]));
        }
        if ($source === []) {
            return self::refuse(__('admin.int.cn.ai_nothing', ['lang' => Cast::string(Locales::label($from))]));
        }
        $parts = array_keys($source);
        $texts = array_values($source);
        if (array_sum(array_map(mb_strlen(...), $texts)) > self::MAX_CHARS) {
            return self::refuse(__('admin.int.cn.ai_too_long', ['lang' => Cast::string(Locales::label($from))]));
        }
        $units = max(1, AiWordQuota::words($texts));
        $state = $this->quota->state($this->ai->period());
        if ($state['left'] < $units) {
            return self::refuse(self::outMessage(), $state['left']);
        }
        $siteId = app(CurrentSite::class)->id();
        $paused = $this->ai->pausedFor(AiTask::Translate, $siteId);
        if ($paused === null || $paused > 0) {
            return self::refuse(__('admin.int.cn.ai_paused'));
        }
        $slot = $this->ai->acquire(AiTask::Translate, $siteId, 'consent-notice:'.$to);
        if ($slot === null) {
            return self::refuse(__('admin.int.cn.ai_paused'));
        }

        $reached = false;
        $charged = false;
        try {
            $why = match ($this->ai->reserve($slot, $units, $state['limit'])) {
                AiReserve::Held => null,
                AiReserve::Expiring => AiWordsShort::expiringKey(),
                AiReserve::Full, AiReserve::Busy => 'admin.int.cn.ai_paused',
            };
            if ($why !== null) {
                return self::refuse(__($why));
            }
            $reached = true;
            $slot->begin();
            try {
                $answers = $this->ai->translate($texts, $from, $to, null, $slot);
            } catch (Throwable $e) {
                report($e);
                $answers = [];
            }
            $out = [];
            foreach ($parts as $i => $part) {
                $answer = $answers[$i] ?? null;
                $answer = is_string($answer) ? ConsentNoticeWords::trim($answer) : '';
                if ($answer !== '') {
                    $out[$part] = $answer;
                }
            }
            if ($out === []) {
                $this->ai->failed(AiTask::Translate, $siteId);
                $this->record($slot, 'failed', 'no_answer');

                return self::failed();
            }
            $words = min($units, max(1, AiWordQuota::words(array_values(array_intersect_key($source, $out)))));
            $used = DB::transaction(fn (): ?int => $this->ai->settle($slot, 'ok', $words));
            if ($used === null) {
                $this->ai->failed(AiTask::Translate, $siteId);
                $this->record($slot, 'skipped', 'expired');

                return self::failed();
            }
            $charged = true;
        } catch (Throwable $e) {
            $slot->unsettled();
            if ($reached) {
                $this->ai->failed(AiTask::Translate, $siteId);
            }

            throw $e;
        } finally {
            if (! $charged) {
                $slot->release();
            }
        }
        $ai = $this->ai;
        DB::afterCommit(static fn () => $slot->release());
        DB::afterRollBack(static function () use ($ai, $slot): void {
            $ai->failed(AiTask::Translate, $slot->siteId);
            $slot->unsettled();
            $slot->release();
        });

        return ['texts' => $out, 'failed' => false, 'left' => AiWordQuota::charged($state, $used)['left'], 'message' => ''];
    }

    /** Records a call that charged nothing, its hold going with it; best effort, as AiSeoRun's. */
    private function record(AiSlot $slot, string $status, string $code): void
    {
        try {
            DB::transaction(fn () => $this->ai->settle($slot, $status, 0, $code));
        } catch (Throwable $e) {
            $slot->unsettled();
            report($e);
        }
    }

    /** @return Result */
    private static function failed(): array
    {
        return ['texts' => [], 'failed' => true, 'message' => Cast::string(__('admin.int.cn.ai_failed')), 'left' => null];
    }

    /** @return Result */
    private static function refuse(mixed $message, ?int $left = null): array
    {
        return ['texts' => [], 'failed' => false, 'message' => Cast::string($message), 'left' => $left];
    }
}
