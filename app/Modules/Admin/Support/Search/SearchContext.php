<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Search;

use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\WordRange;
use Illuminate\Support\Facades\DB;

/**
 * One search of one member on the current site: the words, who asks, the site's languages searched,
 * and the plan the content sources share, read once (one statement) and only when a source needs it.
 * Made per call, never kept: nothing of it outlives the request.
 *
 * The plan counts, for every needle, the rows of the word tables that start with it, each counted only
 * up to GATHER + 1 (`count(*) from (… limit ?)`, a range of the primary key): the content sources gather
 * their candidates from the rarest needle, or walk the newest items when even that one is more common
 * than GATHER. It also finds the categories whose own words hold every needle (at most CATEGORY_MAX,
 * with every category below them), whose items match too, as the storefront search does.
 */
final class SearchContext
{
    /** Most word rows of the rarest needle whose items are all ranked (as the storefront search, measured there). */
    public const int GATHER = 1000;

    /** Most items examined per page when even the rarest needle is more common than GATHER. */
    public const int EXAMINE = 1000;

    /**
     * Most items a walk reads per page when it must test each one against the member's rights (a section
     * they may not view, the categories they are limited to). Past it the walk goes on from the last item
     * they may see, or stops when it met none: a member who sees few of many items is never served a
     * read of the whole site.
     */
    public const int SCAN = 5000;

    /** Most categories a search matches by their own words. */
    public const int CATEGORY_MAX = 20;

    /** @var array{entries: list<int>, products: list<int>, categories: list<int>}|null */
    private ?array $plan = null;

    /**
     * @param  list<string>  $locales  the languages searched: the filter's alone, or every language of the site
     * @param  string  $shownLocale  the language a row's title is read in first
     */
    public function __construct(
        public readonly SearchQuery $q,
        public readonly User $user,
        public readonly int $siteId,
        public readonly array $locales,
        public readonly string $shownLocale,
    ) {}

    /**
     * @return array{entries: list<int>, products: list<int>, categories: list<int>}
     */
    public function plan(): array
    {
        return $this->plan ??= $this->readPlan();
    }

    /**
     * Whether the content sources walk instead of gathering: even the rarest needle is too common.
     *
     * @param  list<int>  $counts
     */
    public static function walks(array $counts): bool
    {
        return $counts !== [] && min($counts) > self::GATHER;
    }

    /**
     * The needle the candidates are gathered from (the rarest), by its place in $counts.
     *
     * @param  list<int>  $counts
     */
    public static function rarest(array $counts): int
    {
        if ($counts === []) {
            return 0;
        }

        return (int) array_search(min($counts), $counts, true);
    }

    /**
     * The SQL that counts the word rows of pages and posts starting with $needle, up to GATHER + 1 in each
     * language, with its bindings.
     *
     * @param  list<string>  $locales
     * @return array{0: literal-string, 1: list<int|string>}
     */
    public static function entryWordCount(string $needle, int $siteId, array $locales): array
    {
        [$range, $values] = WordRange::of('word', $needle);
        // one branch per language, in the order of the primary key (site_id, locale, word, entry_id): each stays a
        // range of it, where a bare LIMIT lets the planner read the whole table for a website that fills most of it
        $parts = [];
        $bindings = [];
        foreach ($locales as $locale) {
            $parts[] = "(select count(*) from (select 1 from entry_search_words where site_id = ? and locale = ? and {$range} order by word limit ?) as bounded)";
            $bindings = [...$bindings, $siteId, $locale, ...$values, self::GATHER + 1];
        }

        return [$parts === [] ? '0' : implode(' + ', $parts), $bindings];
    }

    /**
     * @return array{entries: list<int>, products: list<int>, categories: list<int>}
     */
    private function readPlan(): array
    {
        $site = $this->siteId;
        $needles = $this->q->needles;
        $select = [];
        $bindings = [];
        foreach ($needles as $i => $needle) {
            [$range, $values] = WordRange::of('word', $needle);
            [$entries, $entryBindings] = self::entryWordCount($needle, $site, $this->locales);
            $select[] = "{$entries} as e{$i}";
            $bindings = [...$bindings, ...$entryBindings];
            // in the order of its primary key (site_id, word, product_id), for the same reason as entryWordCount()
            $select[] = "(select count(*) from (select 1 from product_search_words where site_id = ? and {$range} order by word limit ?) as bounded) as p{$i}";
            $bindings = [...$bindings, $site, ...$values, self::GATHER + 1];
        }

        // the categories matched by their own words: driven by the first needle, each other one must be there too
        $locales = '{'.implode(',', $this->locales).'}';
        [$first, $values] = WordRange::of('w.word', $needles[0]);
        $matched = "select w.taxonomy_id from taxonomy_search_words w where w.site_id = ? and w.locale = any (?::text[]) and {$first}";
        $catBindings = [$site, $locales, ...$values];
        foreach (array_slice($needles, 1) as $needle) {
            [$also, $more] = WordRange::of('o.word', $needle);
            $matched .= " and exists (select 1 from taxonomy_search_words o where o.site_id = ? and o.locale = any (?::text[]) and o.taxonomy_id = w.taxonomy_id and {$also})";
            $catBindings = [...$catBindings, $site, $locales, ...$more];
        }
        $matched .= ' group by w.taxonomy_id limit ?';
        $catBindings[] = self::CATEGORY_MAX;
        // with every category under them (by the ltree path; one whose path was never written is still itself)
        $select[] = "array(with m as ({$matched}) select s.id from taxonomies s where s.site_id = ? and s.vocabulary in ('post_cat', 'product_cat')"
            .' and (s.id in (select taxonomy_id from m) or s.path <@ any (array(select t.path from taxonomies t where t.site_id = ? and t.id in (select taxonomy_id from m) and t.path is not null)))) as categories';
        $bindings = [...$bindings, ...$catBindings, $site, $site];

        $row = (array) DB::selectOne('select '.implode(', ', $select), $bindings);
        $plan = ['entries' => [], 'products' => [], 'categories' => self::ints($row['categories'] ?? null)];
        foreach (array_keys($needles) as $i) {
            $plan['entries'][] = Cast::int($row["e{$i}"] ?? 0);
            $plan['products'][] = Cast::int($row["p{$i}"] ?? 0);
        }

        return $plan;
    }

    /**
     * A PostgreSQL array value (`{1,2}`) read back as integers.
     *
     * @return list<int>
     */
    public static function ints(mixed $value): array
    {
        if (! is_string($value) || $value === '{}') {
            return [];
        }

        return array_values(array_map(intval(...), array_filter(explode(',', trim($value, '{}')), is_numeric(...))));
    }

    /**
     * A PostgreSQL array value (`{vi,en}`) read back as strings (language codes: letters, digits and dashes).
     *
     * @return list<string>
     */
    public static function codes(mixed $value): array
    {
        if (! is_string($value) || $value === '{}') {
            return [];
        }

        return array_values(array_filter(explode(',', trim($value, '{}')), static fn (string $v): bool => $v !== ''));
    }

    /** @param  list<int>  $ids */
    public static function pgInts(array $ids): string
    {
        return '{'.implode(',', $ids).'}';
    }
}
