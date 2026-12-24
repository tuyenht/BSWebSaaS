<?php

declare(strict_types=1);

namespace App\Modules\Import\Actions;

use App\Modules\Cms\Actions\CreateEntryDraft;
use App\Modules\Cms\Data\EntryDraftData;
use App\Modules\Cms\Exceptions\EntryCapReachedException;
use App\Modules\Cms\Exceptions\PageMoveRejectedException;
use App\Modules\Cms\Exceptions\SectionReadOnlyException;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Support\EntryCap;
use App\Modules\Identity\Models\User;
use App\Modules\Import\Data\ImportBatch;
use App\Modules\Import\Data\ImportedEntry;
use App\Modules\Import\Data\ImportItemResult;
use App\Modules\Import\Data\ImportReport;
use App\Modules\Import\Enums\ImportedKind;
use App\Modules\Import\Enums\ImportOutcome;
use App\Modules\Import\Exceptions\ImportRefused;
use App\Modules\Import\Models\ImportItem;
use App\Modules\Import\Models\ImportRun;
use App\Modules\Import\Support\BuilderShortcodes;
use App\Modules\Import\Support\ImportContext;
use App\Modules\Import\Support\ImportLedger;
use App\Modules\Import\Support\ImportRuns;
use App\Modules\Import\Support\SourceAddress;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Exceptions\SiteNotActive;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Brings up to MAX_ITEMS pages and posts of an old website into website $siteId as drafts, for $actor:
 * each through CreateEntryDraft, so with the editor's rights, limits and cleaning, always a draft at the
 * workflow's first stage. The old text decides nothing else: the website, the member and the category
 * come from the caller, the status from CreateEntryDraft.
 *
 * Call it outside any website context: every item has its own transaction (ImportContext), in the
 * caller's order, and one that is refused or fails leaves the others alone.
 *
 *  - An item is known by its address on the old website (SourceAddress), kind and language, in
 *    import_items. Imported before: skipped, never written over, and the report says when the old text
 *    has changed since, or when its draft was moved to the Trash or deleted for good here (never made
 *    again silently). Failed before: tried again on the same row. Two imports at once: the second waits
 *    for the first's row and finds the item imported.
 *  - A parent page is named by its old address and must have been imported here first, in the same
 *    language; an item whose parent is not here fails alone.
 *  - Text that still holds page-builder codes (`[vc_row]`…) is refused, naming the first ones.
 *  - A refusal is kept on the item's row (status `failed`) with its sentence; an item whose address
 *    cannot be read, or whose language is not a language code, has no row to keep it on. A database or
 *    programming fault is logged without the page's text and told as a general sentence. When the
 *    connection itself drops, or the website is closed meanwhile, the import stops and the items after
 *    it are reported as not reached.
 *  - A trial does all of this item by item and rolls each one back: no run, row, draft, total or audit
 *    is left. An item whose parent is made in the same trial is tried with its parents made again first,
 *    and the plan's cap counts the items the trial already made, so the answer is what an import gives.
 *
 * Refused as a whole before anything is written: ValidationException (no item, more than MAX_ITEMS, a host
 * that is not one), SiteNotActive (paused, closed, archived, being set up), AuthorizationException (the
 * member may not write pages and posts here).
 *
 * Not here: a second language on an imported page, pictures, products, reading WordPress. Holds no state.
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
        private EntryCap $cap,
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
        $stopped = false;
        foreach ($batch->items as $index => $item) {
            $position = $index + 1;
            if ($stopped) {
                $results[] = self::notReached($position, $item);

                continue;
            }
            try {
                $results[] = $run === null
                    ? $this->tryOut($siteId, $position, $item, $actor, $made)
                    : $this->context->asMember($siteId, $actor, fn (): ImportItemResult => $this->bring($position, $item, $actor, $run->id));
            } catch (SiteNotActive) {
                $stopped = true;
                $results[] = self::notReached($position, $item);
            } catch (Throwable $e) {
                $stopped = $this->context->fault($e, self::about($siteId, $run, $position));
                $results[] = $stopped
                    ? self::failed($position, $item, (string) __('import.connection_lost'))
                    : $this->afterFault($siteId, $position, $item, $actor, $run);
            }
        }

        return $this->runs->finish($siteId, $run, $actor, $results);
    }

    /**
     * One item, inside the website's context: its row taken, then the draft written, or why not. $full
     * (a trial): why there is no room for it after the items tried before it, which an import meets where
     * the writer asks for the cap: after the item's own faults, before its place in the page tree or in a
     * section the plan does not give.
     */
    private function bring(int $position, ImportedEntry $item, User $actor, ?int $runId, ?string $full = null): ImportItemResult
    {
        $address = SourceAddress::of($item->sourceUrl);
        if ($address === null) {
            return self::failed($position, $item, (string) __('import.address_invalid'));
        }
        if (preg_match(self::LOCALE, $item->locale) !== 1) {
            return self::failed($position, $item, (string) __('entries.change_err_locale_disabled'));
        }
        $row = $this->ledger->claim($item->kind->value, $runId, [
            ['locale' => $item->locale, 'address' => $address, 'publishedAt' => $item->sourcePublishedAt],
        ])[0];
        if ($row->status === 'created') {
            return $this->leaveAlone($position, $item, $row, $runId);
        }

        try {
            $entry = $this->write($item, $actor);
        } catch (AuthorizationException|ValidationException|PageMoveRejectedException|ImportRefused $refused) {
            $problem = $full !== null && ($refused instanceof EntryCapReachedException || $refused instanceof PageMoveRejectedException || $refused instanceof SectionReadOnlyException)
                ? $full
                : self::sentence($refused);
            $this->ledger->settle($runId, [[
                'id' => $row->id, 'status' => 'failed', 'problem' => $problem,
                'address' => $address, 'publishedAt' => $item->sourcePublishedAt,
            ]]);

            return self::failed($position, $item, $problem, $row->ulid);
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
     * @throws ImportRefused
     */
    private function write(ImportedEntry $item, User $actor): Entry
    {
        $codes = BuilderShortcodes::in($item->title, $item->html, $item->excerpt, $item->seoDescription);
        if ($codes !== []) {
            throw new ImportRefused((string) __('import.builder_codes', ['codes' => implode(', ', array_slice($codes, 0, self::CODES_NAMED))]));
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
        ), $actor);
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
            throw new ImportRefused((string) __('import.parent_missing'));
        }
        $ulid = $parent->entry_id === null ? null : Entry::query()->whereKey($parent->entry_id)->where('type', 'page')->value('ulid');

        return is_string($ulid) ? $ulid : throw new ImportRefused((string) __('entries.ed.par_gone'));
    }

    /** An item imported before: nothing is written over it; its row says why it was left alone. */
    private function leaveAlone(int $position, ImportedEntry $item, ImportItem $row, ?int $runId): ImportItemResult
    {
        $entry = $row->entry_id === null ? null : Entry::withTrashed()->whereKey($row->entry_id)->first(['id', 'ulid', 'deleted_at']);
        $problem = (string) __(match (true) {
            $entry === null => 'import.draft_deleted',
            $entry->trashed() => 'import.draft_in_trash',
            ! ImportLedger::sameText($row, self::textHash($item)) => 'import.source_changed',
            default => 'import.already_here',
        });
        $this->ledger->settle($runId, [['id' => $row->id, 'status' => 'created', 'problem' => $problem]]);

        return new ImportItemResult($position, $item->sourceUrl, ImportOutcome::Skipped, $problem, $row->ulid, $entry?->ulid);
    }

    /**
     * One item of a trial: written as an import writes it and rolled back. The pages of this trial it
     * stands under are made again first, in the same transaction. Locks are taken in an import's order:
     * the rows of import_items (all in one claim), the cap's lock, the page tree's.
     *
     * @param  array<string, ImportedEntry>  $made  the items this trial could write so far
     */
    private function tryOut(int $siteId, int $position, ImportedEntry $item, User $actor, array &$made): ImportItemResult
    {
        $key = self::key($item->kind, $item->locale, $item->sourceUrl);
        if (isset($made[$key])) {
            // named twice in the batch: an import finds the first one already here
            $problem = self::textHash($made[$key]) === self::textHash($item) ? 'import.already_here' : 'import.source_changed';

            return new ImportItemResult($position, $item->sourceUrl, ImportOutcome::Skipped, (string) __($problem));
        }

        $parents = [];
        for ($parent = $this->madeParent($item, $made); $parent !== null; $parent = $this->madeParent($parent, $made)) {
            array_unshift($parents, $parent);
        }
        $before = count($made);
        $pages = count(array_filter($made, static fn (ImportedEntry $written): bool => $written->kind === ImportedKind::Page));
        $result = $this->context->asMember($siteId, $actor, function () use ($position, $item, $actor, $parents, $before, $pages): ImportItemResult {
            if ($before > 0) {
                $rows = $this->ledger->claim($item->kind->value, null, self::wanted([...$parents, $item]));
                if (($rows[count($parents)] ?? null)?->status === 'created') {
                    // imported before: left alone, which needs neither its parents nor a place under the cap
                    return $this->bring($position, $item, $actor, null);
                }
            }
            $full = $before > 0 ? $this->cap->refusal($item->kind->value, planned: $before, plannedPages: $pages) : null;
            foreach ($parents as $parent) {
                $this->bring(0, $parent, $actor, null);
            }
            $result = $this->bring($position, $item, $actor, null, $full);

            return $full !== null && $result->outcome === ImportOutcome::Created ? self::failed($position, $item, $full) : $result;
        }, keep: false)->undone();
        if ($result->outcome === ImportOutcome::Created) {
            $made[$key] = $item;
        }

        return $result;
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

    /** @param  array<string, ImportedEntry>  $made */
    private function madeParent(ImportedEntry $item, array $made): ?ImportedEntry
    {
        return $item->kind === ImportedKind::Page && $item->parentSourceUrl !== null
            ? $made[self::key(ImportedKind::Page, $item->locale, $item->parentSourceUrl)] ?? null
            : null;
    }

    /**
     * What is left of an item a fault interrupted. Its transaction is gone, except when the fault came
     * after the commit (work that waits for it): then the draft is there and is reported. Otherwise its
     * row is written again as failed, so the next import tries it.
     */
    private function afterFault(int $siteId, int $position, ImportedEntry $item, User $actor, ?ImportRun $run): ImportItemResult
    {
        $problem = (string) __('import.fault');
        $address = SourceAddress::of($item->sourceUrl);
        if ($run === null || $address === null || preg_match(self::LOCALE, $item->locale) !== 1) {
            return self::failed($position, $item, $problem);
        }
        try {
            return $this->context->asMember($siteId, $actor, function () use ($position, $item, $address, $problem, $run): ImportItemResult {
                $row = $this->ledger->claim($item->kind->value, $run->id, [['locale' => $item->locale, 'address' => $address]])[0];
                if ($row->status !== 'created') {
                    $this->ledger->settle($run->id, [['id' => $row->id, 'status' => 'failed', 'problem' => $problem, 'address' => $address]]);

                    return self::failed($position, $item, $problem, $row->ulid);
                }
                $entry = $row->last_run_id === $run->id && $row->entry_id !== null ? Entry::query()->whereKey($row->entry_id)->value('ulid') : null;

                return is_string($entry)
                    ? new ImportItemResult($position, $item->sourceUrl, ImportOutcome::Created, null, $row->ulid, $entry)
                    : self::failed($position, $item, $problem, $row->ulid);
            });
        } catch (Throwable $e) {
            $this->context->fault($e, self::about($siteId, $run, $position));

            return self::failed($position, $item, $problem);
        }
    }

    private static function mayWrite(User $actor): bool
    {
        return Gate::forUser($actor)->allows('create', Entry::class);
    }

    /** Why an item was refused, in the member's words. */
    private static function sentence(AuthorizationException|ValidationException|PageMoveRejectedException|ImportRefused $refused): string
    {
        return match (true) {
            $refused instanceof ValidationException => implode(' ', array_unique(Cast::strings(Arr::flatten($refused->errors())))),
            $refused instanceof PageMoveRejectedException => (string) __(match ($refused->reason) {
                'too_deep' => 'entries.move_depth_page',
                'parent_home' => 'entries.move_refused_parent_home',
                default => 'entries.ed.par_gone',
            }),
            default => $refused->getMessage(),
        };
    }

    /** The old text an import is compared by later: SHA-256 (hex) of the fields a person reads. */
    private static function textHash(ImportedEntry $item): string
    {
        return hash('sha256', implode("\0", [$item->title, $item->html, $item->excerpt, $item->seoDescription]));
    }

    private static function key(ImportedKind $kind, string $locale, string $sourceUrl): string
    {
        return $kind->value.' '.$locale.' '.(SourceAddress::of($sourceUrl)->key ?? '');
    }

    private static function failed(int $position, ImportedEntry $item, string $problem, ?string $itemUlid = null): ImportItemResult
    {
        return new ImportItemResult($position, $item->sourceUrl, ImportOutcome::Failed, $problem, $itemUlid);
    }

    private static function notReached(int $position, ImportedEntry $item): ImportItemResult
    {
        return new ImportItemResult($position, $item->sourceUrl, ImportOutcome::NotReached, (string) __('import.not_reached'));
    }

    /** @return array<string, int|string|null> */
    private static function about(int $siteId, ?ImportRun $run, int $position): array
    {
        return ['site_id' => $siteId, 'run' => $run?->ulid, 'item' => $position];
    }
}
