<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiReserve;
use App\Modules\Shared\Ai\AiSlot;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Tenancy\Context\CurrentSite;
use Closure;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * One call that translates the few short texts of a settings form into ONE other language, for a form the
 * member still has to save or publish (the cookie notice, ConsentNoticeAiRun; the hover labels of the
 * contact buttons, ContactLabelsAiRun). Its callers check that the AI is on, that there is something to
 * send and how much of it, and say the outcome in their own words.
 *
 * The words are held and charged as AiSeoRun's are (AiTask::Translate, one slot per $job):
 *  - refused with nothing sent and nothing charged: fewer words left (the month's and the paid ones) than
 *    the call sends, paused after repeated failures, every slot taken or the same job already running;
 *  - the source words sent are held (AiGateway::reserve) and the words of the texts that came back
 *    are charged (never more than were held) in a savepoint of the request's transaction; a call that
 *    brings nothing back charges nothing, is recorded with its cost and counts toward the pause;
 *  - a real rollback of the request's transaction takes the charge back (DB::afterRollBack), as
 *    AiSeoRun's does.
 *
 * The caller authorizes first. Runs in the current site's tenant context. Holds no state.
 *
 * `why`: `done` (`texts` holds the translations) · `short` too few words left · `paused` · `busy` no slot, or
 * the book cannot say · `held` running parts hold the last words · `expiring` the paid words run out too soon ·
 * `failed` the call brought nothing back. `words`: what was charged. `state`: the month's words after the
 * charge, or as read when too few are left; null where nothing newer is known.
 *
 * @phpstan-type Outcome array{why: 'done'|'short'|'paused'|'busy'|'held'|'expiring'|'failed', texts: array<string, string>, words: int, state: array{used: int, limit: int, left: int, from_lots: int, lots_left: int}|null}
 */
final readonly class FormTextsAiRun
{
    public function __construct(private AiGateway $ai, private AiWordQuota $quota) {}

    /**
     * @param  non-empty-array<string, string>  $source  the texts to translate, by field (none blank)
     * @param  Closure(string, string): string  $clean  an answer as its field ($part, second) takes it; '' for one it does not take, which is not charged
     * @return Outcome
     */
    public function run(array $source, string $from, string $to, string $job, Closure $clean): array
    {
        $parts = array_keys($source);
        $texts = array_values($source);
        $units = max(1, AiWordQuota::words($texts));
        $state = $this->quota->state($this->ai->period());
        if ($state['left'] < $units) {
            return self::none('short', $state);
        }
        $siteId = app(CurrentSite::class)->id();
        $paused = $this->ai->pausedFor(AiTask::Translate, $siteId);
        if ($paused === null || $paused > 0) {
            return self::none('paused');
        }
        $slot = $this->ai->acquire(AiTask::Translate, $siteId, $job);
        if ($slot === null) {
            return self::none('busy');
        }

        $reached = false;
        $charged = false;
        try {
            $why = match ($this->ai->reserve($slot, $units, $state['limit'])) {
                AiReserve::Held => null,
                AiReserve::Expiring => 'expiring',
                AiReserve::Full => 'held',
                AiReserve::Busy => 'busy',
            };
            if ($why !== null) {
                return self::none($why);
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
                $answer = is_string($answer) ? $clean($answer, $part) : '';
                if ($answer !== '') {
                    $out[$part] = $answer;
                }
            }
            if ($out === []) {
                $this->ai->failed(AiTask::Translate, $siteId);
                $this->record($slot, 'failed', 'no_answer');

                return self::none('failed');
            }
            $words = min($units, max(1, AiWordQuota::words(array_values(array_intersect_key($source, $out)))));
            $used = DB::transaction(fn (): ?int => $this->ai->settle($slot, 'ok', $words));
            if ($used === null) {
                $this->ai->failed(AiTask::Translate, $siteId);
                $this->record($slot, 'skipped', 'expired');

                return self::none('failed');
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

        return ['why' => 'done', 'texts' => $out, 'words' => $words, 'state' => AiWordQuota::charged($state, $used)];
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

    /**
     * @param  'short'|'paused'|'busy'|'held'|'expiring'|'failed'  $why
     * @param  array{used: int, limit: int, left: int, from_lots: int, lots_left: int}|null  $state
     * @return Outcome
     */
    private static function none(string $why, ?array $state = null): array
    {
        return ['why' => $why, 'texts' => [], 'words' => 0, 'state' => $state];
    }
}
