<?php

declare(strict_types=1);

namespace App\Modules\Import\Actions;

use App\Modules\Cms\Actions\AddEntryLanguageDraft;
use App\Modules\Cms\Actions\CreateEntryDraft;
use App\Modules\Cms\Data\EntryDraftData;
use App\Modules\Cms\Data\EntryLanguageDraftData;
use App\Modules\Cms\Exceptions\CategoryMoveUnderWayException;
use App\Modules\Cms\Exceptions\EntryCapReachedException;
use App\Modules\Cms\Exceptions\EntryLanguageRejectedException;
use App\Modules\Cms\Exceptions\PageMoveRejectedException;
use App\Modules\Cms\Exceptions\SectionReadOnlyException;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Routing\SectionResolver;
use App\Modules\Cms\Support\EntryCap;
use App\Modules\Cms\Support\EntryDraftFields;
use App\Modules\Identity\Models\User;
use App\Modules\Import\Data\ImportBatch;
use App\Modules\Import\Data\ImportedEntry;
use App\Modules\Import\Data\ImportItemResult;
use App\Modules\Import\Data\ImportReport;
use App\Modules\Import\Enums\ImportedKind;
use App\Modules\Import\Enums\ImportOutcome;
use App\Modules\Import\Enums\ImportProblem;
use App\Modules\Import\Exceptions\ImportRefused;
use App\Modules\Import\Models\ImportItem;
use App\Modules\Import\Models\ImportRun;
use App\Modules\Import\Support\BuilderShortcodes;
use App\Modules\Import\Support\DraftRefusal;
use App\Modules\Import\Support\ImportContext;
use App\Modules\Import\Support\ImportLedger;
use App\Modules\Import\Support\ImportRuns;
use App\Modules\Import\Support\SourceAddress;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Exceptions\SiteNotActive;
use ArrayObject;
use Closure;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Brings up to MAX_ITEMS pages and posts of an old website into website $siteId as drafts, for $actor:
 * each through CreateEntryDraft, so with the editor's rights, limits and cleaning, always a draft at the
 * workflow's first stage. The old text decides nothing else: the website, the member and the category
 * come from the caller, the status from CreateEntryDraft.
 *
 * Call it outside any website context: every item has its own transaction (ImportContext), and one that
 * is refused or fails leaves the others alone. They go in the caller's order, except that the parent
 * page of an item, and the item it is another language of, go before it; the report keeps the caller's.
 *
 *  - An item is known by its address on the old website (SourceAddress), kind and language, in
 *    import_items. Imported before: skipped, never written over, and the report says when the old text
 *    has changed since, or when its draft was moved to the Trash or deleted for good here (never made
 *    again silently). Failed before: tried again on the same row. Two imports at once: the second waits
 *    for the first's row (ImportLedger::claim) and finds the item imported.
 *  - An item that is another language of one imported here (`translationOf`) becomes one more language of
 *    that draft (AddEntryLanguageDraft), with its own row in import_items naming the same entry. Two
 *    imports of two languages of one draft wait for each other on the entry's row; one that runs while
 *    the first language is still being written answers that it is not here yet. Items that only name
 *    each other in a ring, none imported before, are all refused.
 *  - A parent page is named by its old address and must have been imported here first, in the same
 *    language; an item whose parent is not here fails alone.
 *  - Text that still holds page-builder codes (`[vc_row]`…) is refused, naming the first ones.
 *  - A refusal is kept on the item's row (status `failed`) with its sentence; an item whose address
 *    cannot be read, or whose language is not a language code, has no row to keep it on. A database or
 *    programming fault is logged without the page's text and told as a general sentence. When the
 *    connection itself drops, or the website is closed meanwhile, the import stops and the items after
 *    it are reported as not reached.
 *  - An item that meets a category being moved is tried once more, in a new transaction. When the move is
 *    still not done, the item fails with «try again», nothing of it is kept, and the items after it are not
 *    reached, with the same code as the item: the time was not up, and fewer items would not help. The same
 *    import later brings them. It is a colleague's ordinary work, so it is not logged as a fault.
 *  - A trial does all of this item by item and rolls each one back: no run, row, draft, total or audit
 *    is left. What an item needs from the same trial (its parents, the item it is another language of) is
 *    made again before it, and what the trial already made counts: a page or post for the plan's cap, a
 *    language for its draft. So the answer is what an import gives.
 *  - Once the batch's `stopAt` has passed no further item is begun; one begun is finished.
 *  - Every item not written has one ImportProblem beside its sentence.
 *
 * Refused as a whole before anything is written: ValidationException (no item, more than MAX_ITEMS, a host
 * that is not one), SiteNotActive (paused, closed, archived, being set up), AuthorizationException (the
 * member may not write pages and posts here).
 *
 * Not here: bringing in pictures (a text or cover may only name those of the library), products, reading WordPress. Holds no state.
 */
final readonly class ImportEntryDrafts
{
    public const int MAX_ITEMS = 25;

    /** How many leftover codes a refusal names. */
    private const int CODES_NAMED = 3;

    /** A language code as the import_items column can hold it. */
    private const string LOCALE = '/\A(?=.{2,12}\z)[a-z]{2,3}(?:[-_][A-Za-z0-9]{2,8})*\z/';

    public function __construct(
        private ImportContext $context,
        private ImportRuns $runs,
        private ImportLedger $ledger,
        private CreateEntryDraft $drafts,
        private AddEntryLanguageDraft $languages,
        private EntryCap $cap,
        private SiteLocale $locales,
    ) {}

    /**
     * @param  ImportBatch<ImportedEntry>  $batch
     *
     * @throws ValidationException
     * @throws SiteNotActive
     * @throws AuthorizationException
     */
    public function handle(int $siteId, ImportBatch $batch, User $actor): ImportReport
    {
        $run = $this->runs->start($siteId, $batch, self::MAX_ITEMS, $actor, static function () use ($actor): void {
            if (! self::mayWrite($actor)) {
                throw new AuthorizationException((string) __('entries.err_create_forbidden'));
            }
        });

        $results = [];
        $made = [];
        $stopped = null;
        foreach (self::order($batch->items) as $index) {
            $item = $batch->items[$index];
            $position = $index + 1;
            $stopped ??= $batch->timeIsUp() ? ImportProblem::NotReached : null;
            if ($stopped !== null) {
                $results[$index] = self::notReached($position, $item, $stopped);

                continue;
            }
            $once = function () use ($siteId, $position, $item, $actor, $run, &$made): ImportItemResult {
                return $run === null
                    ? $this->tryOut($siteId, $position, $item, $actor, $made)
                    : $this->context->asMember($siteId, $actor, fn (): ImportItemResult => $this->bring($position, $item, $actor, $run->id));
            };
            try {
                try {
                    $results[$index] = $once();
                } catch (CategoryMoveUnderWayException) {
                    app(SectionResolver::class)->flush();   // the move may have given the category another section
                    $results[$index] = $once();
                }
            } catch (CategoryMoveUnderWayException) {
                $again = new DraftRefusal(ImportProblem::Fault, (string) __($run === null ? 'import.trial_conflict' : 'entries.conflict_again'));   // a trial keeps nothing
                [$results[$index], $stopped] = $this->afterFault($siteId, $position, $item, $actor, $run, $again);
                $stopped ??= ImportProblem::Fault;   // not NotReached, which says that the time was up
            } catch (Throwable $e) {
                [$results[$index], $stopped] = $this->ended($e, $siteId, $position, $item, $run)
                    ?? $this->afterFault($siteId, $position, $item, $actor, $run);
            }
        }
        ksort($results);

        return $this->runs->finish($siteId, $run, $actor, array_values($results), $batch->connection);
    }

    /**
     * The places of the items in the order they are written: the caller's, with what an item needs put
     * before it. A ring is entered where the caller's order meets it first.
     *
     * @param  list<ImportedEntry>  $items
     * @return list<int>
     */
    private static function order(array $items): array
    {
        $keys = array_map(static fn (ImportedEntry $item): string => self::key($item->kind, $item->locale, $item->sourceUrl), $items);
        $order = $seen = [];
        foreach (array_keys($items) as $index) {
            self::place($index, $items, $keys, $seen, $order);
        }

        return $order;
    }

    /**
     * @param  list<ImportedEntry>  $items
     * @param  list<string>  $keys
     * @param  array<int, true>  $seen
     * @param  list<int>  $order
     */
    private static function place(int $index, array $items, array $keys, array &$seen, array &$order): void
    {
        if (isset($seen[$index])) {
            return;
        }
        $seen[$index] = true;
        foreach (array_keys(self::needed($items[$index], $keys)) as $first) {
            self::place($first, $items, $keys, $seen, $order);
        }
        $order[] = $index;
    }

    /**
     * Which of these items (by self::key()) must be here before $item: the one it is another language of,
     * whatever that one's language, else its parent page in its own language.
     *
     * @param  array<int, string>  $keys
     * @return array<int, string>
     */
    private static function needed(ImportedEntry $item, array $keys): array
    {
        $language = $item->addsLanguage();
        $address = $language || $item->kind === ImportedKind::Page
            ? SourceAddress::of((string) ($language ? $item->translationOf : $item->parentSourceUrl))
            : null;
        if ($address === null) {
            return [];
        }

        return array_filter($keys, static fn (string $key): bool => $language
            ? str_starts_with($key, $item->kind->value.' ') && str_ends_with($key, ' '.$address->key)
            : $key === self::key($item->kind, $item->locale, $address->url));
    }

    /**
     * One item, inside the website's context: its row taken, then the draft or the language written, or
     * why not. $sooner (a trial) is asked what an import would have been refused for before that: given
     * the refusal met here, or null when the item was written.
     *
     * @param  (Closure(Throwable|null): (DraftRefusal|null))|null  $sooner
     */
    private function bring(int $position, ImportedEntry $item, User $actor, ?int $runId, ?Closure $sooner = null): ImportItemResult
    {
        $address = SourceAddress::of($item->sourceUrl);
        if ($address === null) {
            return self::failed($position, $item, new DraftRefusal(ImportProblem::FieldsInvalid, (string) __('import.address_invalid')));
        }
        if (preg_match(self::LOCALE, $item->locale) !== 1) {
            return self::failed($position, $item, new DraftRefusal(ImportProblem::LanguageOff, (string) __('entries.change_err_locale_disabled')));
        }
        $row = $this->ledger->claim($item->kind->value, $runId, [
            ['locale' => $item->locale, 'address' => $address, 'publishedAt' => $item->sourcePublishedAt],
        ])[0];
        if ($row->status === 'created') {
            return $this->leaveAlone($position, $item, $row, $runId, $actor);
        }

        $entry = null;
        try {
            $entry = $this->write($item, $actor);
            $refusal = $sooner !== null ? $sooner(null) : null;
        } catch (AuthorizationException|ValidationException|PageMoveRejectedException|EntryLanguageRejectedException|ImportRefused $refused) {
            $refusal = ($sooner !== null ? $sooner($refused) : null) ?? DraftRefusal::of($refused, $item->addsLanguage());
        }
        if ($entry === null || $refusal !== null) {
            $this->ledger->settle($runId, [[
                'id' => $row->id, 'status' => 'failed', 'problem' => $refusal->sentence,
                'address' => $address, 'publishedAt' => $item->sourcePublishedAt,
            ]]);

            return self::failed($position, $item, $refusal, $row->ulid);
        }
        $this->ledger->settle($runId, [[
            'id' => $row->id, 'status' => 'created', 'problem' => null, 'entryId' => $entry->id, 'hash' => self::textHash($item),
            'address' => $address, 'publishedAt' => $item->sourcePublishedAt,
        ]]);

        return new ImportItemResult($position, $item->sourceUrl, ImportOutcome::Created, null, $row->ulid, $entry->ulid);
    }

    /**
     * @throws AuthorizationException
     * @throws ValidationException
     * @throws PageMoveRejectedException
     * @throws EntryLanguageRejectedException
     * @throws ImportRefused
     */
    private function write(ImportedEntry $item, User $actor): Entry
    {
        $codes = BuilderShortcodes::in($item->title, $item->html, $item->excerpt, $item->seoDescription, $item->seoTitle);
        if ($codes !== []) {
            throw new ImportRefused(
                (string) __('import.builder_codes', ['codes' => implode(', ', array_slice($codes, 0, self::CODES_NAMED))]),
                ImportProblem::LeftoverCodes,
            );
        }
        if ($item->addsLanguage()) {
            // before the entry is looked for, as AddEntryLanguageDraft does: the answer says nothing of it
            EntryDraftFields::refuseBadEncoding(['title' => $item->title, 'body' => $item->html, 'slug' => $item->slug, 'excerpt' => $item->excerpt, 'seo_title' => $item->seoTitle, 'seo_description' => $item->seoDescription, 'cover_alt' => $item->coverAlt]);
            $entry = $this->otherLanguage($item, $actor);
            $this->languages->handle($entry, new EntryLanguageDraftData(
                locale: $item->locale,
                title: $item->title,
                bodyHtml: $item->html,
                slug: $item->slug,
                excerpt: $item->excerpt,
                seoTitle: $item->seoTitle,
                seoDescription: $item->seoDescription,
                coverAlt: $item->coverAlt,
            ), $actor);

            return $entry;
        }

        return $this->drafts->handle(new EntryDraftData(
            type: $item->kind->value,
            locale: $item->locale,
            title: $item->title,
            bodyHtml: $item->html,
            slug: $item->slug,
            excerpt: $item->excerpt,
            seoDescription: $item->seoDescription,
            categoryUlid: $item->categoryUlid,
            parentUlid: $this->parentUlid($item),
            seoTitle: $item->seoTitle,
            coverUrl: $item->coverUrl,
            coverAlt: $item->coverAlt,
        ), $actor);
    }

    /**
     * What the item this one is another language of became here. One in the Trash is found too: whether
     * the member may be told of it, and that no language is added there, is AddEntryLanguageDraft's to say.
     * That one was deleted for good is told to who may see the website's pages and posts; anyone else gets
     * the answer of an entry they may not edit.
     *
     * @throws ImportRefused
     * @throws AuthorizationException
     * @throws EntryLanguageRejectedException it was deleted here for good
     */
    private function otherLanguage(ImportedEntry $item, User $actor): Entry
    {
        $address = SourceAddress::of((string) $item->translationOf);
        if ($address === null) {
            throw new ImportRefused((string) __('import.translation_address_invalid'));
        }
        $row = $this->ledger->importedItem($item->kind->value, $this->locales->codes(), $address);
        if ($row === null) {
            throw new ImportRefused((string) __('import.translation_missing'), ImportProblem::TranslationMissing);
        }

        $entry = $row->entry_id === null ? null : Entry::withTrashed()->whereKey($row->entry_id)->first();
        if ($entry === null && Gate::forUser($actor)->denies('viewAny', Entry::class)) {
            throw new AuthorizationException(__('entries.err_update_forbidden'));
        }

        return $entry ?? throw new EntryLanguageRejectedException('gone');
    }

    /**
     * The page here that was imported from the parent's old address, in this item's language.
     *
     * @throws ImportRefused
     */
    private function parentUlid(ImportedEntry $item): ?string
    {
        if ($item->parentSourceUrl === null || trim($item->parentSourceUrl) === '') {
            return null;
        }
        if ($item->kind === ImportedKind::Post) {
            throw new ImportRefused((string) __('entries.post_parent_refused'));
        }
        $address = SourceAddress::of($item->parentSourceUrl);
        if ($address === null) {
            throw new ImportRefused((string) __('import.parent_address_invalid'));
        }
        $parent = $this->ledger->importedPage($item->locale, $address);
        if ($parent === null) {
            throw new ImportRefused((string) __('import.parent_missing'), ImportProblem::ParentMissing);
        }
        $ulid = $parent->entry_id === null ? null : Entry::query()->whereKey($parent->entry_id)->where('type', 'page')->value('ulid');

        return is_string($ulid) ? $ulid : throw new ImportRefused((string) __('entries.ed.par_gone'), ImportProblem::ParentMissing);
    }

    /**
     * An item imported before: nothing is written over it; its row says why it was left alone. What became
     * of a page or post the member may not see (one in the Trash is seen by who may edit or restore it) is
     * not told: the answer is the one of a page or post that is still here.
     */
    private function leaveAlone(int $position, ImportedEntry $item, ImportItem $row, ?int $runId, User $actor): ImportItemResult
    {
        $entry = $row->entry_id === null ? null : Entry::withTrashed()->whereKey($row->entry_id)->first(['id', 'ulid', 'type', 'author_id', 'deleted_at']);
        $gate = Gate::forUser($actor);
        $seen = $entry?->trashed() === true ? $gate->any(['update', 'restore'], $entry) : $gate->allows('viewAny', Entry::class);
        $code = match (true) {
            $seen && $entry === null => ImportProblem::DraftDeleted,
            $seen && $entry->trashed() => ImportProblem::DraftInTrash,
            ! ImportLedger::sameText($row, self::textHash($item)) => ImportProblem::SourceChanged,
            default => ImportProblem::AlreadyHere,
        };
        $problem = (string) __('import.'.$code->value);
        $this->ledger->settle($runId, [['id' => $row->id, 'status' => 'created', 'problem' => $problem]]);

        return new ImportItemResult($position, $item->sourceUrl, ImportOutcome::Skipped, $problem, $row->ulid, $seen ? $entry?->ulid : null, $code);
    }

    /**
     * One item of a trial: written as an import writes it and rolled back. The items of this trial it
     * needs are made again first, in the same transaction. Locks are taken in an import's order: the rows
     * of import_items (all in one claim), the cap's lock, the page tree's.
     *
     * $made holds the items this trial could write so far, each with the page or post it went into (by one
     * ulid, although the entry is another one every time it is made again).
     *
     * @param  array<string, array{item: ImportedEntry, entry: string}>  $made
     */
    private function tryOut(int $siteId, int $position, ImportedEntry $item, User $actor, array &$made): ImportItemResult
    {
        $key = self::key($item->kind, $item->locale, $item->sourceUrl);
        if (isset($made[$key])) {
            // named twice in the batch: an import finds the first one already here
            $code = self::textHash($made[$key]['item']) === self::textHash($item) ? ImportProblem::AlreadyHere : ImportProblem::SourceChanged;

            return new ImportItemResult($position, $item->sourceUrl, ImportOutcome::Skipped, (string) __('import.'.$code->value), code: $code);
        }

        $first = self::madeFor($item, $made);
        /** @var ArrayObject<string, string> $entries the entry each one made again went into this time => the one it is known by */
        $entries = new ArrayObject;
        $result = $this->context->asMember($siteId, $actor, function () use ($position, $item, $actor, $first, $made, $entries): ImportItemResult {
            if ($made !== []) {
                $rows = $this->ledger->claim($item->kind->value, null, self::wanted([...array_column($first, 'item'), $item]));
                if (($rows[count($first)] ?? null)?->status === 'created') {
                    // imported before: left alone, which needs neither the others nor a place under the cap
                    return $this->bring($position, $item, $actor, null);
                }
            }
            $sooner = $item->addsLanguage() ? $this->languageTaken($item, $actor, $made, $entries) : $this->noRoom($item, $made);
            foreach ($first as $one) {
                $again = $this->bring(0, $one['item'], $actor, null);
                if ($again->entryUlid !== null) {
                    $entries[$again->entryUlid] = $one['entry'];
                }
            }

            return $this->bring($position, $item, $actor, null, $sooner);
        }, keep: false);
        if ($result->outcome === ImportOutcome::Created && $result->entryUlid !== null) {
            $made[$key] = ['item' => $item, 'entry' => $entries[$result->entryUlid] ?? $result->entryUlid];
        }

        return $result->undone();
    }

    /**
     * What bring() asks for a page or post of a trial: whether the plan had no room left for it after the
     * ones tried before it (the cap's lock is taken now). An import meets that where the writer asks for
     * the cap: after the item's own faults, before its place in the page tree or in a section the plan
     * does not give.
     *
     * @param  array<string, array{item: ImportedEntry, entry: string}>  $made
     * @return (Closure(Throwable|null): (DraftRefusal|null))|null
     */
    private function noRoom(ImportedEntry $item, array $made): ?Closure
    {
        // one more language is no page or post of its own
        $own = array_filter(array_column($made, 'item'), static fn (ImportedEntry $written): bool => ! $written->addsLanguage());
        $pages = array_filter($own, static fn (ImportedEntry $written): bool => $written->kind === ImportedKind::Page);
        $full = $own === [] ? null : $this->cap->refusal($item->kind->value, planned: count($own), plannedPages: count($pages));

        return $full === null ? null : static fn (?Throwable $refused): ?DraftRefusal => $refused === null
            || $refused instanceof EntryCapReachedException || $refused instanceof PageMoveRejectedException || $refused instanceof SectionReadOnlyException
                ? new DraftRefusal(ImportProblem::PlanFull, $full) : null;
    }

    /**
     * What bring() asks for one more language in a trial: whether an item tried before gave the same draft
     * this language. An import meets that before anything of the text itself, once the member may write
     * there and the website has the language.
     *
     * @param  array<string, array{item: ImportedEntry, entry: string}>  $made
     * @param  ArrayObject<string, string>  $entries  filled as the items it needs are made again
     * @return (Closure(Throwable|null): (DraftRefusal|null))|null
     */
    private function languageTaken(ImportedEntry $item, User $actor, array $made, ArrayObject $entries): ?Closure
    {
        $same = array_column(array_filter($made, static fn (array $one): bool => $one['item']->locale === $item->locale), 'entry');

        return $same === [] ? null : function (?Throwable $refused) use ($item, $actor, $same, $entries): ?DraftRefusal {
            // asked before the draft is looked at: text that is not UTF-8, the member's right, the language itself
            $text = [$item->title, $item->html, $item->slug, $item->excerpt, $item->seoTitle, $item->seoDescription, $item->coverAlt];
            if ($refused !== null && (! $refused instanceof ValidationException || isset($refused->errors()['locale']) || ! mb_check_encoding($text, 'UTF-8'))) {
                return null;
            }
            $entry = $this->otherLanguage($item, $actor)->ulid;

            return in_array($entries[$entry] ?? $entry, $same, true) ? DraftRefusal::of(new EntryLanguageRejectedException('language_exists')) : null;
        };
    }

    /**
     * The items of this trial that $item needs, with what those need, in the order they were made (which
     * is one in which each finds what it needs).
     *
     * @param  array<string, array{item: ImportedEntry, entry: string}>  $made
     * @return list<array{item: ImportedEntry, entry: string}>
     */
    private static function madeFor(ImportedEntry $item, array $made): array
    {
        $keys = array_keys($made);
        $needed = [];
        $asked = [$item];
        while (($one = array_pop($asked)) !== null) {
            foreach (self::needed($one, $keys) as $key) {
                if (! isset($needed[$key])) {
                    $needed[$key] = true;
                    $asked[] = $made[$key]['item'];
                }
            }
        }

        return array_values(array_intersect_key($made, $needed));
    }

    /**
     * What ImportLedger::claim() is asked for, by the items' own keys. An item whose address or language
     * cannot be kept has no row, so it is left out.
     *
     * @param  list<ImportedEntry>  $items
     * @return array<int, array{locale: string, address: SourceAddress, publishedAt: DateTimeInterface|null}>
     */
    private static function wanted(array $items): array
    {
        $wanted = [];
        foreach ($items as $index => $item) {
            $address = SourceAddress::of($item->sourceUrl);
            if ($address !== null && preg_match(self::LOCALE, $item->locale) === 1) {
                $wanted[$index] = ['locale' => $item->locale, 'address' => $address, 'publishedAt' => $item->sourcePublishedAt];
            }
        }

        return $wanted;
    }

    /**
     * The item's answer when $e ends the whole call, with what the items after it are told: the website was
     * closed, or the connection to the database dropped. Null for any other fault. Logged, but for a closed
     * website.
     *
     * @return array{0: ImportItemResult, 1: ImportProblem}|null
     */
    private function ended(Throwable $e, int $siteId, int $position, ImportedEntry $item, ?ImportRun $run): ?array
    {
        if ($e instanceof SiteNotActive) {
            return [self::notReached($position, $item, ImportProblem::WebsiteClosed), ImportProblem::WebsiteClosed];
        }

        return $this->context->fault($e, self::about($siteId, $run, $position))
            ? [self::failed($position, $item, new DraftRefusal(ImportProblem::ConnectionLost, (string) __('import.connection_lost'))), ImportProblem::ConnectionLost]
            : null;
    }

    /**
     * What is left of an item a fault interrupted. Its transaction is gone, except when the fault came
     * after the commit (work that waits for it): then the draft is there and is reported. Otherwise its
     * row is written again as failed, so the next import tries it. With it, what the items after it are
     * told when the call ends here (ended()), else null. $fault is why it was not written, when that is known.
     *
     * @return array{0: ImportItemResult, 1: ImportProblem|null}
     */
    private function afterFault(int $siteId, int $position, ImportedEntry $item, User $actor, ?ImportRun $run, ?DraftRefusal $fault = null): array
    {
        $fault ??= new DraftRefusal(ImportProblem::Fault, (string) __('import.fault'));
        $address = SourceAddress::of($item->sourceUrl);
        if ($run === null || $address === null || preg_match(self::LOCALE, $item->locale) !== 1) {
            return [self::failed($position, $item, $fault), null];
        }
        try {
            return [$this->context->asMember($siteId, $actor, function () use ($position, $item, $address, $fault, $run): ImportItemResult {
                $row = $this->ledger->claim($item->kind->value, $run->id, [['locale' => $item->locale, 'address' => $address]])[0];
                if ($row->status !== 'created') {
                    $this->ledger->settle($run->id, [['id' => $row->id, 'status' => 'failed', 'problem' => $fault->sentence, 'address' => $address]]);

                    return self::failed($position, $item, $fault, $row->ulid);
                }
                $entry = $row->last_run_id === $run->id && $row->entry_id !== null ? Entry::query()->whereKey($row->entry_id)->value('ulid') : null;

                return is_string($entry)
                    ? new ImportItemResult($position, $item->sourceUrl, ImportOutcome::Created, null, $row->ulid, $entry)
                    : self::failed($position, $item, $fault, $row->ulid);
            }), null];
        } catch (Throwable $e) {
            return $this->ended($e, $siteId, $position, $item, $run) ?? [self::failed($position, $item, $fault), null];
        }
    }

    private static function mayWrite(User $actor): bool
    {
        return Gate::forUser($actor)->allows('create', Entry::class);
    }

    /** The old text an import is compared by later: the caller's hash of it, else SHA-256 (hex) of the fields a person reads. */
    private static function textHash(ImportedEntry $item): string
    {
        return $item->sourceHash ?? self::hashOf($item->title, $item->html, $item->excerpt, $item->seoDescription);
    }

    /**
     * SHA-256 (hex) of the fields a person reads: what an import keeps of an old text, and what a later reading of it is compared by.
     * Whoever hashes an old text itself (ImportedEntry::$sourceHash) has to do it with this call, over the same fields, or it is told as changed.
     */
    public static function hashOf(string $title, string $html, string $excerpt, string $seoDescription): string
    {
        return hash('sha256', implode("\0", [$title, $html, $excerpt, $seoDescription]));
    }

    private static function key(ImportedKind $kind, string $locale, string $sourceUrl): string
    {
        return $kind->value.' '.$locale.' '.(SourceAddress::of($sourceUrl)->key ?? '');
    }

    private static function failed(int $position, ImportedEntry $item, DraftRefusal $refusal, ?string $itemUlid = null): ImportItemResult
    {
        return new ImportItemResult($position, $item->sourceUrl, ImportOutcome::Failed, $refusal->sentence, $itemUlid, code: $refusal->code);
    }

    private static function notReached(int $position, ImportedEntry $item, ImportProblem $code): ImportItemResult
    {
        return new ImportItemResult($position, $item->sourceUrl, ImportOutcome::NotReached,
            (string) __($code === ImportProblem::WebsiteClosed ? 'import.website_closed' : 'import.not_reached'), code: $code);
    }

    /** @return array<string, int|string|null> */
    private static function about(int $siteId, ?ImportRun $run, int $position): array
    {
        return ['site_id' => $siteId, 'run' => $run?->ulid, 'item' => $position];
    }
}
