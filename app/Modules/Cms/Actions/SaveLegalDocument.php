<?php

declare(strict_types=1);

namespace App\Modules\Cms\Actions;

use App\Modules\Cms\Data\LegalDocumentData;
use App\Modules\Cms\Exceptions\DuplicateLegalDocumentException;
use App\Modules\Cms\Exceptions\LegalDocumentRejectedException;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\LegalDocumentDetail;
use App\Modules\Cms\Routing\SectionResolver;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Identity\Models\User;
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
 *     write of a post keeps: post row, then what hangs off it), then $withEntry, when given, writes the
 *     post's own fields (the editor's save), then the facts. site_id is taken from the locked post, which
 *     was read under the website's scope and RLS, so a post of another website is never found and the row
 *     always names the post's own website.
 *   - It needs the right to change the post (EntryPolicy::update: the section's entries.* rights, the
 *     member's own/any reach and category limits). No permission of its own.
 *   - The post must be a post filed under the «Văn bản» section (SectionResolver, from its main category).
 *   - The number is unique per issuer and year on the website, case ignored (the table's unique key, so
 *     two saves at once cannot both pass); a clash is DuplicateLegalDocumentException, written in a
 *     savepoint so the caller's transaction goes on. A post in the Trash still holds its number.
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
    ) {}

    /**
     * @param  (Closure(Entry): void)|null  $withEntry  writes the post's own fields under the same lock and transaction
     *
     * @throws LegalDocumentRejectedException off: the website's plan does not include the section · not_in_section
     * @throws AuthorizationException the member may not change this post
     * @throws DuplicateLegalDocumentException the issuer already used this number that year on another post
     * @throws ModelNotFoundException the post left meanwhile (purged), or is another website's
     */
    public function handle(Entry $entry, LegalDocumentData $data, User $actor, ?Closure $withEntry = null): LegalDocumentDetail
    {
        if (! $this->section->enabled()) {
            throw new LegalDocumentRejectedException('off');
        }

        return DB::transaction(function () use ($entry, $data, $actor, $withEntry): LegalDocumentDetail {
            $locked = Entry::query()->whereKey($entry->id)->lockForUpdate()->first()
                ?? throw (new ModelNotFoundException)->setModel(Entry::class, [$entry->id]);
            $entry->setRawAttributes($locked->getAttributes(), true);
            $entry->unsetRelation('taxonomies'); // categories loaded before the lock may be stale: the section check reads them again

            if (! Gate::forUser($actor)->allows('update', $entry)) {
                throw new AuthorizationException(__('entries.err_update_forbidden'));
            }

            if ($withEntry !== null) {
                $withEntry($entry);
                $entry->unsetRelation('taxonomies'); // its categories may have changed: read the main one again
            }

            if ($entry->type !== 'post' || ($this->sections->forEntry($entry)['key'] ?? null) !== LegalDocumentSection::KEY) {
                throw new LegalDocumentRejectedException('not_in_section');
            }

            $detail = LegalDocumentDetail::query()->find($entry->id) ?? new LegalDocumentDetail(['entry_id' => $entry->id]);
            $detail->site_id = $entry->site_id;
            $detail->fill([
                'doc_number' => $data->docNumber,
                'issued_on' => $data->issuedOn->toDateString(),
                'effective_on' => $data->effectiveOn?->toDateString(),
                'issuer' => $this->spellingOf($data->issuer, $entry->id),
                'validity' => $data->validity,
            ]);
            if ($detail->exists && ! $detail->isDirty()) {
                return $detail;
            }

            try {
                DB::transaction(static fn (): bool => $detail->save());
            } catch (UniqueConstraintViolationException $e) {
                if (! str_contains($e->getMessage(), 'legal_document_details_number_unique')) {
                    throw $e;
                }
                $year = (int) $data->issuedOn->format('Y');

                throw new DuplicateLegalDocumentException($data->docNumber, $data->issuer, $year, $this->holderOf($data, $year, $entry->id));
            }

            return $detail;
        });
    }

    /**
     * The spelling the website already stores for $issuer on another post, case ignored, or $issuer when
     * none does, so one issuer is shown and suggested under one spelling. When two spellings are
     * stored (two first saves at once), the newest document's wins, the one the suggestions show.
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

    /** The ulid of the other post (in the Trash too) that holds this issuer's number for that year, or null. */
    private function holderOf(LegalDocumentData $data, int $year, int $entryId): ?string
    {
        $ulid = Entry::withTrashed()
            ->join('legal_document_details as d', static fn (JoinClause $join) => $join->on('d.entry_id', '=', 'entries.id')->on('d.site_id', '=', 'entries.site_id'))
            ->whereRaw('d.issuer_key = lower(?)', [$data->issuer])
            ->where('d.doc_number', $data->docNumber)
            ->where('d.issued_on', '>=', sprintf('%04d-01-01', $year))
            ->where('d.issued_on', '<', sprintf('%04d-01-01', $year + 1))
            ->where('entries.id', '<>', $entryId)
            ->value('entries.ulid');

        return is_string($ulid) ? $ulid : null;
    }
}
