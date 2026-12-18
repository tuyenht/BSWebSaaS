<?php

declare(strict_types=1);

namespace App\Modules\Cms\Queries;

use App\Modules\Cms\Data\LegalDocumentData;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\LegalDocumentDetail;
use App\Modules\Shared\Support\Cast;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * Read side of the «Văn bản» section's documents (legal_document_details) of the current website.
 *
 * The list pages by keyset on (issued_on DESC, entry_id ASC), the order of the table's index
 * (site_id, issued_on DESC, entry_id), never OFFSET: the drafts with no day issued yet first (NULL sorts
 * first in that order; none of them is public), then the newest. It filters by issuer, tidied as a
 * save tidies it (LegalDocumentData::normalized()) and case ignored, through the lower-cased issuer_key
 * so the index (site_id, issuer_key, …) serves it (citext's `=` is not leakproof and could not be an
 * index condition under RLS), and by the year issued (a range on issued_on). It selects only the
 * columns a list shows, and loads the posts (with their language's title and address) in two more
 * queries, whatever the page holds: three queries, four from the second page on (the cursor is read
 * first). Posts in the Trash are left out.
 *
 * The cursor is the ulid of the last post shown, so no bigint id leaves the server. An unknown cursor
 * (another website's, or a post purged since) gives an empty page, never a silent restart at page one.
 *
 * It does NO authorization and reads no plan feature: callers gate first (EntryPolicy `viewAny`, and
 * LegalDocumentSection for the section).
 */
final readonly class LegalDocumentList
{
    public const int PAGE = 20;

    /** The most rows one page takes. */
    public const int MAX_PAGE = 100;

    /** Columns of legal_document_details a list shows. */
    private const array COLUMNS = ['entry_id', 'site_id', 'doc_number', 'issued_on', 'effective_on', 'issuer', 'validity'];

    /**
     * @param  string|null  $after  the `cursor` of the previous page; null for the first page
     * @return array{rows: Collection<int, LegalDocumentDetail>, cursor: string|null}
     */
    public function page(string $locale, ?string $issuer = null, ?int $year = null, ?string $after = null, int $limit = self::PAGE): array
    {
        $limit = max(1, min(self::MAX_PAGE, $limit));
        $empty = ['rows' => new Collection, 'cursor' => null];
        if ($year !== null && ($year < 1 || $year > 9998)) {
            return $empty;
        }

        $query = LegalDocumentDetail::query()
            ->whereHas('entry')
            ->with(['entry' => static fn ($entry) => $entry
                ->select(['id', 'ulid', 'site_id', 'type', 'status', 'published_at'])
                ->with(['translations' => static fn (HasMany $translations) => $translations
                    ->where('locale', $locale)
                    ->select(['id', 'entry_id', 'locale', 'title', 'slug', 'status'])])])
            ->orderByDesc('issued_on')
            ->orderBy('entry_id');

        if ($issuer !== null) {
            $query->whereRaw('legal_document_details.issuer_key = lower(?)', [LegalDocumentData::normalized($issuer)]);
        }
        if ($year !== null) {
            $query->where('issued_on', '>=', sprintf('%04d-01-01', $year))->where('issued_on', '<', sprintf('%04d-01-01', $year + 1));
        }
        if ($after !== null) {
            $cursor = LegalDocumentDetail::query()
                ->whereIn('entry_id', Entry::withTrashed()->select('id')->where('ulid', $after))
                ->first(['entry_id', 'issued_on']);
            if (! $cursor instanceof LegalDocumentDetail) {
                return $empty;
            }
            $day = $cursor->issued_on?->toDateString();
            if ($day === null) {
                // still among the drafts with no day: the rest of them, then every dated document
                $query->where(static fn (Builder $q) => $q->whereNotNull('issued_on')->orWhere('entry_id', '>', $cursor->entry_id));
            } else {
                // the first condition walks the index from the cursor's day (and leaves the undated drafts
                // behind it); the second skips that day's rows already shown
                $query->where('issued_on', '<=', $day)
                    ->where(static fn (Builder $q) => $q->where('issued_on', '<', $day)->orWhere('entry_id', '>', $cursor->entry_id));
            }
        }

        // One row past the page answers "is there more?" without a second query.
        $rows = $query->limit($limit + 1)->get(self::COLUMNS);
        $hasMore = $rows->count() > $limit;
        $rows = $rows->take($limit)->values();
        $last = $rows->last();

        return [
            'rows' => $rows,
            'cursor' => $hasMore && $last instanceof LegalDocumentDetail ? $last->entry?->ulid : null,
        ];
    }

    /**
     * The issuers the website has used, each once (case ignored) as stored, in Vietnamese alphabetical
     * order (the filter's and the form's suggestions), at most $limit of them. Saves keep one spelling
     * per issuer; should two ever be stored, the one of the document listed first is offered.
     * A draft with no issuer yet offers none.
     *
     * @return list<string>
     */
    public function issuers(int $limit = 200): array
    {
        $issuers = LegalDocumentDetail::query()
            ->selectRaw('distinct on (issuer_key) issuer::text as name')
            ->whereNotNull('issuer_key')
            ->orderBy('issuer_key')
            ->orderByDesc('issued_on')
            ->orderBy('entry_id');
        $values = DB::query()->fromSub($issuers->toBase(), 'i')
            ->select('name')
            ->orderByRaw('name collate "vi-VN-x-icu"')
            ->orderBy('name')
            ->limit(max(1, $limit))
            ->pluck('name')
            ->all();

        return array_values(array_map(static fn (mixed $name): string => Cast::string($name), $values));
    }
}
