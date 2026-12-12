<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Search;

use App\Modules\Admin\Support\Entries\SectionBranch;
use App\Modules\Cms\Support\CategoryScopes;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\WordRange;
use App\Modules\Tenancy\Models\ContentSection;
use Illuminate\Support\Facades\DB;

/**
 * Pages and posts, one group per content type (section) of the site, in the order of the menu.
 *
 * Who sees what:
 * - A section the member may not view (its own `{prefix}.view`, as the menu asks) is no group, and
 *   none of its titles is read. A post belongs to the section whose categories hold its main category
 *   (SectionBranch, as the posts list counts it); every page to the first page section.
 * - A row opens the editor, so only what the editor would open is found (EntryPolicy::update): every
 *   entry with `entries.edit.any`, the member's own with `entries.edit.own` alone, nothing without
 *   either; a member limited to some categories finds only posts filed inside them, and no page.
 * - Every status except the Trash.
 *
 * Matching: every needle starts a word of the title (weight 1) or the excerpt (weight 3) in a language
 * searched (entry_search_words; words are kept for every status), or the item sits in a category whose
 * own words hold them all (weight 2). Ranked by the worst needle's best field, then the newest edit.
 * Candidates come from the rarest needle; when even that one is more common than GATHER, the newest
 * edited items are examined instead, EXAMINE a page, and the counts say "at least".
 *
 * One statement for every group (the counts included); every table names the site besides RLS; no
 * OFFSET; only the rows shown are read with their titles.
 */
final readonly class EntrySource implements SearchSource
{
    /** The weight of an item found only through a matched category: below a title (1), above an excerpt (3). */
    private const int CATEGORY_WEIGHT = 2;

    /** A weight that never matches (larger than any stored weight). */
    private const int NO_WEIGHT = 9;

    public function __construct(private CategoryScopes $scopes) {}

    public function groups(SearchContext $ctx, int $rows, bool $count): array
    {
        $sections = $this->sections($ctx);
        if ($sections === []) {
            return [];
        }

        return $this->read($ctx, $sections, null, null, $rows, $count);
    }

    public function more(SearchContext $ctx, string $key, ?string $after, int $rows): ?SearchGroup
    {
        if (! str_starts_with($key, 'type:')) {
            return null;
        }
        $sections = $this->sections($ctx);
        $only = null;
        foreach ($sections as $section) {
            if ('type:'.$section['key'] === $key) {
                $only = $section['id'];
            }
        }
        if ($only === null) {
            return null;
        }
        $cursor = $after === null ? null : SearchCursor::parse($after);
        if ($after !== null && $cursor === null) {
            return new SearchGroup($key, $this->labelOf($sections, $only), []);
        }

        return $this->read($ctx, $sections, $only, $cursor, $rows, true)[0]
            ?? new SearchGroup($key, $this->labelOf($sections, $only), []);
    }

    /**
     * The sections the member may view, in menu order (the legacy `products` section is the catalog's).
     *
     * @return list<array{id: int, key: string, label: string, type: string, covers: bool}>
     */
    private function sections(SearchContext $ctx): array
    {
        $user = $ctx->user;
        if (! $user->can('entries.edit.any') && ! $user->can('entries.edit.own')) {
            return [];   // nothing the editor would open
        }
        $out = [];
        $rows = ContentSection::query()->where('key', '<>', 'products')->orderBy('sort_order')->orderBy('id')
            ->get(['id', 'key', 'label', 'entry_type', 'taxonomy_id', 'permission_prefix']);
        foreach ($rows as $section) {
            $prefix = $section->permission_prefix !== null && $section->permission_prefix !== '' ? $section->permission_prefix : 'entries';
            if (! $user->can("{$prefix}.view")) {
                continue;
            }
            $out[] = [
                'id' => (int) $section->id,
                'key' => $section->key,
                'label' => $section->localizedLabel(),
                'type' => $section->entry_type === 'post' ? 'post' : 'page',
                'covers' => $section->taxonomy_id !== null,
            ];
        }

        return $out;
    }

    /**
     * @param  list<array{id: int, key: string, label: string, type: string, covers: bool}>  $sections
     */
    private function labelOf(array $sections, int $id): string
    {
        foreach ($sections as $section) {
            if ($section['id'] === $id) {
                return $section['label'];
            }
        }

        return '';
    }

    /**
     * @param  non-empty-list<array{id: int, key: string, label: string, type: string, covers: bool}>  $sections
     * @param  int|null  $only  one section's id (a «Xem thêm» page), null for every group
     * @param  positive-int  $rows
     * @return list<SearchGroup>
     */
    private function read(SearchContext $ctx, array $sections, ?int $only, ?SearchCursor $after, int $rows, bool $count): array
    {
        $site = $ctx->siteId;
        $q = $ctx->q;
        $plan = $ctx->plan();
        $counts = $plan['entries'];
        $cats = $plan['categories'];
        $byWords = $counts !== [] && min($counts) > 0;
        if (! $byWords && $cats === []) {
            return [];
        }
        $walk = $byWords && SearchContext::walks($counts);
        $user = $ctx->user;
        $author = $user->can('entries.edit.any') ? null : (int) $user->id;
        $allowed = $this->scopes->allowedTaxonomyIds($user);
        $locales = '{'.implode(',', $ctx->locales).'}';

        // which section a row belongs to: every page to the first page section; a post to the section whose
        // categories hold its main category, or to the first post section that covers no category
        $pageSection = null;
        $loosePosts = null;
        $covering = [];
        foreach ($sections as $section) {
            if ($section['type'] === 'page') {
                $pageSection ??= $section['id'];
            } elseif ($section['covers']) {
                $covering[] = $section['id'];
            } else {
                $loosePosts ??= $section['id'];
            }
        }

        $b = [];
        if ($covering !== []) {
            [$sql, $branch] = SectionBranch::ofSections($site, $covering);
            $sql = rtrim($sql).', ';
            $b = $branch;
        } else {
            $sql = 'with ';
        }

        // the candidates
        if ($walk) {
            [$past, $pastBindings] = $after === null ? ['', []] : $after->walkedPast('e', 'entries', $site);
            $streams = [];
            foreach (['post', 'page'] as $type) {
                $streams[] = "(select e.id, e.updated_at from entries e where e.site_id = ? and e.type = '{$type}' and e.deleted_at is null"
                    .($author === null ? '' : ' and e.author_id = ?').($past === '' ? '' : " and {$past}")
                    .' order by e.updated_at desc nulls last, e.id desc limit ?)';
                $b = [...$b, $site, ...($author === null ? [] : [$author]), ...$pastBindings, SearchContext::EXAMINE];
            }
            $sql .= 'c as (select s.id, s.updated_at from ('.implode(' union all ', $streams).') as s order by s.updated_at desc nulls last, s.id desc limit ?)';
            $b[] = SearchContext::EXAMINE;
        } else {
            $parts = [];
            if ($byWords) {
                [$range, $values] = WordRange::of('w.word', $q->needles[SearchContext::rarest($counts)]);
                foreach ($ctx->locales as $locale) {
                    $parts[] = "(select w.entry_id as id from entry_search_words w where w.site_id = ? and w.locale = ? and {$range})";
                    $b = [...$b, $site, $locale, ...$values];
                }
            }
            if ($cats !== []) {
                $parts[] = '(select p.entry_id as id from entry_taxonomies p where p.site_id = ? and p.taxonomy_id = any (?::bigint[]) order by p.entry_id desc limit ?)';
                $b = [...$b, $site, SearchContext::pgInts($cats), SearchContext::GATHER];
            }
            $sql .= 'c as ('.implode(' union ', $parts).')';
        }

        // the live ones the member may open, with each needle's best weight and the main category
        $sql .= ', v as materialized (select e.id, e.ulid, e.type, e.status, e.author_id,'
            .' coalesce((extract(epoch from e.updated_at) * 1000000)::bigint, 0) as us';
        foreach ($q->needles as $i => $needle) {
            if ($byWords) {
                [$range, $values] = WordRange::of('x.word', $needle);
                $sql .= ", (select min(x.weight) from entry_search_words x where x.site_id = ? and x.locale = any (?::text[]) and x.entry_id = e.id and {$range}) as w{$i}";
                $b = [...$b, $site, $locales, ...$values];
            } else {
                $sql .= ", null::smallint as w{$i}";
            }
        }
        if ($cats !== []) {
            $sql .= ', exists (select 1 from entry_taxonomies p where p.site_id = ? and p.entry_id = e.id and p.taxonomy_id = any (?::bigint[])) as in_cat';
            $b = [...$b, $site, SearchContext::pgInts($cats)];
        } else {
            $sql .= ', false as in_cat';
        }
        $sql .= ', (select p.taxonomy_id from entry_taxonomies p where p.site_id = ? and p.entry_id = e.id and p.position = 0 order by p.id limit 1) as primary_id'
            ." from entries e where e.site_id = ? and e.id = any (array(select id from c)) and e.deleted_at is null and e.type in ('page', 'post')";
        $b = [...$b, $site, $site];
        if ($author !== null) {
            $sql .= ' and e.author_id = ?';
            $b[] = $author;
        }
        if ($q->locale !== null) {
            // a category match carries no language: the item must have a translation in it
            $sql .= ' and exists (select 1 from entry_translations t where t.site_id = ? and t.entry_id = e.id and t.locale = ?)';
            $b = [...$b, $site, $q->locale];
        }
        $sql .= ')';

        // the rows that match, their weight and section
        $all = implode(' and ', array_map(static fn (int $i): string => "v.w{$i} is not null", array_keys($q->needles)));
        $worst = 'greatest('.implode(', ', array_map(static fn (int $i): string => "v.w{$i}", array_keys($q->needles))).')';
        $weight = "least(case when {$all} then {$worst} else ".self::NO_WEIGHT.' end, case when v.in_cat then '.self::CATEGORY_WEIGHT.' else '.self::NO_WEIGHT.' end)';
        $postSection = $covering === []
            ? '?::bigint'
            : 'coalesce((select br.section_id from branch br where br.id = v.primary_id and not br.looped limit 1), ?::bigint)';
        $sql .= ", r as (select v.id, v.ulid, v.type, v.status, v.author_id, v.us, {$weight} as weight,"
            ." case when v.type = 'page' then ?::bigint else {$postSection} end as sec from v where ({$all} or v.in_cat)";
        $b = [...$b, $pageSection, $loosePosts];
        if ($allowed !== null) {
            $sql .= " and v.type = 'post' and v.primary_id = any (?::bigint[])";
            $b[] = SearchContext::pgInts($allowed);
        }
        $sql .= ')';

        $sql .= ', f as (select r.* from r where r.sec is not null';
        if ($only !== null) {
            $sql .= ' and r.sec = ?';
            $b[] = $only;
        }
        if ($after !== null) {
            [$later, $laterBindings] = $after->after('r', 'entries', $site, $walk);
            $sql .= " and {$later}";
            $b = [...$b, ...$laterBindings];
        }
        $order = $walk ? 'f.us desc, f.id desc' : 'f.weight, f.us desc, f.id desc';
        $sql .= "), ranked as (select f.*, row_number() over (partition by f.sec order by {$order}) as rn, count(*) over (partition by f.sec) as n from f)";

        // the rows shown (one more per group: whether «Xem thêm» follows), with what the row says
        $shown = 'select k.id, k.ulid, k.type, k.status, k.sec, k.weight, k.us, k.rn, k.n, tr.title, tr.slug, u.name as author,'
            .' array(select l.locale from entry_translations l where l.site_id = ? and l.entry_id = k.id order by l.locale) as langs'
            .' from ranked k left join lateral (select t.title, t.slug from entry_translations t where t.site_id = ? and t.entry_id = k.id'
            .' order by t.locale = ? desc, t.locale) as tr on true left join users u on u.id = k.author_id where k.rn <= ?';
        $shownBindings = [$site, $site, $ctx->shownLocale, $rows + 1];
        if ($walk) {
            // the walk's window: how many items it examined, and the oldest of them (where the next page goes on)
            $sql .= ', edge as (select (select count(*) from c) as examined, oldest.updated_at as last_at, oldest.ulid as last_ulid'
                .' from (select 1) as one left join lateral (select l.updated_at, l.ulid from entries l where l.site_id = ?'
                .' and l.id = (select o.id from c o order by o.updated_at nulls first, o.id limit 1)) as oldest on true)';
            $b[] = $site;
            $sql .= ' select x.*, edge.examined, coalesce((extract(epoch from edge.last_at) * 1000000)::bigint, 0) as last_us, edge.last_ulid'
                ." from edge left join ({$shown}) as x on true order by x.sec, x.rn";
        } else {
            $sql .= " {$shown} order by k.sec, k.rn";
        }
        $b = [...$b, ...$shownBindings];

        return $this->assemble(DB::select($sql, $b), $sections, $only, $walk, $rows, $count);
    }

    /**
     * The rows read, as groups in menu order.
     *
     * @param  array<array-key, mixed>  $rows
     * @param  list<array{id: int, key: string, label: string, type: string, covers: bool}>  $sections
     * @param  positive-int  $per
     * @return list<SearchGroup>
     */
    private function assemble(array $rows, array $sections, ?int $only, bool $walk, int $per, bool $count): array
    {
        /** @var array<int, array{n: int, hits: list<array{hit: SearchHit, meta: list<string>, cursor: string}>}> $found */
        $found = [];
        $edge = null;
        foreach ($rows as $row) {
            $row = (array) $row;
            if ($walk && Cast::int($row['examined'] ?? 0) >= SearchContext::EXAMINE && is_string($row['last_ulid'] ?? null)) {
                $edge = (new SearchCursor(0, Cast::int($row['last_us'] ?? 0), $row['last_ulid']))->encode();
            }
            if (($row['ulid'] ?? null) === null) {
                continue;   // the walk's window alone: nothing in it matched
            }
            $sec = Cast::int($row['sec'] ?? 0);
            $found[$sec] ??= ['n' => Cast::int($row['n'] ?? 0), 'hits' => []];
            $ulid = Cast::string($row['ulid']);
            $title = Cast::string($row['title'] ?? '');
            $slug = Cast::string($row['slug'] ?? '');
            $langs = SearchContext::codes($row['langs'] ?? null);
            $found[$sec]['hits'][] = [
                'hit' => new SearchHit(
                    $title !== '' ? $title : $slug,
                    route('admin.entries.edit', ['ulid' => $ulid]),
                    null,
                    Cast::string($row['status'] ?? ''),
                    $langs,
                ),
                'meta' => [$slug, implode(' ', array_map(strtoupper(...), $langs)), Cast::string($row['author'] ?? '')],
                'cursor' => (new SearchCursor($walk ? 0 : Cast::int($row['weight'] ?? 0), Cast::int($row['us'] ?? 0), $ulid))->encode(),
            ];
        }

        $out = [];
        foreach ($sections as $section) {
            if ($only !== null && $section['id'] !== $only) {
                continue;
            }
            $group = $found[$section['id']] ?? null;
            if ($group === null && ! ($only !== null && $edge !== null)) {
                continue;
            }
            $n = $group['n'] ?? 0;
            $items = $group['hits'] ?? [];
            $held = count($items) > $per;
            $items = array_slice($items, 0, $per);
            $last = $items === [] ? null : $items[array_key_last($items)]['cursor'];
            $hits = array_map(static fn (array $item): SearchHit => new SearchHit(
                $item['hit']->title,
                $item['hit']->url,
                implode(' · ', array_values(array_filter([$section['label'], ...$item['meta']], static fn (string $part): bool => trim($part) !== ''))),
                $item['hit']->status,
                $item['hit']->locales,
            ), $items);
            $out[] = new SearchGroup(
                'type:'.$section['key'],
                $section['label'],
                array_values($hits),
                $count ? min($n, AdminSearch::CAP) : null,
                $count && $n > AdminSearch::CAP,
                $walk,
                $held ? $last : $edge,
            );
        }

        return $out;
    }
}
