<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Search;

use App\Modules\Admin\Support\Entries\PublicVersions;
use App\Modules\Admin\Support\Entries\SectionBranch;
use App\Modules\Admin\Support\LangName;
use App\Modules\Cms\Support\CategoryScopes;
use App\Modules\Cms\Support\SitePersonName;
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
 *   (SectionBranch over every section of the site, as the posts list counts it; a post of a section
 *   the member may not view is left out, never handed to another section); a post no section's
 *   categories hold, to the first post section that covers no category and that the member may view;
 *   every page to the first page section the member may view.
 * - What the list shows (`entries.view`, EntryPolicy::viewAny): every live entry of those sections. A
 *   row opens the editor where the editor would open it (EntryPolicy::update: every entry with
 *   `entries.edit.any`, the member's own with `entries.edit.own`, only posts filed inside the member's
 *   categories when limited to some); any other row opens the list of its section searching for its
 *   title, as the list shows it read-only. Without `entries.view`, only the rows the editor would open.
 * - Every status except the Trash.
 *
 * Matching: every needle starts a word of the title (weight 1) or the excerpt (weight 3) in a language
 * searched (entry_search_words; words are kept for every status), or the item sits in a category whose
 * own words hold them all (weight 2). Ranked by the worst needle's best field, then the newest edit.
 * Candidates come from the rarest needle; when even that one is more common than GATHER, the newest
 * edited items the member may see are examined instead, EXAMINE a page, and the counts say "at least"
 * (where the next page goes on is one of those items, never one outside the member's rights). When
 * some of the newest items may be outside their rights (a post section they may not view, category
 * limits), the walk reads at most SCAN items a page to find them; when none of those is one they may
 * see, nothing follows.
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

    public function __construct(private CategoryScopes $scopes, private PublicVersions $versions) {}

    public function groups(SearchContext $ctx, int $rows, bool $count): array
    {
        $sections = $this->sections($ctx);
        if (! self::anyViewable($sections)) {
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
            if ($section['viewable'] && 'type:'.$section['key'] === $key) {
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
     * Every section of the site in menu order (the legacy `products` section is the catalog's), each
     * with whether the member may view it; none for a member who may neither see the list nor edit.
     *
     * @return list<array{id: int, key: string, label: string, type: string, covers: bool, viewable: bool}>
     */
    private function sections(SearchContext $ctx): array
    {
        $user = $ctx->user;
        if (! $user->can('entries.view') && ! $user->can('entries.edit.any') && ! $user->can('entries.edit.own')) {
            return [];   // nothing the list shows, nothing the editor would open
        }
        $out = [];
        $rows = ContentSection::query()->where('key', '<>', 'products')->orderBy('sort_order')->orderBy('id')
            ->get(['id', 'key', 'label', 'entry_type', 'taxonomy_id', 'permission_prefix']);
        foreach ($rows as $section) {
            $prefix = $section->permission_prefix !== null && $section->permission_prefix !== '' ? $section->permission_prefix : 'entries';
            $out[] = [
                'id' => (int) $section->id,
                'key' => $section->key,
                'label' => $section->localizedLabel(),
                'type' => $section->entry_type === 'post' ? 'post' : 'page',
                'covers' => $section->taxonomy_id !== null,
                'viewable' => $user->can("{$prefix}.view"),
            ];
        }

        return $out;
    }

    /**
     * @param  list<array{id: int, key: string, label: string, type: string, covers: bool, viewable: bool}>  $sections
     */
    private static function anyViewable(array $sections): bool
    {
        foreach ($sections as $section) {
            if ($section['viewable']) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array{id: int, key: string, label: string, type: string, covers: bool, viewable: bool}>  $sections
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
     * @param  list<array{id: int, key: string, label: string, type: string, covers: bool, viewable: bool}>  $sections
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
        $listed = $user->can('entries.view');   // the list shows every live entry (EntryPolicy::viewAny)
        $editAny = $user->can('entries.edit.any');
        $me = (int) $user->id;
        $allowed = $this->scopes->allowedTaxonomyIds($user);
        $locales = '{'.implode(',', $ctx->locales).'}';

        // which section a row belongs to: every page to the first page section the member may view; a
        // post to the section whose categories hold its main category (every section's, so a post of a
        // section the member may not view stays there and is left out), else to the first post section
        // that covers no category and that the member may view
        $pageSection = null;
        $loosePosts = null;
        $covering = [];
        $viewable = [];
        // whether some post section is one the member may not view: only then may a post the walk reads be
        // outside their rights, and only then is each one tested (a member who views every section walks
        // the plain index)
        $postsHidden = false;
        foreach ($sections as $section) {
            if ($section['viewable']) {
                $viewable[] = $section['id'];
            }
            if ($section['type'] === 'page') {
                $pageSection ??= $section['viewable'] ? $section['id'] : null;

                continue;
            }
            $postsHidden = $postsHidden || ! $section['viewable'];
            if ($section['covers']) {
                $covering[] = $section['id'];
            } elseif ($section['viewable']) {
                $loosePosts ??= $section['id'];
            }
        }

        // the main category of the entry $alias; the section of a post whose main category is $primary
        /** @return array{0: string, 1: list<int>} */
        $primaryOf = static fn (string $alias): array => [
            "(select p0.taxonomy_id from entry_taxonomies p0 where p0.site_id = ? and p0.entry_id = {$alias}.id and p0.position = 0 order by p0.id limit 1)",
            [$site],
        ];
        /**
         * @param  list<int|string>  $bindings
         * @return array{0: string, 1: list<int|string|null>}
         */
        $postSectionOf = static fn (string $primary, array $bindings): array => $covering === []
            ? ['?::bigint', [$loosePosts]]
            : ["coalesce((select br.section_id from branch br where br.id = {$primary} and not br.looped limit 1), ?::bigint)", [...$bindings, $loosePosts]];

        // whether the editor would open the row $alias (columns author_id, type, primary_id): EntryPolicy::update
        $editOwn = ! $editAny && $user->can('entries.edit.own');
        /** @return array{0: string, 1: list<int|string>} */
        $mayEdit = static fn (string $alias): array => [
            '('.($editAny ? 'true' : ($editOwn ? "{$alias}.author_id = ?" : 'false')).') and ('
                .($allowed === null ? 'true' : "{$alias}.type = 'post' and {$alias}.primary_id = any (?::bigint[])").')',
            [...($editOwn ? [$me] : []), ...($allowed === null ? [] : [SearchContext::pgInts($allowed)])],
        ];

        $b = [];
        if ($covering !== []) {
            [$sql, $branch] = SectionBranch::ofSections($site, $covering);
            $sql = rtrim($sql).', ';
            $b = $branch;
        } else {
            $sql = 'with ';
        }

        // the candidates
        $scan = SearchContext::EXAMINE;
        if ($walk) {
            // the newest items the member may see: where the walk ends is one of them, never an item outside
            // their rights. The window `win` reads the newest items in the index order (only the member's
            // own when they see no list and edit only their own); a rights test that needs a row lookup per
            // item (a section they may not view, their category limits) then keeps those they may see, over
            // at most SCAN items. With no such test the window is the EXAMINE items examined.
            [$past, $pastBindings] = $after === null ? ['', []] : $after->walkedPast('e', 'entries', $site);
            $streams = [];
            $streamBindings = [];
            $keep = [];
            $keepBindings = [];
            foreach (['post', 'page'] as $type) {
                $where = [];
                $wb = [];
                $tests = [];
                $tb = [];
                if ($type === 'page' && $pageSection === null) {
                    continue;
                }
                if (! $listed) {
                    if (! $editAny) {
                        $where[] = 'e.author_id = ?';
                        $wb[] = $me;
                    }
                    if ($allowed !== null) {
                        if ($type === 'page') {
                            continue;   // a member limited to some categories edits no page
                        }
                        [$primary, $pb] = $primaryOf('e');
                        $tests[] = "{$primary} = any (?::bigint[])";
                        $tb = [...$tb, ...$pb, SearchContext::pgInts($allowed)];
                    }
                }
                if ($type === 'post' && $postsHidden) {
                    [$primary, $pb] = $primaryOf('e');
                    [$sec, $sb] = $postSectionOf($primary, $pb);
                    $tests[] = "{$sec} = any (?::bigint[])";
                    $tb = [...$tb, ...$sb, SearchContext::pgInts($viewable)];
                }
                if ($tests !== []) {
                    $keep[] = "(e.type <> '{$type}' or (".implode(' and ', $tests).'))';
                    $keepBindings = [...$keepBindings, ...$tb];
                }
                if ($past !== '') {
                    $where[] = $past;
                    $wb = [...$wb, ...$pastBindings];
                }
                $streams[] = "(select e.id, e.updated_at, e.type from entries e where e.site_id = ? and e.type = '{$type}' and e.deleted_at is null"
                    .implode('', array_map(static fn (string $w): string => " and {$w}", $where))
                    .' order by e.updated_at desc nulls last, e.id desc limit ?)';
                $streamBindings[] = [$site, ...$wb];
            }
            // the posts' stream is always there (only the pages' may be left out)
            $scan = $keep === [] ? SearchContext::EXAMINE : SearchContext::SCAN;
            foreach ($streamBindings as $sb) {
                $b = [...$b, ...$sb, $scan];
            }
            $sql .= 'win as (select s.id, s.updated_at, s.type from ('.implode(' union all ', $streams).') as s'
                .' order by s.updated_at desc nulls last, s.id desc limit ?)';
            $b[] = $scan;
            $sql .= ', c as (select e.id, e.updated_at from win e'.($keep === [] ? '' : ' where '.implode(' and ', $keep))
                .' order by e.updated_at desc nulls last, e.id desc limit ?)';
            $b = [...$b, ...$keepBindings, SearchContext::EXAMINE];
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

        // the live ones, with each needle's best weight and the main category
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
        [$primary, $pb] = $primaryOf('e');
        $sql .= ", {$primary} as primary_id"
            ." from entries e where e.site_id = ? and e.id = any (array(select id from c)) and e.deleted_at is null and e.type in ('page', 'post')";
        $b = [...$b, ...$pb, $site];
        if (! $listed && ! $editAny) {
            $sql .= ' and e.author_id = ?';
            $b[] = $me;
        }
        if ($q->locale !== null) {
            // a category match carries no language: the item must have a translation in it
            $sql .= ' and exists (select 1 from entry_translations t where t.site_id = ? and t.entry_id = e.id and t.locale = ?)';
            $b = [...$b, $site, $q->locale];
        }
        $sql .= ')';

        // the rows that match, their weight, their section and whether the editor would open them
        $all = implode(' and ', array_map(static fn (int $i): string => "v.w{$i} is not null", array_keys($q->needles)));
        $worst = 'greatest('.implode(', ', array_map(static fn (int $i): string => "v.w{$i}", array_keys($q->needles))).')';
        $weight = "least(case when {$all} then {$worst} else ".self::NO_WEIGHT.' end, case when v.in_cat then '.self::CATEGORY_WEIGHT.' else '.self::NO_WEIGHT.' end)';
        [$postSection, $sb] = $postSectionOf('v.primary_id', []);
        [$editable, $eb] = $mayEdit('v');
        $sql .= ", r as (select v.id, v.ulid, v.type, v.status, v.author_id, v.us, {$weight} as weight,"
            ." case when v.type = 'page' then ?::bigint else {$postSection} end as sec, {$editable} as editable from v where ({$all} or v.in_cat)";
        $b = [...$b, $pageSection, ...$sb, ...$eb];
        if (! $listed) {
            $sql .= " and {$editable}";
            $b = [...$b, ...$eb];
        }
        $sql .= ')';

        $sql .= ', f as (select r.* from r where r.sec = any (?::bigint[])';
        $b[] = SearchContext::pgInts($viewable);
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
        $standing = SitePersonName::standing('u.id', $site);
        $shown = 'select k.id, k.ulid, k.type, k.status, k.sec, k.weight, k.us, k.rn, k.n, k.editable, tr.title, tr.slug, u.name as author, ('.$standing->toSql().') as author_standing,'
            .' array(select l.locale from entry_translations l where l.site_id = ? and l.entry_id = k.id order by l.locale) as langs,'
            ." array(select l.locale from entry_translations l where l.site_id = ? and l.entry_id = k.id and l.status = 'published') as published_in"
            .' from ranked k left join lateral (select t.title, t.slug from entry_translations t where t.site_id = ? and t.entry_id = k.id'
            .' order by t.locale = ? desc, t.locale) as tr on true left join users u on u.id = k.author_id where k.rn <= ?';
        $shownBindings = [...$standing->getBindings(), $site, $site, $site, $ctx->shownLocale, $rows + 1];
        if ($walk) {
            // the walk's window: whether older items may follow (it examined EXAMINE items, or read SCAN to
            // find them), and the oldest item examined (where the next page goes on; none when it examined none)
            $sql .= ', edge as (select ((select count(*) from c) >= ? or (select count(*) from win) >= ?) as goes_on,'
                .' oldest.updated_at as last_at, oldest.ulid as last_ulid'
                .' from (select 1) as one left join lateral (select l.updated_at, l.ulid from entries l where l.site_id = ?'
                .' and l.id = (select o.id from c o order by o.updated_at nulls first, o.id limit 1)) as oldest on true)';
            $b = [...$b, SearchContext::EXAMINE, $scan, $site];
            $sql .= ' select x.*, edge.goes_on, coalesce((extract(epoch from edge.last_at) * 1000000)::bigint, 0) as last_us, edge.last_ulid'
                ." from edge left join ({$shown}) as x on true order by x.sec, x.rn";
        } else {
            $sql .= " {$shown} order by k.sec, k.rn";
        }
        $b = [...$b, ...$shownBindings];

        return $this->assemble(DB::select($sql, $b), $sections, $only, $walk, $rows, $count);
    }

    /**
     * Who wrote a row read, as SitePersonName names them; '' for a row without an author.
     *
     * @param  array<array-key, mixed>  $row
     */
    private static function authorName(array $row): string
    {
        return ($row['author'] ?? null) === null ? '' : (SitePersonName::say($row['author_standing'] ?? null, Cast::string($row['author'])) ?? SitePersonName::left());
    }

    /**
     * The rows read, as groups in menu order.
     *
     * @param  array<array-key, mixed>  $rows
     * @param  list<array{id: int, key: string, label: string, type: string, covers: bool, viewable: bool}>  $sections
     * @param  positive-int  $per
     * @return list<SearchGroup>
     */
    private function assemble(array $rows, array $sections, ?int $only, bool $walk, int $per, bool $count): array
    {
        /** @var array<int, array{n: int, hits: list<array{ulid: string, title: string, editable: bool, status: string, status_text: string|null, langs: list<string>, meta: list<string>, cursor: string}>}> $found */
        $found = [];
        $edge = null;
        foreach ($rows as $row) {
            $row = (array) $row;
            if ($walk && ($row['goes_on'] ?? false) === true && is_string($row['last_ulid'] ?? null)) {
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
            $status = Cast::string($row['status'] ?? '');
            // as the list's pill: a live row says what visitors can open where that is not its main version
            $instead = $this->versions->instead($status, SearchContext::codes($row['published_in'] ?? null));
            $found[$sec]['hits'][] = [
                'ulid' => $ulid,
                'title' => $title !== '' ? $title : $slug,
                'editable' => ($row['editable'] ?? false) === true,
                'status' => $instead === [] ? 'draft' : $status,
                'status_text' => match (true) {
                    $instead === null => null,
                    $instead === [] => Cast::string(__('entries.status_not_public')),
                    default => Cast::string(__('entries.status_published_langs', ['names' => implode(', ', array_map(LangName::short(...), $instead))])),
                },
                'langs' => $langs,
                'meta' => [$slug, implode(', ', array_map(LangName::short(...), $langs)), self::authorName($row)],
                'cursor' => (new SearchCursor($walk ? 0 : Cast::int($row['weight'] ?? 0), Cast::int($row['us'] ?? 0), $ulid))->encode(),
            ];
        }

        $out = [];
        foreach ($sections as $section) {
            if (! $section['viewable'] || ($only !== null && $section['id'] !== $only)) {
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
                $item['title'],
                // the editor where it would open the row; else the section's list searching for its title,
                // where the row shows read-only (no dead end)
                $item['editable']
                    ? route('admin.entries.edit', ['ulid' => $item['ulid']])
                    : route('admin.entries.index', ['section' => $section['key'], 'q' => mb_substr($item['title'], 0, SearchQuery::MAX_LENGTH)]),
                implode(' · ', array_values(array_filter([$section['label'], ...$item['meta']], static fn (string $part): bool => trim($part) !== ''))),
                $item['status'],
                $item['langs'],
                $item['status_text'],
            ), $items);
            $out[] = new SearchGroup(
                'type:'.$section['key'],
                $section['label'],
                $hits,
                $count ? min($n, AdminSearch::CAP) : null,
                $count && $n > AdminSearch::CAP,
                $walk,
                $held ? $last : $edge,
                $section['type'],
            );
        }

        return $out;
    }
}
