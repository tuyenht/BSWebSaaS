<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Support;

use App\Modules\Import\Actions\ImportEntryDrafts;
use App\Modules\Import\Data\ImportedEntry;
use App\Modules\Import\Data\ImportItemResult;
use App\Modules\Import\Data\ImportReport;
use App\Modules\Import\Enums\ImportedKind;
use App\Modules\Import\Enums\ImportOutcome;
use App\Modules\Import\Enums\ImportProblem;
use App\Modules\Import\Support\OldHtmlLimit;
use App\Modules\Import\Support\SourceAddress;
use App\Modules\Import\WordPress\PageOrder;
use App\Modules\Import\WordPress\SourceHost;
use App\Modules\Import\WordPress\WpItem;
use App\Modules\Import\WordPress\WpItems;
use App\Modules\Import\WordPress\WpPicture;
use App\Modules\Import\WordPress\WpSlug;
use App\Modules\Mcp\Enums\ToolProblem;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PlainText;
use Illuminate\Support\Str;

/**
 * One call of import_drafts: what was asked for, what the old website said of it, the page or post each item is to
 * become, and what came of it. An item is known by its place in the call throughout, for one number may stand there
 * in two languages. No step asks a database or a network; what has to be looked up comes in from the tool.
 *
 *  - An item is refused here when the old website does not give it, or gives it in another language, or gives no
 *    text to copy; and, unless it was imported before, when what it stands under, is another language of, or shows
 *    is not to be had, or when its old text is empty and none was sent. One imported before goes to the import as
 *    it is, which leaves it alone and says why.
 *  - The hash an item is known by is that of the old text as it was read, or of a typed text as it was sent: never
 *    of the text with this library's addresses in it, which would differ from one call to the next.
 *  - One text is parsed at a time, and let go before the next: the parser's memory is counted by nobody, and a few
 *    texts written for it would take all of the machine's. So a text with pictures is parsed once to list them and
 *    once more to change them.
 *
 * @phpstan-type Refusal array{code: ImportProblem|ToolProblem, problem: string, pictures?: list<string>, next?: string}
 * @phpstan-type Pictures array{written: list<string>, untouched: bool}
 */
final readonly class DraftRound
{
    /** The most missing pictures named for one item, and the characters given of each address. */
    public const int MAX_PICTURES = 10;

    private const int ADDRESS = 300;

    /** What to do about pages that are each other's parent; an item by number has no field for its parent. */
    private const string RING = 'on the old website this page stands under itself, or under a page that stands under it: ask the person which page is on top, ';

    private const string RING_READ = self::RING.'send that one typed out (old_url, kind page, title, html, without parent_url) in a call of its own, then the others by old_id without it.';

    private const string RING_TYPED = self::RING.'and send that one without parent_url, the others as they are.';

    /** Why the import stops before the end of its items, the plainest reason first. */
    private const array ENDS = [ImportProblem::WebsiteClosed, ImportProblem::ConnectionLost, ImportProblem::NotReached];

    /**
     * @param  non-empty-list<DraftRequest>  $requests
     * @param  array<int, string>  $links  addresses of old items that are not in the call
     * @param  array<int, ImportedEntry>  $entries  by place
     * @param  array<int, Refusal>  $refused  by place, whatever became of the item before
     * @param  array<int, Refusal>  $held  by place, only for one that was not imported before
     * @param  array<int, int>  $leftOut  by place: pictures dropped
     * @param  array<int, Pictures>  $pictures  by place
     * @param  list<int>  $sent  the places in the order the import was given them
     */
    private function __construct(
        private array $requests,
        private string $type,
        private WpItems $items,
        private array $links,
        private array $entries = [],
        private array $refused = [],
        private array $held = [],
        private array $leftOut = [],
        private array $pictures = [],
        private array $sent = [],
        private ?ImportReport $report = null,
    ) {}

    /**
     * @param  non-empty-list<DraftRequest>  $requests
     * @param  array<int, string>  $links
     */
    public static function of(array $requests, string $type = '', WpItems $items = new WpItems([]), array $links = []): self
    {
        return new self($requests, $type, $items, $links);
    }

    /** Whether its items were typed out: nothing was read then. */
    public function isTyped(): bool
    {
        return $this->requests[0]->isTyped();
    }

    /** @param  array<string, mixed>  $with */
    private function copy(array $with): self
    {
        /** @var array{requests: non-empty-list<DraftRequest>, type: string, items: WpItems, links: array<int, string>} $all */
        $all = [...get_object_vars($this), ...$with];

        return new self(...$all);
    }

    /**
     * The old items whose address is still to be asked for: what an item of the call is another language of, or else
     * its parent page, when that is not in the call itself. Never more than there are items.
     *
     * @param  non-empty-list<DraftRequest>  $requests
     * @return list<int>
     */
    public static function others(array $requests, string $type, WpItems $items): array
    {
        $read = array_column($items->items, null, 'id');
        $others = [];
        foreach ($requests as $request) {
            $item = $read[$request->oldId] ?? null;
            $other = $request->translationOf ?? ($type === 'page' && $item !== null ? $item->parentId : 0);
            if ($item !== null && $other > 0 && ! isset($read[$other])) {
                $others[$other] = $other;
            }
        }

        return array_values($others);
    }

    /** The page or post each item is to become, with the text and the picture addresses of the old website. */
    public function mapped(SourceHost $host, string $language): self
    {
        $read = array_column($this->items->items, null, 'id');
        $problems = array_column($this->items->problems, 'field', 'id');
        $alone = array_filter($this->requests, static fn (DraftRequest $one): bool => $one->translationOf === null);
        $ring = array_flip($this->type === 'page' ? PageOrder::of(array_values(array_intersect_key($read, array_column($alone, null, 'oldId'))))->loops : []);
        $typedRing = $this->isTyped() ? self::typedRing($this->requests) : [];
        $entries = $refused = $held = [];
        foreach ($this->requests as $place => $request) {
            if ($request->isTyped()) {
                $entries[$place] = self::typed($request);
                if (isset($typedRing[$place])) {
                    $held[$place] = [...self::import(ImportProblem::ParentMissing, 'parent_missing', $language), 'next' => self::RING_TYPED];
                }
            } else {
                $old = $read[$request->oldId] ?? null;
                if ($old === null) {
                    $gone = ! isset($problems[$request->oldId]) || $problems[$request->oldId] === 'protected';
                    $refused[$place] = self::tool($gone ? ToolProblem::OldItemGone : ToolProblem::AnswerUnreadable, $language);

                    continue;
                }
                if ($old->language !== null && $old->language !== '' && self::primary($old->language) !== self::primary($request->locale)) {
                    $refused[$place] = self::import(ImportProblem::LanguageMismatch, 'other_language', $language);

                    continue;
                }
                $text = OldItemText::of($old, $host);
                if ($text->notRead !== null && $request->html === null) {
                    $refused[$place] = self::tool(ToolProblem::AnswerUnreadable, $language);

                    continue;
                }
                $of = $request->translationOf === null ? null : ($read[$request->translationOf]->link ?? $this->links[$request->translationOf] ?? null);
                $under = $request->translationOf === null && $old->type === 'page' && $old->parentId > 0 && ! isset($ring[$old->id])
                    ? ($read[$old->parentId]->link ?? $this->links[$old->parentId] ?? null) : null;
                if ($text->isEmpty && $request->html === null) {
                    $held[$place] = self::tool(ToolProblem::NoOldText, $language);
                } elseif ($request->translationOf !== null && $of === null) {
                    $held[$place] = self::import(ImportProblem::TranslationMissing, 'translation_missing', $language);
                } elseif ($request->translationOf === null && $old->type === 'page' && $old->parentId > 0 && $under === null) {
                    $held[$place] = [...self::import(ImportProblem::ParentMissing, 'parent_missing', $language), ...(isset($ring[$old->id]) ? ['next' => self::RING_READ] : [])];
                }
                $entries[$place] = self::copied($request, $old, $text, $of, $under);
            }
            if (strtolower($entries[$place]->slug) === 'home') {
                $held[$place] ??= self::import(ImportProblem::FieldsInvalid, 'link_home', $language);
            }
        }

        return $this->copy(['entries' => $entries, 'refused' => $refused, 'held' => $held]);
    }

    /**
     * The places of typed pages that are each other's parent, in one language.
     *
     * @param  non-empty-list<DraftRequest>  $requests
     * @return array<int, int> place => any number
     */
    private static function typedRing(array $requests): array
    {
        $key = static fn (DraftRequest $one, ?string $url): string => $one->locale.' '.(SourceAddress::of((string) $url)->key ?? '');
        $pages = array_filter($requests, static fn (DraftRequest $one): bool => $one->kind === 'page' && $one->translationOfUrl === null);
        // numbers from 1 on, for 0 is no parent
        $numbers = array_map(static fn (int $place): int => $place + 1, array_flip(array_map(static fn (DraftRequest $one): string => $key($one, $one->oldUrl), $pages)));
        $loops = PageOrder::of(array_map(static fn (int $place, DraftRequest $one): WpItem => new WpItem(
            id: $place + 1, type: 'page', link: $one->oldUrl, parentId: $one->parentUrl === null ? 0 : $numbers[$key($one, $one->parentUrl)] ?? 0,
        ), array_keys($pages), $pages))->loops;

        return array_flip(array_map(static fn (int $number): int => $number - 1, $loops));
    }

    private static function typed(DraftRequest $request): ImportedEntry
    {
        [$title, $html, $excerpt, $description] = [(string) $request->title, (string) $request->html, (string) $request->excerpt, (string) $request->seoDescription];

        return new ImportedEntry(
            kind: ImportedKind::from($request->kind),
            locale: $request->locale,
            sourceUrl: trim($request->oldUrl),
            title: $title,
            html: $html,
            slug: self::link($request->slug, '', $title),
            excerpt: $excerpt,
            seoDescription: $description,
            categoryUlid: $request->category,
            parentSourceUrl: $request->parentUrl,
            translationOf: $request->translationOfUrl,
            sourceHash: ImportEntryDrafts::hashOf($title, $html, $excerpt, $description),
            seoTitle: (string) $request->seoTitle,
        );
    }

    private static function copied(DraftRequest $request, WpItem $old, OldItemText $text, ?string $of, ?string $under): ImportedEntry
    {
        $title = $request->title ?? $old->title;

        return new ImportedEntry(
            kind: ImportedKind::from($old->type),
            locale: $request->locale,
            sourceUrl: $old->link,
            title: $title,
            html: $request->html ?? $text->html,
            slug: self::link($request->slug, $old->slug, $title),
            excerpt: $request->excerpt ?? OldExcerpt::of($old->excerpt)->text,
            seoDescription: $request->seoDescription ?? $old->seoDescription,
            categoryUlid: $request->category,
            parentSourceUrl: $under,
            sourcePublishedAt: $old->publishedAt,
            translationOf: $of,
            sourceHash: $text->hash,
            seoTitle: $request->seoTitle ?? $old->seoTitle,
            coverUrl: $request->translationOf === null ? trim((string) $old->coverUrl) : '',
        );
    }

    /**
     * The link of an item: the one sent, else the old one, else empty for the editor to make one from the title.
     * «home» is the Home page's: an old one is left out, and a title that would make it gets another link.
     */
    private static function link(?string $sent, string $old, string $title): string
    {
        $link = $sent === null ? WpSlug::of($old) : PlainText::line($sent);
        if ($sent === null && $link === 'home') {
            $link = '';
        }

        return $link === '' && Str::slug($title) === 'home' ? 'home-page' : $link;
    }

    private static function primary(string $language): string
    {
        return strtolower(substr($language, 0, strcspn($language, '-_')));
    }

    /** @return array<string, list<string>> kind => SourceAddress keys, to ask what was imported before */
    public function keys(): array
    {
        $keys = [];
        foreach ($this->entries as $entry) {
            $key = SourceAddress::of($entry->sourceUrl)?->key;
            if ($key !== null) {
                $keys[$entry->kind->value][] = $key;
            }
        }

        return $keys;
    }

    /**
     * Now that it is known what was imported before: the others that are held back here are refused, and the
     * pictures of the rest are looked for in their texts.
     *
     * @param  array<string, array<string, array<string, string>>>  $outcomes  kind => key => language => outcome
     */
    public function known(array $outcomes, string $language): self
    {
        $refused = $this->refused;
        $pictures = [];
        foreach ($this->entries as $place => $entry) {
            $key = (string) SourceAddress::of($entry->sourceUrl)?->key;
            if (($outcomes[$entry->kind->value][$key][$entry->locale] ?? null) === ImportOutcome::Created->value) {
                continue;
            }
            if (isset($this->held[$place])) {
                $refused[$place] = $this->held[$place];

                continue;
            }
            $found = TextPictures::of($entry->html);
            if ($found instanceof TextPictures) {
                $pictures[$place] = ['written' => $found->written(), 'untouched' => $found->isUntouched()];
            } else {
                $refused[$place] = $this->unreadable($place, $found, $language);
            }
        }

        return $this->copy(['refused' => $refused, 'pictures' => $pictures]);
    }

    /** @return Refusal of a text TextPictures does not take */
    private function unreadable(int $place, ?OldHtmlLimit $limit, string $language): array
    {
        return $limit !== null && $this->requests[$place]->html === null
            ? self::tool(ToolProblem::AnswerUnreadable, $language)
            : self::import(ImportProblem::FieldsInvalid, 'text_unreadable', $language);
    }

    /** @return array<string, string> place in the call and in its text => address made whole; the cover's is «cover» */
    public function wanted(SourceHost $host): array
    {
        $wanted = [];
        foreach ($this->pictures as $place => $pictures) {
            $link = $this->entries[$place]->sourceUrl;
            foreach ($pictures['written'] as $at => $written) {
                $wanted[$place.'.'.$at] = WpPicture::whole($written, $link, $host);
            }
            if ($this->entries[$place]->coverUrl !== '') {
                $wanted[$place.'.cover'] = WpPicture::whole($this->entries[$place]->coverUrl, $link, $host);
            }
        }

        return $wanted;
    }

    /**
     * Each text and cover with this library's addresses. A picture that has none holds its item back, unless it is one
     * to leave out.
     *
     * @param  array<string, string>  $here  by the keys of wanted(): the library's address, or its own for one that is ours already
     * @param  array<string, true>  $leaveOut  by the same keys: those that cannot come in, when the caller said to go without them
     */
    public function pictured(array $here, array $leaveOut, string $language): self
    {
        [$entries, $refused, $leftOut] = [$this->entries, $this->refused, []];
        foreach ($this->pictures as $place => $pictures) {
            $entry = $entries[$place];
            $addresses = $missing = [];
            $out = 0;
            foreach (($entry->coverUrl === '' ? [] : ['cover' => $entry->coverUrl]) + $pictures['written'] as $at => $written) {
                $key = $place.'.'.$at;
                $addresses[$at] = $here[$key] ?? null;
                if ($addresses[$at] === null && isset($leaveOut[$key])) {
                    $out++;
                } elseif ($addresses[$at] === null) {
                    $missing[] = $written;
                }
            }
            $cover = $addresses['cover'] ?? '';
            unset($addresses['cover']);
            if ($missing !== []) {
                $refused[$place] = [...self::import(ImportProblem::PicturesMissing, 'pictures_missing', $language), 'pictures' => self::shown($missing)];

                continue;
            }
            // the same text as in known(), read again
            $text = $pictures['untouched'] ? null : TextPictures::of($entry->html);
            if (! $pictures['untouched'] && ! $text instanceof TextPictures) {
                $refused[$place] = $this->unreadable($place, $text, $language);

                continue;
            }
            $leftOut[$place] = $out;
            $entries[$place] = $entry->withPictures($text instanceof TextPictures ? $text->with($addresses) : $entry->html, $cover);
        }

        return $this->copy(['entries' => $entries, 'refused' => $refused, 'leftOut' => $leftOut, 'pictures' => []]);
    }

    /**
     * @param  list<string>  $missing
     * @return list<string> each once, as they are written, without what can carry a signature
     */
    private static function shown(array $missing): array
    {
        $shown = [];
        foreach ($missing as $address) {
            $most = str_starts_with(strtolower(substr($address, 0, 5)), 'data:') ? '?#;,' : '?#';
            // far more than is given of it: an address of any length is not looked through to its end
            $address = mb_strcut(substr($address, 0, strcspn($address, $most)), 0, 8 * self::ADDRESS, 'UTF-8');
            $shown['='.$address] ??= $address;
            if (count($shown) === self::MAX_PICTURES) {
                break;
            }
        }

        return array_map(static fn (string $address): string => (string) OldText::clean($address, self::ADDRESS), array_values($shown));
    }

    /** @return list<ImportedEntry> what the import is given: every item that is not refused here */
    public function batch(): array
    {
        return array_values(array_diff_key($this->entries, $this->refused));
    }

    public function reported(ImportReport $report): self
    {
        return $this->copy(['report' => $report, 'sent' => array_keys(array_diff_key($this->entries, $this->refused))]);
    }

    /** How many items the import tried to write: neither those it found here nor those it did not come to. */
    public function tried(): int
    {
        return $this->report === null ? 0 : $this->report->count(ImportOutcome::Created) + $this->report->count(ImportOutcome::Failed);
    }

    /**
     * The counts are over every item of the call. Rows for which there is no room are named by their place in
     * `rows_cut`; those that were written and the one that says why the call ended are kept before the others.
     *
     * @return non-empty-array<string, mixed>
     */
    public function answer(bool $trial, string $language): array
    {
        $rows = $this->rows($trial, $language);
        $counts = array_count_values(array_column($rows, 'outcome'));
        $codes = array_column($rows, 'code');
        $ended = array_find(self::ENDS, static fn (ImportProblem $end): bool => in_array($end->value, $codes, true));
        $answer = [
            'trial' => $trial,
            'run' => $this->report?->runUlid,
            'created' => $counts[ImportOutcome::Created->value] ?? 0,
            'skipped' => $counts[ImportOutcome::Skipped->value] ?? 0,
            'failed' => $counts[ImportOutcome::Failed->value] ?? 0,
            'not_reached' => $counts[ImportOutcome::NotReached->value] ?? 0,
            'ended' => $ended?->value,
            'items' => [],
            // measured with every row in it: the longest it can be
            'rows_cut' => array_column($rows, 'position'),
        ];
        // the items behind a lost connection carry its code too: the one that failed says more
        $enders = $ended === null ? [] : array_keys($codes, $ended->value, true);
        $ender = array_find($enders, static fn (int $place): bool => $rows[$place]['outcome'] === ImportOutcome::Failed->value) ?? $enders[0] ?? null;
        $ranks = [];
        foreach ($rows as $place => $row) {
            $ranks[] = [$row['outcome'] === ImportOutcome::Created->value ? 0 : ($place === $ender ? 1 : 2), $place];
        }
        sort($ranks);
        $kept = AnswerLength::fitting(array_map(static fn (array $rank): array => $rows[$rank[1]], $ranks), $answer);
        usort($kept, static fn (array $one, array $other): int => $one['position'] <=> $other['position']);
        $answer['items'] = $kept;
        $answer['rows_cut'] = array_values(array_diff($answer['rows_cut'], array_column($kept, 'position')));

        return $answer;
    }

    /** @return list<array{position: int, outcome: string, code: string|null, ...}> one for each item of the call, in its order */
    private function rows(bool $trial, string $language): array
    {
        $read = array_column($this->items->items, null, 'id');
        $results = $this->report === null ? [] : array_combine($this->sent, $this->report->items);
        $made = ($this->report?->count(ImportOutcome::Created) ?? 0) > 0;
        $rows = [];
        foreach ($this->requests as $place => $request) {
            $refusal = $this->refused[$place] ?? null;
            $result = $results[$place] ?? null;
            $outcome = $result !== null ? $result->outcome : ($refusal === null ? ImportOutcome::NotReached : ImportOutcome::Failed);
            $code = $result !== null ? $result->code : ($refusal['code'] ?? ImportProblem::NotReached);
            $problem = $result !== null ? $result->problem : ($refusal['problem'] ?? self::sentence('import.not_reached', $language));
            if ($result !== null && $code === ImportProblem::LanguageOff) {
                // the core's own speaks of the change a person makes in the editor
                $problem = self::sentence('import.language_not_here', $language);
            }
            $old = [
                ...($request->isTyped() ? ['url' => (string) OldText::clean($request->oldUrl, self::ADDRESS)] : []),
                ...(isset($refusal['pictures']) ? ['pictures' => $refusal['pictures']] : []),
            ];
            $isNew = $outcome === ImportOutcome::Created;
            $rows[] = [
                'position' => $place + 1,
                ...($request->isTyped() ? [] : ['old_id' => $request->oldId]),
                'locale' => $request->locale,
                'outcome' => $outcome->value,
                'code' => $code?->value,
                'problem' => $problem === null ? null : OldText::clean($problem, OldText::PROBLEM),
                'next' => $code === null ? $this->pair($request) : ($result === null ? $refusal['next'] ?? null : null) ?? $this->beside($request, $code, $results) ?? self::next($code, $trial, $made),
                'entry' => $result?->entryUlid,
                ...($isNew && ($this->leftOut[$place] ?? 0) > 0 ? ['pictures_left_out' => $this->leftOut[$place]] : []),
                ...($isNew && $request->translationOf === null && in_array($request->oldId, $this->items->withoutCover, true) ? ['cover_not_read' => true] : []),
                ...($isNew && $request->excerpt === null && isset($read[$request->oldId]) && OldExcerpt::of($read[$request->oldId]->excerpt)->isShortened ? ['excerpt_shortened' => true] : []),
                ...($old === [] ? [] : ['old' => $old]),
            ];
        }

        return $rows;
    }

    /**
     * What to do about a language whose first one is in this call too, and was refused there; null for all others.
     *
     * @param  array<int, ImportItemResult>  $results  by the place of the item in the call
     */
    private function beside(DraftRequest $request, ImportProblem|ToolProblem $code, array $results): ?string
    {
        if ($code !== ImportProblem::TranslationMissing) {
            return null;
        }
        $first = $request->isTyped() ? SourceAddress::of((string) $request->translationOfUrl)?->key : $request->translationOf;
        foreach ($this->requests as $place => $other) {
            $isFirst = $first !== null && $other !== $request && $first === ($other->isTyped() ? SourceAddress::of($other->oldUrl)?->key : $other->oldId);
            if ($isFirst && (isset($results[$place]) ? $results[$place]->outcome === ImportOutcome::Failed : isset($this->refused[$place]))) {
                return 'the item this is another language of is in this call and was not made: do what its own row says, then send both again.';
            }
        }

        return null;
    }

    /** What to do about an item written on its own although the old website pairs it with another one of this call. */
    private function pair(DraftRequest $request): ?string
    {
        $item = array_find($this->items->items, static fn (WpItem $one): bool => $one->id === $request->oldId);
        if ($item === null || $request->translationOf !== null) {
            return null;
        }
        foreach ($this->requests as $other) {
            if ($other->oldId !== $request->oldId && $other->translationOf === null && in_array($other->oldId, $item->translations, true)) {
                return 'the old website says this is old_id '.$other->oldId.' in another language, and each became one of its own: in a trial, send translation_of with one of the two; else tell the person.';
            }
        }

        return null;
    }

    /**
     * What the application is to do about an item, in English; null for a problem no page or post can have. A trial
     * keeps nothing, so the same trial sent again would stop at the same place; so would an import that ran out of
     * time before it made one item ($made).
     */
    public static function next(ImportProblem|ToolProblem $code, bool $trial = false, bool $made = false): ?string
    {
        return match ($code) {
            ImportProblem::AlreadyHere => 'nothing: it is here.',
            ImportProblem::SourceChanged => 'nothing is written over: look at the difference with compare_texts and tell the person.',
            ImportProblem::DraftInTrash, ImportProblem::DraftDeleted => 'tell the person; it is not made again.',
            ImportProblem::ParentMissing => 'import its parent page first, in the same language, then this one; if that is not on the old website any more, tell the person.',
            ImportProblem::TranslationMissing => 'import the item named by translation_of or translation_of_url first, then this one.',
            ImportProblem::LanguageMismatch => 'check locale and translation_of with list_old_items and list_imported; if they are right, tell the person.',
            ImportProblem::LanguageOff => 'use a language get_website names, or ask the person to switch this one on.',
            ImportProblem::EntryLive => 'no language can be added to it by an import: tell the person.',
            ImportProblem::LeftoverCodes => 'ask the person, then send html with the text visitors see on the old page, without these codes.',
            ImportProblem::CategoryInvalid => 'send the category of a post as its ulid from get_website; a page has none.',
            ImportProblem::PicturesMissing => 'call import_images for this item until goes_on is false, then send it again; for pictures it tried and could not bring in, or cannot fetch (data:, or a path that does not begin with /), ask the person before you send leave_out_pictures. import_images reads old pages only: a picture of an item typed out, of an old page that cannot be read, or one the old page does not have is never tried, so take it out of the html you send.',
            ImportProblem::FieldsInvalid => 'correct what the problem names: send that field yourself (an empty excerpt or description is allowed), after the person agrees to a changed text.',
            ImportProblem::PlanFull, ImportProblem::Forbidden, ImportProblem::WebsiteClosed => 'stop and tell the person.',
            ImportProblem::NotReached => match (true) {
                $trial => 'a trial keeps nothing, so do not send the same one again: send only the items not reached, fewer in a call, each together with its parent page or first language.',
                $made => 'send the same call again.',
                default => 'the time was up before one item was made, so do not send the same call again: send fewer items in a call, each together with its parent page or first language.',
            },
            ImportProblem::ConnectionLost, ImportProblem::Fault => 'send the same call again later; after three times, stop and tell the person.',
            ToolProblem::OldItemGone => 'check old_id and type with list_old_items; if they are right, tell the person.',
            ToolProblem::NoOldText => $code->next(),
            ToolProblem::AnswerUnreadable => 'go on with other items and tell the person about this one; its text can only come in as html they agree to.',
            default => null,
        };
    }

    /** @return Refusal */
    private static function import(ImportProblem $code, string $sentence, string $language): array
    {
        return ['code' => $code, 'problem' => self::sentence('import.'.$sentence, $language)];
    }

    /** @return Refusal */
    private static function tool(ToolProblem $code, string $language): array
    {
        return ['code' => $code, 'problem' => self::sentence('mcp.tool.'.$code->value, $language)];
    }

    private static function sentence(string $key, string $language): string
    {
        return Cast::string(__($key, [], $language));
    }
}
