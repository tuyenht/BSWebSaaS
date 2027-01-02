<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Search;

use App\Modules\Catalog\Support\CatalogMode;
use App\Modules\Catalog\Support\ProductSearchWords;
use App\Modules\Cms\Support\HiddenSections;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Shared\Support\Cast;
use App\Modules\Storefront\Support\ThankYouPages;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Entitlement\PlanWrites;
use Illuminate\Support\Facades\DB;

/**
 * The storefront search of the current site (`/tim-kiem`): which posts, pages and products a visitor
 * may see match the words typed, in which group, in which order. Reads only the word tables
 * (SiteSearchWords: titles, names, codes at weight 1, short descriptions at 3) and the category words,
 * never the long text, in the page's language only.
 *
 * - Every word typed must match a stored word of the item, the last one as the start of a word.
 * - Candidates come from the rarest word (its rows counted up to GATHER + 1 in one statement): when it
 *   has at most GATHER rows, all of them are ranked by the best field (title before short description),
 *   then newest; titles that hold the accented words typed come first. When even the rarest word is
 *   more common than that, the newest visible items are walked instead (at most EXAMINE per page: the
 *   posts and pages as one stream, the products as another, newest first, continued by a keyset on the
 *   publish time; only the walked items are judged, so the cursor never passes one not yet examined),
 *   and the counts say "at least". A full window offers "Xem thêm" even when it held few matches (going
 *   on from the last item examined); the walk's end offers it no more.
 * - A category whose words hold every word typed (at most CATEGORY_MAX) brings its items and those of
 *   its subcategories, through the category pivots, ranked between a title and a short description.
 * - Only what a visitor may open: published, not in the Trash, publish time reached, a published
 *   translation in the language (posts and pages) or a translation (products), never a form's thank-you page.
 * - Groups: the products, each level-1 post category (an item's main category decides), and the
 *   rest (pages, posts without a category).
 *
 * Every statement names the site (`site_id = ?`) besides RLS, selects ids and sort keys only (the
 * page loads what it shows for the few rows shown), and has a bound: no OFFSET, no count past the caps.
 *
 * The caps were measured on one site of 200,000 items (150,000 posts and pages, 50,000 products, skewed
 * words, 3.1M word rows): a first page takes 3–90 ms at the 95th percentile for one to three words
 * (common, rare, a two-letter start, a product code) and 170 ms for eight common words, all three
 * statements together. The candidates are looked up by id (`= any (array(…))`, an index lookup each)
 * and the posts walk follows the posts list index (newest first, never-dated last).
 *
 * Kept to one product group, measured on a site of 1,000,000 products (groups of 1,500 to 166,000, the site's
 * oldest or spread over all its years; words common in the site and absent from the group, 1%, a category's
 * name), a first page takes at the median 10–140 ms for most, 200–280 ms when a group over GROUP_READ has no match
 * among all the products one page examines, and at worst about 350 ms (400 the first time): three words that none
 * of the products examined holds, in a group of 19,400 spread over the site. 200 ms of it read that group, once.
 */
final class SiteSearch
{
    /** Most word rows of the rarest word whose items are all ranked (measured, see the class doc). */
    public const int GATHER = 1000;

    /** Most items walked per page (posts and pages together; products) when even the rarest word is more common than GATHER (2,000 cost a common word about 30% more). */
    public const int EXAMINE = 1000;

    /** Most rows read per window while looking for a product group's: a group up to this size is read itself, a larger one is looked for among the site's newest products. */
    public const int GROUP_READ = 20000;

    /** Most windows examined for one page of a product group: the first alone, the others in one further pass when it held no match. */
    public const int GROUP_WINDOWS = 5;

    /** Rows a group shows on the first page. */
    public const int PER_GROUP = 3;

    /** Rows each "Xem thêm" adds. */
    public const int PAGE = 10;

    /** Most categories a search matches by their own words. */
    public const int CATEGORY_MAX = 20;

    /** The products group. */
    public const string PRODUCTS = 'sp';

    /** The group of pages and posts without a level-1 post category. */
    public const string OTHER = 'khac';

    /** The weight of an item found only through a matched category: below a title (1), above a short description (3). */
    private const int CATEGORY_WEIGHT = 2;

    /** A weight that never matches (larger than any stored weight). */
    private const int NO_WEIGHT = 9;

    /**
     * SQL (%s: a product's id): the product is filed under one of these categories. `+ 0`: its few rows are read and
     * looked up in the list, which a search of the index would go through once per product; `offset 0`: asked of each
     * product in turn, never by reading all the categories' rows first.
     */
    private const string FILED = ' and exists (select 1 from product_taxonomies g where g.site_id = ? and g.product_id = %s and g.taxonomy_id + 0 = any (?::bigint[]) offset 0)';

    /** @var array<string, list<int>> what openCounts() last counted, by website, language and words (this object lives for one request) */
    private array $opened = [];

    public function __construct(
        private readonly CurrentSite $current,
        private readonly ThankYouPages $thankYou,
        private readonly LegalDocumentSection $documents,
    ) {}

    /**
     * The first page: each group with its count and its first PER_GROUP rows, products first, then the
     * post groups by their level-1 category's id, the rest last (the page puts the categories in their own order).
     *
     * @param  int|null  $within  only the products of this category and those below it: then no post group
     */
    public function overview(SearchText $q, string $locale, ?int $within = null): SearchResult
    {
        if (! $q->searchable()) {
            return new SearchResult([], false);
        }
        $plan = $this->plan($q, $locale);
        $groups = [];
        if ($within !== null) {
            return new SearchResult($this->productsWithin($q, $locale, $plan, null, true, $within), false);
        }
        foreach ($this->products($q, $locale, $plan, null, true) as $group) {
            $groups[] = $group;
        }
        foreach ($this->entries($q, $locale, $plan, null, null, true) as $group) {
            $groups[] = $group;
        }

        return new SearchResult($groups, false);
    }

    /**
     * One group's next PAGE rows after the row with ulid $after (from the start when null).
     *
     * @param  string  $group  PRODUCTS, OTHER or the level-1 post category's id as "c{id}"
     * @param  int|null  $within  as in overview(), for PRODUCTS
     */
    public function more(SearchText $q, string $locale, string $group, ?string $after, ?int $within = null): SearchResult
    {
        if (! $q->searchable()) {
            return new SearchResult([], false);
        }
        $plan = $this->plan($q, $locale);
        if ($group === self::PRODUCTS) {
            $groups = $within === null
                ? $this->products($q, $locale, $plan, $after, false)
                : $this->productsWithin($q, $locale, $plan, $after, false, $within);
        } else {
            $root = $group === self::OTHER ? 0 : (preg_match('/^c([1-9][0-9]{0,18})$/', $group, $m) === 1 ? (int) $m[1] : null);
            $groups = $root === null ? [] : $this->entries($q, $locale, $plan, $root, $after, false);
        }

        return new SearchResult($groups, true);
    }

    /**
     * The posts of one category and those below it that match the words (a list page's own search box):
     * the rows of its level-1 post category's group ($root) whose main category is $category or under it,
     * ranked and continued as more() does, $page rows at a time (after the row with ulid $after).
     *
     * When even the rarest word is too common to gather, the newest posts are walked a window at a time and a
     * small category may have none in a window: up to $windows windows are read (one plan for all) until the
     * page is full, so the page never says "nothing found" while older posts still match. The group's cursor
     * and `more` then speak for the last window read.
     *
     * @param  positive-int  $page
     * @param  positive-int  $windows
     */
    public function inCategory(SearchText $q, string $locale, int $root, int $category, ?string $after, int $page, int $windows = 1): SearchGroup
    {
        $empty = new SearchGroup('c'.$root, 0, false, [], false);
        if (! $q->searchable()) {
            return $empty;
        }
        // a level-1 category the website's plan hides is no group: what shows below it is in the rest
        $root = app(HiddenSections::class)->hidesCategory($root) ? 0 : $root;
        $plan = $this->plan($q, $locale);
        $hits = [];
        $last = $empty;
        for ($read = 0; $read < $windows; $read++) {
            $last = $this->entries($q, $locale, $plan, $root, $after, false, $category, max(1, $page - count($hits)))[0] ?? $empty;
            $hits = [...$hits, ...$last->hits];
            // the page is full, the search ended, or rows were held back (the next page goes on from the last shown)
            if (! $last->more || $last->cursor === null || count($hits) >= $page) {
                break;
            }
            $after = $last->cursor;
        }

        return new SearchGroup($last->key, $last->count, $last->capped, $hits, $last->more, $last->cursor);
    }

    /**
     * How many items the first page would list for these words (the same candidates and rules as
     * overview(): every word in any field, or a matched category), counted up to $cap at most of each
     * kind and in all, with no ranking and no rows read: the plan and ONE statement. `lower` when a kind
     * was walked (even the rarest word too common to gather): the count then covers the newest items
     * walked only, as the page's "at least".
     *
     * @param  positive-int  $cap
     * @return array{count: int, lower: bool}
     */
    public function countUpTo(SearchText $q, string $locale, int $cap): array
    {
        if (! $q->searchable()) {
            return ['count' => 0, 'lower' => false];
        }
        $plan = $this->plan($q, $locale);
        $select = [];
        $b = [];
        $lower = false;
        foreach (['entries', 'products'] as $kind) {
            $part = $this->countSql($q, $locale, $plan, $kind);
            if ($part === null) {
                continue;
            }
            [$sql, $values, $walk] = $part;
            $select[] = "(select count(*) from ({$sql} limit ?) as n)";
            $b = [...$b, ...$values, $cap];
            $lower = $lower || $walk;
        }
        if ($select === []) {
            return ['count' => 0, 'lower' => false];
        }
        $row = (array) DB::selectOne('select '.implode(' + ', $select).' as n', $b);

        return ['count' => min($cap, Cast::int($row['n'] ?? 0)), 'lower' => $lower];
    }

    /**
     * SQL: the visible items of one kind that the first page would list (one row each, nothing read),
     * its bindings and whether it walks; null when none can match.
     *
     * @param  array{entries: list<int>, products: list<int>, categories: list<int>, hidden: bool}  $plan
     * @param  'entries'|'products'  $kind
     * @return array{0: string, 1: list<int|string>, 2: bool}|null
     */
    private function countSql(SearchText $q, string $locale, array $plan, string $kind): ?array
    {
        $site = $this->current->id();
        $counts = $plan[$kind];
        $cats = $plan['categories'];
        if ($counts === [] || ($kind === 'products' && ! app(PlanWrites::class)->productsShown())) {
            return null;
        }
        $byWords = min($counts) > 0;
        if (! $byWords && $cats === []) {
            return null;
        }
        $rarest = (int) array_search(min($counts), $counts, true);
        $walk = $byWords && $counts[$rarest] > self::GATHER;
        $entries = $kind === 'entries';
        [$words, $own, $pivot, $alias] = $entries
            ? ['entry_search_words', 'entry_id', 'entry_taxonomies', 'e']
            : ['product_site_words', 'product_id', 'product_taxonomies', 'p'];

        [$open, $openBindings] = $this->documents->openEntry('e.id');
        // the candidates: the rarest word's items and the matched categories' items, or the newest walked
        // (nothing the website's plan hides takes a place in a bounded read, as in entries())
        [$shown, $shownBindings] = $entries ? app(HiddenSections::class)->postsSql() : ['', []];
        $sb = [];
        if ($walk) {
            if ($entries) {
                $streams = [];
                [$out, $outBindings] = $plan['hidden'] ? [' and '.$open, $openBindings] : ['', []];   // as entries() walks
                foreach (['post', 'page'] as $type) {
                    [$also, $alsoBindings] = $type === 'post' ? [$shown, $shownBindings] : ['', []];
                    $streams[] = "(select e.id, e.published_at from entries e where e.site_id = ? and e.type = '{$type}' and e.deleted_at is null and e.status = 'published'"
                        ." and e.published_at <= now(){$out}{$also} order by e.published_at desc nulls last, e.id desc limit ?)";
                    $sb = [...$sb, $site, ...$outBindings, ...$alsoBindings, self::EXAMINE];
                }
                $source = 'select s.id from ('.implode(' union all ', $streams).') as s order by s.published_at desc nulls last, s.id desc limit ?';
            } else {
                $source = "select p.id from products p where p.site_id = ? and p.status = 'published' and p.deleted_at is null"
                    .' and p.published_at <= now() order by p.published_at desc, p.id desc limit ?';
                $sb[] = $site;
            }
            $sb[] = self::EXAMINE;
        } else {
            $parts = [];
            if ($byWords) {
                [$cond, $values] = $this->match('w.word', $q, $rarest);
                [$filed, $filedBindings] = $entries ? app(HiddenSections::class)->filedSql('w.entry_id') : ['', []];
                $parts[] = "(select w.{$own} as id from {$words} w where w.site_id = ? and w.locale = ? and {$cond}{$filed})";
                $sb = [...$sb, $site, $locale, ...$values, ...$filedBindings];
            }
            if ($cats !== []) {
                [$filed, $filedBindings] = $entries ? app(HiddenSections::class)->filedSql('c.entry_id') : ['', []];
                $parts[] = "(select c.{$own} as id from {$pivot} c where c.site_id = ? and c.taxonomy_id = any (?::bigint[]){$filed} order by c.{$own} desc limit ?)";
                $sb = [...$sb, $site, self::pgInts($cats), ...$filedBindings, self::GATHER];
            }
            $source = 'select u.id from ('.implode(' union ', $parts).') as u';
        }

        // every word in any field of the item, or the item in a matched category
        $wb = [];
        $all = [];
        if ($byWords) {
            foreach (array_keys($q->words) as $i) {
                [$cond, $values] = $this->match('x.word', $q, $i);
                $all[] = "exists (select 1 from {$words} x where x.site_id = ? and x.locale = ? and x.{$own} = {$alias}.id and {$cond})";
                $wb = [...$wb, $site, $locale, ...$values];
            }
        }
        $either = $all === [] ? [] : ['('.implode(' and ', $all).')'];
        if ($cats !== []) {
            $either[] = "exists (select 1 from {$pivot} c where c.site_id = ? and c.{$own} = {$alias}.id and c.taxonomy_id = any (?::bigint[]))";
            $wb = [...$wb, $site, self::pgInts($cats)];
        }

        if ($entries) {
            [$kept, $keptBindings] = $walk ? ['', []] : [$shown, $shownBindings];   // a walk's streams hold none of them
            $sql = "select 1 from entries e join entry_translations t on t.entry_id = e.id and t.site_id = ? and t.locale = ? and t.status = 'published'"
                ." where e.site_id = ? and e.id = any (array({$source})) and e.deleted_at is null and e.status = 'published' and e.type in ('page', 'post')"
                .' and (e.published_at is null or e.published_at <= now()) and e.ulid::text <> all (?::text[]) and '.$open.$kept;
            $b = [$site, $locale, $site, ...$sb, self::pgTexts($this->thankYou->all()), ...$openBindings, ...$keptBindings];
        } else {
            $sql = 'select 1 from products p join product_translations t on t.product_id = p.id and t.site_id = ? and t.locale = ?'
                ." where p.site_id = ? and p.id = any (array({$source})) and p.deleted_at is null and p.status = 'published'"
                .' and (p.published_at is null or p.published_at <= now())'.app(CatalogMode::class)->listedSql();
            $b = [$site, $locale, $site, ...$sb];
        }

        return [$sql.' and ('.implode(' or ', $either).')', [...$b, ...$wb], $walk];
    }

    /**
     * How many rows each word has in each table (up to GATHER + 1), and the categories (with their
     * subcategories) whose own words hold every word typed, in one statement; `hidden`: the website has a
     * section of posts it may not show now (LegalDocumentSection). The road is chosen by what may be found
     * (openCounts(): one more statement at most), the same on the first page and on every next one.
     *
     * @return array{entries: list<int>, products: list<int>, categories: list<int>, hidden: bool}
     */
    private function plan(SearchText $q, string $locale): array
    {
        $site = $this->current->id();
        $select = [];
        $bindings = [];
        // each count in the order of its table's primary key (site_id, locale, word, item), for an exact word and a
        // prefix alike: with a bare LIMIT the planner may scan the table instead, past the other websites' rows
        foreach (['entry_search_words' => ['e', 'entry_id'], 'product_site_words' => ['p', 'product_id']] as $table => [$alias, $item]) {
            foreach ($q->words as $i => $word) {
                [$cond, $values] = $this->match('word', $q, $i);
                $select[] = "(select count(*) from (select 1 from {$table} where site_id = ? and locale = ? and {$cond} order by word, {$item} limit ?) as bounded) as {$alias}{$i}";
                $bindings = [...$bindings, $site, $locale, ...$values, self::GATHER + 1];
            }
        }

        // the categories matched by their own words: driven by the first word, each other word must be there too
        [$first, $values] = $this->match('w.word', $q, 0);
        $matched = "select w.taxonomy_id from taxonomy_search_words w where w.site_id = ? and w.locale = ? and {$first}";
        $catBindings = [$site, $locale, ...$values];
        foreach (array_keys($q->words) as $i) {
            if ($i === 0) {
                continue;
            }
            [$also, $more] = $this->match('o.word', $q, $i);
            $matched .= " and exists (select 1 from taxonomy_search_words o where o.site_id = ? and o.locale = ? and o.taxonomy_id = w.taxonomy_id and {$also})";
            $catBindings = [...$catBindings, $site, $locale, ...$more];
        }
        // one the website's plan hides, or one of a section it may not show, matches nothing: it takes no place
        // among the CATEGORY_MAX, and nothing is found through it
        [$named, $namedBindings] = app(HiddenSections::class)->categoriesSql('w.taxonomy_id');
        [$listed, $listedBindings] = app(HiddenSections::class)->categoriesSql('s.id');
        [$openNamed, $openNamedBindings] = $this->documents->openCategory('w.taxonomy_id');
        $matched .= "{$named} and {$openNamed} group by w.taxonomy_id limit ?";
        $catBindings = [...$catBindings, ...$namedBindings, ...$openNamedBindings, self::CATEGORY_MAX];
        // with every category under them (by the ltree path; one whose path was never written is still itself)
        // (nor one of a section the website may not show: its posts would take the places of the others among the ones gathered)
        [$open, $openBindings] = $this->documents->openCategory('s.id');
        $select[] = "array(with m as ({$matched}) select s.id from taxonomies s where s.site_id = ? and s.vocabulary in ('post_cat', 'product_cat')"
            ." and (s.id in (select taxonomy_id from m) or s.path <@ any (array(select t.path from taxonomies t where t.site_id = ? and t.id in (select taxonomy_id from m) and t.path is not null))){$listed} and {$open}) as categories";
        [$hidden, $hiddenBindings] = $this->documents->hiddenNow();
        $select[] = "{$hidden} as hidden";
        $bindings = [...$bindings, ...$catBindings, $site, $site, ...$listedBindings, ...$openBindings, ...$hiddenBindings];

        $row = (array) DB::selectOne('select '.implode(', ', $select), $bindings);
        $plan = ['entries' => [], 'products' => [], 'categories' => self::intArray($row['categories'] ?? null), 'hidden' => (bool) ($row['hidden'] ?? false)];
        foreach (array_keys($q->words) as $i) {
            $plan['entries'][] = Cast::int($row["e{$i}"] ?? 0);
            $plan['products'][] = Cast::int($row["p{$i}"] ?? 0);
        }

        $plan['entries'] = $this->openCounts($q, $locale, $plan['entries']);

        return $plan;
    }

    /**
     * The word counts of plan() over the posts a visitor may find: posts the plan hides do not make a word
     * common. Each word is counted again, in one statement, only when posts are hidden and every word is over
     * GATHER: the counts stop there, so which of them is the rarest is not known before.
     *
     * @param  list<int>  $counts
     * @return list<int>
     */
    public function openCounts(SearchText $q, string $locale, array $counts): array
    {
        [$filed, $filedBindings] = app(HiddenSections::class)->filedSql('w.entry_id');
        if ($filed === '' || $counts === [] || min($counts) <= self::GATHER) {
            return $counts;
        }
        // the suggestions ask for their rows, then for how many results the page lists
        $asked = $this->current->id().'|'.$locale.'|'.implode(' ', $q->words);
        if (isset($this->opened[$asked])) {
            return $this->opened[$asked];
        }
        $select = [];
        $bindings = [];
        foreach (array_keys($counts) as $i) {
            [$cond, $values] = $this->match('w.word', $q, $i);
            $select[] = "(select count(*) from (select 1 from entry_search_words w where w.site_id = ? and w.locale = ? and {$cond}{$filed} order by w.word, w.entry_id limit ?) as bounded) as n{$i}";
            $bindings = [...$bindings, $this->current->id(), $locale, ...$values, ...$filedBindings, self::GATHER + 1];
        }
        $row = (array) DB::selectOne('select '.implode(', ', $select), $bindings);

        $open = array_map(static fn (int $i): int => Cast::int($row["n{$i}"] ?? 0), array_keys($counts));
        $this->opened = [$asked => $open];

        return $open;
    }

    /**
     * The posts and pages: on the first page every group with its count and first rows, else the next
     * rows of one group ($root: a level-1 post category's id, 0 = the rest), $page at a time; $within keeps
     * the rows whose main category is that category or one below it.
     *
     * @param  array{entries: list<int>, products: list<int>, categories: list<int>, hidden: bool}  $plan
     * @param  positive-int  $page
     * @return list<SearchGroup>
     */
    private function entries(SearchText $q, string $locale, array $plan, ?int $root, ?string $after, bool $overview, ?int $within = null, int $page = self::PAGE): array
    {
        $site = $this->current->id();
        $counts = $plan['entries'];
        if ($counts === []) {
            return [];
        }
        $byWords = min($counts) > 0;
        $cats = $plan['categories'];
        if (! $byWords && $cats === []) {
            return [];
        }
        $rarest = (int) array_search(min($counts), $counts, true);
        $walk = $byWords && $counts[$rarest] > self::GATHER;

        $b = [];
        $keyset = '';
        $keysetBindings = [];
        if ($walk && $after !== null) {
            $keyset = ' and (e.published_at, e.id) < (select a.published_at, a.id from entries a where a.site_id = ? and a.ulid = ?)';
            $keysetBindings = [$site, $after];
        }

        // the posts of a section the website may not show are found by no word
        [$open, $openBindings] = $this->documents->openEntry('e.id');

        // the candidates: the rarest word's items and the matched categories' items, or, walking, the newest
        // posts and pages as ONE stream in one order (a matched category's items are judged inside it too:
        // a candidate from outside the stream would move the cursor past items it never examined).
        // A post the website's plan hides is left out inside each bounded read, before its limit: however many
        // of the newest are hidden, a window is EXAMINE items a visitor may open, and so is what its cursor passes
        [$shown, $shownBindings] = app(HiddenSections::class)->postsSql();
        if ($walk) {
            $streams = [];
            // nor do those posts fill the window: stepped over here, and only while there are any to hide (on a large
            // website the condition alone lifts the statement's estimated cost past the one JIT compiling starts at)
            [$out, $outBindings] = $plan['hidden'] ? [' and '.$open, $openBindings] : ['', []];
            foreach (['post', 'page'] as $type) {
                [$also, $alsoBindings] = $type === 'post' ? [$shown, $shownBindings] : ['', []];
                $streams[] = "(select e.id, e.published_at from entries e where e.site_id = ? and e.type = '{$type}' and e.deleted_at is null and e.status = 'published'"
                    ." and e.published_at <= now(){$keyset}{$out}{$also} order by e.published_at desc nulls last, e.id desc limit ?)";   // nulls last: a backward walk of the posts list index
                $b = [...$b, $site, ...$keysetBindings, ...$outBindings, ...$alsoBindings, self::EXAMINE];
            }
            // merged in order (a merge of the two ordered reads), the newest EXAMINE of both together
            $sql = 'with c as (select s.id, s.published_at from ('.implode(' union all ', $streams).') as s order by s.published_at desc nulls last, s.id desc limit ?)';
            $b[] = self::EXAMINE;
        } else {
            $parts = [];
            if ($byWords) {
                [$cond, $values] = $this->match('w.word', $q, $rarest);
                [$filed, $filedBindings] = app(HiddenSections::class)->filedSql('w.entry_id');
                $parts[] = "(select w.entry_id as id from entry_search_words w where w.site_id = ? and w.locale = ? and {$cond}{$filed})";
                $b = [...$b, $site, $locale, ...$values, ...$filedBindings];
            }
            if ($cats !== []) {
                // the newest-made first, so the same rows are gathered on every page (no repeat, no skip)
                [$filed, $filedBindings] = app(HiddenSections::class)->filedSql('p.entry_id');
                $parts[] = "(select p.entry_id as id from entry_taxonomies p where p.site_id = ? and p.taxonomy_id = any (?::bigint[]){$filed} order by p.entry_id desc limit ?)";
                $b = [...$b, $site, self::pgInts($cats), ...$filedBindings, self::GATHER];
            }
            $sql = 'with c as ('.implode(' union ', $parts).')';
        }

        // The visible ones, with each word's best weight and the main category (materialized: the filter, the
        // weight and the sort each read the weights, which an inlined CTE would compute again each time)
        $sql .= ', v as materialized (select e.id, e.ulid, e.published_at, t.title';
        foreach (array_keys($q->words) as $i) {
            if ($byWords) {
                [$cond, $values] = $this->match('x.word', $q, $i);
                $sql .= ", (select min(x.weight) from entry_search_words x where x.site_id = ? and x.locale = ? and x.entry_id = e.id and {$cond}) as w{$i}";
                $b = [...$b, $site, $locale, ...$values];
            } else {
                $sql .= ", null::smallint as w{$i}";
            }
        }
        if ($cats !== []) {
            $sql .= ', exists (select 1 from entry_taxonomies p where p.site_id = ? and p.entry_id = e.id and p.taxonomy_id = any (?::bigint[])) as in_cat';
            $b = [...$b, $site, self::pgInts($cats)];
        } else {
            $sql .= ', false as in_cat';
        }
        [$kept, $keptBindings] = $walk ? ['', []] : [$shown, $shownBindings];   // a walk's streams hold no hidden post
        $sql .= ', (select p.taxonomy_id from entry_taxonomies p where p.site_id = ? and p.entry_id = e.id and p.position = 0 order by p.id limit 1) as primary_id'
            .' from entries e join entry_translations t on t.entry_id = e.id and t.site_id = ? and t.locale = ? and t.status = \'published\''
            ." where e.site_id = ? and e.id = any (array(select id from c)) and e.deleted_at is null and e.status = 'published' and e.type in ('page', 'post')"
            .' and (e.published_at is null or e.published_at <= now()) and e.ulid::text <> all (?::text[]) and '.$open.$kept.$keyset.')';
        $b = [...$b, $site, $site, $locale, $site, self::pgTexts($this->thankYou->all()), ...$openBindings, ...$keptBindings, ...$keysetBindings];

        // the rows that match, their weight, accents and group (the main category's level-1 post category)
        [$weight, $accent, $accentBindings] = $this->scores($q);
        [$rootShown, $rootBindings] = app(HiddenSections::class)->categoriesSql('root.id');
        [$rootOpen, $rootOpenBindings] = $this->documents->openCategory('root.id');
        $sql .= ", r as (select v.id, v.ulid, v.published_at, v.primary_id, coalesce(root.id, 0) as root_id, {$weight} as weight, {$accent} as accent"
            .' from v left join taxonomies pt on pt.site_id = ? and pt.id = v.primary_id'
            // the level-1 category: the first id of the main category's path (itself when it is top-level and has no path yet)
            ." left join taxonomies root on root.site_id = ? and root.id = coalesce(nullif(split_part(pt.path::text, '.', 1), '')::bigint, case when pt.parent_id is null then pt.id end) and root.vocabulary = 'post_cat'{$rootShown} and {$rootOpen}"
            .' where ('.$this->allWords($q).' or v.in_cat)';
        $b = [...$b, ...$accentBindings, $site, $site, ...$rootBindings, ...$rootOpenBindings];
        if ($root !== null) {
            // the group asked for is itself the rest when it is of a documents section that is off
            [$asked, $askedBindings] = $this->documents->openCategory('asked.id');
            $sql .= " and coalesce(root.id, 0) = coalesce((select case when {$asked} then asked.id else 0 end from taxonomies asked where asked.site_id = ? and asked.id = ?), ?)";
            $b = [...$b, ...$askedBindings, $site, $root, $root];
        }
        if ($within !== null) {
            $sql .= ' and (pt.id = ? or pt.path <@ (select w.path from taxonomies w where w.site_id = ? and w.id = ?))';
            $b = [...$b, $within, $site, $within];
        }
        $order = $walk ? 'r.published_at desc nulls last, r.id desc' : 'r.accent desc, r.weight, r.published_at desc nulls last, r.id desc';
        $sql .= "), ranked as (select r.*, row_number() over (partition by r.root_id order by {$order}) as rn, count(*) over (partition by r.root_id) as n from r)";

        if ($walk) {
            $sql .= self::edge('entries');
            $b[] = $site;
        }
        if ($overview) {
            $sql .= $walk
                ? self::withEdge('select id, ulid, primary_id, root_id, rn, n from ranked where rn <= ?', 'x.root_id = 0, x.root_id, x.rn')
                : ' select id, ulid, primary_id, root_id, rn, n from ranked where rn <= ? order by root_id = 0, root_id, rn';
            $b[] = self::PER_GROUP;
        } elseif ($walk) {
            $sql .= self::withEdge('select id, ulid, primary_id, root_id, rn, n from ranked order by rn limit ?', 'x.rn');
            $b[] = $page + 1;
        } else {
            $sql .= ' select id, ulid, primary_id, root_id, rn, n from ranked where rn > coalesce((select k.rn from ranked k where k.ulid = ?), 0) order by rn limit ?';
            $b = [...$b, (string) $after, $page + 1];
        }

        $key = fn (int $rootId): string => $rootId === 0 ? self::OTHER : 'c'.$rootId;

        return $this->groups(DB::select($sql, $b), $walk, $overview, $key, $root === null ? null : $key($root), $page);
    }

    /**
     * products() of one category and those below it. When a walk's first window held no match, ONE further pass reads
     * the rest of what GROUP_WINDOWS allows; a walk says "nothing found" only when it read to the end.
     *
     * @param  array{entries: list<int>, products: list<int>, categories: list<int>, hidden: bool}  $plan
     * @return list<SearchGroup>
     */
    private function productsWithin(SearchText $q, string $locale, array $plan, ?string $after, bool $overview, int $within): array
    {
        $filed = $this->filedUnder($within);
        $walk = $plan['products'] !== [] && min($plan['products']) > self::GATHER;
        // a walk of the group itself reads it once for both passes: finding its newest takes reading all of it
        $own = $walk && $filed['count'] > self::GATHER && $filed['count'] <= self::GROUP_READ ? $this->newestFiled($filed['ids'], $after) : null;
        $groups = $this->products($q, $locale, $plan, $after, $overview, $filed, 1, $own === null ? null : array_slice($own, 0, self::EXAMINE));
        if ($groups === [] && ! $walk && $this->cutShort($plan['categories'], $filed)) {
            // the gathering left out a part of the matched categories: walked instead, which says when it did not read all
            // (in one pass, a window shorter than another walk's further pass: the gathering has taken its time already)
            // (a product filed in both between two pages is gathered by the next one, which then ends with it: a new search starts over)
            return $this->products($q, $locale, $plan, $after, $overview, ['walk' => true] + $filed, self::GROUP_WINDOWS - 2);
        }
        $cursor = $groups[0]->cursor ?? null;
        if ($cursor === null || $groups[0]->hits !== []) {
            return $groups;
        }

        return $this->products($q, $locale, $plan, $cursor, $overview, $filed, self::GROUP_WINDOWS - 1, $own === null ? null : array_slice($own, self::EXAMINE));
    }

    /**
     * The newest products a visitor may open of these categories, after the one with ulid $after: as many as the
     * windows of one page examine, newest first.
     *
     * @param  list<int>  $categories
     * @return list<int>
     */
    private function newestFiled(array $categories, ?string $after): array
    {
        $site = $this->current->id();
        $row = (array) DB::selectOne(
            "select array(select p.id from products p where p.site_id = ? and p.status = 'published' and p.deleted_at is null"
            .' and p.id = any (array(select pc.product_id from product_taxonomies pc where pc.site_id = ? and pc.taxonomy_id = any (?::bigint[])))'
            .' and p.published_at <= now()'.($after === null ? '' : ' and (p.published_at, p.id) < (select a.published_at, a.id from products a where a.site_id = ? and a.ulid = ?)')
            .' order by p.published_at desc, p.id desc limit ?) as ids',
            [$site, $site, self::pgInts($categories), ...($after === null ? [] : [$site, $after]), self::EXAMINE * self::GROUP_WINDOWS],
        );

        return self::intArray($row['ids'] ?? null);
    }

    /**
     * Whether products() gathering for a group over GROUP_READ asked only a part of the matched categories outside it.
     * Matched categories inside the group are not asked about: as in the whole search, the GATHER newest-made products of all of them together stand for them.
     *
     * @param  list<int>  $matched
     * @param  array{ids: list<int>, count: int, walk: bool}  $filed
     */
    private function cutShort(array $matched, array $filed): bool
    {
        $outside = array_values(array_diff($matched, $filed['ids']));
        if ($outside === [] || $filed['count'] <= self::GROUP_READ) {
            return false;
        }
        $row = (array) DB::selectOne(
            'select count(*) as n from (select 1 from product_taxonomies pc where pc.site_id = ? and pc.taxonomy_id = any (?::bigint[]) order by pc.site_id, pc.taxonomy_id limit ?) as bounded',
            [$this->current->id(), self::pgInts($outside), self::GROUP_READ + 1],
        );

        return Cast::int($row['n'] ?? 0) > self::GROUP_READ;
    }

    /**
     * The products (one group), as entries() does for posts; $filed (filedUnder()) keeps those of a category and the
     * ones below it. Their candidates are then, whichever is bounded:
     * - the group's products themselves when it holds at most GATHER, unless the rarest word has fewer rows;
     * - else the rarest word's items and the matched categories' that are in the group (of a group over GROUP_READ,
     *   the categories outside it are asked for their newest-made GROUP_READ rows: see cutShort());
     * - else, walking, the newest of the group's own products ($own, read by newestFiled()), or, of a group over
     *   GROUP_READ, those met among the site's next ones. The cursor passes what was read, in the group or not.
     *
     * @param  array{entries: list<int>, products: list<int>, categories: list<int>, hidden: bool}  $plan
     * @param  array{ids: list<int>, count: int, walk: bool}|null  $filed  `walk`: walk even when the words are rare
     * @param  positive-int  $windows  how many windows (EXAMINE, and GROUP_READ of the site's) this pass may examine
     * @param  list<int>|null  $own  the group's products this pass examines, when it walks the group itself
     * @return list<SearchGroup>
     */
    private function products(SearchText $q, string $locale, array $plan, ?string $after, bool $overview, ?array $filed = null, int $windows = 1, ?array $own = null): array
    {
        $site = $this->current->id();
        $counts = $plan['products'];
        if ($counts === [] || ! app(PlanWrites::class)->productsShown()) {
            return [];
        }
        $byWords = min($counts) > 0;
        $cats = $plan['categories'];
        if (! $byWords && $cats === []) {
            return [];
        }
        $rarest = (int) array_search(min($counts), $counts, true);
        $walk = $byWords && $counts[$rarest] > self::GATHER;
        $whole = $filed !== null && $filed['count'] <= self::GATHER && ($cats !== [] || $counts[$rarest] > $filed['count']);
        $walk = ($walk && ! $whole) || ($filed['walk'] ?? false);
        $inGather = $filed !== null && ! $walk && ! $whole;
        $scan = $walk && $filed !== null && $filed['count'] > self::GROUP_READ;
        $inGroupBindings = $filed === null ? [] : [$site, self::pgInts($filed['ids'])];
        $window = self::EXAMINE * $windows;

        $b = [];
        $keyset = '';
        $keysetBindings = [];
        if ($walk && $after !== null) {
            $keyset = ' and (p.published_at, p.id) < (select a.published_at, a.id from products a where a.site_id = ? and a.ulid = ?)';
            $keysetBindings = [$site, $after];
        }

        if ($whole) {
            $sql = 'with c as (select pc.product_id as id from product_taxonomies pc where pc.site_id = ? and pc.taxonomy_id = any (?::bigint[]))';
            $b = [...$b, ...$inGroupBindings];
        } elseif ($scan) {
            $sql = "with s as (select p.id, p.published_at from products p where p.site_id = ? and p.status = 'published' and p.deleted_at is null"
                ." and p.published_at <= now(){$keyset} order by p.published_at desc, p.id desc limit ?)"
                // asked of each product: one read of all their category rows (`= any (array(…))`) takes half the time, but
                // minutes when the table has no statistics yet and the planner goes another way
                .', c as (select s.id, s.published_at from s where true'.sprintf(self::FILED, 's.id').' order by s.published_at desc, s.id desc limit ?)';
            $b = [...$b, $site, ...$keysetBindings, self::GROUP_READ * $windows, ...$inGroupBindings, $window];
        } elseif ($walk && $own !== null) {
            $sql = 'with c as (select o.id, o.n from unnest(?::bigint[]) with ordinality as o (id, n))';
            $b[] = self::pgInts($own);
        } elseif ($walk) {
            // the newest products only (a matched category's are judged inside the walk, as entries() does)
            $sql = "with c as (select p.id, p.published_at from products p where p.site_id = ? and p.status = 'published' and p.deleted_at is null"
                ." and p.published_at <= now(){$keyset} order by p.published_at desc, p.id desc limit ?)";
            $b = [...$b, $site, ...$keysetBindings, self::EXAMINE];
        } else {
            $parts = [];
            if ($byWords) {
                [$cond, $values] = $this->match('w.word', $q, $rarest);
                $parts[] = "(select w.product_id as id from product_site_words w where w.site_id = ? and w.locale = ? and {$cond})";
                $b = [...$b, $site, $locale, ...$values];
            }
            if ($cats !== []) {
                // the newest-made first, so the same rows are gathered on every page (no repeat, no skip)
                $newest = '(select pc.product_id as id from product_taxonomies pc where pc.site_id = ? and pc.taxonomy_id = any (?::bigint[]) order by pc.product_id desc limit ?)';
                if ($filed === null) {
                    $parts[] = $newest;
                    $b = [...$b, $site, self::pgInts($cats), self::GATHER];
                } elseif ($filed['count'] <= self::GROUP_READ) {
                    // the group's rows, each asked whether a matched category holds it too
                    $parts[] = '(select pc.product_id as id from product_taxonomies pc where pc.site_id = ? and pc.taxonomy_id = any (?::bigint[])'
                        .sprintf(self::FILED, 'pc.product_id').' order by pc.product_id desc limit ?)';
                    $b = [...$b, ...$inGroupBindings, $site, self::pgInts($cats), self::GATHER];
                } else {
                    // the matched categories inside the group as they are, the others' newest-made rows that are in the group
                    $parts[] = $newest;
                    $parts[] = '(select o.id from (select pc.product_id as id from product_taxonomies pc where pc.site_id = ? and pc.taxonomy_id = any (?::bigint[]) order by pc.product_id desc limit ?) as o'
                        .' where true'.sprintf(self::FILED, 'o.id').' order by o.id desc limit ?)';
                    $b = [...$b, $site, self::pgInts(array_values(array_intersect($cats, $filed['ids']))), self::GATHER,
                        $site, self::pgInts(array_values(array_diff($cats, $filed['ids']))), self::GROUP_READ, ...$inGroupBindings, self::GATHER];
                }
            }
            $sql = 'with c as ('.implode(' union ', $parts).')';
        }
        $from = 'c';
        if ($windows > 1 && $own !== null) {
            // a further pass examines many products of which few or none match: the others are left out before they are read
            // (not in the site scan: it would lift the statement's estimated cost past the one JIT compiling starts at)
            [$either, $eitherBindings] = $this->matches($q, $locale, $byWords, $cats);
            $sql .= ", m as (select c.id from c where {$either})";
            $b = [...$b, ...$eitherBindings];
            $from = 'm';
        }

        $sql .= ', v as materialized (select p.id, p.ulid, p.published_at, t.name as title';
        foreach (array_keys($q->words) as $i) {
            if ($byWords) {
                [$cond, $values] = $this->match('x.word', $q, $i);
                $sql .= ", (select min(x.weight) from product_site_words x where x.site_id = ? and x.locale = ? and x.product_id = p.id and {$cond}) as w{$i}";
                $b = [...$b, $site, $locale, ...$values];
            } else {
                $sql .= ", null::smallint as w{$i}";
            }
        }
        if ($cats !== []) {
            $sql .= ', exists (select 1 from product_taxonomies pc where pc.site_id = ? and pc.product_id = p.id and pc.taxonomy_id = any (?::bigint[])) as in_cat';
            $b = [...$b, $site, self::pgInts($cats)];
        } else {
            $sql .= ', false as in_cat';
        }
        $sql .= ' from products p join product_translations t on t.product_id = p.id and t.site_id = ? and t.locale = ?'
            ." where p.site_id = ? and p.id = any (array(select id from {$from})) and p.deleted_at is null and p.status = 'published'"
            // the stock rule is asked of the candidates, not inside the walk: its window stays bounded and pages go on
            .' and (p.published_at is null or p.published_at <= now())'.app(CatalogMode::class)->listedSql().$keyset.($inGather ? sprintf(self::FILED, 'p.id') : '').')';
        $b = [...$b, $site, $locale, $site, ...$keysetBindings, ...($inGather ? $inGroupBindings : [])];

        [$weight, $accent, $accentBindings] = $this->scores($q);
        $sql .= ", r as (select v.id, v.ulid, v.published_at, null::bigint as primary_id, 0 as root_id, {$weight} as weight, {$accent} as accent from v"
            .' where ('.$this->allWords($q).' or v.in_cat))';
        $b = [...$b, ...$accentBindings];
        $order = $walk ? 'r.published_at desc nulls last, r.id desc' : 'r.accent desc, r.weight, r.published_at desc nulls last, r.id desc';
        $sql .= ", ranked as (select r.*, row_number() over (order by {$order}) as rn, count(*) over () as n from r)";

        if ($walk) {
            $sql .= $scan ? self::scanEdge() : self::edge('products', $own === null ? 'c.published_at, c.id' : 'c.n desc');
            $b = $scan ? [...$b, $window, self::GROUP_READ * $windows, $window, $site, $window] : [...$b, $site];
        }
        if ($overview) {
            $sql .= $walk
                ? self::withEdge('select id, ulid, primary_id, root_id, rn, n from ranked where rn <= ?', 'x.rn')
                : ' select id, ulid, primary_id, root_id, rn, n from ranked where rn <= ? order by rn';
            $b[] = self::PER_GROUP;
        } elseif ($walk) {
            $sql .= self::withEdge('select id, ulid, primary_id, root_id, rn, n from ranked order by rn limit ?', 'x.rn');
            $b[] = self::PAGE + 1;
        } else {
            $sql .= ' select id, ulid, primary_id, root_id, rn, n from ranked where rn > coalesce((select k.rn from ranked k where k.ulid = ?), 0) order by rn limit ?';
            $b = [...$b, (string) $after, self::PAGE + 1];
        }

        return $this->groups(DB::select($sql, $b), $walk, $overview, fn (int $rootId): string => self::PRODUCTS, $overview && $filed === null ? null : self::PRODUCTS, window: $window);
    }

    /**
     * SQL: a product of c holds every word typed (the last as a prefix), or is in one of these categories.
     *
     * @param  list<int>  $categories
     * @return array{0: string, 1: list<int|string>}
     */
    private function matches(SearchText $q, string $locale, bool $byWords, array $categories): array
    {
        $site = $this->current->id();
        $either = [];
        $b = [];
        if ($byWords) {
            $all = [];
            foreach (array_keys($q->words) as $i) {
                [$cond, $values] = $this->match('x.word', $q, $i);
                $all[] = "exists (select 1 from product_site_words x where x.site_id = ? and x.locale = ? and x.product_id = c.id and {$cond} offset 0)";
                $b = [...$b, $site, $locale, ...$values];
            }
            $either[] = '('.implode(' and ', $all).')';
        }
        if ($categories !== []) {
            $either[] = 'exists (select 1 from product_taxonomies g where g.site_id = ? and g.product_id = c.id and g.taxonomy_id + 0 = any (?::bigint[]) offset 0)';
            $b = [...$b, $site, self::pgInts($categories)];
        }

        return [implode(' or ', $either), $b];
    }

    /**
     * A category with every one below it, and how many rows of the category pivot they have, counted up to
     * GROUP_READ + 1 (a product filed twice counts twice).
     *
     * @return array{ids: list<int>, count: int, walk: bool}
     */
    private function filedUnder(int $category): array
    {
        $site = $this->current->id();
        $row = (array) DB::selectOne(
            'with s as materialized (select t.id from taxonomies t where t.site_id = ? and (t.id = ? or t.path <@ (select top.path from taxonomies top where top.site_id = ? and top.id = ?)))'
            .' select array(select s.id from s) as ids,'
            .' (select count(*) from (select 1 from product_taxonomies pc where pc.site_id = ? and pc.taxonomy_id = any (array(select s.id from s)) order by pc.site_id, pc.taxonomy_id limit ?) as bounded) as n',
            [$site, $category, $site, $category, $site, self::GROUP_READ + 1],
        );

        return ['ids' => self::intArray($row['ids'] ?? null), 'count' => Cast::int($row['n'] ?? 0), 'walk' => false];
    }

    /**
     * SQL: the walk's window, as one more CTE: how many items it examined and the last of them (its ulid,
     * from $table), so a page can go on past a full window that held few matches.
     *
     * @param  'entries'|'products'  $table
     * @param  literal-string  $last  the window's order from its last item
     */
    private static function edge(string $table, string $last = 'c.published_at, c.id'): string
    {
        return ", edge as (select (select count(*) from c) as examined, (select l.ulid from {$table} l where l.site_id = ?"
            .' and l.id = (select c.id from c order by '.$last.' limit 1)) as last_ulid)';
    }

    /**
     * SQL: edge() for a group looked for among the site's products: the window is full when it holds as many of
     * the group's as it may or as many of the site's were read, and goes on from the last of whichever ended it.
     */
    private static function scanEdge(): string
    {
        return ', edge as (select case when (select count(*) from c) >= ? or (select count(*) from s) >= ? then ? else 0 end as examined, (select l.ulid from products l where l.site_id = ?'
            .' and l.id = case when (select count(*) from c) >= ? then (select c.id from c order by c.published_at, c.id limit 1) else (select s.id from s order by s.published_at, s.id limit 1) end) as last_ulid)';
    }

    /**
     * SQL: the rows read by $select with the walk's window on each, and one row of the window alone when
     * none matched (its item columns null).
     */
    private static function withEdge(string $select, string $order): string
    {
        return " select x.id, x.ulid, x.primary_id, x.root_id, x.rn, x.n, edge.examined, edge.last_ulid from edge left join ({$select}) as x on true order by {$order}";
    }

    /**
     * The rows read, as groups in the order their rows came. A walk whose window was full (EXAMINE items
     * examined) may have older matches: its groups offer "Xem thêm" even with every match shown, going on
     * from the last item examined ($cursor), and the group asked for ($only) comes back without rows when
     * this window held none of its items. A walk that reached the end offers it only for rows held back.
     *
     * @param  array<array-key, mixed>  $rows
     * @param  \Closure(int): string  $key
     * @param  string|null  $only  the group continued (null on the first page)
     * @param  positive-int  $page  rows a continued page shows
     * @param  positive-int  $window  the items a full window holds
     * @return list<SearchGroup>
     */
    private function groups(array $rows, bool $walk, bool $overview, \Closure $key, ?string $only = null, int $page = self::PAGE, int $window = self::EXAMINE): array
    {
        /** @var array<string, array{count: int, hits: list<SearchHit>}> $groups */
        $groups = [];
        $full = false;
        $last = null;
        foreach ($rows as $row) {
            $row = (array) $row;
            if ($walk) {
                $full = Cast::int($row['examined'] ?? 0) >= $window;
                $last = is_string($row['last_ulid'] ?? null) && $row['last_ulid'] !== '' ? $row['last_ulid'] : null;
            }
            if (($row['id'] ?? null) === null) {
                continue;   // the walk's window alone: nothing in it matched
            }
            $group = $key(Cast::int($row['root_id'] ?? 0));
            $groups[$group] ??= ['count' => Cast::int($row['n'] ?? 0), 'hits' => []];
            $primary = $row['primary_id'] ?? null;
            $groups[$group]['hits'][] = new SearchHit(
                Cast::int($row['id']),
                Cast::string($row['ulid'] ?? ''),
                is_numeric($primary) ? (int) $primary : null,
                Cast::int($row['rn'] ?? 0),
            );
        }

        $onward = $walk && $full && $last !== null;
        if ($onward && $only !== null && $groups === []) {
            $groups[$only] = ['count' => 0, 'hits' => []];
        }

        $out = [];
        foreach ($groups as $group => $found) {
            $hits = $found['hits'];
            // rows held back: the next page goes on from the last row shown
            $held = $overview ? $found['count'] > count($hits) : count($hits) > $page;
            if ($held && ! $overview) {
                array_pop($hits);
            }
            $out[] = new SearchGroup((string) $group, $found['count'], $walk, $hits, $held || $onward, $held || ! $onward ? null : $last);
        }

        return $out;
    }

    /**
     * The SQL weight of a row (its worst word's best field, or CATEGORY_WEIGHT through a matched
     * category, whichever is better) and its accent score (how many accented words typed its title holds).
     *
     * @return array{0: string, 1: string, 2: list<string>}
     */
    private function scores(SearchText $q): array
    {
        $columns = array_map(static fn (int $i): string => "v.w{$i}", array_keys($q->words));
        $weight = 'least(case when '.$this->allWords($q).' then greatest('.implode(', ', $columns).') else '.self::NO_WEIGHT.' end,'
            .' case when v.in_cat then '.self::CATEGORY_WEIGHT.' else '.self::NO_WEIGHT.' end)';
        $accent = [];
        $bindings = [];
        foreach ($q->accented as $typed) {
            $accent[] = '(position(? in lower(v.title collate "vi-VN-x-icu")) > 0)::int';
            $bindings[] = $typed;
        }

        return [$weight, $accent === [] ? '0' : '('.implode(' + ', $accent).')', $bindings];
    }

    /** SQL: every word typed matched a stored word of the row. */
    private function allWords(SearchText $q): string
    {
        return implode(' and ', array_map(static fn (int $i): string => "v.w{$i} is not null", array_keys($q->words)));
    }

    /**
     * The condition one word typed puts on a word column: the same word, or for the last word typed
     * any word that starts with it (a range on collation "C", which an index serves under RLS).
     *
     * @param  literal-string  $column
     * @return array{0: literal-string, 1: list<string>}
     */
    private function match(string $column, SearchText $q, int $index): array
    {
        $word = $q->words[$index];
        if ($index === array_key_last($q->words)) {
            return ProductSearchWords::range($column, $word);
        }

        return ["{$column} = ?", [$word]];
    }

    /**
     * A PostgreSQL array value (`{1,2}`) read back as integers.
     *
     * @return list<int>
     */
    private static function intArray(mixed $value): array
    {
        if (! is_string($value) || $value === '{}') {
            return [];
        }

        return array_values(array_map(intval(...), array_filter(explode(',', trim($value, '{}')), is_numeric(...))));
    }

    /** @param list<int> $ids */
    private static function pgInts(array $ids): string
    {
        return '{'.implode(',', $ids).'}';
    }

    /** @param list<string> $values ulids (letters and digits only) */
    private static function pgTexts(array $values): string
    {
        return '{'.implode(',', array_filter($values, static fn (string $v): bool => preg_match('/^[0-9A-Za-z]+$/', $v) === 1)).'}';
    }
}
