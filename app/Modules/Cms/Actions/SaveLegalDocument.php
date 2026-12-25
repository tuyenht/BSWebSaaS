<?php

declare(strict_types=1);

namespace App\Modules\Cms\Actions;

use App\Modules\Cms\Data\LegalDocumentData;
use App\Modules\Cms\Exceptions\DuplicateLegalDocumentException;
use App\Modules\Cms\Exceptions\IncompleteLegalDocumentException;
use App\Modules\Cms\Exceptions\LegalDocumentRejectedException;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\LegalDocumentDetail;
use App\Modules\Cms\Routing\SectionResolver;
use App\Modules\Cms\Support\LegalDocumentPublication;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\Context\SiteTime;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Creates or changes the facts of an official document (number, day issued, day in force, issuer,
 * status) on a post of the «Văn bản» section: the one road every screen uses, so the rules hold however
 * it is reached.
 *
 *   - The website must have the section (`sections.legal_documents`, LegalDocumentSection); off, nothing
 *     is written and what is stored stays.
 *   - One transaction (the caller's, when it has one): the post's row is locked first (the order every
 *     write of a post keeps: post row, then what hangs off it), then the facts are written, then
 *     $withEntry, when given, writes the post's own fields (the editor's save). The facts come first so
 *     that a live post may be filed under the section in the same save: the category's own check
 *     (EntryCategoryWriter) then finds them. site_id is taken from the locked post, which was read under
 *     the website's scope and RLS, so a post of another website is never found and the row always names
 *     the post's own website.
 *   - It needs the right to change the post (EntryPolicy::update: the section's entries.* rights, the
 *     member's own/any reach and category limits). No permission of its own. A scheduled post is written
 *     only by a member it is not locked for (SaveEntryDraft::scheduleLock).
 *   - The post must be a post filed under the «Văn bản» section (SectionResolver, from its main category).
 *   - A draft may leave the number, the day issued and the issuer out; a post on the website may not
 *     (LegalDocumentPublication), so a save that would empty them there is refused whole.
 *   - The day issued is today at the latest, in the website's time zone. The day in force may be before it
 *     (retroactive) or still to come.
 *   - The number is unique per issuer and year on the website, case ignored, whatever the post's status
 *     (the table's unique key, so two saves at once cannot both pass); a clash is
 *     DuplicateLegalDocumentException, written in a savepoint so the caller's transaction goes on. A post
 *     in the Trash still holds its number. While one of the three is missing, nothing can clash.
 *   - An issuer the website already uses, in other capitals, is stored as it is already spelt there.
 *   - Nothing changed, nothing written. The model writes the post's search words again when the number
 *     is new or changed (EntrySearchWords).
 *
 * Under an approval workflow the facts are written as they are saved, like a post's category; they are
 * not held as a pending change (EntryDraft) yet.
 */
final readonly class SaveLegalDocument
{
    public function __construct(
        private LegalDocumentSection $section,
        private SectionResolver $sections,
        private LegalDocumentPublication $publication,
        private SiteTime $time,
        private SaveEntryDraft $changes,
    ) {}

    /**
     * @param  (Closure(Entry): void)|null  $withEntry  writes the post's own fields under the same lock and transaction
     *
     * @throws LegalDocumentRejectedException off: the website's plan does not include the section · issued_in_future · not_in_section
     * @throws IncompleteLegalDocumentException the post is on the website and would lack something it needs there
     * @throws AuthorizationException the member may not change this post, or not while it is scheduled
     * @throws DuplicateLegalDocumentException the issuer already used this number that year on another post
     * @throws ModelNotFoundException the post left meanwhile (purged), or is another website's
     */
    public function handle(Entry $entry, LegalDocumentData $data, User $actor, ?Closure $withEntry = null): LegalDocumentDetail
    {
        if (! $this->section->enabled()) {
            throw new LegalDocumentRejectedException('off');
        }
        if ($data->issuedOn !== null && $data->issuedOn->toDateString() > $this->time->now()->toDateString()) {
            throw new LegalDocumentRejectedException('issued_in_future');
        }

        return DB::transaction(function () use ($entry, $data, $actor, $withEntry): LegalDocumentDetail {
            $locked = Entry::query()->whereKey($entry->id)->lockForUpdate()->first()
                ?? throw (new ModelNotFoundException)->setModel(Entry::class, [$entry->id]);
            $entry->setRawAttributes($locked->getAttributes(), true);
            $entry->unsetRelation('taxonomies'); // categories loaded before the lock may be stale: the section check reads them again

            if (! Gate::forUser($actor)->allows('update', $entry)) {
                throw new AuthorizationException(__('entries.err_update_forbidden'));
            }
            $lock = $this->changes->scheduleLock($entry, $actor);
            if ($lock !== null) {
                throw new AuthorizationException(__('entries.err_'.$lock));
            }

            if ($withEntry === null) {
                $this->assertInSection($entry);
            }
            $detail = $this->write($entry, $data);
            if ($withEntry !== null) {
                $withEntry($entry);
                $entry->unsetRelation('taxonomies'); // its categories may have changed: read the main one again
                $this->assertInSection($entry);
            }
            $this->publication->guardLive($entry);

            return $detail;
        });
    }

    /**
     * The refusal handle() would answer for a number already taken on another post, or null: for a screen
     * to say it before the save. $entry: the post the facts are for, null while it is not stored yet. The
     * save stays the judge (the table's unique key).
     */
    public function clashOf(LegalDocumentData $data, ?Entry $entry): ?DuplicateLegalDocumentException
    {
        if ($data->docNumber === null || $data->issuer === null || $data->issuedOn === null) {
            return null;
        }
        $year = (int) $data->issuedOn->format('Y');
        $holder = $this->holderOf($data->docNumber, $data->issuer, $year, $entry->id ?? 0);

        return $holder === null ? null : new DuplicateLegalDocumentException($data->docNumber, $data->issuer, $year, $holder->ulid, $holder->trashed());
    }

    /** @throws LegalDocumentRejectedException not_in_section */
    private function assertInSection(Entry $entry): void
    {
        if ($entry->type !== 'post' || ($this->sections->forEntry($entry)['key'] ?? null) !== LegalDocumentSection::KEY) {
            throw new LegalDocumentRejectedException('not_in_section');
        }
    }

    /** @throws DuplicateLegalDocumentException */
    private function write(Entry $entry, LegalDocumentData $data): LegalDocumentDetail
    {
        $detail = LegalDocumentDetail::query()->find($entry->id) ?? new LegalDocumentDetail(['entry_id' => $entry->id]);
        $detail->site_id = $entry->site_id;
        $detail->fill([
            'doc_number' => $data->docNumber,
            'issued_on' => $data->issuedOn?->toDateString(),
            'effective_on' => $data->effectiveOn?->toDateString(),
            'issuer' => $data->issuer === null ? null : $this->spellingOf($data->issuer, $entry->id),
            'validity' => $data->validity,
        ]);
        if ($detail->exists && ! $detail->isDirty()) {
            return $detail;
        }

        try {
            DB::transaction(static fn (): bool => $detail->save());
        } catch (UniqueConstraintViolationException $e) {
            // the key holds all three: a row that lacks one clashes with nothing
            if (! str_contains($e->getMessage(), 'legal_document_details_number_unique')
                || $data->docNumber === null || $data->issuer === null || $data->issuedOn === null) {
                throw $e;
            }
            $year = (int) $data->issuedOn->format('Y');
            $holder = $this->holderOf($data->docNumber, $data->issuer, $year, $entry->id);

            throw new DuplicateLegalDocumentException($data->docNumber, $data->issuer, $year, $holder?->ulid, $holder?->trashed() === true);
        }

        return $detail;
    }

    /**
     * The spelling the website already stores for $issuer on another post, case ignored, or $issuer when
     * none does, so one issuer is shown and suggested under one spelling. When two spellings are
     * stored (two first saves at once), the one of a draft with no day issued wins, else of the document
     * issued last, as in the suggestions.
     * One lookup on the index (site_id, issuer_key, issued_on DESC, entry_id), read in its order.
     */
    private function spellingOf(string $issuer, int $entryId): string
    {
        $stored = LegalDocumentDetail::query()
            ->whereRaw('issuer_key = lower(?)', [$issuer])
            ->where('entry_id', '<>', $entryId)
            ->selectRaw('issuer::text as spelling')
            ->orderByDesc('issued_on')
            ->orderBy('entry_id')
            ->limit(1)
            ->toBase()
            ->value('spelling');

        return is_string($stored) ? $stored : $issuer;
    }

    /** The other post (in the Trash too) that holds this issuer's number for that year, or null. */
    private function holderOf(string $docNumber, string $issuer, int $year, int $entryId): ?Entry
    {
        return Entry::withTrashed()
            ->join('legal_document_details as d', static fn (JoinClause $join) => $join->on('d.entry_id', '=', 'entries.id')->on('d.site_id', '=', 'entries.site_id'))
            ->whereRaw('d.issuer_key = lower(?)', [$issuer])
            ->where('d.doc_number', $docNumber)
            ->where('d.issued_on', '>=', sprintf('%04d-01-01', $year))
            ->where('d.issued_on', '<', sprintf('%04d-01-01', $year + 1))
            ->where('entries.id', '<>', $entryId)
            ->first(['entries.id', 'entries.ulid', 'entries.deleted_at']);
    }
}
