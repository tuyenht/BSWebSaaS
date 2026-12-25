<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Routing\SectionResolver;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Entitlement\PlanWrites;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * What the current website's plan takes off the website: the posts and categories of the content sections it
 * does not give (PlanWrites::closedSections()) and, without products, the product categories. Everything is
 * kept as stored and shown again when the plan gives the part back. The products themselves are asked of
 * PlanWrites::productsShown() by the readers that load them (Cms never loads Catalog).
 *
 * A post is hidden by its main category (pivot position 0) alone, the section that covers it or the nearest
 * category above it (SectionResolver): one with no main category, or in a section the plan does not decide,
 * stays, and so does one that is only also filed under a hidden category. A page is never hidden.
 *
 * Every public reader asks here; the admin and the previews of one item do not, and read everything. There is
 * no global scope for that reason. While nothing is hidden (the plans decide nothing, or give everything) no
 * query runs, and a query it is asked to narrow is left as it is. The categories are read once per website for
 * one request or job, in one query however deep the tree (SectionResolver::categoriesIn()), plus one for the
 * product categories of a website without products, only when a category is asked about: under 1 ms for forty
 * categories, 12 to 20 ms for four thousand. Nothing is kept between requests for that reason: a kept list
 * would have to be emptied by every change of a category, a section or a plan, and a stale one shows what the
 * plan hides. A SCOPED binding, so a class kept between Octane requests (a controller and what it
 * holds) asks the container for it at each use, never in its constructor.
 */
final class HiddenSections
{
    /** The key of the section the product list is built on (ProductIndexLink). */
    private const string PRODUCTS = 'products';

    private const string PRODUCT_VOCABULARY = 'product_cat';

    /** @var array<int, array<int, string>> per website id, for this request only: hidden category id => its section */
    private array $held = [];

    /** @var array<int, list<int>> per website id, for this request only: every hidden category (a page asks many times) */
    private array $all = [];

    /** @var array<int, list<int>> per website id, for this request only: the categories whose posts are hidden */
    private array $posts = [];

    public function __construct(
        private readonly PlanWrites $plan,
        private readonly SectionResolver $sections,
        private readonly CurrentSite $current,
    ) {}

    /**
     * Every category no visitor may see: those of the closed sections and, without products, the product ones.
     *
     * @return list<int>
     */
    public function categories(): array
    {
        if (! $this->current->hasId() || $this->closed() === []) {
            return [];
        }

        return $this->all[$this->current->id()] ??= array_values(array_unique([...array_keys($this->held()), ...$this->productCategories()]));
    }

    public function hidesCategory(int $id): bool
    {
        return in_array($id, $this->categories(), true);
    }

    /** Whether the posts whose main category is this one are hidden (a product category hides none). */
    public function hidesPostsOf(int $categoryId): bool
    {
        return in_array($categoryId, $this->postCategories(), true);
    }

    /**
     * Leaves the hidden posts out of a query of entries (`entries`), pages untouched.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>|QueryBuilder  $entries
     */
    public function exceptPosts(Builder|QueryBuilder $entries): void
    {
        $ids = $this->postCategories();
        if ($ids !== []) {
            $entries->whereRaw(self::notHidden('entries'), [$this->current->id(), self::pgInts($ids)]);
        }
    }

    /**
     * exceptPosts() for a hand-written statement: a condition to put after another one (" and not exists …") on
     * the entries table under the alias `e`, with its bindings; both empty while no post is hidden.
     *
     * @return array{0: literal-string, 1: list<int|string>}
     */
    public function postsSql(): array
    {
        $ids = $this->postCategories();

        return $ids === [] ? ['', []] : [' and '.self::notHidden('e'), [$this->current->id(), self::pgInts($ids)]];
    }

    /**
     * postsSql() for a read of a table that only names the entry (a category pivot, the search words, an address):
     * a row of a hidden post takes no place in it; empty while no post is hidden.
     *
     * @param  'c.entry_id'|'p.entry_id'|'w.entry_id'|'routes.entry_id'  $entry  that table's column
     * @return array{0: literal-string, 1: list<int|string>}
     */
    public function filedSql(string $entry): array
    {
        [$shown, $bindings] = $this->postsSql();

        return $shown === '' ? ['', []] : [" and exists (select 1 from entries e where e.site_id = ? and e.id = {$entry}{$shown})", [$this->current->id(), ...$bindings]];
    }

    /**
     * Leaves the hidden categories out of a query that holds their id in $column.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>|QueryBuilder  $query
     * @param  literal-string  $column
     */
    public function exceptCategories(Builder|QueryBuilder $query, string $column = 'taxonomies.id'): void
    {
        $ids = $this->categories();
        if ($ids !== []) {
            $query->whereRaw("{$column} <> all (?::bigint[])", [self::pgInts($ids)]);
        }
    }

    /**
     * exceptCategories() for a hand-written statement.
     *
     * @param  literal-string  $column
     * @return array{0: literal-string, 1: list<string>}
     */
    public function categoriesSql(string $column): array
    {
        $ids = $this->categories();

        return $ids === [] ? ['', []] : [" and {$column} <> all (?::bigint[])", [self::pgInts($ids)]];
    }

    /**
     * What to add to the key of a copy the application keeps of public addresses, so a copy built under one
     * plan never answers for another: '' while nothing is hidden. Reads the plan only, no category.
     */
    public function cacheKey(): string
    {
        $closed = $this->closed();

        return $closed === [] ? '' : ':'.substr(sha1(implode(',', $closed)), 0, 12);
    }

    /** @return list<string> the keys of the sections whose categories are hidden */
    private function closed(): array
    {
        return $this->plan->productsShown() ? $this->plan->closedSections() : [...$this->plan->closedSections(), self::PRODUCTS];
    }

    /**
     * The categories whose posts are hidden; nothing is read for them while every section of posts is given.
     *
     * @return list<int>
     */
    private function postCategories(): array
    {
        if (! $this->current->hasId() || $this->plan->closedSections() === []) {
            return [];
        }

        return $this->posts[$this->current->id()] ??= array_keys(array_filter($this->held(), static fn (string $section): bool => $section !== self::PRODUCTS));
    }

    /**
     * The product categories of a website without products: each stands under the products section, or (a
     * website without that section) nowhere.
     *
     * @return list<int>
     */
    private function productCategories(): array
    {
        return $this->plan->productsShown() ? [] : array_map(
            Cast::int(...),
            array_values(Taxonomy::query()->where('vocabulary', self::PRODUCT_VOCABULARY)->pluck('id')->all()),
        );
    }

    /** @return array<int, string> the categories of the closed sections => the section of each (asked on a website with one) */
    private function held(): array
    {
        $closed = $this->closed();

        return $closed === [] ? [] : $this->held[$this->current->id()] ??= $this->sections->categoriesIn($closed);
    }

    /**
     * The category is compared as an expression (`+ 0`), never searched in the index of (entry, category): with
     * thousands of hidden categories each post examined would set the whole list up again for its own search,
     * while a filter reads the post's few rows and looks each up in one hash of the list (40,000 hidden posts
     * passed over, 2,000 hidden categories: 0.12 s against 1.9 s).
     *
     * @param  'entries'|'e'  $entries  the entries table's name in the statement
     * @return literal-string
     */
    private static function notHidden(string $entries): string
    {
        return "not exists (select 1 from entry_taxonomies as main_cat where main_cat.site_id = ? and main_cat.entry_id = {$entries}.id"
            ." and main_cat.position = 0 and main_cat.taxonomy_id + 0 = any (?::bigint[]) and {$entries}.type = 'post')";
    }

    /** @param  list<int>  $ids */
    private static function pgInts(array $ids): string
    {
        return '{'.implode(',', $ids).'}';
    }
}
