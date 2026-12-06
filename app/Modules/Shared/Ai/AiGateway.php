<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai;

use App\Modules\Shared\Contracts\TextTranslator;
use App\Modules\Shared\Support\Cast;
use Closure;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use RuntimeException;
use Throwable;

/**
 * The one road every AI call of a website takes (docs/notes/ai-platform.md §2.3, phase P0): which jobs
 * are on, how many parts of one website and of the whole platform may call at once, the units a
 * running part holds against the website's book, the pause after repeated failures, and the call
 * itself. P0 wraps the translation path that already exists: the provider and model still come from
 * `.env` (config/bs-ai.php, `Shared\Contracts\TextTranslator`); P1 moves them to the console's tables
 * behind this same class.
 *
 * The caller (a module that owns the book, e.g. Admin's EntryAiTranslation with AiWordQuota) names the
 * website: Shared depends on no module, so the website's id comes in as a number.
 *
 *  - Parts at once (acquire()): one job split in parts (one per target language) runs its parts in
 *    separate requests, at most `bs-ai.<job>.concurrent` per website and `bs-ai.<job>.platform`
 *    across the platform (cache locks, held at most budget + 15 s). Each part holds an Octane worker
 *    for up to `budget` seconds, so a busy moment is refused in plain words by the caller, as is a
 *    moment the cache store is down; a store whose locks are not shared by every worker (database,
 *    file, a failover chain…) refuses every call and is reported.
 *  - Holding (reserve()): a part holds its units against the website's book before it calls, beside
 *    the units the website's other running parts hold, so two parts never both pass on the same last
 *    words. The hold is a cache value that lives and dies with the slot: the book itself is charged
 *    only once the part's result is written (the caller's savepoint), so a part that fails, is
 *    cancelled or never runs charges nothing, and a cache outage can never charge twice.
 *  - The pause (pausedFor()/failed()/succeeded()/wasted()): a website whose calls reach the AI and
 *    write nothing FAILURES times in FAILURE_WINDOW seconds is refused until the window passes. A
 *    provider failure is cleared by the next call that writes; a call that was answered and then
 *    could not be written (wasted()) is counted apart, and no success clears it.
 *
 * Holds no state (a slot carries the locks of one part).
 */
final readonly class AiGateway
{
    /** Cache drivers whose locks every worker shares (an array store is one worker's own: tests only). */
    private const array LOCK_DRIVERS = ['redis', 'memcached', 'dynamodb'];

    /** The most parts of one website that may run at once, whatever the configuration says. */
    private const int MAX_PARALLEL = 8;

    /** Calls of one website that reached the AI and wrote nothing, allowed in FAILURE_WINDOW seconds. */
    private const int FAILURES = 5;

    private const int FAILURE_WINDOW = 3600;

    /** Answered calls of one website that could not be written, allowed in FAILURE_WINDOW seconds. */
    private const int WASTED = 5;

    public function __construct(private TextTranslator $translator) {}

    /** Whether the job can run on this system (P0: translation, while its provider has a key). */
    public static function enabled(AiTask $task): bool
    {
        return $task === AiTask::Translate && AnthropicTextTranslator::configured();
    }

    /** How many parts of one website may call at once (`bs-ai.<job>.concurrent`, 1–MAX_PARALLEL). */
    public static function perSite(AiTask $task): int
    {
        return min(self::MAX_PARALLEL, max(1, Cast::int(config("bs-ai.{$task->value}.concurrent"), 2)));
    }

    /** How many parts may call at once across the platform (`bs-ai.<job>.platform`, at least 1). */
    public static function platform(AiTask $task): int
    {
        return max(1, Cast::int(config("bs-ai.{$task->value}.platform"), 2));
    }

    /** How many parts the editor sends at once: never more than a website or the platform may run. */
    public static function parts(AiTask $task): int
    {
        return min(self::perSite($task), self::platform($task));
    }

    /** How long a slot's locks and hold last when the part never lets them go. */
    private static function lockSeconds(AiTask $task): int
    {
        return max(1, Cast::int(config("bs-ai.{$task->value}.budget"), 25)) + 15;
    }

    /** Whether the cache store's locks are seen at once by every worker (else every call is refused). */
    private static function sharedLocks(): bool
    {
        $driver = config('cache.stores.'.Cast::string(config('cache.default')).'.driver');

        return in_array($driver, self::LOCK_DRIVERS, true) || ($driver === 'array' && app()->runningUnitTests());
    }

    /**
     * A free slot of the website's and one of the platform's, held; null when either is taken, the
     * cache store is down or its locks are not shared (nothing is held then).
     */
    public function acquire(AiTask $task, int $siteId): ?AiSlot
    {
        if (! self::sharedLocks()) {
            report(new RuntimeException('AI calls need a cache store whose locks every worker shares (Valkey)'));

            return null;
        }
        $seconds = self::lockSeconds($task);
        $prefix = 'ai-'.$task->value;
        /** @var list<Lock> $held */
        $held = [];
        try {
            $index = null;
            for ($i = 0; $i < self::perSite($task); $i++) {
                $lock = Cache::lock("{$prefix}:site:{$siteId}:{$i}", $seconds);
                if ($lock->get()) {
                    $held[] = $lock;
                    $index = $i;

                    break;
                }
            }
            if ($index !== null) {
                for ($i = 0; $i < self::platform($task); $i++) {
                    $lock = Cache::lock("{$prefix}:slot:{$i}", $seconds);
                    if ($lock->get()) {
                        $held[] = $lock;
                        // what an earlier holder of this slot left behind is not this part's
                        Cache::forget(AiSlot::holdKey($task, $siteId, $index));

                        return new AiSlot($task, $siteId, $index, $held);
                    }
                }
            }
        } catch (Throwable $e) {
            report($e);
        }
        AiSlot::releaseAll($held);

        return null;
    }

    /**
     * Hold $units for the part in $slot while it runs, when they fit in $left (what the website's book
     * has left) beside what its other running parts hold: true when held, false when they do not fit
     * (nothing held), null when the cache store cannot say (refused as busy by the caller). Read and
     * written under a short lock of the website, so two parts never both pass on the same units; a
     * closure for $left is read under that lock too, so a part that charged and let its hold go just
     * before is seen in the book.
     *
     * @param  int|Closure(): int  $left
     */
    public function reserve(AiSlot $slot, int $units, int|Closure $left): ?bool
    {
        $task = $slot->task;
        try {
            $held = Cache::lock('ai-'.$task->value.':hold-guard:'.$slot->siteId, 5)->block(3, static function () use ($slot, $task, $units, $left): bool {
                $keys = [];
                for ($i = 0; $i < self::perSite($task); $i++) {
                    if ($i !== $slot->index) {
                        $keys[] = AiSlot::holdKey($task, $slot->siteId, $i);
                    }
                }
                $others = 0;
                foreach ($keys === [] ? [] : Cache::many($keys) as $value) {
                    $others += max(0, Cast::int($value));
                }
                if ($units > ($left instanceof Closure ? $left() : $left) - $others) {
                    return false;
                }
                Cache::put(AiSlot::holdKey($task, $slot->siteId, $slot->index), $units, self::lockSeconds($task));

                return true;
            });

            return $held === true;
        } catch (LockTimeoutException) {
            return null;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * Translate $texts from $from to $to (AiTask::Translate) with the configured provider and model:
     * one string per text, null for a text left untranslated (Shared\Contracts\TextTranslator).
     *
     * @param  list<string>  $texts
     * @return list<string|null>
     */
    public function translate(array $texts, string $from, string $to): array
    {
        return $this->translator->translate($texts, $from, $to);
    }

    /**
     * One translation call with $model, timed, with the tokens it used — for `ai:eval`, which compares
     * models on fixed samples; never on a website's path (no slot, no book, no retry).
     *
     * @param  list<string>  $texts
     * @return array{answers: list<string|null>, input: int, output: int, ms: int, error: string|null}
     */
    public function probe(array $texts, string $from, string $to, string $model): array
    {
        $started = hrtime(true);
        $none = array_map(static fn (string $text): ?string => null, $texts);
        try {
            $answer = AnthropicTextTranslator::once($texts, $from, $to, $model, max(1, Cast::int(config('bs-ai.translate.timeout'), 20)));
            $result = ['answers' => $answer['answers'] ?? $none, 'input' => $answer['input'], 'output' => $answer['output'], 'error' => $answer['answers'] === null ? 'shape' : null];
        } catch (Throwable $e) {
            $result = ['answers' => $none, 'input' => 0, 'output' => 0, 'error' => $e::class];
        }

        return [...$result, 'ms' => (int) round((hrtime(true) - $started) / 1_000_000)];
    }

    /**
     * Seconds the website's job is paused for after repeated failures (0: not paused), or null when
     * the count cannot be read (the caller refuses as busy).
     */
    public function pausedFor(AiTask $task, int $siteId): ?int
    {
        try {
            $seconds = 0;
            foreach ([[self::failureKey($task, $siteId), self::FAILURES], [self::wastedKey($task, $siteId), self::WASTED]] as [$key, $allowed]) {
                if (RateLimiter::tooManyAttempts($key, $allowed)) {
                    $seconds = max($seconds, 1, RateLimiter::availableIn($key));
                }
            }

            return $seconds;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /** One more call of this website reached the AI and wrote nothing (a cache error is only reported). */
    public function failed(AiTask $task, int $siteId): void
    {
        try {
            RateLimiter::hit(self::failureKey($task, $siteId), self::FAILURE_WINDOW);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * One more call of this website was answered (and paid for) but its result could not be written:
     * counted toward the pause apart from failures, so a later success never clears it.
     */
    public function wasted(AiTask $task, int $siteId): void
    {
        try {
            RateLimiter::hit(self::wastedKey($task, $siteId), self::FAILURE_WINDOW);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** A call wrote its result: the website's provider failures start again from none. */
    public function succeeded(AiTask $task, int $siteId): void
    {
        try {
            RateLimiter::clear(self::failureKey($task, $siteId));
        } catch (Throwable $e) {
            report($e);
        }
    }

    private static function failureKey(AiTask $task, int $siteId): string
    {
        return 'ai-'.$task->value.'-fail:'.$siteId;
    }

    private static function wastedKey(AiTask $task, int $siteId): string
    {
        return 'ai-'.$task->value.'-wasted:'.$siteId;
    }
}
