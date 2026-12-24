<?php

declare(strict_types=1);

namespace App\Modules\Cms\Queries;

use App\Modules\Cms\Data\LegalDocumentData;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\LegalDocumentDetail;
use App\Modules\Cms\Routing\SectionResolver;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Cms\Taxonomy\TaxonomyTree;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\VietnameseFold;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * Read side of the «Văn bản» section's documents (legal_document_details) of the current website.
 *
 * The list shows the posts filed under the section now, by their main category as SectionResolver files
 * them: a post moved to another section keeps its facts, and is listed again once it is back. It shows the
 * documents with a day issued, newest first (the same day: by entry_id), then the
 * drafts with no day yet, by entry_id (none of them is public). It pages by keyset, never OFFSET and
 * with no count, on the table's index (site_id, issued_on DESC, entry_id): the dated part first, and the
 * undated part only when the dated one does not fill the page and the row past it. It filters by issuer,
 * tidied as a save tidies it (LegalDocumentData::normalized()) and case ignored, through the lower-cased
 * issuer_key so the index (site_id, issuer_key, …) serves it (citext's `=` is not leakproof and could not
 * be an index condition under RLS), by the year issued (a range on issued_on; no undated draft has one),
 * by state (LegalDocumentDetail::whereState()) and by category: the post's main category is that one or
 * one below it, as the posts list matches it. It selects only the columns a list shows, and loads the
 * posts (with their language's title and address) in two more queries. The number of queries does not
 * grow with the page: the section's categories (SectionResolver::categoriesOf()), then three, four when
 * the dated documents run out on the page; one more from the second page on (the cursor is read first).
 * A category filter adds one query per level of its branch, and a state by date the website's time zone
 * when not yet read. Posts in the Trash are left out.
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

    /** The most years, and the most issuers, choices() offers. */
    public const int MAX_CHOICES = 200;

    /** Columns of legal_document_details a list shows. */
    public const array COLUMNS = ['entry_id', 'site_id', 'doc_number', 'issued_on', 'effective_on', 'issuer', 'validity'];

    public function __construct(private SectionResolver $sections) {}

    /**
     * @param  string|null  $after  the `cursor` of the previous page; null for the first page
     * @param  string|null  $state  `in_force`, `not_yet`, `partial` or `expired`
     * @param  int|null  $category  a category of the section, its descendants included
     * @return array{rows: Collection<int, LegalDocumentDetail>, cursor: string|null}
     */
    public function page(string $locale, ?string $issuer = null, ?int $year = null, ?string $after = null, int $limit = self::PAGE, ?string $state = null, ?int $category = null): array
    {
        $limit = max(1, min(self::MAX_PAGE, $limit));
        $empty = ['rows' => new Collection, 'cursor' => null];
        if ($year !== null && ($year < 1 || $year > 9998)) {
            return $empty;
        }

        $categories = $this->sections->categoriesOf(LegalDocumentSection::KEY);
        if ($category !== null) {
            $categories = array_values(array_intersect($categories, array_keys(TaxonomyTree::branchOf($category))));
        }
        if ($categories === []) {
            return $empty;
        }

        $cursor = null;
        if ($after !== null) {
            $cursor = LegalDocumentDetail::query()
                ->whereIn('entry_id', Entry::withTrashed()->select('id')->where('ulid', $after))
                ->first(['entry_id', 'issued_on']);
            if (! $cursor instanceof LegalDocumentDetail) {
                return $empty;
            }
        }

        $query = LegalDocumentDetail::query()
            ->whereHas('entry')
            ->whereExists(static fn (QueryBuilder $primary) => $primary->selectRaw('1')->from('entry_taxonomies')
                ->whereColumn('entry_taxonomies.site_id', 'legal_document_details.site_id')
                ->whereColumn('entry_taxonomies.entry_id', 'legal_document_details.entry_id')
                ->where('entry_taxonomies.position', 0)
                ->whereIntegerInRaw('entry_taxonomies.taxonomy_id', $categories))
            ->orderByDesc('issued_on')
            ->orderBy('entry_id');

        self::narrow($query, $issuer === null ? [] : [$issuer], $year === null ? [] : [$year], $state === null ? [] : [$state]);

        // One row past the page answers "is there more?" without a count.
        $take = $limit + 1;
        $rows = new Collection;
        $day = $cursor?->issued_on?->toDateString();

        // the dated documents, unless the cursor is already among the undated ones
        if ($cursor === null || $day !== null) {
            $dated = (clone $query)->whereNotNull('issued_on');
            if ($cursor !== null) {
                // the first condition walks the index from the cursor's day; the second skips that day's
                // rows already shown
                $dated->where('issued_on', '<=', $day)
                    ->where(static fn (Builder $q) => $q->where('issued_on', '<', $day)->orWhere('entry_id', '>', $cursor->entry_id));
            }
            $rows = $dated->limit($take)->get(self::COLUMNS);
        }
        if ($year === null && $rows->count() < $take) {
            $undated = (clone $query)->whereNull('issued_on');
            if ($cursor !== null && $day === null) {
                $undated->where('entry_id', '>', $cursor->entry_id);
            }
            $rows = $rows->concat($undated->limit($take - $rows->count())->get(self::COLUMNS));
        }

        $hasMore = $rows->count() > $limit;
        $rows = $rows->take($limit)->values();
        $rows->load(['entry' => static fn ($entry) => $entry
            ->select(['id', 'ulid', 'site_id', 'type', 'status', 'published_at'])
            ->with(['translations' => static fn (HasMany $translations) => $translations
                ->where('locale', $locale)
                ->select(['id', 'entry_id', 'locale', 'title', 'slug', 'status'])])]);
        $last = $rows->last();

        return [
            'rows' => $rows,
            'cursor' => $hasMore && $last instanceof LegalDocumentDetail ? $last->entry?->ulid : null,
        ];
    }

    /**
     * Narrows a query of legal_document_details by issuers, years issued and states: any of the values
     * within a group, every group together; an empty group narrows nothing. The one place these filters
     * are written: page() and the admin's list both ask it. $table is the name the facts go by in $query
     * (`ld` after joinDated(), so one index serves the filter and the order).
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  list<string>  $issuers
     * @param  list<int>  $years
     * @param  list<string>  $states  as LegalDocumentDetail::whereState() names them
     * @param  'legal_document_details'|'ld'  $table
     */
    public static function narrow(Builder $query, array $issuers, array $years, array $states, string $table = 'legal_document_details'): void
    {
        if ($issuers !== []) {
            $query->where(static function (Builder $any) use ($issuers, $table): void {
                foreach ($issuers as $issuer) {
                    $any->orWhereRaw($table.'.issuer_key = lower(?)', [LegalDocumentData::normalized($issuer)]);
                }
            });
        }
        if ($years !== []) {
            $query->where(static function (Builder $any) use ($years, $table): void {
                foreach ($years as $year) {
                    $any->orWhere(static fn (Builder $one) => $year < 1 || $year > 9998
                        ? $one->whereRaw('false')
                        : $one->where($table.'.issued_on', '>=', sprintf('%04d-01-01', $year))
                            ->where($table.'.issued_on', '<', sprintf('%04d-01-01', $year + 1)));
                }
            });
        }
        if ($states !== []) {
            $query->where(static function (Builder $any) use ($states, $table): void {
                foreach ($states as $state) {
                    $any->orWhere(static fn (Builder $one) => LegalDocumentDetail::whereState($one, $state, $table));
                }
            });
        }
    }

    /**
     * Keeps the posts of a query of entries whose document has a day issued, joined as `ld`: read by
     * (ld.issued_on DESC, ld.entry_id) they stand in the order of page(), from the same index. The posts
     * whereUndated() keeps follow them.
     *
     * @param  Builder<Entry>  $entries
     */
    public static function joinDated(Builder $entries, int $siteId): void
    {
        $entries->join('legal_document_details as ld', static fn (JoinClause $facts) => $facts->on('ld.entry_id', '=', 'entries.id')
            ->where('ld.site_id', '=', $siteId))
            ->whereNotNull('ld.issued_on');
    }

    /**
     * Keeps the posts of a query of entries with no day issued: drafts whose day is not set, and posts
     * of the section that carry no facts yet (a member must still find those, to finish them).
     *
     * @param  Builder<Entry>  $entries
     */
    public static function whereUndated(Builder $entries, int $siteId): void
    {
        $entries->whereNotExists(static fn (QueryBuilder $facts) => $facts->selectRaw('1')->from('legal_document_details as lu')
            ->where('lu.site_id', $siteId)
            ->whereColumn('lu.entry_id', 'entries.id')
            ->whereNotNull('lu.issued_on'));
    }

    /**
     * What the admin's list offers to filter by: the years and the issuers of the documents filed under
     * the section now (live, or in the Trash when $trashed; only $owner's when given), so no choice lists
     * nothing. Years newest first; issuers in Vietnamese alphabetical order, as issuers() spells them.
     *
     * Each is one statement that steps through its index from one value to the next (a few probes per
     * value, however many documents), at most MAX_CHOICES steps. A website with more issuers finds the
     * others by $issuerSearch, a part of the name (case and accents ignored): that read walks the website's
     * documents once at most.
     *
     * @return array{years: list<int>, issuers: list<string>}
     */
    public function choices(int $siteId, bool $trashed = false, ?int $owner = null, string $issuerSearch = ''): array
    {
        $categories = $this->sections->categoriesOf(LegalDocumentSection::KEY);
        if ($categories === []) {
            return ['years' => [], 'issuers' => []];
        }
        $listed = 'd.site_id = ? and exists (select 1 from entries e join entry_taxonomies et on et.site_id = e.site_id and et.entry_id = e.id and et.position = 0'
            ." where e.site_id = d.site_id and e.id = d.entry_id and e.type = 'post' and e.deleted_at ".($trashed ? 'is not null' : 'is null')
            .' and et.taxonomy_id = any(?::bigint[])'.($owner === null ? '' : ' and e.author_id = ?').')';
        $bound = [$siteId, '{'.implode(',', $categories).'}', ...($owner === null ? [] : [$owner])];
        $steps = self::MAX_CHOICES;
        $needle = VietnameseFold::text(trim($issuerSearch));
        $named = $needle === '' ? $listed : $listed.' and '.VietnameseFold::sql('d.issuer::text').' like ?';
        $boundNamed = $needle === '' ? $bound : [...$bound, VietnameseFold::like($needle)];

        $years = DB::select(
            "with recursive y(day, n) as (
                (select d.issued_on, 1 from legal_document_details d where d.issued_on is not null and {$listed} order by d.issued_on desc limit 1)
                union all
                select (select d.issued_on from legal_document_details d where d.issued_on < make_date(extract(year from y.day)::int, 1, 1) and {$listed}
                    order by d.issued_on desc limit 1), y.n + 1 from y where y.day is not null and y.n < {$steps})
             select extract(year from day)::int as value from y where day is not null order by 1 desc",
            [...$bound, ...$bound],
        );
        $issuers = DB::select(
            "with recursive i(k, name, n) as (
                (select d.issuer_key, d.issuer::text, 1 from legal_document_details d where d.issuer_key is not null and {$named}
                    order by d.issuer_key, d.issued_on desc, d.entry_id limit 1)
                union all
                select f.issuer_key, f.name, i.n + 1 from i cross join lateral (select d.issuer_key, d.issuer::text as name from legal_document_details d
                    where d.issuer_key > i.k and {$named} order by d.issuer_key, d.issued_on desc, d.entry_id limit 1) f where i.n < {$steps})
             select name as value from i order by name collate \"vi-VN-x-icu\", name",
            [...$boundNamed, ...$boundNamed],
        );

        return [
            'years' => array_values(array_map(static fn (mixed $row): int => Cast::int(((array) $row)['value'] ?? 0), $years)),
            'issuers' => array_values(array_map(static fn (mixed $row): string => Cast::string(((array) $row)['value'] ?? ''), $issuers)),
        ];
    }

    /**
     * The issuers the website has used, each once (case ignored) as stored, in Vietnamese alphabetical
     * order (the filter's and the form's suggestions), at most $limit of them. Saves keep one spelling
     * per issuer; should two ever be stored, the one of a draft with no day issued is offered, else of
     * the document issued last.
     * A draft with no issuer yet offers none. They are the whole website's, for the form: one used only by
     * posts in the Trash or moved out of the section is offered too, and filters the list to nothing.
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
