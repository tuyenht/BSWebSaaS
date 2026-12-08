<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Entries;

use App\Modules\Admin\Support\Ai\AiWordQuota;
use App\Modules\Admin\Support\EntryProseBody;
use App\Modules\Admin\Support\LangBar;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Support\BlankEntrySlug;
use App\Modules\Cms\Support\BlockLayoutTranslation;
use App\Modules\Cms\Support\EntryBlockMediaReconciler;
use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiSlot;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * «Dịch sang N ngôn ngữ» / «Dịch bản X» of the content editor (board 07): one EMPTY language version of
 * a post or page made by AI from the SAVED source version (the site's default language), and stored as
 * a version not yet published. Each target language is one PART (docs/notes/ai-platform.md §2.3): the
 * editor asks plan() once for the whole run, then run() once per language, several at once
 * (Livewire\Concerns\TranslatesWithAi authorizes (EntryPolicy update) and refuses an editor with unsaved
 * changes first). Every AI call goes through Shared\Ai\AiGateway (AiTask::Translate).
 *
 *  - Fill only: the target must have no version, or one with none of its fields filled
 *    (EntryLangStates, checked again under the entry's row lock before anything is written).
 *  - What is sent, in ONE call per part: the title, the short description, the Google title and
 *    description, and the body's text (BlockLayoutTranslation::segments: block headings, labels,
 *    paragraphs, formatted text), each distinct text once.
 *  - The body: a block-built page keeps its layout one to one (BlockLayoutTranslation::applyTranslations:
 *    the same blocks, every prop that is not text, fresh ids with `src`, category keys, the categories
 *    named in the target language); a written body is its one formatted-text block, sanitized.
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
 *    One part per entry and language at a time (the job's lock). A part that wrote keeps its slot
 *    until the request commits (DB::afterCommit) and lets it go at once otherwise; a request that
 *    rolls back after a part wrote counts the paid call toward the pause and lets its hold go.
 *  - The version: title, link (BlankEntrySlug, from the translated title), short description, Google
 *    title and description, body; a new version is a draft (status `draft`), an existing empty one
 *    keeps its status. Nothing is published, no revision is recorded (nothing reached visitors), and
 *    block pictures are indexed as for any save (EntryBlockMediaReconciler).
 *  - The mark: «AI vừa dịch — chưa kiểm» on the language bar and the report under it, kept in the
 *    cache (mark()) until that version is next saved from the editor (forget()). Written after commit.
 *
 * Every read and write runs in the current site's tenant context. Holds no state.
 *
 * @phpstan-type Result array{ok: bool, tone: string, message: string, lines: list<string>, words: int, left: int|null}
 * @phpstan-type Plan array{ok: bool, tone: string, message: string, codes: list<string>, words: int, parts: int}
 * @phpstan-type Source array{refused: Result|null, texts: list<string>, words: int, fields: array<string, string>, body: array<array-key, mixed>, segments: list<array{id: string, type: string, text: string}>}
 */
final readonly class EntryAiTranslation
{
    /** The translatable text fields beside the body, as stored. */
    private const array FIELDS = ['title', 'excerpt', 'seo_title', 'seo_description'];

    /** The stored size of each translatable field beside the body (varchar(255)). */
    private const int FIELD_CHARS = 255;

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
        private BlockLayoutTranslation $layout,
        private AiGateway $ai,
        private AiWordQuota $quota,
        private BlankEntrySlug $slugs,
        private EntryBlockMediaReconciler $media,
        private EntryTranslationContext $context,
    ) {}

    /**
     * The whole run of «Dịch sang N ngôn ngữ» before any part is sent: the languages of $codes still
     * empty, the words ONE part sends, and how many parts the editor may send at once; refused (nothing
     * sent, nothing charged) when the source cannot be sent, no language is empty, or the parts together
     * need more words than the month has left. Charges nothing: each part holds and pays its own words.
     *
     * @param  list<string>  $codes
     * @return Plan
     */
    public function plan(Entry $entry, string $from, array $codes): array
    {
        $source = $this->source($entry, $from);
        if ($source['refused'] !== null) {
            return self::refusePlan($source['refused']['message']);
        }
        $states = EntryLangStates::read($entry->id);
        $empty = array_values(array_filter($codes, static fn (string $code): bool => ($states[$code]['done'] ?? 0) === 0));
        if ($empty === []) {
            return self::refusePlan(count($codes) === 1
                ? __('entries.ai.err_filled', ['lang' => LangBar::name($codes[0])])
                : __('entries.ai.none_empty'));
        }
        $total = $source['words'] * count($empty);
        $left = $this->quota->state()['left'];
        if ($total > $left) {
            return self::refusePlan(__('entries.ai.err_quota', ['words' => self::number($total), 'left' => self::number($left)]));
        }

        return ['ok' => true, 'tone' => 'ok', 'message' => '', 'codes' => $empty, 'words' => $source['words'], 'parts' => AiGateway::parts(AiTask::Translate)];
    }

    /**
     * What one part sends from the saved $from version, or why it cannot be sent (`refused`, with
     * nothing else filled).
     *
     * @return Source
     */
    private function source(Entry $entry, string $from): array
    {
        $source = EntryTranslation::query()->where('entry_id', $entry->id)->where('locale', $from)
            ->first(['id', 'title', 'excerpt', 'seo_title', 'seo_description', 'body']);
        if ($source === null || trim($source->title) === '') {
            return self::unsendable(__('entries.ai.err_source', ['lang' => LangBar::name($from)]));
        }

        // what is sent: the fields, then the body's segments, each distinct text once
        $body = Cast::arr($source->getAttribute('body'));
        $segments = $this->layout->segments($body);
        $fields = [];
        foreach (self::FIELDS as $field) {
            $value = Cast::string($source->getAttribute($field));
            if (trim($value) !== '') {
                $fields[$field] = $value;
            }
        }
        $texts = array_values(array_unique([...array_values($fields), ...array_column($segments, 'text')]));
        $words = AiWordQuota::words($texts);
        $max = max(1, Cast::int(config('bs-ai.translate.max_words'), 4000));
        if ($words > $max) {
            return self::unsendable(__('entries.ai.err_long', ['words' => self::number($words), 'max' => self::number($max)]));
        }
        if (array_sum(array_map(mb_strlen(...), $texts)) > $max * self::CHARS_PER_WORD) {
            return self::unsendable(__('entries.ai.err_size', ['max' => self::number($max * self::CHARS_PER_WORD)]));
        }

        return ['refused' => null, 'texts' => $texts, 'words' => $words, 'fields' => $fields, 'body' => $body, 'segments' => $segments];
    }

    /**
     * One part: translate $entry's saved $from version into its empty $to version.
     *
     * @return Result
     */
    public function run(Entry $entry, string $from, string $to): array
    {
        $source = $this->source($entry, $from);
        if ($source['refused'] !== null) {
            return $source['refused'];
        }
        if ($this->filled($entry, $to)) {
            return self::refuse(__('entries.ai.err_filled', ['lang' => LangBar::name($to)]));
        }
        $siteId = app(CurrentSite::class)->id();
        $paused = $this->ai->pausedFor(AiTask::Translate, $siteId);
        if ($paused === null) {
            return self::refuse(__('entries.ai.err_busy'));
        }
        if ($paused > 0) {
            return self::refuse(__('entries.ai.err_paused', ['minutes' => max(1, (int) ceil($paused / 60))]));
        }
        // one part per entry and language at a time: a second tab asking the same is refused before it pays
        $slot = $this->ai->acquire(AiTask::Translate, $siteId, $entry->id.':'.$to);
        if ($slot === null) {
            return self::refuse(__('entries.ai.err_busy'));
        }

        $reached = false;
        $partial = false;
        $written = false;
        try {
            // read again under the job's lock: a part that wrote this language lets the lock go only after
            // its commit, so one that finished since the check above is seen here, before anything is paid
            // (inside the try: the slot goes in the finally, even when the read fails)
            if ($this->filled($entry, $to)) {
                return self::refuse(__('entries.ai.err_filled', ['lang' => LangBar::name($to)]));
            }
            $result = DB::transaction(function () use ($entry, $from, $to, $source, $slot, &$reached, &$partial): array {
                return $this->translate($entry, $from, $to, $source, $slot, $reached, $partial);
            });
            $written = $result['ok'];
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
     * @param  bool  $reached  set once the AI is called
     * @param  bool  $partial  set when the version is written from fewer than PARTIAL_MIN_PERCENT of the words held
     * @return Result
     */
    private function translate(Entry $entry, string $from, string $to, array $source, AiSlot $slot, bool &$reached, bool &$partial): array
    {
        $toName = LangBar::name($to);
        $fromName = LangBar::name($from);
        $texts = $source['texts'];
        $words = $source['words'];
        $fields = $source['fields'];
        $body = $source['body'];
        $segments = $source['segments'];

        // held before the call, beside every running part of the subscription's websites: past the
        // month's words nothing is sent
        $state = $this->quota->state($this->ai->period());
        if ($words > $state['left']) {
            return self::refuse(__('entries.ai.err_quota', ['words' => self::number($words), 'left' => self::number($state['left'])]));
        }
        $held = $this->ai->reserve($slot, $words, $state['limit']);
        if ($held === null) {
            return self::refuse(__('entries.ai.err_busy'));
        }
        if (! $held) {
            return self::refuse(__('entries.ai.err_held'));
        }

        // built before the call: a fault reading the website's own data is not the AI's failure
        $context = $this->context->for($entry, $from, $to, $fields, $texts);
        $reached = true;
        $slot->begin();
        try {
            $answers = $this->ai->translate($texts, $from, $to, $context, $slot);
        } catch (Throwable $e) {
            report($e);
            $answers = [];
        }
        $byText = [];
        $answered = [];
        foreach ($texts as $i => $text) {
            $answer = $answers[$i] ?? null;
            if (is_string($answer) && trim($answer) !== '') {
                $byText[$text] = $answer;
                $answered[] = $text;
            }
        }
        if ($byText === []) {
            $this->ai->failed(AiTask::Translate, $slot->siteId);
            $this->record($slot, 'failed', 'no_answer');

            return self::refuse(__('entries.ai.err_failed'));
        }

        // the entry's row first, as every entry writer takes it; then the target must still be empty
        Entry::query()->whereKey($entry->id)->lockForUpdate()->value('id');
        if ($this->filled($entry, $to)) {
            // the AI was paid for and nothing is written: counted toward the pause, and recorded
            $this->ai->failed(AiTask::Translate, $slot->siteId);
            $this->record($slot, 'skipped', 'filled');

            return self::refuse(__('entries.ai.err_filled', ['lang' => $toName]));
        }
        // only what came back translated is paid for (the count is not additive: its length floor is
        // over the whole list, so the translated texts are counted, never the missed ones subtracted)
        $held = $words;
        $returned = AiWordQuota::words($answered);
        $words = min($held, $returned);
        $charged = $this->ai->settle($slot, 'ok', $words);
        if ($charged === null) {
            // the part's hold ran out while the AI worked (its words may have gone elsewhere): nothing
            // written, nothing charged
            $left = $this->quota->state($slot->hold()?->period)['left'];
            // the paid call counts toward the pause (after the read, so an error there counts it once)
            // and is recorded with nothing charged
            $this->ai->failed(AiTask::Translate, $slot->siteId);
            $this->record($slot, 'skipped', 'expired');

            return self::refuse(__('entries.ai.err_quota', ['words' => self::number($words), 'left' => self::number($left)]));
        }

        // under half the words held came back: written and charged for what came back, and counted
        // toward the pause by run() once the request commits
        $partial = $returned * 100 < $held * self::PARTIAL_MIN_PERCENT;

        $byId = [];
        foreach ($segments as $segment) {
            if (isset($byText[$segment['text']])) {
                $byId[$segment['id']] = $byText[$segment['text']];
            }
        }
        $built = $this->layout->applyTranslations($body, $byId, $from, $to);
        $blocks = $built['body']['blocks'];
        $report = $built['report'];
        $prose = count($blocks) === 1 && ($blocks[0]['type'] ?? null) === EntryProseBody::TYPE;
        if ($prose) {
            // a written body is stored without a source id (TranslatesPageCode does the same)
            unset($blocks[0]['src']);
        }

        $values = [];
        $fieldsDone = 0;
        $cut = 0;
        foreach (self::FIELDS as $field) {
            $value = $fields[$field] ?? null;
            if ($value === null) {
                $values[$field] = null;

                continue;
            }
            $done = $byText[$value] ?? null;
            $fieldsDone += $done !== null ? 1 : 0;
            $whole = trim((string) preg_replace('/\s*\n\s*/u', ' ', $done ?? $value));
            $values[$field] = self::fit($whole);
            $cut += $values[$field] !== $whole ? 1 : 0;
        }
        $title = Cast::string($values['title']);

        $target = EntryTranslation::query()->where('entry_id', $entry->id)->where('locale', $to)->first()
            ?? new EntryTranslation(['entry_id' => $entry->id, 'locale' => $to, 'status' => 'draft']);
        $target->fill([
            'title' => $title,
            'slug' => trim(Cast::string($target->getAttribute('slug'))) !== '' ? Cast::string($target->getAttribute('slug')) : $this->slugs->make($entry, $to, $title),
            'body' => ['blocks' => $blocks],
            'excerpt' => $values['excerpt'],
            'seo_title' => $values['seo_title'],
            'seo_description' => $values['seo_description'],
        ])->save();
        $this->media->reconcile($entry);

        $texted = $report['translated'] + $fieldsDone;
        $lines = [self::reportLine($toName, $prose, $report['blocks'], $texted, $report['cats'])];
        $left = $report['left'] + (count($fields) - $fieldsDone);
        if ($left > 0) {
            $lines[] = Cast::string(__('entries.ai.r_left', ['count' => $left, 'lang' => $fromName]));
        }
        if ($cut > 0) {
            $lines[] = Cast::string(__('entries.ai.r_cut', ['count' => $cut, 'max' => self::FIELD_CHARS]));
        }
        if ($report['catMiss'] !== []) {
            $lines[] = Cast::string(__('entries.code.r_cat_miss', ['lang' => $toName, 'list' => implode(', ', $report['catMiss'])]));
        }
        $siteId = app(CurrentSite::class)->id();
        $ulid = $entry->ulid;
        DB::afterCommit(static fn () => self::putMark($siteId, $ulid, $to, $from, $lines));

        $remaining = max(0, $state['limit'] - $charged);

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
     * The «AI vừa dịch» marks of one entry's versions, by language: the source language and the report.
     *
     * @param  list<string>  $locales
     * @return array<string, array{from: string, lines: list<string>}>
     */
    public static function marks(string $ulid, array $locales): array
    {
        if ($locales === []) {
            return [];
        }
        $siteId = app(CurrentSite::class)->id();
        $keys = [];
        foreach ($locales as $locale) {
            $keys[self::markKey($siteId, $ulid, $locale)] = $locale;
        }
        try {
            $stored = Cache::many(array_keys($keys));
        } catch (Throwable $e) {
            report($e);

            return [];
        }
        $marks = [];
        foreach ($stored as $key => $value) {
            $locale = $keys[$key] ?? null;
            if ($locale === null || ! is_array($value) || ! is_string($value['from'] ?? null)) {
                continue;
            }
            $marks[$locale] = ['from' => $value['from'], 'lines' => Cast::strings($value['lines'] ?? null)];
        }

        return $marks;
    }

    /** The version was saved from the editor: it is no longer «AI vừa dịch — chưa kiểm». */
    public static function forget(string $ulid, string $locale): void
    {
        try {
            Cache::forget(self::markKey(app(CurrentSite::class)->id(), $ulid, $locale));
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Whether the version in $locale has any of its translatable fields filled (EntryLangStates), read
     * from the database at each call.
     *
     * @phpstan-impure
     */
    private function filled(Entry $entry, string $locale): bool
    {
        return (EntryLangStates::read($entry->id)[$locale]['done'] ?? 0) > 0;
    }

    /** @param  list<string>  $lines */
    private static function putMark(int $siteId, string $ulid, string $to, string $from, array $lines): void
    {
        try {
            Cache::put(self::markKey($siteId, $ulid, $to), ['from' => $from, 'lines' => $lines], self::MARK_TTL);
        } catch (Throwable $e) {
            report($e);
        }
    }

    private static function markKey(int $siteId, string $ulid, string $locale): string
    {
        return "entry-ai-translated:v1:{$siteId}:{$ulid}:{$locale}";
    }

    /**
     * «Bản X: giữ N khối đúng bố cục bản nguồn · dịch M đoạn chữ · chuyên mục tự khớp: …» (board 07).
     *
     * @param  list<array{0: string, 1: string}>  $cats
     */
    private static function reportLine(string $lang, bool $prose, int $blocks, int $texted, array $cats): string
    {
        $line = $prose || $blocks === 0
            ? Cast::string(__('entries.ai.r_prose', ['lang' => $lang, 'texts' => $texted]))
            : Cast::string(__('entries.ai.r_blocks', ['lang' => $lang, 'blocks' => $blocks, 'texts' => $texted]));
        if ($cats !== []) {
            $line .= Cast::string(__('entries.code.r_cats', ['list' => implode(', ', array_map(static fn (array $c): string => $c[0].' → '.$c[1], $cats))]));
        }

        return $line;
    }

    /** @return Result */
    private static function refuse(mixed $message): array
    {
        return ['ok' => false, 'tone' => 'error', 'message' => Cast::string($message), 'lines' => [], 'words' => 0, 'left' => null];
    }

    /** @return Source */
    private static function unsendable(mixed $message): array
    {
        return ['refused' => self::refuse($message), 'texts' => [], 'words' => 0, 'fields' => [], 'body' => [], 'segments' => []];
    }

    /** @return Plan */
    private static function refusePlan(mixed $message): array
    {
        return ['ok' => false, 'tone' => 'error', 'message' => Cast::string($message), 'codes' => [], 'words' => 0, 'parts' => 0];
    }

    /**
     * A translation can run longer than its source: kept to what the column stores, cut after the last
     * whole word that fits when that keeps at least FIELD_KEEP characters, else at the column's size
     * (text without spaces, one long word), never inside a character cluster (a letter and its marks,
     * an emoji sequence, a flag).
     */
    private static function fit(string $text): string
    {
        if (mb_strlen($text) <= self::FIELD_CHARS) {
            return $text;
        }
        // one character past the size: a space there means the word before it ends inside
        $head = mb_substr($text, 0, self::FIELD_CHARS + 1);
        $words = (string) preg_replace('/\s+\S*\z/u', '', $head);
        if ($words !== $head && mb_strlen(trim($words)) >= self::FIELD_KEEP) {
            return trim($words);
        }

        // the character cluster that reaches past the size (a letter and its marks, an emoji
        // sequence, a flag) is dropped whole
        $exact = trim((string) preg_replace('/\X\z/u', '', $head));

        // a head that is one cluster (a letter under hundreds of marks) is cut where it must be
        return $exact !== '' ? $exact : mb_substr($text, 0, self::FIELD_CHARS);
    }

    /** A count as the admin writes it (18.500). */
    private static function number(int $n): string
    {
        return number_format($n, 0, ',', '.');
    }
}
