<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiReserve;
use App\Modules\Shared\Ai\AiSlot;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Ai\SeoPair;
use App\Modules\Shared\Ai\SeoSource;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use Closure;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * One «Gợi ý tiêu đề & mô tả» of the post and page editor (board 07): the AI reads the form's text
 * (SeoSource) and gives one Google title and description to preview. Nothing is written to the content.
 *
 *  - Refused with nothing sent and nothing charged: AI off, no title, no text, fewer than `units` words
 *    left (the month's and the paid ones), paused after repeated failures, every slot taken, or the same item and language
 *    ($job) already running.
 *  - The words: `bs-ai.seo_pair.units` are held before the call (AiGateway::reserve) and the words of the
 *    pair that came back are charged, at least MIN_CHARGE and never more than were held, whatever the
 *    number of calls it took. No accepted pair (SeoPairLint refuses one too short) charges nothing; its
 *    calls are recorded with their cost and count toward the pause.
 *  - The charge is settled in a savepoint of the REQUEST's transaction, as a translation's is
 *    (AiTranslationRun), and the pair travels in that same request's answer, so no pair is shown that was
 *    not paid for. A rollback of that transaction (a database error that aborts it, a PHP error after the
 *    charge, which ends the request with an error page (Tenancy::enter), or a caller that rolls it back)
 *    takes the charge back (DB::afterRollBack): the hold row is back and goes at once, and the paid call
 *    counts toward the pause. Only an answer lost on its way to the browser after the commit leaves a
 *    charge with no pair shown: at most `units` words, as with any call that costs money (the writing panel
 *    shows it at the next press, SuggestsSeoInWriter). A committed charge is final. The hold is one row
 *    settled once, and the slot (with the $job lock) goes only after the commit or the rollback, so a
 *    second request for the same item cannot charge beside one still open.
 *  - A pair whose charge was refused (its hold ran out while the AI worked) is not shown.
 *
 * The caller authorizes first. Runs in the current site's tenant context. Holds no state.
 *
 * @phpstan-type State array{used: int, limit: int, left: int, from_lots: int, lots_left: int}
 * @phpstan-type Result array{pair: SeoPair|null, failed: bool, message: string, words: int, state: State|null}
 */
final readonly class AiSeoRun
{
    public function __construct(
        private AiGateway $ai,
        private AiWordQuota $quota,
        private SiteTranslationBrief $brief,
    ) {}

    /**
     * The least an accepted suggestion is charged (never more than units()). A call reads up to
     * `source_words` of the page whatever comes back, and the shortest pair SeoPairLint accepts (a title of
     * 20 characters, a description of 70) counts about 15 to 20 words in a language with spaces between
     * words (Japanese and Chinese count each character, so more): a pair that comes back shorter than
     * that, or one that counts few words because they are long, is charged as the shortest real answer is,
     * so no answer makes a call cheaper than a real one.
     */
    public const int MIN_CHARGE = 20;

    /** AI words one suggestion holds, and the most it is charged. */
    public static function units(): int
    {
        return max(1, Cast::int(config('bs-ai.seo_pair.units'), 45));
    }

    /**
     * `pair` when one came back and was charged; `failed` when the AI was asked and gave none; otherwise
     * refused before the call, with the reason in `message`.
     *
     * @param  string  $noContent  the sentence for an item with no text yet
     * @param  (Closure(): bool)|null  $given  asked once this job is held by nobody else: whether its pair came meanwhile, so that none is asked for (a refusal with no message)
     * @param  (Closure(SeoPair, int): void)|null  $keep  told of the pair and its words once the charge is committed, before the job is let go
     * @return Result
     */
    public function run(SeoSource $source, string $locale, string $job, string $noContent, ?Closure $given = null, ?Closure $keep = null): array
    {
        $why = match (true) {
            ! AiGateway::enabled(AiTask::SeoPair) => __('entries.seo_ai.off'),
            $source->title === '' => __('entries.seo_ai.err_title'),
            ! $source->hasContent() => $noContent,
            default => null,
        };
        if ($why !== null) {
            return self::refuse($why);
        }
        $units = self::units();
        $state = $this->quota->state($this->ai->period());
        if ($state['left'] < $units) {
            return self::refuse(self::short($state['left']), $state);
        }
        $siteId = app(CurrentSite::class)->id();
        $paused = $this->ai->pausedFor(AiTask::SeoPair, $siteId);
        if ($paused === null) {
            return self::refuse(__('entries.seo_ai.err_busy'));
        }
        if ($paused > 0) {
            return self::refuse(__('entries.seo_ai.err_paused', ['minutes' => max(1, (int) ceil($paused / 60))]));
        }
        $slot = $this->ai->acquire(AiTask::SeoPair, $siteId, $job);
        if ($slot === null) {
            return self::refuse(__('entries.seo_ai.err_busy'));
        }

        $reached = false;
        $charged = false;
        try {
            if ($given !== null && $given()) {
                return self::refuse('');
            }
            // built before anything is held: a fault reading the website's own data is not the AI's
            $source = $source->withBrand($this->brief->site($locale, $locale)['brand']);
            $why = match ($this->ai->reserve($slot, $units, $state['limit'])) {
                AiReserve::Held => null,
                AiReserve::Full => 'entries.seo_ai.err_held',
                AiReserve::Expiring => AiWordsShort::seoExpiringKey(),
                AiReserve::Busy => 'entries.seo_ai.err_busy',
            };
            if ($why !== null) {
                return self::refuse(__($why));
            }
            $reached = true;
            $slot->begin();
            $pair = $this->ask($source, $locale, $slot);
            if ($pair === null) {
                $this->ai->failed(AiTask::SeoPair, $siteId);
                $this->record($slot, 'failed', 'no_answer');

                return self::failed();
            }
            $words = min($units, max(self::MIN_CHARGE, AiWordQuota::words([$pair->title, $pair->description])));
            $used = DB::transaction(fn (): ?int => $this->ai->settle($slot, 'ok', $words));
            if ($used === null) {
                $this->ai->failed(AiTask::SeoPair, $siteId);
                $this->record($slot, 'skipped', 'expired');

                return self::failed();
            }
            $charged = true;
        } catch (Throwable $e) {
            // the savepoint that settled the hold was rolled back: the hold is back, and is let go
            $slot->unsettled();
            if ($reached) {
                $this->ai->failed(AiTask::SeoPair, $siteId);
            }

            throw $e;
        } finally {
            if (! $charged) {
                $slot->release();
            }
        }
        // the charge commits with the request; should its transaction roll back, the hold row is back and
        // goes at once, and the paid call counts toward the pause
        $ai = $this->ai;
        DB::afterCommit(static function () use ($slot, $keep, $pair, $words): void {
            try {
                $keep !== null && $keep($pair, $words);
            } finally {
                $slot->release();
            }
        });
        DB::afterRollBack(static function () use ($ai, $slot): void {
            $ai->failed(AiTask::SeoPair, $slot->siteId);
            $slot->unsettled();
            $slot->release();
        });
        $state = AiWordQuota::charged($state, $used);

        return ['pair' => $pair, 'failed' => false, 'words' => $words, 'state' => $state,
            'message' => Cast::string(__('entries.seo_ai.done', ['words' => self::number($words), 'left' => self::number($state['left'])]))];
    }

    /** «Không đủ từ AI — cần ~45, còn N.» */
    public static function short(int $left): string
    {
        return Cast::string(__('entries.seo_ai.short', ['need' => self::number(self::units()), 'left' => self::number($left)]));
    }

    private function ask(SeoSource $source, string $locale, AiSlot $slot): ?SeoPair
    {
        try {
            return $this->ai->suggestSeo($source, $locale, $slot);
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /** Records a call that charged nothing, its hold going with it; best effort, as AiTranslationRun's. */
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
        return ['pair' => null, 'failed' => true, 'message' => Cast::string(__('entries.seo_ai.err_failed')), 'words' => 0, 'state' => null];
    }

    /**
     * @param  State|null  $state
     * @return Result
     */
    private static function refuse(mixed $message, ?array $state = null): array
    {
        return ['pair' => null, 'failed' => false, 'message' => Cast::string($message), 'words' => 0, 'state' => $state];
    }

    /** A count as the admin writes it (18.500). */
    public static function number(int $n): string
    {
        return number_format($n, 0, ',', '.');
    }
}
