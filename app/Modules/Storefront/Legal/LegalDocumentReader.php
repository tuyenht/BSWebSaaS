<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Legal;

use App\Modules\Cms\Models\LegalDocumentDetail;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\EntrySearchWords;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\SiteSearchWords;
use App\Modules\Shared\Support\WordRange;
use App\Modules\Storefront\Search\SearchText;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteTime;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * The official documents a visitor of the current website may see: posts filed under the «Văn bản»
 * section (their main category), published in the page's language and not past their end time. Drafts,
 * scheduled posts and the Trash are never read, not even for the choices of the filters.
 *
 * Newest day issued first, then by entry_id, the order of the index (site_id, issued_on DESC, entry_id).
 * It pages by keyset after a document's public ulid, with no OFFSET and no count, in the order and with
 * the cursor of Cms\Queries\LegalDocumentList (the staff's list, which holds the drafts too). The page
 * before is reached with the same cursor: the document standing one page further back.
 */
final readonly class LegalDocumentReader
{
    public const int PAGE = 20;

    /** Most words of a search that are looked for, as in the site search. */
    private const int MAX_WORDS = 8;

    private const int MAX_YEARS = 100;

    private const int MAX_ISSUERS = 200;

    /** Most documents looked at, newest first, to learn whether a year or an issuer has a public one. */
    private const int EXAMINE = 200;

    public function __construct(private CurrentSite $site, private SiteTime $time) {}

    /**
     * The section's categories in their own order, named in $locale; one without a name there is kept,
     * nameless, so that its documents stay in the list.
     *
     * @param  list<int>  $categories
     * @return array<int, LegalDocumentKind>
     */
    public function kinds(array $categories, string $locale): array
    {
        $kinds = [];
        $rows = $categories === [] ? [] : Taxonomy::query()
            ->leftJoin('taxonomy_translations as t', static fn (JoinClause $join) => $join->on('t.taxonomy_id', '=', 'taxonomies.id')->on('t.site_id', '=', 'taxonomies.site_id')->where('t.locale', $locale))
            ->whereIntegerInRaw('taxonomies.id', $categories)
            ->orderBy('taxonomies.position')
            ->orderBy('taxonomies.id')
            ->toBase()
            ->get(['taxonomies.id', 'taxonomies.parent_id', 'taxonomies.path', 't.name', 't.slug']);
        foreach ($rows as $row) {
            $id = Cast::int($row->id);
            $path = array_map(intval(...), explode('.', Cast::string($row->path ?? '')));
            if (end($path) !== $id) {
                // a path never written: itself and the category above
                $path = $row->parent_id === null ? [$id] : [Cast::int($row->parent_id), $id];
            }
            $kinds[$id] = new LegalDocumentKind($id, Cast::string($row->name ?? ''), Cast::string($row->slug ?? ''), $path);
        }

        return $kinds;
    }

    /**
     * One page of the documents filed under $within that $filters leaves; null when the page it goes on
     * after is not one of the website's public documents.
     *
     * @param  list<int>  $within  category ids
     * @param  array<int, LegalDocumentKind>  $kinds
     * @return array{rows: Collection<int, LegalDocumentDetail>, next: string|null, prev: string|null}|null `next` and `prev`: the ulid each page goes on after; `prev` null for the first page
     */
    public function page(string $locale, array $within, array $kinds, LegalDocumentFilters $filters): ?array
    {
        $anchor = null;
        if ($filters->after !== null) {
            $anchor = $this->shown($locale, $within)->where('e.ulid', $filters->after)
                ->first(['legal_document_details.entry_id', 'legal_document_details.issued_on']);
            if (! $anchor instanceof LegalDocumentDetail) {
                return null;
            }
        }

        $words = SiteSearchWords::sequence($filters->text);
        if ($filters->text !== '' && $words === []) {
            return ['rows' => new Collection, 'next' => null, 'prev' => null];
        }

        $query = $this->shown($locale, $within);
        $this->narrow($query, $filters);
        $this->search($query, $locale, $words, $kinds);

        $day = $anchor?->issued_on?->toDateString();
        $prev = null;
        if ($anchor !== null) {
            // the page before ends with the anchor: one row past it, going back, is what it goes on after
            $back = (clone $query)
                ->where('legal_document_details.issued_on', '>=', $day)
                ->where(static fn (Builder $q) => $q->where('legal_document_details.issued_on', '>', $day)->orWhere('legal_document_details.entry_id', '<=', $anchor->entry_id))
                ->orderBy('legal_document_details.issued_on')
                ->orderByDesc('legal_document_details.entry_id')
                ->limit(self::PAGE + 1)
                ->pluck('e.ulid');
            $prev = $back->count() > self::PAGE ? Cast::string($back->last()) : null;

            // the first condition walks the index from the anchor's day, the second skips that day's rows already shown
            $query->where('legal_document_details.issued_on', '<=', $day)
                ->where(static fn (Builder $q) => $q->where('legal_document_details.issued_on', '<', $day)->orWhere('legal_document_details.entry_id', '>', $anchor->entry_id));
        }

        // one row past the page answers "is there more?" without a count
        $rows = $this->newest($query, $locale, self::PAGE + 1);
        $more = $rows->count() > self::PAGE;
        $rows = $rows->take(self::PAGE)->values();

        return ['rows' => $rows, 'next' => $more ? Cast::string($rows->last()?->getAttribute('ulid')) : null, 'prev' => $prev];
    }

    /**
     * The newest documents filed under $category itself, without $except.
     *
     * @return Collection<int, LegalDocumentDetail>
     */
    public function sameKind(string $locale, int $category, int $except, int $limit): Collection
    {
        return $this->newest($this->shown($locale, [$category])->where('legal_document_details.entry_id', '!=', $except), $locale, $limit);
    }

    /**
     * The years the documents under $within were issued in, the latest first. One index step per year of
     * the website's documents, at most MAX_YEARS, and at most EXAMINE of a year's looked at for a public
     * one, so a large website with few public documents costs no more than that.
     *
     * @param  list<int>  $within
     * @return list<int>
     */
    public function years(string $locale, array $within): array
    {
        [$public, $bindings] = $this->publicly($locale, $within);
        $site = $this->site->id();
        $rows = DB::select(
            "with recursive y (year) as (
                (select extract(year from d.issued_on)::int from legal_document_details d where d.site_id = ? and d.issued_on is not null order by d.issued_on desc limit 1)
                union all
                select (select extract(year from d.issued_on)::int from legal_document_details d where d.site_id = ? and d.issued_on < make_date(y.year, 1, 1) order by d.issued_on desc limit 1)
                from y where y.year is not null
            ), s as (select y.year from y where y.year is not null limit ?)
            select s.year from s where exists (
                select 1 from (
                    select n.site_id, n.entry_id from legal_document_details n
                    where n.site_id = ? and n.issued_on >= make_date(s.year, 1, 1) and n.issued_on < make_date(s.year + 1, 1, 1)
                    order by n.issued_on desc, n.entry_id limit ?
                ) d where {$public}
            ) order by s.year desc",
            [$site, $site, self::MAX_YEARS, $site, self::EXAMINE, ...$bindings],
        );

        return array_map(static fn (mixed $row): int => Cast::int(((array) $row)['year'] ?? 0), array_values($rows));
    }

    /**
     * Who issued the documents under $within, each once (case ignored), in Vietnamese alphabetical
     * order. One index step per issuer, at most MAX_ISSUERS, and at most EXAMINE documents of each, as
     * years().
     *
     * @param  list<int>  $within
     * @return list<string>
     */
    public function issuers(string $locale, array $within): array
    {
        [$public, $bindings] = $this->publicly($locale, $within);
        $site = $this->site->id();
        $rows = DB::select(
            "with recursive i (key) as (
                (select d.issuer_key from legal_document_details d where d.site_id = ? and d.issuer_key is not null order by d.issuer_key limit 1)
                union all
                select (select d.issuer_key from legal_document_details d where d.site_id = ? and d.issuer_key > i.key order by d.issuer_key limit 1)
                from i where i.key is not null
            ), s as (select i.key from i where i.key is not null limit ?)
            select found.name from s cross join lateral (
                select d.name from (
                    select n.site_id, n.entry_id, n.issued_on, n.issuer::text as name from legal_document_details n
                    where n.site_id = ? and n.issuer_key = s.key and n.issued_on is not null
                    order by n.issued_on desc, n.entry_id limit ?
                ) d where {$public} order by d.issued_on desc, d.entry_id limit 1
            ) found order by found.name collate \"vi-VN-x-icu\", found.name",
            [$site, $site, self::MAX_ISSUERS, $site, self::EXAMINE, ...$bindings],
        );

        return array_map(static fn (mixed $row): string => Cast::string(((array) $row)['name'] ?? ''), array_values($rows));
    }

    /**
     * The public documents filed under $within, in no order and with no columns chosen.
     *
     * @param  list<int>  $within
     * @return Builder<LegalDocumentDetail>
     */
    private function shown(string $locale, array $within): Builder
    {
        return LegalDocumentDetail::query()
            ->join('entries as e', static fn (JoinClause $join) => $join->on('e.id', '=', 'legal_document_details.entry_id')->on('e.site_id', '=', 'legal_document_details.site_id'))
            ->join('entry_translations as t', static fn (JoinClause $join) => $join->on('t.entry_id', '=', 'legal_document_details.entry_id')->on('t.site_id', '=', 'legal_document_details.site_id')
                ->where('t.locale', $locale)->where('t.status', 'published'))
            ->join('entry_taxonomies as p', static fn (JoinClause $join) => $join->on('p.entry_id', '=', 'legal_document_details.entry_id')->on('p.site_id', '=', 'legal_document_details.site_id')
                ->where('p.position', 0))
            ->whereIntegerInRaw('p.taxonomy_id', $within)
            ->whereNotNull('legal_document_details.issued_on')
            ->where('e.type', 'post')
            ->where('e.status', 'published')
            ->whereNull('e.deleted_at')
            ->whereRaw('(e.expires_at is null or e.expires_at > now())');
    }

    /**
     * @param  Builder<LegalDocumentDetail>  $query
     * @return Collection<int, LegalDocumentDetail>
     */
    private function newest(Builder $query, string $locale, int $limit): Collection
    {
        return $query
            ->select([
                'legal_document_details.entry_id', 'legal_document_details.doc_number', 'legal_document_details.issued_on',
                'legal_document_details.effective_on', 'legal_document_details.issuer', 'legal_document_details.validity',
                'e.ulid', 't.title', 'p.taxonomy_id as kind_id',
            ])
            ->selectRaw('(select r.path from routes r where r.site_id = legal_document_details.site_id and r.entry_id = legal_document_details.entry_id and r.locale = ? order by r.id limit 1) as path', [$locale])
            ->orderByDesc('legal_document_details.issued_on')
            ->orderBy('legal_document_details.entry_id')
            ->limit($limit)
            ->get();
    }

    /** @param  Builder<LegalDocumentDetail>  $query */
    private function narrow(Builder $query, LegalDocumentFilters $filters): void
    {
        if ($filters->issuer !== null) {
            $query->whereRaw('legal_document_details.issuer_key = lower(?)', [$filters->issuer]);
        }
        if ($filters->year !== null) {
            $query->where('legal_document_details.issued_on', '>=', $filters->year.'-01-01')
                ->where('legal_document_details.issued_on', '<', ($filters->year + 1).'-01-01');
        }
        $filters->state?->narrow($query, $this->time->now()->toDateString());
    }

    /**
     * Every word typed must be one of the document's words (its number, title or summary, accents
     * ignored: entry_search_words) or a word of its kind's name; the last, from two letters on, may be the
     * start of one. The
     * «số» said before a number («Quyết định số 15») is no word of the document.
     *
     * @param  Builder<LegalDocumentDetail>  $query
     * @param  list<string>  $words  folded, in the order typed
     * @param  array<int, LegalDocumentKind>  $kinds
     */
    private function search(Builder $query, string $locale, array $words, array $kinds): void
    {
        $kept = [];
        foreach ($words as $i => $word) {
            if (! (in_array($word, ['so', 'no'], true) && preg_match('/^[0-9]/', $words[$i + 1] ?? '') === 1)) {
                $kept[] = $word;
            }
        }
        $words = array_slice($kept, 0, self::MAX_WORDS);
        $site = $this->site->id();
        foreach ($words as $i => $word) {
            // one letter or digit is a word of its own, never the start of others: it would range over half the website's words
            $start = $i === array_key_last($words) && mb_strlen($word) >= SearchText::MIN_LENGTH;
            [$match, $values] = $start ? WordRange::of('w.word', $word) : ['w.word = ?', [$word]];
            $named = array_keys(array_filter($kinds, static fn (LegalDocumentKind $kind): bool => $kind->named($word, $start)));
            $query->where(static function (Builder $either) use ($match, $values, $named, $site, $locale): void {
                $either->whereExists(static fn (QueryBuilder $found) => $found->selectRaw('1')
                    ->from(EntrySearchWords::TABLE.' as w')->where('w.site_id', $site)->where('w.locale', $locale)
                    ->whereColumn('w.entry_id', 'legal_document_details.entry_id')->whereRaw($match, $values));
                if ($named !== []) {
                    $either->orWhereIntegerInRaw('p.taxonomy_id', $named);
                }
            });
        }
    }

    /**
     * SQL: the document `d` (site_id, entry_id) is a public one under $within, and its bindings.
     *
     * @param  list<int>  $within
     * @return array{0: literal-string, 1: list<int|string>}
     */
    private function publicly(string $locale, array $within): array
    {
        return [
            "exists (select 1 from entries e where e.site_id = d.site_id and e.id = d.entry_id and e.type = 'post' and e.status = 'published'
                and e.deleted_at is null and (e.expires_at is null or e.expires_at > now()))
             and exists (select 1 from entry_translations t where t.site_id = d.site_id and t.entry_id = d.entry_id and t.locale = ? and t.status = 'published')
             and exists (select 1 from entry_taxonomies p where p.site_id = d.site_id and p.entry_id = d.entry_id and p.position = 0 and p.taxonomy_id = any (?::bigint[]))",
            [$locale, '{'.implode(',', $within).'}'],
        ];
    }
}
