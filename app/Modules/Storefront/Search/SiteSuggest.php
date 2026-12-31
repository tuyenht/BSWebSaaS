<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Search;

use App\Modules\Catalog\Support\CatalogMode;
use App\Modules\Catalog\Support\ProductSearchWords;
use App\Modules\Cms\Support\EntryCover;
use App\Modules\Cms\Support\HiddenSections;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\VietnameseFold;
use App\Modules\Storefront\Support\CategoryContent;
use App\Modules\Storefront\Support\ThankYouPages;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Entitlement\PlanWrites;
use Illuminate\Support\Facades\DB;

/**
 * What the suggestions under a search box may show while the visitor types (SearchSuggestions draws
 * them): the categories whose names hold every word typed and that have something to read (the sitemap's
 * rule, CategoryContent), and the newest posts, pages and products
 * whose title (a product's name or code) holds them, ROWS of each at most. The same word tables and
 * rules as the search page (SiteSearch): every word must match a stored word, the last one its start,
 * accents or none; only what a visitor may open (published, not in the Trash, publish time reached,
 * translated in the language, never a form's thank-you page; a category with its page in the language).
 * Only title words (weight 1) count here, never a short description.
 *
 * - The rarest word decides how: when it has at most SiteSearch::GATHER rows, all its items are judged,
 *   else the newest visible items are walked (SiteSearch::EXAMINE at most, posts and pages as one
 *   stream) and the walk stops at the first ROWS that hold every word.
 * - A product whose code starts with what was typed (its letters and digits run together, as the code's
 *   words were stored) comes before the other products; a walk orders the newest ones it saw that way.
 *
 * Four statements at most (the word counts with the categories, the posts and pages, the products), one
 * more while the plan hides posts and every word is over SiteSearch::GATHER. A matched category that is not
 * surely filled (filled) costs one more, after CategoryContent's few small reads (the products section's
 * category, the document sections' categories and the first one of each, whether a product is published):
 * a category without an item of its own and without a description, the root of the products section often. Each
 * naming the site (`site_id = ?`) besides RLS, each bounded; a row brings its title, its stored address
 * and the storage key of its picture (a post's or page's cover, a product's first photo: read with the
 * few rows found, never a query of its own), never an id that leaves the server.
 */
final readonly class SiteSuggest
{
    /** Most rows of each kind (and of the suggestions shown). */
    public const int ROWS = 5;

    /** Most matched categories looked at for the ROWS that have something to read. */
    private const int CANDIDATES = 20;

    public function __construct(
        private CurrentSite $current,
        private ThankYouPages $thankYou,
        private LegalDocumentSection $documents,
    ) {}

    /**
     * @return array{categories: list<int>, entries: list<array{id: int, type: string, title: string, path: string, at: string|null, day: string|null, root: int, image: string}>, products: list<array{id: int, title: string, sku: string, path: string, at: string|null, image: string}>}
     */
    public function find(SearchText $q, string $locale): array
    {
        if (! $q->searchable()) {
            return ['categories' => [], 'entries' => [], 'products' => []];
        }
        $plan = $this->plan($q, $locale);

        return [
            'categories' => $plan['categories'],
            'entries' => $this->entries($q, $locale, $plan['entries'], $plan['hidden']),
            'products' => $this->products($q, $locale, $plan['products']),
        ];
    }

    /**
     * The typed text's letters and digits run together, folded (what a product code starts with), cut
     * like a stored word; '' when shorter than the shortest code ending stored.
     */
    public static function compact(string $text): string
    {
        $compact = mb_substr((string) preg_replace('/[^\p{L}\p{M}\p{N}]+/u', '', VietnameseFold::text($text)), 0, ProductSearchWords::MAX_LENGTH);

        return mb_strlen($compact) >= ProductSearchWords::MIN_SKU_ENDING ? $compact : '';
    }

    /**
     * How many rows each word has in each table (up to GATHER + 1, any weight: an upper bound of its
     * title rows, read from the primary key alone), and the categories matched, in one statement; `hidden`:
     * the website has a section of posts it may not show now (LegalDocumentSection).
     *
     * @return array{entries: list<int>, products: list<int>, categories: list<int>, hidden: bool}
     */
    private function plan(SearchText $q, string $locale): array
    {
        $site = $this->current->id();
        $select = [];
        $b = [];
        // each count in the order of its table's primary key (site_id, locale, word, item), for an exact word and a
        // prefix alike: with a bare LIMIT the planner may scan the table instead, past the other websites' rows
        foreach (['entry_search_words' => ['e', 'entry_id'], 'product_site_words' => ['p', 'product_id']] as $table => [$alias, $item]) {
            foreach (array_keys($q->words) as $i) {
                [$cond, $values] = self::match('word', $q, $i);
                $select[] = "(select count(*) from (select 1 from {$table} where site_id = ? and locale = ? and {$cond} order by word, {$item} limit ?) as bounded) as {$alias}{$i}";
                $b = [...$b, $site, $locale, ...$values, SiteSearch::GATHER + 1];
            }
        }

        // the post and product categories whose own words hold every word typed (driven by the first), with a page in the
        // language: CANDIDATES of them, each as its id when it surely has something to read, else as minus its id. «Surely»
        // is two of the conditions CategoryContent accepts by themselves (an item of its own, a description), so it never
        // disagrees with that rule; the others are asked of it afterwards (filled)
        [$first, $values] = self::match('w.word', $q, 0);
        // none the website's plan hides
        [$named, $namedBindings] = app(HiddenSections::class)->categoriesSql('w.taxonomy_id');
        $cats = 'array(select case when bool_or(tt.public_own_count > 0 or coalesce(tt.description, \'\') ~ \'[^[:space:]]\') then w.taxonomy_id else -w.taxonomy_id end'
            .' from taxonomy_search_words w'
            ." join taxonomies t on t.site_id = ? and t.id = w.taxonomy_id and t.vocabulary in ('post_cat', 'product_cat')"
            .' join taxonomy_translations tt on tt.site_id = ? and tt.taxonomy_id = w.taxonomy_id and tt.locale = ?'
            ." where w.site_id = ? and w.locale = ? and {$first}{$named}";
        $b = [...$b, $site, $site, $locale, $site, $locale, ...$values, ...$namedBindings];
        foreach (array_keys($q->words) as $i) {
            if ($i === 0) {
                continue;
            }
            [$also, $more] = self::match('o.word', $q, $i);
            $cats .= " and exists (select 1 from taxonomy_search_words o where o.site_id = ? and o.locale = ? and o.taxonomy_id = w.taxonomy_id and {$also})";
            $b = [...$b, $site, $locale, ...$more];
        }
        [$open, $openBindings] = $this->documents->openCategory('w.taxonomy_id');
        $cats .= ' and exists (select 1 from routes r where r.site_id = ? and r.locale = ? and r.taxonomy_id = w.taxonomy_id) and '.$open
            .' group by w.taxonomy_id, t.position order by t.position, w.taxonomy_id limit ?) as categories';
        $select[] = $cats;
        [$hidden, $hiddenBindings] = $this->documents->hiddenNow();
        $select[] = "{$hidden} as hidden";
        $b = [...$b, $site, $locale, ...$openBindings, self::CANDIDATES, ...$hiddenBindings];

        $row = (array) DB::selectOne('select '.implode(', ', $select), $b);
        $plan = ['entries' => [], 'products' => [], 'categories' => $this->filled(self::intArray($row['categories'] ?? null), $locale), 'hidden' => (bool) ($row['hidden'] ?? false)];
        foreach (array_keys($q->words) as $i) {
            $plan['entries'][] = Cast::int($row["e{$i}"] ?? 0);
            $plan['products'][] = Cast::int($row["p{$i}"] ?? 0);
        }

        $plan['entries'] = app(SiteSearch::class)->openCounts($q, $locale, $plan['entries']);

        return $plan;
    }

    /**
     * The first ROWS of the candidates that have something to read, in their order. CategoryContent, the sitemap's
     * rule, is asked in one statement, and only about the unsure ones that stand before the ROWS-th sure one: none
     * there, nothing is read. With more than CANDIDATES matches, nearly all of the first ones empty, fewer than ROWS
     * come out although a later match has something to read.
     *
     * @param  list<int>  $candidates  a category's id when it surely has something to read, else minus its id (plan)
     * @return list<int>
     */
    private function filled(array $candidates, string $locale): array
    {
        $unsure = [];
        $sure = 0;
        foreach ($candidates as $candidate) {
            if ($candidate < 0) {
                $unsure[] = -$candidate;
            } elseif (++$sure === self::ROWS) {
                break;
            }
        }
        $read = [];
        if ($unsure !== []) {
            $site = $this->current->id();
            // the rule names the row `taxonomies` and its translation
            [$filled, $filledBindings] = app(CategoryContent::class)->sql('taxonomy_translations', app(SiteLocale::class)->default());
            $rows = DB::select(
                'select taxonomies.id from taxonomies join taxonomy_translations on taxonomy_translations.site_id = ?'
                .' and taxonomy_translations.taxonomy_id = taxonomies.id and taxonomy_translations.locale = ?'
                ." where taxonomies.site_id = ? and taxonomies.id = any (?::bigint[]) and {$filled}",
                [$site, $locale, $site, '{'.implode(',', $unsure).'}', ...$filledBindings],
            );
            foreach ($rows as $row) {
                $read[Cast::int(((array) $row)['id'] ?? 0)] = true;
            }
        }
        $out = [];
        foreach ($candidates as $candidate) {
            if ($candidate > 0 || isset($read[-$candidate])) {
                $out[] = abs($candidate);
            }
        }

        return array_slice($out, 0, self::ROWS);
    }

    /**
     * The newest posts and pages whose title holds every word typed.
     *
     * @param  list<int>  $counts  each word's rows (plan)
     * @param  bool  $hidden  some posts are not to be shown (plan)
     * @return list<array{id: int, type: string, title: string, path: string, at: string|null, day: string|null, root: int, image: string}>
     */
    private function entries(SearchText $q, string $locale, array $counts, bool $hidden): array
    {
        if ($counts === [] || min($counts) === 0) {
            return [];
        }
        $site = $this->current->id();
        $rarest = (int) array_search(min($counts), $counts, true);
        $b = [];
        [$open, $openBindings] = $this->documents->openEntry('e.id');
        // a post the website's plan hides is left out before the walk's limit: it never takes the place of an open one
        [$shown, $shownBindings] = app(HiddenSections::class)->postsSql();
        $walk = $counts[$rarest] > SiteSearch::GATHER;
        if ($walk) {
            // the newest visible posts and pages, as ONE stream in one order (the posts list index read backwards)
            $streams = [];
            // stepping over the posts of a section the website may not show, as SiteSearch walks
            [$out, $outBindings] = $hidden ? [' and '.$open, $openBindings] : ['', []];
            foreach (['post', 'page'] as $type) {
                [$also, $alsoBindings] = $type === 'post' ? [$shown, $shownBindings] : ['', []];
                $streams[] = "(select e.id, e.published_at from entries e where e.site_id = ? and e.type = '{$type}' and e.deleted_at is null and e.status = 'published'"
                    ." and e.published_at <= now(){$out}{$also} order by e.published_at desc nulls last, e.id desc limit ?)";
                $b = [...$b, $site, ...$outBindings, ...$alsoBindings, SiteSearch::EXAMINE];
            }
            $source = '(select s.id, s.published_at from ('.implode(' union all ', $streams).') as s order by s.published_at desc nulls last, s.id desc limit ?) as c';
            $b[] = SiteSearch::EXAMINE;
            $order = 'c.published_at desc nulls last, c.id desc';
        } else {
            [$cond, $values] = self::match('w.word', $q, $rarest);
            [$filed, $filedBindings] = app(HiddenSections::class)->filedSql('w.entry_id');
            $source = "(select distinct w.entry_id as id from entry_search_words w where w.site_id = ? and w.locale = ? and {$cond} and w.weight = 1{$filed}) as c";
            $b = [...$b, $site, $locale, ...$values, ...$filedBindings];
            $order = 'e.published_at desc nulls last, e.id desc';
        }

        [$kept, $keptBindings] = $walk ? ['', []] : [$shown, $shownBindings];
        $inner = 'select e.id, e.type, e.published_at, '.EntryCover::valueSql('e')." as image, e.meta->>'display_date' as shown_day, t.title from {$source} join entries e on e.site_id = ? and e.id = c.id"
            ." join entry_translations t on t.entry_id = e.id and t.site_id = ? and t.locale = ? and t.status = 'published'"
            ." where e.deleted_at is null and e.status = 'published' and e.type in ('page', 'post')"
            .' and (e.published_at is null or e.published_at <= now()) and e.ulid::text <> all (?::text[]) and '.$open.$kept;
        $b = [...$b, $site, $site, $locale, self::pgTexts($this->thankYou->all()), ...$openBindings, ...$keptBindings];
        foreach (array_keys($q->words) as $i) {
            [$cond, $values] = self::match('x.word', $q, $i);
            $inner .= " and exists (select 1 from entry_search_words x where x.site_id = ? and x.locale = ? and x.entry_id = e.id and x.weight = 1 and {$cond})";
            $b = [...$b, $site, $locale, ...$values];
        }
        $inner .= " order by {$order} limit ?";
        $b[] = self::ROWS;

        // for the few rows found: the address and the level-1 post category of the main category (the group)
        // (a level-1 category the website's plan hides, or of a documents section that is off, is no group: the post is in the rest)
        [$rootShown, $rootBindings] = app(HiddenSections::class)->categoriesSql('root.id');
        [$rootOpen, $rootOpenBindings] = $this->documents->openCategory('root.id');
        $sql = 'select x.id, x.type, x.published_at, x.shown_day, x.title, x.image, (select r.path from routes r where r.site_id = ? and r.locale = ? and r.entry_id = x.id order by r.id limit 1) as path,'
            ." coalesce(root.id, 0) as root_id from ({$inner}) as x"
            .' left join lateral (select p.taxonomy_id from entry_taxonomies p where p.site_id = ? and p.entry_id = x.id and p.position = 0 order by p.id limit 1) as main on true'
            .' left join taxonomies pt on pt.site_id = ? and pt.id = main.taxonomy_id'
            ." left join taxonomies root on root.site_id = ? and root.id = coalesce(nullif(split_part(pt.path::text, '.', 1), '')::bigint, case when pt.parent_id is null then pt.id end) and root.vocabulary = 'post_cat'{$rootShown} and {$rootOpen}"
            .' order by x.published_at desc nulls last, x.id desc';
        $b = [$site, $locale, ...$b, $site, $site, $site, ...$rootBindings, ...$rootOpenBindings];

        $out = [];
        foreach (DB::select($sql, $b) as $row) {
            $row = (array) $row;
            $path = Cast::stringOrNull($row['path'] ?? null);
            if ($path === null) {
                continue;   // no address in the language: nothing to open
            }
            $out[] = [
                'id' => Cast::int($row['id'] ?? 0),
                'type' => Cast::string($row['type'] ?? ''),
                'title' => Cast::string($row['title'] ?? ''),
                'path' => $path,
                'at' => Cast::stringOrNull($row['published_at'] ?? null),
                // the day the post shows as published (DisplayDate), null for the real one
                'day' => Cast::stringOrNull($row['shown_day'] ?? null),
                'root' => Cast::int($row['root_id'] ?? 0),
                'image' => Cast::string($row['image'] ?? ''),
            ];
        }

        return $out;
    }

    /**
     * The products whose name or code holds every word typed: those whose code starts with what was
     * typed first, then the newest.
     *
     * @param  list<int>  $counts  each word's rows (plan)
     * @return list<array{id: int, title: string, sku: string, path: string, at: string|null, image: string}>
     */
    private function products(SearchText $q, string $locale, array $counts): array
    {
        if ($counts === [] || min($counts) === 0 || ! app(PlanWrites::class)->productsShown()) {
            return [];
        }
        $site = $this->current->id();
        $rarest = (int) array_search(min($counts), $counts, true);
        $compact = self::compact($q->text);
        $b = [];
        if ($counts[$rarest] > SiteSearch::GATHER) {
            // the newest visible products (the products list index), the code rows only among them
            $source = "(select p.id, p.published_at from products p where p.site_id = ? and p.status = 'published' and p.deleted_at is null"
                .' and p.published_at <= now() order by p.published_at desc, p.id desc limit ?) as c';
            $b = [...$b, $site, SiteSearch::EXAMINE];
            $newest = 'c.published_at desc, c.id desc';
        } else {
            [$cond, $values] = self::match('w.word', $q, $rarest);
            $source = "(select distinct w.product_id as id from product_site_words w where w.site_id = ? and w.locale = ? and {$cond} and w.weight = 1) as c";
            $b = [...$b, $site, $locale, ...$values];
            $newest = 'p.published_at desc nulls last, p.id desc';
        }
        // a code that starts with what was typed first (its letters and digits; SearchSuggestions folds accents too)
        $order = $compact === '' ? $newest : "starts_with(regexp_replace(lower(coalesce(p.sku, '')), '[^[:alnum:]]+', '', 'g'), ?) desc, {$newest}";

        // the first photo of the gallery (the product_images index in its order), not in the media trash
        $sql = 'select p.id, p.published_at, p.sku, t.name, (select r.path from routes r where r.site_id = ? and r.locale = ? and r.product_id = p.id order by r.id limit 1) as path,'
            .' (select m.storage_key from product_images i join media m on m.site_id = ? and m.id = i.media_id and m.deleted_at is null'
            .' where i.site_id = ? and i.product_id = p.id order by i.position, i.id limit 1) as image'
            ." from {$source}"
            .' join products p on p.site_id = ? and p.id = c.id'
            .' join product_translations t on t.product_id = p.id and t.site_id = ? and t.locale = ?'
            ." where p.deleted_at is null and p.status = 'published' and (p.published_at is null or p.published_at <= now())"
            .app(CatalogMode::class)->listedSql();
        $b = [$site, $locale, $site, $site, ...$b, $site, $site, $locale];
        foreach (array_keys($q->words) as $i) {
            [$cond, $values] = self::match('x.word', $q, $i);
            $sql .= " and exists (select 1 from product_site_words x where x.site_id = ? and x.locale = ? and x.product_id = p.id and x.weight = 1 and {$cond})";
            $b = [...$b, $site, $locale, ...$values];
        }
        $sql .= " order by {$order} limit ?";
        if ($compact !== '') {
            $b[] = $compact;
        }
        $b[] = self::ROWS;

        $out = [];
        foreach (DB::select($sql, $b) as $row) {
            $row = (array) $row;
            $path = Cast::stringOrNull($row['path'] ?? null);
            if ($path === null) {
                continue;
            }
            $out[] = [
                'id' => Cast::int($row['id'] ?? 0),
                'title' => Cast::string($row['name'] ?? ''),
                'sku' => trim(Cast::string($row['sku'] ?? '')),
                'path' => $path,
                'at' => Cast::stringOrNull($row['published_at'] ?? null),
                'image' => Cast::string($row['image'] ?? ''),
            ];
        }

        return $out;
    }

    /**
     * The condition one word typed puts on a word column: the same word, or for the last word typed
     * any word that starts with it (a range on collation "C", which an index serves under RLS).
     *
     * @param  literal-string  $column
     * @return array{0: literal-string, 1: list<string>}
     */
    private static function match(string $column, SearchText $q, int $index): array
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

    /** @param list<string> $values ulids (letters and digits only) */
    private static function pgTexts(array $values): string
    {
        return '{'.implode(',', array_filter($values, static fn (string $v): bool => preg_match('/^[0-9A-Za-z]+$/', $v) === 1)).'}';
    }
}
