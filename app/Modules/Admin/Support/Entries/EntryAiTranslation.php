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
use App\Modules\Shared\Contracts\TextTranslator;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use RuntimeException;
use Throwable;

/**
 * «Dịch sang N ngôn ngữ» / «Dịch bản X» of the content editor (board 07): one EMPTY language version of
 * a post or page made by AI from the SAVED source version (the site's default language), and stored as
 * a version not yet published. Called once per target language by Livewire\Concerns\TranslatesWithAi,
 * which authorizes (EntryPolicy update) and refuses an editor with unsaved changes first.
 *
 *  - Fill only: the target must have no version, or one with none of its fields filled
 *    (EntryLangStates, checked again under the entry's row lock before anything is written).
 *  - What is sent, in ONE TextTranslator call: the title, the short description, the Google title and
 *    description, and the body's text (BlockLayoutTranslation::segments: block headings, labels,
 *    paragraphs, formatted text), each distinct text once.
 *  - The body: a block-built page keeps its layout one to one (BlockLayoutTranslation::applyTranslations:
 *    the same blocks, every prop that is not text, fresh ids with `src`, category keys, the categories
 *    named in the target language); a written body is its one formatted-text block, sanitized.
 *  - The words: the source words sent (AiWordQuota::words). Refused before the call, nothing charged,
 *    when they pass `bs-ai.translate.max_words`. Then RESERVED before the call (AiWordQuota::charge,
 *    atomic with the limit: past what is left of the month the call never runs), and the words of
 *    texts that came back untranslated given back after it (AiWordQuota::refund; all of them when the
 *    call fails or the version filled up meanwhile). Reserving, calling and writing run in their own
 *    savepoint: any error that escapes (not only a database one, which Laravel would turn into an
 *    error page while the request's transaction still commits) takes the reservation back with it.
 *    A website whose calls reach the AI and write nothing FAILURES times in FAILURE_WINDOW seconds
 *    is refused, with the minutes left, until the window passes; a call that writes its version clears
 *    the count. Words are counted with a length floor (AiWordQuota::words), so `max_words` also bounds
 *    what one call sends. The month is read once, so a call crossing the month's midnight charges and
 *    refunds the same month.
 *  - At most `bs-ai.translate.concurrent` calls run at once across the platform and one per website
 *    (locks in the cache store, Valkey; held at most budget + 15 s): the call holds an Octane worker and
 *    the request's transaction for up to `budget` seconds, so a busy moment is refused in plain words
 *    («thử lại sau ít phút») instead of taking every worker; so is a moment the cache store is down.
 *    One per website also means another translation of that website never queues on the month's row
 *    for the length of a call. The locks need a store whose locks other workers see at once (Valkey,
 *    the pinned store); any store whose locks are not shared by every worker (database, file, a
 *    failover chain…) refuses every call as busy and is reported.
 *  - The version: title, link (BlankEntrySlug, from the translated title), short description, Google
 *    title and description, body; a new version is a draft (status `draft`), an existing empty one
 *    keeps its status. Nothing is published, no revision is recorded (nothing reached visitors), and
 *    block pictures are indexed as for any save (EntryBlockMediaReconciler).
 *  - The mark: «AI vừa dịch — chưa kiểm» on the language bar and the report under it, kept in the
 *    cache (mark()) until that version is next saved from the editor (forget()). Written after commit.
 *
 * Every read and write runs in the current site's tenant context. Holds no state.
 *
 * @phpstan-type Result array{ok: bool, tone: string, message: string, lines: list<string>}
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

    /** Cache drivers whose locks every worker shares (an array store is one worker's own: tests only). */
    private const array LOCK_DRIVERS = ['redis', 'memcached', 'dynamodb'];

    /** Calls of one website that reached the AI and wrote nothing, allowed in FAILURE_WINDOW seconds. */
    private const int FAILURES = 5;

    private const int FAILURE_WINDOW = 3600;

    /** How long the «AI vừa dịch» mark lasts when the version is never saved again. */
    private const int MARK_TTL = 2_592_000;

    public function __construct(
        private BlockLayoutTranslation $layout,
        private TextTranslator $translator,
        private AiWordQuota $quota,
        private BlankEntrySlug $slugs,
        private EntryBlockMediaReconciler $media,
    ) {}

    /**
     * A free slot of the platform's AI calls and the website's own: the two locks, held, or null when
     * either is taken (nothing is held then).
     *
     * @return list<Lock>|null
     */
    private function slots(): ?array
    {
        $seconds = max(1, Cast::int(config('bs-ai.translate.budget'), 25)) + 15;
        $held = [];
        // the cache store down: refused as busy (plain words, nothing called or charged), never an error
        try {
            $site = Cache::lock('ai-translate:site:'.app(CurrentSite::class)->id(), $seconds);
            if (! $site->get()) {
                return null;
            }
            $held[] = $site;
            $slots = max(1, Cast::int(config('bs-ai.translate.concurrent'), 1));
            for ($i = 0; $i < $slots; $i++) {
                $slot = Cache::lock('ai-translate:slot:'.$i, $seconds);
                if ($slot->get()) {
                    $held[] = $slot;

                    return $held;
                }
            }
        } catch (Throwable $e) {
            report($e);
        }
        self::release($held);

        return null;
    }

    /**
     * Let the locks go. A release that fails (the cache store down) is reported and left to the lock's
     * own expiry, so it never turns a finished translation into an error that rolls it back.
     *
     * @param  list<Lock>  $locks
     */
    private static function release(array $locks): void
    {
        foreach ($locks as $lock) {
            try {
                $lock->release();
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    /**
     * Translate $entry's saved $from version into its empty $to version.
     *
     * @return Result
     */
    public function run(Entry $entry, string $from, string $to): array
    {
        $toName = LangBar::name($to);
        $fromName = LangBar::name($from);

        $source = EntryTranslation::query()->where('entry_id', $entry->id)->where('locale', $from)
            ->first(['id', 'title', 'excerpt', 'seo_title', 'seo_description', 'body']);
        if ($source === null || trim($source->title) === '') {
            return self::refuse(__('entries.ai.err_source', ['lang' => $fromName]));
        }
        if ($this->filled($entry, $to)) {
            return self::refuse(__('entries.ai.err_filled', ['lang' => $toName]));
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
            return self::refuse(__('entries.ai.err_long', ['words' => self::number($words), 'max' => self::number($max)]));
        }
        if (array_sum(array_map(mb_strlen(...), $texts)) > $max * self::CHARS_PER_WORD) {
            return self::refuse(__('entries.ai.err_size', ['max' => self::number($max * self::CHARS_PER_WORD)]));
        }
        $driver = config('cache.stores.'.Cast::string(config('cache.default')).'.driver');
        if (! in_array($driver, self::LOCK_DRIVERS, true) && ! ($driver === 'array' && app()->runningUnitTests())) {
            report(new RuntimeException('AI translation needs a cache store whose locks every worker shares (Valkey)'));

            return self::refuse(__('entries.ai.err_busy'));
        }
        try {
            $wait = RateLimiter::tooManyAttempts(self::failureKey(), self::FAILURES) ? RateLimiter::availableIn(self::failureKey()) : 0;
        } catch (Throwable $e) {
            report($e);

            return self::refuse(__('entries.ai.err_busy'));
        }
        if ($wait > 0) {
            return self::refuse(__('entries.ai.err_paused', ['minutes' => max(1, (int) ceil($wait / 60))]));
        }
        $locks = $this->slots();
        if ($locks === null) {
            return self::refuse(__('entries.ai.err_busy'));
        }

        $reached = false;
        try {
            $result = DB::transaction(function () use ($entry, $from, $to, $texts, $words, $fields, $body, $segments, &$reached): array {
                return $this->translate($entry, $from, $to, $texts, $words, $fields, $body, $segments, $reached);
            });
        } catch (Throwable $e) {
            if ($reached) {
                self::failed();
            }

            throw $e;
        } finally {
            self::release($locks);
        }
        if ($result['ok']) {
            self::succeeded();
        }

        return $result;
    }

    /** The failure count of the current website's AI calls. */
    private static function failureKey(): string
    {
        return 'ai-translate-fail:'.Cast::int(app(CurrentSite::class)->id());
    }

    /** One more call of this website reached the AI and wrote nothing (a cache error is only reported). */
    private static function failed(): void
    {
        try {
            RateLimiter::hit(self::failureKey(), self::FAILURE_WINDOW);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** A call wrote its version: the website's failures start again from none. */
    private static function succeeded(): void
    {
        try {
            RateLimiter::clear(self::failureKey());
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Reserve the words, call the AI, give back what it did not translate, and write the version.
     *
     * @param  list<string>  $texts
     * @param  array<string, string>  $fields
     * @param  array<array-key, mixed>  $body
     * @param  list<array{id: string, type: string, text: string}>  $segments
     * @param  bool  $reached  set once the AI is called
     * @return Result
     */
    private function translate(Entry $entry, string $from, string $to, array $texts, int $words, array $fields, array $body, array $segments, bool &$reached): array
    {
        $toName = LangBar::name($to);
        $fromName = LangBar::name($from);

        // reserved before the call: past the month's words nothing is sent
        $period = $this->quota->period();
        $state = $this->quota->state($period);
        $charged = $words <= $state['left'] ? $this->quota->charge($words, $state['limit'], $period) : null;
        if ($charged === null) {
            $left = $this->quota->state($period)['left'];

            return self::refuse(__('entries.ai.err_quota', ['words' => self::number($words), 'left' => self::number($left)]));
        }

        $reached = true;
        try {
            $answers = $this->translator->translate($texts, $from, $to);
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
            $this->quota->refund($words, $period);
            self::failed();

            return self::refuse(__('entries.ai.err_failed'));
        }

        // the entry's row first, as every entry writer takes it; then the target must still be empty
        Entry::query()->whereKey($entry->id)->lockForUpdate()->value('id');
        if ($this->filled($entry, $to)) {
            $this->quota->refund($words, $period);

            return self::refuse(__('entries.ai.err_filled', ['lang' => $toName]));
        }
        // only what came back translated is paid for (the count is not additive: its length floor is
        // over the whole list, so the translated texts are counted, never the missed ones subtracted)
        $unpaid = max(0, $words - AiWordQuota::words($answered));
        $this->quota->refund($unpaid, $period);
        $charged -= $unpaid;
        $words -= $unpaid;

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
        ];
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
        return ['ok' => false, 'tone' => 'error', 'message' => Cast::string($message), 'lines' => []];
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
