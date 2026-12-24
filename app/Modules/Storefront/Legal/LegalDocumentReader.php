<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Legal;

use App\Modules\Cms\Models\LegalDocumentDetail;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\EntrySearchWords;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\SiteSearchWords;
use App\Modules\Shared\Support\WordRange;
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

    public function __construct(private CurrentSite $site, private SiteTime $time) {}

    /**
     * The section's categories named in $locale, in their own order.
     *
     * @param  list<int>  $categories
     * @return array<int, LegalDocumentKind>
     */
    public function kinds(array $categories, string $locale): array
    {
        $kinds = [];
        $rows = $categories === [] ? [] : Taxonomy::query()
            ->join('taxonomy_translations as t', static fn (JoinClause $join) => $join->on('t.taxonomy_id', '=', 'taxonomies.id')->on('t.site_id', '=', 'taxonomies.site_id')->where('t.locale', $locale))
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
            $kinds[$id] = new LegalDocumentKind($id, Cast::string($row->name), Cast::string($row->slug), $path);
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
     * The years the documents under $within were issued in, the latest first: one index step per year.
     *
     * @param  list<int>  $within
     * @return list<int>
     */
    public function years(string $locale, array $within): array
    {
        [$from, $bindings] = $this->choices($locale, $within);
        $rows = DB::select(
            "with recursive y (day) as (
                (select d.issued_on {$from} order by d.issued_on desc limit 1)
                union all
                select (select d.issued_on {$from} and d.issued_on < date_trunc('year', y.day)::date order by d.issued_on desc limit 1)
                from y where y.day is not null
            ) select extract(year from day)::int as year from y where day is not null limit ".self::MAX_YEARS,
            [...$bindings, ...$bindings],
        );

        return array_map(static fn (mixed $row): int => Cast::int(((array) $row)['year'] ?? 0), array_values($rows));
    }

    /**
     * Who issued the documents under $within, each once (case ignored), in Vietnamese alphabetical
     * order: one index step per issuer.
     *
     * @param  list<int>  $within
     * @return list<string>
     */
    public function issuers(string $locale, array $within): array
    {
        [$from, $bindings] = $this->choices($locale, $within);
        $rows = DB::select(
            "with recursive i (key, name) as (
                (select d.issuer_key, d.issuer::text {$from} and d.issuer_key is not null order by d.issuer_key, d.issued_on desc limit 1)
                union all
                select n.key, n.name from i cross join lateral (
                    select d.issuer_key as key, d.issuer::text as name {$from} and d.issuer_key > i.key order by d.issuer_key, d.issued_on desc limit 1
                ) n
            ) select name from (select name from i limit ".self::MAX_ISSUERS.') as names order by name collate "vi-VN-x-icu", name',
            [...$bindings, ...$bindings],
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
     * ignored: entry_search_words) or a word of its kind's name; the last may be the start of one. The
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
            $start = $i === array_key_last($words);
            [$match, $values] = $start ? WordRange::of('w.word', $word) : ['w.word = ?', [$word]];
            $named = array_keys(array_filter($kinds, static fn (LegalDocumentKind $kind): bool => $kind->named($word, $start)));
            $query->where(static function (Builder $either) use ($match, $values, $named, $site, $locale): void {
                $either->whereIn('legal_document_details.entry_id', static fn (QueryBuilder $found) => $found->select('w.entry_id')
                    ->from(EntrySearchWords::TABLE.' as w')->where('w.site_id', $site)->where('w.locale', $locale)->whereRaw($match, $values));
                if ($named !== []) {
                    $either->orWhereIntegerInRaw('p.taxonomy_id', $named);
                }
            });
        }
    }

    /**
     * The `from … where …` of the public documents under $within for the filters' choices, and its bindings.
     *
     * @param  list<int>  $within
     * @return array{0: literal-string, 1: list<int|string>}
     */
    private function choices(string $locale, array $within): array
    {
        return [
            "from legal_document_details d join entries e on e.id = d.entry_id and e.site_id = d.site_id
             where d.site_id = ? and d.issued_on is not null and e.type = 'post' and e.status = 'published' and e.deleted_at is null
             and (e.expires_at is null or e.expires_at > now())
             and exists (select 1 from entry_translations t where t.site_id = d.site_id and t.entry_id = d.entry_id and t.locale = ? and t.status = 'published')
             and exists (select 1 from entry_taxonomies p where p.site_id = d.site_id and p.entry_id = d.entry_id and p.position = 0 and p.taxonomy_id = any (?::bigint[]))",
            [$this->site->id(), $locale, '{'.implode(',', $within).'}'],
        ];
    }
}
