<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use App\Modules\Admin\Support\LangBar;
use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiReserve;
use App\Modules\Shared\Ai\AiSlot;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Ai\TranslationContext;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PlainText;
use App\Modules\Tenancy\Context\CurrentSite;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * «Dịch sang N ngôn ngữ» / «Dịch bản X» of an editor (board 07 for posts and pages, board 09 for
 * products): one EMPTY language version of an item (AiTranslatable) made by AI from its SAVED source
 * version (the site's default language). Each target language is one PART (docs/notes/ai-platform.md
 * §2.3): the editor asks plan() once for the whole run, then run() once per language, several at once
 * (Livewire\Concerns\TranslatesWithAi authorizes and refuses an editor with unsaved changes first).
 * Every AI call goes through Shared\Ai\AiGateway (AiTask::Translate).
 *
 *  - Fill only: the target must have no version, or one with none of its fields filled
 *    (AiTranslatable::filled, checked again under the item's row lock before anything is written).
 *    «Dịch lại bản X» (owner's decision of 07/12) is the one exception: a run of ONE language asked
 *    with the fingerprint of the version the member confirmed (plan() with $replace returns it,
 *    AiTranslatable::version), translates the saved source again over a version that holds text; the
 *    item writes it as the member's own save would (AiTranslatable::write, its refusals in
 *    AiTranslatable::replaceRefusal). Both are read before the AI is called (a confirmation sent
 *    twice, or from a dialog read before another tab translated or saved that version, is refused
 *    there: nothing called, nothing charged) and again under the row lock before anything is charged
 *    (a save landing while the AI works). A write the member's own save would see refused
 *    (AiWriteRefused) is answered in plain words, its charge going back with the savepoint. Its
 *    words are held and charged exactly as a fill's.
 *    An item filled text by text (AiFillsMissing: a form, board 15) is never translated again: a part
 *    sends only the texts its version misses, read again once the job's lock is held (what another tab's
 *    part has just filled is not sent again), and again under the row lock, so a text filled, changed or
 *    removed while the AI worked is neither written nor charged. A version holding a text its box cannot
 *    store (AiFillsMissing::unstorable) is refused before the call: nothing could be written there.
 *  - What is sent, in ONE call per part: the item's short fields, then its body's texts, each
 *    distinct text once.
 *  - The words of a part: the source words sent (AiWordQuota::words). Refused before the call, nothing
 *    charged, when they pass `bs-ai.translate.max_words`. plan() refuses a run whose parts together do
 *    not fit in what is left of the month. The quota is the SUBSCRIPTION's (every website of the
 *    customer shares it) for the calendar month in Asia/Ho_Chi_Minh. Each part then HOLDS its words
 *    while it runs (AiGateway::reserve → Shared\Contracts\AiUsageBook: a database row committed at
 *    once and expiring by itself, beside what every running part of the subscription holds, so two
 *    parts never both pass on the same last words; past what is left the call never runs) and is
 *    CHARGED only once its version is written, for the texts that came back translated
 *    (AiGateway::settle → ai_usage_settle(), the only money write, in the same savepoint as the write,
 *    from the part's hold). So a part that fails, finds its version filled, or is never run (the
 *    member cancelled) charges nothing (its call is recorded, its hold let go), a finished part
 *    keeps its version and its charge whatever happens to the others, a cache outage neither loses
 *    a hold nor charges twice (the holds and the book are in the database, charged once per written
 *    version), and a worker that dies mid-call leaves a hold that stops counting by itself
 *    (AiGateway::holdSeconds). No row of the month is locked while the AI works, so the parts really
 *    run side by side. Any error that escapes after the call takes the charge and the version back
 *    together, and the hold is let go. The month is the hold's, so a call crossing the month's
 *    midnight charges the month it was held in.
 *  - A website whose calls reach the AI and write nothing 5 times in an hour is paused, with the
 *    minutes left (AiGateway::pausedFor); a call that writes its version never clears the count. A
 *    part whose answer holds fewer than half the words it held (PARTIAL_MIN_PERCENT; the words of the
 *    texts that came back translated against the words sent) still writes its version and is charged
 *    only those words, but counts toward the pause too, once its request commits (decision of 07/12:
 *    the customer never pays for what did not come back, and a call that returns almost nothing is
 *    not free of the pause).
 *  - The cost: every provider call of the part (the first, a retry, a repair call) is recorded with
 *    its tokens and cost on the part's attempt (AiGateway::settle, the slot's AiUsageMeter), whether
 *    it charged words, failed or was skipped. A repair call never changes the words charged.
 *  - At most `bs-ai.translate.concurrent` parts of one website and `bs-ai.translate.platform` across the
 *    platform run at once (AiGateway::acquire, cache locks): each holds an Octane worker and its
 *    request's transaction for up to `budget` seconds, so a busy moment is refused in plain words
 *    («thử lại sau ít phút»), as is a moment the cache store is down or its locks are not shared.
 *    One part per item and language at a time (the job's lock). A part that wrote keeps its slot
 *    until the request commits (DB::afterCommit) and lets it go at once otherwise; a request that
 *    rolls back after a part wrote counts the paid call toward the pause and lets its hold go.
 *  - The short fields: each translation kept to what its column stores (fit()), said in the report.
 *    The version itself is written by the item (AiTranslatable::write).
 *  - The mark: «AI vừa dịch — chưa kiểm» on the language bar and the report under it, kept in the
 *    cache (marks()) until that version is next saved from the editor (forget()). Written after commit.
 *
 * An editor that keeps every language in one form until «Lưu» (AiFormTexts: board 12's file drawer,
 * board 10's category panel) uses fill() instead of plan() and run(): the same guards, hold, charge and record, but the source is the
 * form's, only boxes still empty are filled, and the texts are handed back to the form: nothing is
 * written and nothing is marked.
 *
 * Every read and write runs in the current site's tenant context. Holds no state.
 *
 * @phpstan-type Filled array{ok: bool, tone: string, message: string, lines: list<string>, words: int, left: int|null, texts: array<string, string>}
 * @phpstan-type Result array{ok: bool, tone: string, message: string, lines: list<string>, words: int, left: int|null}
 * @phpstan-type Plan array{ok: bool, tone: string, message: string, codes: list<string>, words: int, parts: int, version: string, total?: int}
 * @phpstan-type Source array{refused: Result|null, texts: list<string>, words: int, saved: array{fields: array<string, string>, body: array<array-key, mixed>, segments: list<array{id: string, type: string, text: string}>}}
 *
 * @phpstan-import-type Saved from AiTranslatable
 */
final readonly class AiTranslationRun
{
    /**
     * Characters one call may send per word of `max_words`, markup included: above what prose of any
     * language averages (long-word languages and link-rich bodies stay near 11–16), so it binds on text
     * that is mostly links, markup or letters without spaces, and bounds how long one call can run.
     */
    private const int CHARS_PER_WORD = 12;

    /** A cut at a word boundary must keep at least this many characters, else the cut is exact. */
    private const int FIELD_KEEP = 200;

    /**
     * A part whose translated texts hold fewer than this share of the words it held counts toward the
     * pause (it is still written and charged only for what came back).
     */
    public const int PARTIAL_MIN_PERCENT = 50;

    /** How long the «AI vừa dịch» mark lasts when the version is never saved again. */
    private const int MARK_TTL = 2_592_000;

    public function __construct(
        private AiGateway $ai,
        private AiWordQuota $quota,
    ) {}

    /**
     * The whole run of «Dịch sang N ngôn ngữ» before any part is sent: the languages of $codes still
     * empty, the words ONE part sends, and how many parts the editor may send at once; refused (nothing
     * sent, nothing charged) when the source cannot be sent, no language is empty, or the parts together
     * need more words than the month has left. Charges nothing: each part holds and pays its own words.
     *
     * With $replace (one language: «Dịch lại bản X»), the version may hold text: it is counted as is,
     * and `version` is its fingerprint (AiTranslatable::version), which the run is sent back with.
     *
     * @param  list<string>  $codes
     * @return Plan
     */
    public function plan(AiTranslatable $item, string $from, array $codes, bool $replace = false): array
    {
        if ($item instanceof AiFillsMissing) {
            return $this->planMissing($item, $from, $codes, $replace);
        }
        $source = self::sendable($item, $from, $item->saved($from));
        if ($source['refused'] !== null) {
            return self::refusePlan($source['refused']['message']);
        }
        $why = match (true) {
            ! $replace => $item->writeRefusal($codes),
            count($codes) === 1 => self::said($item->replaceRefusal($codes[0])),
            default => self::said('entries.ai.err_language'),
        };
        if ($why !== null) {
            return self::refusePlan($why);
        }
        $states = $item->filled();
        $empty = $replace ? $codes : array_values(array_filter($codes, static fn (string $code): bool => ($states[$code] ?? 0) === 0));
        if ($empty === []) {
            return self::refusePlan(count($codes) === 1
                ? __('entries.ai.err_filled', ['lang' => LangBar::name($codes[0])])
                : __('entries.ai.none_empty'));
        }
        $total = $source['words'] * count($empty);
        $state = $this->quota->state();
        if ($total > $state['left']) {
            return self::refusePlan(AiWordsShort::tooFew($total, $state, $item->words('short')));
        }

        return ['ok' => true, 'tone' => 'ok', 'message' => '', 'codes' => $empty, 'words' => $source['words'], 'parts' => AiGateway::parts(AiTask::Translate),
            'version' => $replace ? $item->version($empty[0]) : ''];
    }

    /**
     * The run of an item filled text by text: the languages of $codes that miss a text, the words of the
     * largest part, and `total`, those of all the parts together (each sends only what its version
     * misses). Refused as plan() is, and always with $replace: no text of such a version is replaced.
     *
     * @param  list<string>  $codes
     * @return Plan
     */
    private function planMissing(AiFillsMissing $item, string $from, array $codes, bool $replace): array
    {
        $why = $replace ? ($item->replaceRefusal($codes[0] ?? $from) ?? 'entries.ai.err_language') : null;
        if ($why !== null) {
            return self::refusePlan(__($why));
        }
        $missing = $item->missing($from, $codes);
        $words = [];
        foreach ($codes as $code) {
            $source = self::sendable($item, $from, $missing[$code] ?? null, $code);
            if ($source['refused'] !== null) {
                return self::refusePlan($source['refused']['message']);
            }
            if ($source['words'] > 0) {
                $words[$code] = $source['words'];
            }
        }
        if ($words === []) {
            return self::refusePlan(__($item->words('filled')));
        }
        $held = $item->unstorable($from, array_map(strval(...), array_keys($words)));
        if ($held !== []) {
            return self::refusePlan(reset($held));
        }
        $total = array_sum($words);
        $state = $this->quota->state();
        if ($total > $state['left']) {
            return self::refusePlan(AiWordsShort::tooFew($total, $state));
        }

        return ['ok' => true, 'tone' => 'ok', 'message' => '', 'codes' => array_map(strval(...), array_keys($words)), 'words' => max($words),
            'parts' => AiGateway::parts(AiTask::Translate), 'version' => '', 'total' => $total];
    }

    /**
     * What one part into $to sends from the saved $from version: all of it, or only what $to misses for
     * an item filled text by text; or why it cannot be sent.
     *
     * @return Source
     */
    private function source(AiTranslatable $item, string $from, string $to): array
    {
        return self::sendable($item, $from, $item instanceof AiFillsMissing ? ($item->missing($from, [$to])[$to] ?? null) : $item->saved($from), $to);
    }

    /**
     * $saved as one part sends it, or why it cannot be sent (`refused`, with nothing else filled). $to is the
     * language it is for, where versions send different texts: named in what the refusal says.
     *
     * @param  Saved|null  $saved
     * @return Source
     */
    private static function sendable(AiTranslatable $item, string $from, ?array $saved, ?string $to = null): array
    {
        if ($saved === null) {
            return self::unsendable(__($item->words('source'), ['lang' => LangBar::name($from)]));
        }

        // what is sent: the fields, then the body's segments, each distinct text once
        $texts = array_values(array_unique([...array_values($saved['fields']), ...array_column($saved['segments'], 'text')]));
        $words = AiWordQuota::words($texts);
        $lang = $to === null ? '' : LangBar::name($to);
        $max = self::maxWords();
        $over = self::over($texts, $words);
        if ($over === 'long') {
            return self::unsendable(__($item->words('long'), ['lang' => $lang, 'words' => self::number($words), 'max' => self::number($max)]));
        }
        if ($over === 'size') {
            return self::unsendable(__($item->words('size'), ['lang' => $lang, 'max' => self::number($max * self::CHARS_PER_WORD)]));
        }

        return ['refused' => null, 'texts' => $texts, 'words' => $words, 'saved' => $saved];
    }

    /** The most words one call sends (`bs-ai.translate.max_words`). */
    private static function maxWords(): int
    {
        return max(1, Cast::int(config('bs-ai.translate.max_words'), 4000));
    }

    /**
     * Which limit of one call the texts pass, or null: `long` too many words, `size` too many characters.
     *
     * @param  list<string>  $texts
     * @return 'long'|'size'|null
     */
    private static function over(array $texts, int $words): ?string
    {
        return match (true) {
            $words > self::maxWords() => 'long',
            array_sum(array_map(mb_strlen(...), $texts)) > self::maxWords() * self::CHARS_PER_WORD => 'size',
            default => null,
        };
    }

    /**
     * One part: translate $item's saved $from version into its empty $to version; with $version (the
     * member confirmed «Dịch lại bản X» of the version with that fingerprint), also over the text $to
     * holds, as long as it is still that version.
     *
     * @return Result
     */
    public function run(AiTranslatable $item, string $from, string $to, ?string $version = null): array
    {
        $source = $this->source($item, $from, $to);
        if ($source['refused'] !== null) {
            return $source['refused'];
        }
        if ($version === null && $this->filled($item, $to)) {
            return self::refuse(__('entries.ai.err_filled', ['lang' => LangBar::name($to)]));
        }
        $why = $version !== null ? self::said(self::replaceRefusal($item, $to, $version)) : $item->writeRefusal([$to]);
        if ($why !== null) {
            return self::refuse($why);
        }

        return $this->guarded($item->partKey($to), function () use ($item, $from, $to, &$source, $version): ?array {
            // read again under the job's lock: a part that wrote this language lets the lock go only after
            // its commit, so one that finished since the check above is seen here, before anything is paid;
            // for «Dịch lại» the version must still be the one confirmed, so a confirmation sent again is
            // refused here
            if ($version === null && $this->filled($item, $to)) {
                return self::refuse(__('entries.ai.err_filled', ['lang' => LangBar::name($to)]));
            }
            $why = $version !== null ? self::said(self::replaceRefusal($item, $to, $version)) : $item->writeRefusal([$to]);
            if ($why !== null) {
                return self::refuse($why);
            }
            if (! $item instanceof AiFillsMissing) {
                return null;
            }

            // a part that finished since the read above may have filled some of the texts and left others:
            // only what is still missing is held, sent and charged
            $source = $this->source($item, $from, $to);
            if ($source['refused'] !== null) {
                return $source['refused'];
            }
            if ($source['texts'] === []) {
                return self::refuse(__('entries.ai.err_filled', ['lang' => LangBar::name($to)]));
            }
            $held = $item->unstorable($from, [$to])[$to] ?? null;

            return $held !== null ? self::refuse($held) : null;
        }, function (AiSlot $slot, bool &$reached, bool &$partial) use ($item, $from, $to, &$source, $version): array {
            return $this->translate($item, $from, $to, $source, $slot, $version, $reached, $partial);
        });
    }

    /**
     * One language of a form: the filled source boxes whose box in $to is empty, translated and handed
     * back by box. Refused before anything is held when the source cannot be sent, no box is empty, or
     * this language and those still to come ($after) need more words together than are left. A box somebody
     * filled while the AI worked is left out, and the words charged are those of the boxes handed back;
     * none of them, or an item deleted meanwhile, charges nothing. A refusal of tone `warn` is about this
     * language only (nothing left to fill in it): a run over several goes on with the next one.
     *
     * @param  list<string>  $after
     * @return Filled
     */
    public function fill(AiFormTexts $form, string $from, string $to, array $after = []): array
    {
        $source = $form->source();
        if ($source === []) {
            return self::unfilled($form->sourceMissing());
        }
        foreach ($source as $box => $text) {
            if (mb_strlen($text) > $form->limit($box)) {
                return self::unfilled($form->tooLong($box));
            }
        }
        $open = self::openTexts($form, $source, $to);
        if ($open === []) {
            return [...self::unfilled(__('entries.ai.err_filled', ['lang' => LangBar::name($to)])), 'tone' => 'warn'];
        }
        $texts = array_values(array_unique($open));
        $words = AiWordQuota::words($texts);
        if (self::over($texts, $words) !== null) {
            return self::unfilled(__('admin.ai_form.too_much', ['max' => self::number(self::maxWords())]));
        }
        $total = $words;
        foreach ($after as $code) {
            $total += AiWordQuota::words(array_values(array_unique(self::openTexts($form, $source, $code))));
        }
        if ($after !== []) {
            $state = $this->quota->state();
            if ($total > $state['left']) {
                return self::unfilled(AiWordsShort::tooFew($total, $state));
            }
        }

        $kept = [];
        $result = $this->guarded($form->partKey($to), static fn (): null => null, function (AiSlot $slot, bool &$reached, bool &$partial) use ($form, $from, $to, $open, $texts, $words, &$kept): array {
            return $this->translateForm($form, $from, $to, $open, $texts, $words, $slot, $reached, $partial, $kept);
        });

        return [...$result, 'texts' => $result['ok'] ? $kept : []];
    }

    /**
     * Hold the words, call the AI, and charge the words of the boxes that came back and are still empty.
     *
     * @param  array<string, string>  $open  the source text by box to fill
     * @param  list<string>  $texts  the same texts, each once, as sent
     * @param  bool  $reached  set once the AI is called
     * @param  bool  $partial  set when fewer than PARTIAL_MIN_PERCENT of the words held came back
     * @param  array<string, string>  $kept  set to the texts handed back, by box
     * @return Result
     */
    private function translateForm(AiFormTexts $form, string $from, string $to, array $open, array $texts, int $words, AiSlot $slot, bool &$reached, bool &$partial, array &$kept): array
    {
        $toName = LangBar::name($to);
        $asked = $this->ask($slot, $texts, $words, $from, $to, static fn (): TranslationContext => $form->context($from, $to, $texts), $reached);
        if ($asked['refused'] !== null) {
            return $asked['refused'];
        }
        $values = [];
        $cut = [];
        foreach ($open as $box => $text) {
            $answer = $asked['byText'][$text] ?? '';
            $whole = $form->keepsLines($box) ? PlainText::lines($answer) : PlainText::line($answer);
            if (PlainText::hasVisible($whole)) {
                $values[$box] = self::fit($whole, $form->limit($box));
                $cut[$box] = $values[$box] !== $whole;
            }
        }
        if ($values === []) {
            $this->ai->failed(AiTask::Translate, $slot->siteId);
            $this->record($slot, 'failed', 'no_answer');

            return self::refuse(__('entries.ai.err_failed'));
        }

        // the item first, as every writer of it takes it: a box is handed back only while nobody filled it
        $there = $form->lock();
        $still = $there ? array_intersect_key($values, array_flip($form->empty($to))) : [];
        if ($still === []) {
            // the AI was paid for and nothing is handed back: counted toward the pause, and recorded
            $this->ai->failed(AiTask::Translate, $slot->siteId);
            $this->record($slot, 'skipped', $there ? 'filled' : 'gone');

            return $there
                ? [...self::refuse(__('entries.ai.err_filled', ['lang' => $toName])), 'tone' => 'warn']
                : self::refuse(__('admin.ai_form.gone'));
        }
        $paid = $this->pay($slot, $words, array_values(array_unique(array_intersect_key($open, $still))), $partial);
        if ($paid['refused'] !== null) {
            return $paid['refused'];
        }
        // what the AI left out counts toward the pause, not a box somebody filled while it worked
        $back = AiWordQuota::words(array_values(array_unique(array_intersect_key($open, $values))));
        $partial = $back * 100 < $words * self::PARTIAL_MIN_PERCENT;
        $kept = $still;

        $lines = [];
        foreach ([
            'admin.ai_form.not_back' => count($open) - count($values),
            'admin.ai_form.filled' => count($values) - count($still),
            'admin.ai_form.cut' => count(array_filter(array_intersect_key($cut, $still))),
        ] as $line => $count) {
            if ($count > 0) {
                $lines[] = Cast::string(__($line, ['lang' => $toName, 'count' => $count]));
            }
        }
        $remaining = AiWordQuota::charged($asked['state'], $paid['used'])['left'];

        return [
            'ok' => true,
            'tone' => $lines !== [] ? 'warn' : 'ok',
            'message' => Cast::string(__('entries.ai.done', ['lang' => $toName, 'words' => self::number($paid['words']), 'left' => self::number($remaining)])),
            'lines' => $lines,
            'words' => $paid['words'],
            'left' => $remaining,
        ];
    }

    /**
     * The source texts whose box in $to may be filled now, by box.
     *
     * @param  array<string, string>  $source
     * @return array<string, string>
     *
     * @phpstan-impure
     */
    private static function openTexts(AiFormTexts $form, array $source, string $to): array
    {
        return array_intersect_key($source, array_flip($form->empty($to)));
    }

    /** @return Filled a language of a form not translated, and why: nothing is handed back or charged */
    public static function unfilled(mixed $message): array
    {
        return [...self::refuse($message), 'texts' => []];
    }

    /**
     * One part behind the guards every part has: the pause, one part per job at a time and the slots;
     * then $ready under the job's lock (a refusal, or null to go on) and $work in a savepoint. A part
     * that ends without a charge, or throws, lets its slot and its hold go.
     *
     * @param  Closure(): (Result|null)  $ready
     * @param  Closure(AiSlot, bool &$reached, bool &$partial): Result  $work  sets its second argument once the AI is called, its third when under PARTIAL_MIN_PERCENT of the words held came back
     * @return Result
     */
    private function guarded(string $job, Closure $ready, Closure $work): array
    {
        $siteId = app(CurrentSite::class)->id();
        $paused = $this->ai->pausedFor(AiTask::Translate, $siteId);
        if ($paused === null) {
            return self::refuse(__('entries.ai.err_busy'));
        }
        if ($paused > 0) {
            return self::refuse(__('entries.ai.err_paused', ['minutes' => max(1, (int) ceil($paused / 60))]));
        }
        // one part per item and language at a time: a second tab asking the same is refused before it pays
        $slot = $this->ai->acquire(AiTask::Translate, $siteId, $job);
        if ($slot === null) {
            return self::refuse(__('entries.ai.err_busy'));
        }

        $reached = false;
        $partial = false;
        $written = false;
        try {
            // inside the try: the slot goes in the finally, even when the read fails
            $refused = $ready();
            if ($refused !== null) {
                return $refused;
            }
            $result = DB::transaction(function () use ($work, $slot, &$reached, &$partial): array {
                /** @var bool $reached */
                /** @var bool $partial */
                return $work($slot, $reached, $partial);
            });
            $written = $result['ok'];
        } catch (AiWriteRefused $e) {
            // the version could not take the answer, as the member's own save would be refused: the
            // savepoint that settled the hold was rolled back (nothing written, nothing charged); the paid
            // call counts toward the pause and is recorded with nothing charged
            $slot->unsettled();
            $this->ai->failed(AiTask::Translate, $siteId);
            DB::transaction(fn () => $this->record($slot, 'skipped', 'refused'));

            return self::refuse($e->getMessage());
        } catch (Throwable $e) {
            // the savepoint that settled the hold was rolled back: the hold is back, and is let go
            $slot->unsettled();
            if ($reached) {
                $this->ai->failed(AiTask::Translate, $siteId);
            }

            throw $e;
        } finally {
            if (! $written) {
                $slot->release();
            }
        }
        if ($written) {
            // the charge commits with the request: until then the slot stays (the job's lock, so a second
            // tab sees the written version), and the hold row it settled stays visible to every other
            // worker until the commit (its settle needed 60 s of it left). Should the request roll back,
            // the charge and the version go with it, the hold row is back: the paid answer counts toward
            // the pause and the hold and the slot go at once. A part that came back with under half its
            // words counts toward the pause once it commits (only once: a rollback counts it above).
            $ai = $this->ai;
            DB::afterCommit(static fn () => $slot->release());
            if ($partial) {
                DB::afterCommit(static fn () => $ai->failed(AiTask::Translate, $slot->siteId));
            }
            DB::afterRollBack(static function () use ($ai, $slot): void {
                $ai->failed(AiTask::Translate, $slot->siteId);
                $slot->unsettled();
                $slot->release();
            });
        }

        return $result;
    }

    /**
     * Hold the words, call the AI, and write the version with the words of what came back translated.
     *
     * @param  Source  $source
     * @param  string|null  $version  the fingerprint of the version in $to the member confirmed to replace
     * @param  bool  $reached  set once the AI is called
     * @param  bool  $partial  set when the version is written from fewer than PARTIAL_MIN_PERCENT of the words held
     * @return Result
     */
    private function translate(AiTranslatable $item, string $from, string $to, array $source, AiSlot $slot, ?string $version, bool &$reached, bool &$partial): array
    {
        $toName = LangBar::name($to);
        $fromName = LangBar::name($from);
        $texts = $source['texts'];
        $words = $source['words'];
        $saved = $source['saved'];
        $fields = $saved['fields'];

        // built before the call: a fault reading the website's own data is not the AI's failure
        $asked = $this->ask($slot, $texts, $words, $from, $to, static fn (): TranslationContext => $item->context($from, $to, $fields, $texts), $reached);
        if ($asked['refused'] !== null) {
            return $asked['refused'];
        }
        ['state' => $state, 'byText' => $byText] = $asked;
        // a body text whose answer the item cannot write (nothing left once cleaned up) did not come
        // back: never written, never charged
        foreach ($saved['segments'] as $segment) {
            $answer = $byText[$segment['text']] ?? null;
            if ($answer !== null && ! $item->writable($segment, $answer)) {
                unset($byText[$segment['text']]);
            }
        }
        $answered = array_values(array_filter($texts, static fn (string $text): bool => isset($byText[$text])));
        if ($byText === []) {
            $this->ai->failed(AiTask::Translate, $slot->siteId);
            $this->record($slot, 'failed', 'no_answer');

            return self::refuse(__('entries.ai.err_failed'));
        }
        if ($version !== null && count($answered) < count($texts)) {
            // «Dịch lại» is all or nothing: a text that did not come back would leave the source's text
            // over the version's own, so nothing is written and nothing charged; the paid call counts
            // toward the pause and is recorded, and its hold goes with the record
            $this->ai->failed(AiTask::Translate, $slot->siteId);
            $this->record($slot, 'skipped', 'partial');

            return self::refuse(__('entries.ai.err_partial'));
        }

        // the item's row first, as every writer of it takes it; then the target must still be empty and the
        // item one the member may write to, or (a confirmed «Dịch lại») the target still be the version
        // confirmed, one the member may write over now
        $item->lock();
        $filled = $this->filled($item, $to);
        $why = match (true) {
            $version !== null => self::said(self::replaceRefusal($item, $to, $version)),
            $filled => Cast::string(__('entries.ai.err_filled', ['lang' => $toName])),
            default => $item->writeRefusal([$to]),
        };
        if ($why !== null) {
            // the AI was paid for and nothing is written: counted toward the pause, and recorded
            $this->ai->failed(AiTask::Translate, $slot->siteId);
            $this->record($slot, 'skipped', $version === null && $filled ? 'filled' : 'refused');

            return self::refuse($why);
        }
        // what the AI left out counts toward the pause (below), not a text somebody filled while it worked
        $back = AiWordQuota::words($answered);
        if ($item instanceof AiFillsMissing) {
            // only what the version still misses, of the texts sent, is written and paid for: a text filled,
            // changed or removed while the AI worked has gone from the list read under the lock
            $saved = $item->missing($from, [$to])[$to] ?? ['fields' => [], 'body' => [], 'segments' => []];
            $wanted = array_column($saved['segments'], 'text');
            $answered = array_values(array_filter($answered, static fn (string $text): bool => in_array($text, $wanted, true)));
            if ($answered === []) {
                $this->ai->failed(AiTask::Translate, $slot->siteId);
                $this->record($slot, 'skipped', 'filled');

                return self::refuse(__('entries.ai.err_changed'));
            }
        }
        // only what came back translated is paid for (the count is not additive: its length floor is
        // over the whole list, so the translated texts are counted, never the missed ones subtracted)
        $paid = $this->pay($slot, $words, $answered, $partial, $back);
        if ($paid['refused'] !== null) {
            return $paid['refused'];
        }
        ['words' => $words, 'used' => $charged] = $paid;

        $byId = [];
        foreach ($saved['segments'] as $segment) {
            if (isset($byText[$segment['text']])) {
                $byId[$segment['id']] = $byText[$segment['text']];
            }
        }

        $values = [];
        $fieldsDone = 0;
        $cut = 0;
        $max = 0;
        $multiline = $item->lines();
        foreach ($item->fields() as $field => $chars) {
            $value = $fields[$field] ?? null;
            if ($value === null) {
                $values[$field] = null;

                continue;
            }
            $done = $byText[$value] ?? null;
            $fieldsDone += $done !== null ? 1 : 0;
            $whole = in_array($field, $multiline, true)
                ? PlainText::lines($done ?? $value)
                : trim((string) preg_replace('/\s*\n\s*/u', ' ', $done ?? $value));
            $values[$field] = self::fit($whole, $chars);
            if ($values[$field] !== $whole) {
                $cut++;
                $max = max($max, $chars);
            }
        }

        $written = $item->write($from, $to, $saved, $values, $byId, $fieldsDone, $filled);

        $cut += $written['cut'] ?? 0;
        $left = $written['left'] + (count($fields) - $fieldsDone);
        $locale = app()->getLocale(); // the member's own, also for the mark written after the commit
        $report = static function (int $cut) use ($item, $written, $left, $fromName, $max, $locale): array {
            $lines = [$written['head']];
            if ($left > 0) {
                $lines[] = Cast::string(__($item instanceof AiFillsMissing ? $item->words('left') : 'entries.ai.r_left', ['count' => $left, 'lang' => $fromName], $locale));
            }
            if ($cut > 0) {
                $lines[] = Cast::string(__($item->words('cut'), ['count' => $cut, 'max' => $max], $locale));
            }

            return [...$lines, ...$written['tail']];
        };
        $lines = $report($cut);
        $key = $item->markKey(app(CurrentSite::class)->id(), $to);
        $adds = $item instanceof AiFillsMissing;
        DB::afterCommit(static fn () => self::putMark($key, $from, $report, $cut, $adds));

        $remaining = AiWordQuota::charged($state, $charged)['left'];

        return [
            'ok' => true,
            'tone' => count($lines) > 1 ? 'warn' : 'ok',
            'message' => Cast::string(__('entries.ai.done', ['lang' => $toName, 'words' => self::number($words), 'left' => self::number($remaining)])),
            'lines' => $lines,
            'words' => $words,
            'left' => $remaining,
        ];
    }

    /**
     * Hold $words for the part and ask the AI for $texts: the answers that show something, by the text
     * they translate, with the month's words as read before the hold. `refused` when the words are not
     * there to hold (nothing sent).
     *
     * @param  list<string>  $texts
     * @param  Closure(): TranslationContext  $context
     * @param  bool  $reached  set once the AI is called
     * @return array{refused: Result|null, state: array{used: int, limit: int, left: int, from_lots: int, lots_left: int}, byText: array<string, string>}
     */
    private function ask(AiSlot $slot, array $texts, int $words, string $from, string $to, Closure $context, bool &$reached): array
    {
        // held before the call, beside every running part of the subscription's websites: past the
        // month's words and the paid ones nothing is sent
        $state = $this->quota->state($this->ai->period());
        $refuse = static fn (mixed $message): array => ['refused' => self::refuse($message), 'state' => $state, 'byText' => []];
        if ($words > $state['left']) {
            return $refuse(AiWordsShort::tooFew($words, $state));
        }
        $why = match ($this->ai->reserve($slot, $words, $state['limit'])) {
            AiReserve::Held => null,
            AiReserve::Full => 'entries.ai.err_held',
            AiReserve::Expiring => AiWordsShort::expiringKey(),
            AiReserve::Busy => 'entries.ai.err_busy',
        };
        if ($why !== null) {
            return $refuse(__($why));
        }

        $about = $context();
        $reached = true;
        $slot->begin();
        try {
            $answers = $this->ai->translate($texts, $from, $to, $about, $slot);
        } catch (Throwable $e) {
            report($e);
            $answers = [];
        }
        $byText = [];
        foreach ($texts as $i => $text) {
            $answer = $answers[$i] ?? null;
            if (is_string($answer) && PlainText::hasVisible($answer)) {
                $byText[$text] = $answer;
            }
        }

        return ['refused' => null, 'state' => $state, 'byText' => $byText];
    }

    /**
     * Charge the part for the source texts it brought back ($answered), never more than it held.
     *
     * @param  list<string>  $answered
     * @param  bool  $partial  set when fewer than PARTIAL_MIN_PERCENT of the words held came back
     * @param  int|null  $returned  the words that came back, when some of them are not charged (a text filled meanwhile)
     * @return array{refused: Result|null, words: int, used: int} `words` charged, `used` the month's words after
     */
    private function pay(AiSlot $slot, int $held, array $answered, bool &$partial, ?int $returned = null): array
    {
        $kept = AiWordQuota::words($answered);
        $words = min($held, $kept);
        $charged = $this->ai->settle($slot, 'ok', $words);
        if ($charged === null) {
            // the part's hold ran out while the AI worked (its words may have gone elsewhere): nothing
            // written, nothing charged
            $now = $this->quota->state($slot->hold()?->period);
            // the paid call counts toward the pause (after the read, so an error there counts it once)
            // and is recorded with nothing charged
            $this->ai->failed(AiTask::Translate, $slot->siteId);
            $this->record($slot, 'skipped', 'expired');

            return ['refused' => self::refuse(AiWordsShort::tooFew($words, $now)), 'words' => 0, 'used' => 0];
        }

        // under half the words held came back: written and charged for what came back, and counted
        // toward the pause by guarded() once the request commits
        $partial = ($returned ?? $kept) * 100 < $held * self::PARTIAL_MIN_PERCENT;

        return ['refused' => null, 'words' => $words, 'used' => $charged];
    }

    /**
     * Records a call that wrote nothing (`failed` / `skipped`), letting its hold go with it, in the
     * part's savepoint. Best effort: a record that fails is reported, and the hold is then let go by
     * AiSlot::release() or expires.
     */
    private function record(AiSlot $slot, string $status, string $code): void
    {
        try {
            $this->ai->settle($slot, $status, 0, $code);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * The «AI vừa dịch» marks of one item's versions, by language: the source language and the report.
     * $key gives the cache key of a version (AiTranslatable::markKey) from the site and the language.
     *
     * @param  Closure(int, string): string  $key
     * @param  list<string>  $locales
     * @return array<string, array{from: string, lines: list<string>}>
     */
    public static function marks(Closure $key, array $locales): array
    {
        if ($locales === []) {
            return [];
        }
        $siteId = app(CurrentSite::class)->id();
        $keys = [];
        foreach ($locales as $locale) {
            $keys[$key($siteId, $locale)] = $locale;
        }
        try {
            $stored = Cache::many(array_keys($keys));
        } catch (Throwable $e) {
            report($e);

            return [];
        }
        $marks = [];
        foreach ($stored as $stamp => $value) {
            $locale = $keys[$stamp] ?? null;
            if ($locale === null || ! is_array($value) || ! is_string($value['from'] ?? null)) {
                continue;
            }
            $marks[$locale] = ['from' => $value['from'], 'lines' => Cast::strings($value['lines'] ?? null)];
        }

        return $marks;
    }

    /**
     * The version was saved from the editor: it is no longer «AI vừa dịch — chưa kiểm».
     *
     * @param  Closure(int, string): string  $key
     */
    public static function forget(Closure $key, string $locale): void
    {
        try {
            Cache::forget($key(app(CurrentSite::class)->id(), $locale));
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Whether the version in $locale has any of its translatable fields filled, read from the database
     * at each call.
     *
     * @phpstan-impure
     */
    private function filled(AiTranslatable $item, string $locale): bool
    {
        return ($item->filled()[$locale] ?? 0) > 0;
    }

    /**
     * Marks a version with its report. With $adds (AiFillsMissing) the texts shortened by earlier runs
     * count too while their mark is still there: nobody has read them yet. What those runs left empty
     * was sent again, so the last run's own line says it.
     *
     * @param  Closure(int): list<string>  $report  the lines of the report, from how many texts were shortened
     */
    private static function putMark(string $key, string $from, Closure $report, int $cut, bool $adds): void
    {
        try {
            if ($adds) {
                $cut += Cast::int(Cast::arr(Cache::get($key))['cut'] ?? null);
            }
            Cache::put($key, ['from' => $from, 'lines' => $report($cut)] + ($adds ? ['cut' => $cut] : []), self::MARK_TTL);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** @return Result */
    private static function refuse(mixed $message): array
    {
        return ['ok' => false, 'tone' => 'error', 'message' => Cast::string($message), 'lines' => [], 'words' => 0, 'left' => null];
    }

    /** @return Source */
    private static function unsendable(mixed $message): array
    {
        return ['refused' => self::refuse($message), 'texts' => [], 'words' => 0, 'saved' => ['fields' => [], 'body' => [], 'segments' => []]];
    }

    /** @return Plan */
    private static function refusePlan(mixed $message): array
    {
        return ['ok' => false, 'tone' => 'error', 'message' => Cast::string($message), 'codes' => [], 'words' => 0, 'parts' => 0, 'version' => ''];
    }

    /**
     * Why «Dịch lại bản X» of the version in $to cannot run now (a lang key), or null: the item's own
     * refusals (AiTranslatable::replaceRefusal), then a version no longer the one confirmed ($version).
     */
    private static function replaceRefusal(AiTranslatable $item, string $to, string $version): ?string
    {
        return $item->replaceRefusal($to) ?? (hash_equals($item->version($to), $version) ? null : 'entries.ai.err_changed');
    }

    /** The sentence of a refusal's lang key, in the current locale; null stays null. */
    private static function said(?string $key): ?string
    {
        return $key === null ? null : Cast::string(__($key));
    }

    /**
     * The fingerprint of a version (AiTranslatable::version) from what is stored of it, as read from the
     * database (raw values: the same rows give the same fingerprint, any saved change another).
     *
     * @param  list<array<string, mixed>|null>  $rows
     */
    public static function fingerprint(array $rows): string
    {
        return hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /**
     * After «Dịch lại» saved $row (a version, a draft or a pending change it already held): when its
     * updated_at did not move — the AI gave the same text back, or it was saved in the second it
     * already held (the column keeps whole seconds) — it is set a second past the one stored, so the
     * version's fingerprint (which hashes the row with its updated_at) is new after every replace and
     * the confirmation that ran it can never pass again. A row just created is new anyway.
     */
    public static function movedOn(Model $row): void
    {
        $column = $row->getUpdatedAtColumn();
        if ($column === null || $row->wasRecentlyCreated || $row->wasChanged($column)) {
            return;
        }
        $was = $row->getAttribute($column);
        $now = now()->startOfSecond();
        $row->setAttribute($column, $was instanceof CarbonInterface && $now->lte($was) ? $was->copy()->startOfSecond()->addSecond() : $now);
        $row->save();
    }

    /**
     * A translation can run longer than its source: kept to what the column stores ($chars), cut after
     * the last whole word that fits when that keeps at least FIELD_KEEP characters (or most of the
     * column, when it is shorter), else at the column's size (text without spaces, one long word), never
     * inside a character cluster (a letter and its marks, an emoji sequence, a flag).
     */
    public static function fit(string $text, int $chars): string
    {
        if (mb_strlen($text) <= $chars) {
            return $text;
        }
        // one character past the size: a space there means the word before it ends inside
        $head = mb_substr($text, 0, $chars + 1);
        $words = (string) preg_replace('/\s+\S*\z/u', '', $head);
        if ($words !== $head && mb_strlen(trim($words)) >= min(self::FIELD_KEEP, intdiv($chars * 4, 5))) {
            return trim($words);
        }

        // the character cluster that reaches past the size (a letter and its marks, an emoji
        // sequence, a flag) is dropped whole
        $exact = trim((string) preg_replace('/\X\z/u', '', $head));

        // a head that is one cluster (a letter under hundreds of marks) is cut where it must be
        return $exact !== '' ? $exact : mb_substr($text, 0, $chars);
    }

    /** A count as the admin writes it (18.500). */
    private static function number(int $n): string
    {
        return number_format($n, 0, ',', '.');
    }
}
