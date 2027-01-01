<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai;

use App\Modules\Shared\Ai\Editing\CheckRequest;
use App\Modules\Shared\Ai\Editing\EditedPassage;
use App\Modules\Shared\Ai\Editing\EditedText;
use App\Modules\Shared\Ai\Editing\EditRequest;
use App\Modules\Shared\Ai\Editing\TextEditorException;
use App\Modules\Shared\Ai\Editing\TextVerdict;
use App\Modules\Shared\Ai\Writing\PostBrief;
use App\Modules\Shared\Ai\Writing\PostOutline;
use App\Modules\Shared\Ai\Writing\PostWriterException;
use App\Modules\Shared\Ai\Writing\VoiceManner;
use App\Modules\Shared\Ai\Writing\WrittenFinish;
use App\Modules\Shared\Ai\Writing\WrittenOutline;
use App\Modules\Shared\Ai\Writing\WrittenSection;
use App\Modules\Shared\Contracts\AiUsageBook;
use App\Modules\Shared\Contracts\ModelPrices;
use App\Modules\Shared\Contracts\PostWriter;
use App\Modules\Shared\Contracts\SeoSuggester;
use App\Modules\Shared\Contracts\TextEditor;
use App\Modules\Shared\Contracts\TextTranslator;
use App\Modules\Shared\Contracts\VoiceLearner;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\WaitingPlaces;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;
use Throwable;

/**
 * The one road every AI call of a website takes (docs/notes/ai-platform.md §2.3, phase P0): which jobs
 * are on, how many parts of one website and of the whole platform may call at once, the units a
 * running part holds against the website's book, the pause after repeated failures, and the call
 * itself. P0 wraps the translation path that already exists and the suggestion of a Google title and
 * description: the provider and model still come from the server configuration (config/bs-ai.php,
 * `Shared\Contracts\TextTranslator`, `Shared\Contracts\SeoSuggester`); the key from AiKeySource, for each
 * call (AiProviderCall).
 *
 * The caller (a module, e.g. Admin's EntryAiTranslation) names the website for the slots: Shared
 * depends on no module, so the website's id comes in as a number. The book behind the holds is
 * Shared\Contracts\AiUsageBook (Admin's database ledger, pooled per subscription).
 *
 *  - Parts at once (acquire()): one job split in parts (one per target language) runs its parts in
 *    separate requests, at most `bs-ai.<job>.concurrent` per website and `bs-ai.<job>.platform`
 *    across the platform (cache locks, held at most lockSeconds(): budget + timeout + 25 s). One
 *    website never takes every slot of the platform: while the platform has more than one, a website gets one fewer at most. A part that runs inside a web
 *    request (AiTask::waitsInRequest()) holds its Octane worker for up to `budget` seconds, so it also
 *    takes one of the places these waits share (Shared\Support\WaitingPlaces), last: together they leave
 *    one worker for pages, and one website never holds every place. A part on the queue takes none. A busy moment is refused in plain words by the
 *    caller, as is a moment the cache store is down; a store whose locks are not shared by every worker (database,
 *    file, a failover chain…) refuses every call and is reported.
 *  - Holding (reserve()): a part holds its units in the subscription's book before it calls, beside
 *    what every running part of the subscription's websites holds, so two parts never both pass on
 *    the same last words. The hold is a database row committed at once on its own (AiUsageBook::hold),
 *    alive for holdSeconds(): a cache outage loses no hold, and a worker that dies mid-call leaves a
 *    hold that stops counting by itself. The book is charged only by settle(), once the part's result
 *    is written, in the caller's savepoint; a part that fails, is cancelled or never runs charges
 *    nothing (its hold is let go by AiSlot::release(), or expires).
 *  - The pause (pausedFor()/failed()): a website whose calls reach the AI and write nothing FAILURES
 *    times in FAILURE_WINDOW seconds is refused until the window passes. No call that writes clears
 *    the count: whether a provider answered cannot always be told apart from no answer, so a cheap
 *    success between costly ones must never reset it. Only an operator lifts a pause early
 *    (clearPause(), `ai:unpause`).
 *  - The cost (settle()): every provider call of the part (the first, a retry, a repair) is added to
 *    the slot's AiUsageMeter by the translator; settle() records their tokens (all input tokens, and
 *    of them the ones written to and read from the prompt cache) and their cost at the model's list
 *    prices in force when the part began (ModelPrices, else `bs-ai.prices`; micro-USD per million tokens,
 *    each kind of token at its own price, rounded up), on every attempt it records — charged, failed or skipped. The customer's units never depend
 *    on how many calls it took nor on the tokens: they are the words.
 *  - An edit of a text (editText(), AiTask::Rewrite): what its caller does.
 *    1. Refuse a request whose fault() is not null. acquire() a slot, reserve() editWords($request) for it,
 *       begin() it, then editText() with no database transaction open. A check (checkText(), AiTask::Check) is
 *       the same with 0 words.
 *    2. In ONE transaction: lock the row the texts belong to; go on only while it still waits for this run; keep
 *       of the texts those whose passage has not changed since it was read; settle() `ok` with editCharge() of
 *       exactly the texts kept (0 when none is); store those texts, and no other, with the words charged. When
 *       settle() answers null the hold ran out: store nothing.
 *    3. When that transaction was rolled back: AiSlot::unsettled(). Then, as after a TextEditorException, a run
 *       that is gone or a hold that ran out: settle() `failed` or `skipped` with 0 words in a transaction of its
 *       own, so the provider's cost is recorded and the customer pays nothing; and failed(), but not after an
 *       exception whose failure made no call (TextEditorFailure::reachedAi()): it says nothing of the AI, and
 *       five of them would pause the website.
 *    4. release() the slot whatever happened, after the commit.
 *
 * Holds no state (a slot carries the locks and the hold of one part). The cache keeps only the slots'
 * locks and the failure pause, never a unit of the book.
 */
final readonly class AiGateway
{
    /** The number the platform's own calls go under, in place of a website's id (those start at 1). */
    public const int PLATFORM = 0;

    /** The most parts of one website that may run at once, whatever the configuration says. */
    private const int MAX_PARALLEL = 8;

    /** Calls of one website that reached the AI and wrote nothing, allowed in FAILURE_WINDOW seconds. */
    private const int FAILURES = 5;

    private const int FAILURE_WINDOW = 3600;

    /**
     * Seconds a hold outlives the slot's locks: the settle needs at least 60 s of its hold left (so its
     * request commits before the hold could stop counting), and the AI call ends within lockSeconds().
     */
    private const int HOLD_MARGIN = 120;

    /**
     * The longest laravel/ai waits before it sends a call again: a 429 or overloaded answer is retried
     * once after its Retry-After, used only when it is at most 10 s
     * (vendor/laravel/ai/src/Gateway/Concerns/HandlesFailoverErrors.php:28-33 retry(2, …) and :106).
     */
    private const int PROVIDER_RETRY_WAIT = 10;

    /** Seconds the slot's locks outlast the AI calls, for the work around them (reading, settling). */
    private const int LOCK_MARGIN = 15;

    /** SQLSTATEs of a hold that waited too long for another part's (lock_timeout, statement_timeout). */
    private const array BUSY_STATES = ['55P03', '57014'];

    public function __construct(private TextTranslator $translator, private AiUsageBook $book, private SeoSuggester $suggester, private PostWriter $writer, private TextEditor $editor, private VoiceLearner $learner) {}

    /**
     * Whether the job can run on this system (P0: translation and the Google title and description, while
     * their provider may be called; writing a post, editing a text, checking one and learning a manner of writing, while each is switched on as well).
     */
    public static function enabled(AiTask $task): bool
    {
        return match ($task) {
            AiTask::Translate => AnthropicTextTranslator::configured(),
            AiTask::SeoPair => AnthropicSeoSuggester::configured(),
            AiTask::WritePost => AnthropicPostWriter::configured(),
            AiTask::Rewrite, AiTask::Check => AnthropicTextEditor::configured($task),
            AiTask::LearnVoice => AnthropicVoiceLearner::configured(),
            default => false,
        };
    }

    /**
     * How many parts of one website may call at once (`bs-ai.<job>.concurrent`, 1–MAX_PARALLEL), and
     * fewer than the platform's slots whenever it has more than one, so one website never holds them all.
     */
    public static function perSite(AiTask $task): int
    {
        $platform = self::platform($task);
        $cap = $platform > 1 ? $platform - 1 : 1;

        return min(self::MAX_PARALLEL, $cap, max(1, Cast::int(config("bs-ai.{$task->value}.concurrent"), 2)));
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

    /**
     * How long a slot's locks last when the part never lets them go: longer than the part's calls can
     * run. A call starts only while `budget` lasts and stops after `timeout`, but laravel/ai sends a 429
     * or overloaded call once more after waiting up to PROVIDER_RETRY_WAIT, with the same `timeout`; so
     * the last call may end `budget` + PROVIDER_RETRY_WAIT + `timeout` after the start, and LOCK_MARGIN
     * more covers the rest of the part. A lock that ran out while a call still runs would let one more
     * part past the platform's limit.
     */
    public static function lockSeconds(AiTask $task): int
    {
        $budget = max(1, Cast::int(config("bs-ai.{$task->value}.budget"), 25));
        $timeout = max(1, Cast::int(config("bs-ai.{$task->value}.timeout"), 20));

        return $budget + $timeout + self::PROVIDER_RETRY_WAIT + self::LOCK_MARGIN;
    }

    /** How long a part's hold on the book lasts when the part never settles nor lets it go (a dead worker). */
    public static function holdSeconds(AiTask $task): int
    {
        return self::lockSeconds($task) + self::HOLD_MARGIN;
    }

    /**
     * A free slot of the website's and one of the platform's, held, and for a job that runs inside a web
     * request one of the places all long waits share; null when any of them is taken, when $job (one piece
     * of work of the website, such as an entry's language) is already running, when the cache store is down
     * or its locks are not shared (nothing is held then).
     */
    public function acquire(AiTask $task, int $siteId, ?string $job = null): ?AiSlot
    {
        if (! WaitingPlaces::sharedLocks()) {
            report(new RuntimeException('AI calls need a cache store whose locks every worker shares (Valkey)'));

            return null;
        }
        $seconds = self::lockSeconds($task);
        $prefix = 'ai-'.$task->value;
        /** @var list<Lock> $held */
        $held = [];
        try {
            // one part per job (an entry's language): a second request for it is refused before it pays
            if ($job !== null) {
                $lock = Cache::lock("{$prefix}:job:{$siteId}:{$job}", $seconds);
                if (! $lock->get()) {
                    return null;
                }
                $held[] = $lock;
            }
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
                    if (! $lock->get()) {
                        continue;
                    }
                    $held[] = $lock;
                    if ($task->waitsInRequest()) {
                        $place = WaitingPlaces::take($siteId, $seconds);
                        if ($place === null) {
                            break;
                        }
                        array_push($held, ...$place);
                    }

                    return new AiSlot($task, $siteId, $index, $held, $this->book);
                }
            }
        } catch (Throwable $e) {
            report($e);
        }
        AiSlot::releaseAll($held);

        return null;
    }

    /** The quota period running now (AiUsageBook::period()), Y-m-d. */
    public function period(): string
    {
        return $this->book->period();
    }

    /**
     * Hold $units of the job's book for the part in $slot, when what the subscription used and what
     * its running parts hold leave room for them within $limit. Anything but AiReserve::Held held
     * nothing and says why (Full, Expiring, or Busy when the book cannot say); the caller refuses.
     * A part that is free of charge ($units 0) holds nothing and is recorded by settle() as any other, for a job
     * that may be free (AiTask::mayBeFree()); the book refuses 0 units of any other.
     * $userId: the person a queued part runs for (null: whoever is signed in).
     */
    public function reserve(AiSlot $slot, int $units, int $limit, ?int $userId = null): AiReserve
    {
        try {
            $hold = new AiHold((string) Str::ulid(), $slot->task, $units, $limit, $this->book->period(), self::holdSeconds($slot->task), $slot->siteId, $userId);
            $free = $units === 0 && $slot->task->mayBeFree();
            if (! $free && $this->book->hold($hold) === null) {
                return $this->book->refusedByExpiry($hold) ? AiReserve::Expiring : AiReserve::Full;
            }
        } catch (QueryException $e) {
            // waiting for another part's hold too long is «busy»; any other database error is the
            // caller's, never an answer of «busy»
            if (! in_array(Cast::string($e->errorInfo[0] ?? null), self::BUSY_STATES, true)) {
                throw $e;
            }
            report($e);

            return AiReserve::Busy;
        } catch (Throwable $e) {
            report($e);

            return AiReserve::Busy;
        }
        $slot->held($hold);

        return AiReserve::Held;
    }

    /**
     * Record the part's attempt and charge $units of its hold ($status ok), or record a call that
     * charged nothing ($status failed / skipped, $units 0): inside the caller's transaction, the hold
     * let go with it, with the tokens of every provider call the part made, their cost, the catalog
     * channel they went through and the stored key they used (channelOf(), AiUsageMeter::keyId()). The
     * subscription's used units after, or null when the charge was refused (the hold ran out: nothing
     * written, the hold left to AiSlot::release(); the caller then records the call as skipped).
     */
    public function settle(AiSlot $slot, string $status, int $units, ?string $errorCode = null): ?int
    {
        $hold = $slot->hold();
        if ($hold === null) {
            throw new LogicException('An AI part is settled only after its units were held.');
        }
        if ($units > $hold->units) {
            throw new LogicException('An AI part is charged no more than it held.');
        }
        $input = $slot->usage->inputTokens();
        $output = $slot->usage->outputTokens();
        $cacheRead = $slot->usage->cacheReadTokens();
        $cacheWrite = $slot->usage->cacheWriteTokens();
        $channel = self::channelOf($slot->task, $slot->usage);
        $used = $this->book->settle(
            $hold, $slot->attempt(), $status, $units, $errorCode, $slot->latencyMs(),
            $input, $output, self::costMicroUsd($slot->task, $input, $output, $cacheRead, $cacheWrite, $slot->startedAt(), self::candidatesOf($slot->task, $slot->usage)),
            $cacheRead, $cacheWrite, $channel, $slot->usage->keyId(),
        );
        if ($used !== null) {
            $slot->settled();
        }

        return $used;
    }

    /**
     * Translate $texts from $from to $to (AiTask::Translate) with the configured provider and model:
     * one string per text, null for a text left untranslated (Shared\Contracts\TextTranslator).
     *
     * @param  list<string>  $texts
     * @param  TranslationContext|null  $context  what the texts are (a title, a navigation page…), when known
     * @param  AiSlot|null  $slot  the running part: every provider call is added to its usage
     * @return list<string|null>
     */
    public function translate(array $texts, string $from, string $to, ?TranslationContext $context = null, ?AiSlot $slot = null): array
    {
        return $this->translator->translate($texts, $from, $to, $context, $slot?->usage);
    }

    /**
     * A Google title and description for $source in $language (AiTask::SeoPair) with the configured
     * provider and model; null when no accepted pair came back (Shared\Contracts\SeoSuggester). Every
     * provider call is added to the running part's usage.
     */
    public function suggestSeo(SeoSource $source, string $language, AiSlot $slot): ?SeoPair
    {
        return $this->suggester->suggest($source, $language, $slot->usage);
    }

    /**
     * The outline of a post (AiTask::WritePost, Shared\Contracts\PostWriter). A post takes many steps; a
     * slot's locks and hold last for one (lockSeconds), so each step has a slot of its own. Every
     * provider call is added to the slot's usage, also when the step throws.
     *
     * @throws PostWriterException
     */
    public function writeOutline(PostBrief $brief, AiSlot $slot): WrittenOutline
    {
        return $this->writer->outline($brief, $slot->usage);
    }

    /**
     * One row of a post's outline, written; $digest and $replaced as PostWriter::section takes them.
     *
     * @throws PostWriterException
     */
    public function writeSection(PostBrief $brief, PostOutline $outline, int $index, string $endOfPrevious, AiSlot $slot, string $digest = '', string $replaced = ''): WrittenSection
    {
        return $this->writer->section($brief, $outline, $index, $endOfPrevious, $digest, $replaced, $slot->usage);
    }

    /**
     * The titles and the excerpt of a written post.
     *
     * @throws PostWriterException
     */
    public function finishPost(PostBrief $brief, PostOutline $outline, string $digest, AiSlot $slot): WrittenFinish
    {
        return $this->writer->finish($brief, $outline, $digest, $slot->usage);
    }

    /**
     * Passages of a text edited (AiTask::Rewrite, Shared\Contracts\TextEditor); the class comment says what the
     * caller does around it. Every provider call is added to the slot's usage, also when it throws.
     *
     * @throws TextEditorException
     */
    public function editText(EditRequest $request, AiSlot $slot): EditedText
    {
        self::slotOf(AiTask::Rewrite, $slot);

        return $this->editor->edit($request, $slot->usage);
    }

    /**
     * The one question a text's quality check asks a model (AiTask::Check). It is free: held and settled with 0
     * words, its cost recorded all the same.
     *
     * @throws TextEditorException
     */
    public function checkText(CheckRequest $request, AiSlot $slot): TextVerdict
    {
        self::slotOf(AiTask::Check, $slot);

        return $this->editor->check($request, $slot->usage);
    }

    /**
     * How the website's posts are written (AiTask::LearnVoice, Shared\Contracts\VoiceLearner): choices of the closed
     * list, never none. Free as checkText() is.
     *
     * @param  list<string>  $texts  the beginning of each post, plain text
     * @return non-empty-list<VoiceManner>
     *
     * @throws PostWriterException
     */
    public function learnVoice(array $texts, string $language, AiSlot $slot): array
    {
        self::slotOf(AiTask::LearnVoice, $slot);

        return $this->learner->learn($texts, $language, $slot->usage);
    }

    /** The most AI words an edit may cost, held before its call. */
    public static function editWords(EditRequest $request): int
    {
        return $request->most() * self::wordsPerWord();
    }

    /**
     * What an edit costs in AI words: the words of the texts that are used, each `bs-ai.rewrite.words_per_word`
     * times, never more than the slot holds. A passage left as it was, or whose text is not used, costs nothing.
     *
     * @param  list<EditedPassage>  $used
     */
    public static function editCharge(AiSlot $slot, array $used): int
    {
        $hold = $slot->hold();

        return $hold === null ? 0 : min($hold->units, self::wordsOf($used) * self::wordsPerWord());
    }

    /**
     * editCharge() for a request nothing was held for, as if editWords() of it had been: `ai:eval`.
     *
     * @param  list<EditedPassage>  $used
     */
    public static function editCost(EditRequest $request, array $used): int
    {
        return min(self::editWords($request), self::wordsOf($used) * self::wordsPerWord());
    }

    /** @param  list<EditedPassage>  $used */
    private static function wordsOf(array $used): int
    {
        return AiWords::count(array_map(static fn (EditedPassage $passage): string => $passage->text, $used));
    }

    private static function wordsPerWord(): int
    {
        return max(1, Cast::int(config('bs-ai.rewrite.words_per_word'), 6));
    }

    /** A call on another job's slot would be priced at that job's model and counted in its slots. */
    private static function slotOf(AiTask $task, AiSlot $slot): void
    {
        if ($slot->task !== $task) {
            throw new LogicException("This call needs a slot of the job {$task->value}, not {$slot->task->value}.");
        }
    }

    /**
     * The cost in micro-USD of the job's tokens at its model's list prices (listPrice(), micro-USD per
     * million tokens) in force at $at, the moment of the call (null: now), rounded up once so a cost is
     * never understated; 0 when the model has no price (reported, so the gap is seen).
     *
     * $input counts ALL input tokens, as laravel/ai's TextUsage::$inputTokens does; $cacheRead and
     * $cacheWrite are the part of them read from and written to the prompt cache. The plain part
     * ($input less both) is priced at `input`, a cache write at `cache_write`, a cache read at
     * `cache_read`. Cache counts that pass $input are priced in full, with no plain part:
     * never less than they say. With no cache tokens the cost is exactly $input × `input` + $output ×
     * `output`, rounded up. $among: candidatesOf() the calls; the price is then one of theirs, never another provider's.
     *
     * @param  list<int>|null  $among
     */
    public static function costMicroUsd(AiTask $task, int $input, int $output, int $cacheRead = 0, int $cacheWrite = 0, ?CarbonInterface $at = null, ?array $among = null): int
    {
        return self::modelCostMicroUsd(Cast::string(config("bs-ai.{$task->value}.model")), $input, $output, $cacheRead, $cacheWrite, AiProviderCall::providerOf($task->value), $at, $among);
    }

    /**
     * costMicroUsd() for a model by name, whatever job it is set to: `ai:eval` compares models no job uses.
     * $provider: the one that was called; null, not known: the server configuration's price.
     *
     * @param  list<int>|null  $among
     */
    public static function modelCostMicroUsd(string $model, int $input, int $output, int $cacheRead = 0, int $cacheWrite = 0, ?string $provider = null, ?CarbonInterface $at = null, ?array $among = null): int
    {
        $input = max(0, $input);
        $output = max(0, $output);
        $cacheRead = max(0, $cacheRead);
        $cacheWrite = max(0, $cacheWrite);
        if ($input === 0 && $output === 0 && $cacheRead === 0 && $cacheWrite === 0) {
            return 0;
        }
        $price = self::listPrice($provider, $model, $at ?? now(), $among);
        if ($price === null) {
            // the checks after a release count the words «has no list price (» in the log: they stay together
            report(new RuntimeException("AI model {$model} has no list price (ai_model_prices, bs-ai.prices) for the provider called: its cost is recorded as 0."));

            return 0;
        }
        $plain = max(0, $input - $cacheRead - $cacheWrite);
        $micro = $plain * $price->input
            + $cacheWrite * ($price->cacheWrite ?? intdiv($price->input * 5 + 3, 4))
            + $cacheRead * ($price->cacheRead ?? $price->input)
            + $output * $price->output;

        return intdiv($micro + 999_999, 1_000_000);
    }

    /**
     * The model's price in force at $at: the bound ModelPrices', else the server configuration's
     * (`bs-ai.prices.<model>`), else null. A prompt cache price the first does not know is the configuration's
     * only while both name the same input price, so it belongs to the same list; otherwise it stays unknown, and
     * a write is priced at 1.25× the input (rounded up) and a read at the input price: never less than it cost.
     *
     * @param  list<int>|null  $among
     */
    private static function listPrice(?string $provider, string $model, CarbonInterface $at, ?array $among): ?ModelPrice
    {
        $entry = config('bs-ai.prices.'.$model);
        $configured = is_array($entry) ? new ModelPrice(
            max(0, Cast::int($entry['input'] ?? null)),
            max(0, Cast::int($entry['output'] ?? null)),
            isset($entry['cache_write']) ? max(0, Cast::int($entry['cache_write'])) : null,
            isset($entry['cache_read']) ? max(0, Cast::int($entry['cache_read'])) : null,
        ) : null;
        $listed = $provider !== null && app()->bound(ModelPrices::class) ? app(ModelPrices::class)->inForce($provider, $model, $at, $among) : null;
        if ($listed === null || $configured === null || $listed->input !== $configured->input) {
            return $listed ?? $configured;
        }

        return new ModelPrice($listed->input, $listed->output, $listed->cacheWrite ?? $configured->cacheWrite, $listed->cacheRead ?? $configured->cacheRead);
    }

    /**
     * The catalog channel (ModelPrices) the calls of $usage went through, for the job's provider and model; null
     * when it is not known for certain, and when no call was sent, without asking. The channel of a call made with a
     * stored key belongs to that key's provider, so calls made with the keys of two providers have none in common,
     * and calls made with a stored key and with the server configuration's have one only when both name the same.
     * Asked with the provider and model of costMicroUsd(), so the two share one read.
     */
    public static function channelOf(AiTask $task, AiUsageMeter $usage): ?int
    {
        if (! $usage->wasSent() || count($usage->providerIds()) > 1 || ! app()->bound(ModelPrices::class)) {
            return null;
        }
        $named = self::perOwner($usage, static fn (?int $owner): ?int => app(ModelPrices::class)->channel(...self::called($task), owner: $owner));

        return count(array_unique($named)) === 1 ? $named[0] : null;
    }

    /** Whether the catalog channel of the job's calls is known while they are made with the server configuration's key. */
    public static function channelKnownOnServerKey(AiTask $task): bool
    {
        return app()->bound(ModelPrices::class) && app(ModelPrices::class)->channel(...self::called($task), owner: null) !== null;
    }

    /**
     * The catalog channels the calls of $usage can have gone through, whose price is the calls' (costMicroUsd()): the
     * one of channelOf() when that is known. None as soon as one of the calls has none: its price is not in the
     * catalog. Null when no call was sent, and with no catalog.
     *
     * @return list<int>|null
     */
    public static function candidatesOf(AiTask $task, AiUsageMeter $usage): ?array
    {
        if (! $usage->wasSent() || ! app()->bound(ModelPrices::class)) {
            return null;
        }
        $each = self::perOwner($usage, static fn (?int $owner): array => app(ModelPrices::class)->candidates(...self::called($task), owner: $owner));

        return in_array([], $each, true) ? [] : array_values(array_unique(array_merge(...$each)));
    }

    /** @return array{string, string} the provider and the model of the job $task */
    private static function called(AiTask $task): array
    {
        return [AiProviderCall::providerOf($task->value), Cast::string(config("bs-ai.{$task->value}.model"))];
    }

    /**
     * $ask for each entered provider whose key made a call of $usage, and null for the server configuration's key.
     *
     * @template T
     *
     * @param  Closure(int|null): T  $ask
     * @return list<T>
     */
    private static function perOwner(AiUsageMeter $usage, Closure $ask): array
    {
        return array_map($ask, $usage->usedServerKey() ? [null, ...$usage->providerIds()] : $usage->providerIds());
    }

    /**
     * One translation call with $model, timed, with the tokens it used — for `ai:eval`, which compares
     * models on fixed samples; never on a website's path (no slot, no book, no retry).
     *
     * @param  list<string>  $texts
     * @return array{answers: list<string|null>, input: int, output: int, cache_read: int, cache_write: int, ms: int, error: string|null}
     */
    public function probe(array $texts, string $from, string $to, string $model, ?TranslationContext $context = null): array
    {
        $started = hrtime(true);
        $none = array_map(static fn (string $text): ?string => null, $texts);
        try {
            $answer = AnthropicTextTranslator::once($texts, $from, $to, $model, max(1, Cast::int(config('bs-ai.translate.timeout'), 20)), $context);
            $result = ['answers' => $answer['answers'] ?? $none, 'input' => $answer['input'], 'output' => $answer['output'], 'cache_read' => $answer['cache_read'], 'cache_write' => $answer['cache_write'], 'error' => $answer['answers'] === null ? 'shape' : null];
        } catch (Throwable $e) {
            $result = ['answers' => $none, 'input' => 0, 'output' => 0, 'cache_read' => 0, 'cache_write' => 0, 'error' => $e::class];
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
            $key = self::failureKey($task, $siteId);

            return RateLimiter::tooManyAttempts($key, self::FAILURES) ? max(1, RateLimiter::availableIn($key)) : 0;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * One more call of this website reached the AI and wrote nothing (a cache error is only reported). Not
     * counted when no call could be made (no key, a pause, the provider's daily ceiling): that is the platform's matter.
     */
    public function failed(AiTask $task, int $siteId): void
    {
        if (AiProviderCall::refused($task->value)) {
            return;
        }
        try {
            RateLimiter::hit(self::failureKey($task, $siteId), self::FAILURE_WINDOW);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * An operator lifts the pause of a website, or of the platform's own calls (PLATFORM), at once (`ai:unpause`): its count starts again from 0. A
     * cache error is thrown to the operator, never hidden.
     */
    public function clearPause(AiTask $task, int $siteId): void
    {
        RateLimiter::clear(self::failureKey($task, $siteId));
    }

    private static function failureKey(AiTask $task, int $siteId): string
    {
        return 'ai-'.$task->value.'-fail:'.$siteId;
    }
}
