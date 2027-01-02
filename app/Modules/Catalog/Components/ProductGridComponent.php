<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Components;

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Support\CatalogMode;
use App\Modules\Catalog\Support\NextPriceChange;
use App\Modules\Catalog\Support\ProductPrice;
use App\Modules\Catalog\Support\ProductsInLanguage;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\PostsInLanguage;
use App\Modules\Media\Services\MediaUrlResolver;
use App\Modules\Shared\Contracts\Component;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Entitlement\PlanWrites;
use App\Modules\Theme\Components\DrawsPickedList;
use App\Modules\Theme\Components\ListDisplay;
use App\Modules\Theme\Components\SectionProps;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * A DATA-BOUND grid of published catalog products, rendered as cards (image / name / summary) on the
 * shared grid section. Auto-scoped to the current site (RLS). Reuses the entry-grid card view — a
 * product card carries the same shape (title / url / image / short outcome) minus the sector badge.
 * URLs come from the STORED product routes, read with the products, so the grid links exactly where
 * the resolver serves (matching the entry grid, no N+1). It holds only the products it can draw in the
 * page's language (ProductsInLanguage).
 *
 * The `overlay` variant shows each product as a photo card with its category over it (the shared
 * card partial); it adds the products' categories and their names to the same batch (two reads).
 * What a card shows of price and stock, and whether a product out of stock is listed, is CatalogMode's
 * answer, resolved per render (this object is registered once and outlives the request).
 *
 * The newest products and a category's can be narrowed (featured, on sale), put in order (by date, by price,
 * the featured ones first, by name in the page's language), have those out of stock last or left out
 * (`out_of_stock`), and started after the first `offset`. "On sale" and "price" are what offer() shows a visitor: on a website that
 * shows no price nothing is on sale, and an order by price is the newest first.
 */
final readonly class ProductGridComponent implements Component, DrawsPickedList
{
    /** Cards display ~480px wide; 640 (next Worker-whitelist width) keeps them crisp on retina. */
    private const int CARD_WIDTH = 640;

    /** The widths a card photo offers through srcset. */
    private const array CARD_SRCSET_WIDTHS = [320, 640, 768, 960, 1280];

    /** Names in the order of the Vietnamese alphabet, as the index on them holds it. */
    private const string NAME_ORDER = 'collate "vi-VN-x-icu"';

    public function __construct(private MediaUrlResolver $media) {}

    public function view(): string
    {
        return 'theme::sections.entry_grid';
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function schema(): array
    {
        // `locale` is server-resolved (the page's language), not author-set → not in the schema.
        return [
            'heading' => ['type' => 'text'],
            'limit' => ['type' => 'int', 'default' => 6, 'min' => ListDisplay::LIMIT_MIN, 'max' => ListDisplay::LIMIT_MAX],
            'variant' => ['type' => 'enum', 'options' => SectionProps::PRODUCT_GRID_VARIANTS, 'default' => 'grid'],
            'source' => ['type' => 'enum', 'options' => SectionProps::PRODUCT_SOURCES, 'default' => 'latest'],
            'sort' => ['type' => 'enum', 'options' => SectionProps::PRODUCT_SORTS, 'default' => 'newest'],
            // The category's ulid (never its id): renaming the category or its path keeps the block right.
            'taxonomy_key' => ['type' => 'text', 'pattern' => SectionProps::ULID_PATTERN],
            // The hand-picked products' ulids, in the order to show them.
            'product_keys' => ['type' => 'list', 'of' => ['type' => 'text', 'pattern' => SectionProps::ULID_PATTERN], 'max' => SectionProps::PRODUCT_PICK_MAX],
            'offset' => ['type' => 'int', 'default' => 0, 'min' => 0, 'max' => SectionProps::LIST_OFFSET_MAX],
            'featured_only' => ['type' => 'bool'],
            'on_sale_only' => ['type' => 'bool'],
            'out_of_stock' => ['type' => 'enum', 'options' => SectionProps::PRODUCT_OUT_OF_STOCK, 'default' => 'show'],
            // What a card shows (ListDisplay::cardParts). No starter value: saved only when ticked.
            'show_image' => ['type' => 'bool'],
            'show_price' => ['type' => 'bool'],
            'show_compare' => ['type' => 'bool'],
            'show_badge' => ['type' => 'bool'],
            'show_stock' => ['type' => 'bool'],
            'description' => ['type' => 'textarea'],
            'view_all_label' => ['type' => 'text'],
            'view_all_url' => ['type' => 'url', 'action' => 'view_all_label'],
        ] + SectionProps::LIST_DISPLAY;
    }

    /**
     * @param  array<string, mixed>  $props  supports: heading, limit, locale
     * @return array<string, mixed>
     */
    public function data(array $props): array
    {
        // Coerce like EntryGridComponent: number inputs hydrate as strings; clamp 1..50 so a
        // careless/forged limit can't issue an unbounded query.
        $rawLimit = $props['limit'] ?? 6;
        $limit = is_numeric($rawLimit) ? min(ListDisplay::LIMIT_MAX, max(ListDisplay::LIMIT_MIN, (int) $rawLimit)) : 6;
        $locale = app(PostsInLanguage::class)->ofPage($props);
        $variant = SectionProps::choice($props, 'variant', SectionProps::PRODUCT_GRID_VARIANTS);

        $source = SectionProps::choice($props, 'source', SectionProps::PRODUCT_SOURCES);
        $keys = $source === 'picked' ? self::keys($props['product_keys'] ?? null) : [];
        // A hand-picked list shows every product on it (at most the pick limit): its length is the count.
        if ($source === 'picked') {
            $limit = max(1, count($keys));
        }

        $category = $source === 'category' ? $this->categoryId($props) : null;
        $byPrice = $source !== 'picked' && self::followsPrices($props);
        // one moment for the whole draw: a sale that starts while the list is read is a change still to come
        $now = CarbonImmutable::now();
        // One row more than shown when the block carries the display group: it tells "view all"
        // there is more, with no COUNT(*). A picked list has no "more".
        $rows = $limit + ($source !== 'picked' && ListDisplay::applies($props) ? 1 : 0);
        $products = $this->products($props, $source, $keys, $category, $locale, $rows, $now)
            // the address of the version shown, in this read
            ->addSelect(['version_path' => SiteRoute::query()->select('path')->whereColumn('routes.product_id', 'products.id')->where('locale', $locale)->limit(1)])
            ->with($variant === 'overlay' ? ['translations', 'images.media', 'taxonomies.translations'] : ['translations', 'images.media'])
            ->when($byPrice, fn (Builder $query) => $query->addSelect(['next_change' => $this->nextChange($source, $category, $now)]))
            ->get();
        if ($byPrice) {
            // a sale of a product outside the list may bring it in: the page is right until the next one
            $next = $products->isEmpty() ? $this->nextChange($source, $category, $now)->toBase()->value('next_change') : $products->first()->getAttribute('next_change');
            app(NextPriceChange::class)->noteMoment(is_string($next) ? $next : null);
        }
        if ($source === 'picked') {
            // The list's own order; a product that is gone, not published or without this language is not in the result.
            $order = array_flip($keys);
            $products = $products->sortBy(fn (Product $product): int => $order[$product->ulid] ?? PHP_INT_MAX)->values();
        }

        $display = ListDisplay::plan($variant === 'overlay' ? 'product-overlay' : 'product', $props, $products->count(), $limit);
        if ($display !== null) {
            $products = $products->take($display['shown']);
        } elseif ($products->count() > $limit) {
            $products = $products->take($limit);
        }

        $parts = ListDisplay::cardParts('product_grid', $props);
        if ($variant === 'overlay') {
            return ['props' => $props, 'items' => $this->cards($products, $locale, $parts, $now), 'variant' => $variant, 'display' => $display, 'cardParts' => $parts];
        }

        $mode = app(CatalogMode::class);
        $items = $products->map(function (Product $product) use ($locale, $mode, $parts, $now): array {
            $translation = $product->translationFor($locale);
            $media = $product->images->first()?->media;
            $image = $media?->storage_key;
            $offer = self::narrowed($mode->offer($product, $now), $product->price, $parts);

            return [
                'title' => $translation !== null ? $translation->name : '',
                'url' => self::address($product, $locale),
                'image' => is_string($image) && $image !== '' ? $this->media->url($image, self::CARD_WIDTH) : '',
                'srcset' => is_string($image) && $image !== '' ? $this->media->srcset($image, self::CARD_SRCSET_WIDTHS, $media->width) : null,
                'short_outcome' => $translation !== null ? ($translation->summary ?? '') : '',
                'sector' => '',
                ...($offer !== null ? ['offer' => $offer] : []),
            ];
        })->all();

        return ['props' => $props, 'items' => $items, 'variant' => $variant, 'display' => $display, 'cardParts' => $parts, 'productList' => true];
    }

    /**
     * What the card shows of the website's offer: the block's ticks only take away. `off` is the running
     * sale's reduction in whole percent, only when the block asks for the badge and the website shows the
     * price before the sale.
     *
     * @param  array{amount: int|null, price: string, was: string, state: 'in'|'out'|null, stock: string}|null  $offer
     * @param  array<string, bool>  $parts
     * @return array{amount: int|null, price: string, was: string, state: 'in'|'out'|null, stock: string, off?: int}|null
     */
    private static function narrowed(?array $offer, ?int $regular, array $parts): ?array
    {
        if ($offer === null) {
            return null;
        }
        if (($parts['show_badge'] ?? false) && $offer['was'] !== '' && $offer['amount'] !== null && $regular !== null && $regular > 0) {
            // half up; a sale that still costs something never reads as 100%
            $off = intdiv(($regular - $offer['amount']) * 200 + $regular, $regular * 2);
            $off = $offer['amount'] > 0 ? min(99, $off) : $off;
            if ($off > 0) {
                $offer['off'] = $off;
            }
        }
        if (! ($parts['show_price'] ?? true)) {
            $offer = ['amount' => null, 'price' => '', 'was' => ''] + $offer;
        }
        if (! ($parts['show_compare'] ?? true)) {
            $offer['was'] = '';
        }
        if (! ($parts['show_stock'] ?? true)) {
            $offer = ['state' => null, 'stock' => ''] + $offer;
        }

        return $offer['price'] === '' && $offer['state'] === null && ! isset($offer['off']) ? null : $offer;
    }

    /**
     * How many products the block draws with these props (its limit at most), for the builder's panel
     * to say what the list is. The ids only, of the same products as data().
     *
     * @param  array<string, mixed>  $props
     */
    public function listCount(array $props, string $locale): int
    {
        $source = SectionProps::choice($props, 'source', SectionProps::PRODUCT_SOURCES);
        $keys = $source === 'picked' ? self::keys($props['product_keys'] ?? null) : [];
        $limit = $source === 'picked' ? max(1, count($keys)) : SectionProps::clampInt($props, 'limit', ListDisplay::LIMIT_MIN, ListDisplay::LIMIT_MAX, 6);
        $query = $this->products($props, $source, $keys, $source === 'category' ? $this->categoryId($props) : null, $locale, $limit, CarbonImmutable::now());

        return count($query->pluck($query->getModel()->getQualifiedKeyName())->all());
    }

    public function pickedKeys(mixed $saved): array
    {
        return self::keys($saved);
    }

    public function drawnLanguages(array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        $rows = $this->published()->whereIn('products.ulid', $keys)
            ->join('product_translations as version', static fn (JoinClause $join) => $join->on('version.product_id', '=', 'products.id')->on('version.site_id', '=', 'products.site_id'))
            ->where('version.name', '<>', '')
            ->whereExists(SiteRoute::query()->selectRaw('1')->whereColumn('routes.product_id', 'products.id')->whereColumn('routes.locale', 'version.locale')->toBase())
            ->toBase()->get(['products.ulid', 'version.locale']);

        $drawn = [];
        foreach ($rows as $row) {
            $drawn[Cast::string($row->ulid ?? null)][] = Cast::string($row->locale ?? null);
        }

        return $drawn;
    }

    /**
     * The picked keys that name a product of this site, published or not and not in the trash, upper case,
     * in the list's order: what a block copied from elsewhere keeps when it is pasted. One query.
     *
     * @return list<string>
     */
    public static function ownKeys(mixed $keys): array
    {
        $keys = self::keys($keys);
        if ($keys === []) {
            return [];
        }

        return array_values(array_intersect($keys, Cast::strings(Product::query()->whereIn('ulid', $keys)->pluck('ulid')->all())));
    }

    /**
     * The valid ulids of a saved list, upper case (as stored), no repeats, at most the pick limit, in order.
     *
     * @return list<string>
     */
    private static function keys(mixed $value): array
    {
        $keys = [];
        foreach (is_array($value) ? $value : [] as $item) {
            if (is_string($item) && preg_match(SectionProps::ULID_PATTERN, $item) === 1) {
                $keys[strtoupper($item)] = true;
            }
        }

        return array_slice(array_keys($keys), 0, SectionProps::PRODUCT_PICK_MAX);
    }

    /**
     * The published products visitors are shown: none on a website whose plan has no products.
     *
     * @return Builder<Product>
     */
    private function published(): Builder
    {
        $query = app(CatalogMode::class)->listed(Product::query())->where('products.status', 'published');

        // as with none published
        return app(PlanWrites::class)->productsShown() ? $query : $query->whereRaw('false');
    }

    /**
     * The first $rows published products of the block's source that have this language, in the block's order, past the
     * ones it skips (a picked list skips none and is put in its own order after the read). All through BelongsToSite,
     * so another site's ulid finds nothing.
     *
     * @param  array<string, mixed>  $props
     * @param  list<string>  $keys
     * @return Builder<Product>
     */
    private function products(array $props, string $source, array $keys, ?int $category, string $locale, int $rows, CarbonImmutable $now): Builder
    {
        $query = $this->published();
        $language = app(ProductsInLanguage::class);

        if ($source === 'picked') {
            $language->among($query, $locale);

            return $query->whereIn('ulid', $keys)->limit($rows);
        }
        $language->only($query, $locale);

        self::inCategory($query, $source, $category);
        if (($props['featured_only'] ?? null) === true) {
            $query->where('products.is_featured', true);
        }

        $soldOut = self::soldOut($props);
        if ($soldOut === 'hide') {
            $query->whereRaw(CatalogMode::IN_SIGHT);
        }

        $offset = SectionProps::listOffset($props);
        $sort = SectionProps::choice($props, 'sort', SectionProps::PRODUCT_SORTS);
        $onSale = ($props['on_sale_only'] ?? null) === true;
        $prices = app(CatalogMode::class)->showsPrice();
        if (! $prices && in_array($sort, SectionProps::PRICE_SORTS, true)) {
            $sort = 'newest';
        }
        if ($onSale) {
            $prices ? $query->whereRaw(...ProductPrice::onSaleSql($now)) : $query->whereRaw('false');
        }

        // what comes one after the other, each in the block's order
        $parts = [$query];
        if ($soldOut === 'last') {
            $parts = self::split($parts, CatalogMode::IN_SIGHT);
        }
        if ($sort === 'featured') {
            $parts = self::split($parts, 'products.is_featured');
        }

        if (count($parts) === 1 && in_array($sort, ['newest', 'oldest'], true)) {
            return self::walked($query, 'products.published_at', $sort === 'oldest' ? 'asc' : 'desc')
                ->when($offset > 0, static fn (Builder $query) => $query->offset($offset))
                ->limit($rows);
        }

        return $this->inParts($parts, $sort, $locale, $onSale, $offset, $rows, $now);
    }

    /**
     * What the block does with products that are out of stock: `show`, `last` or `hide`. Its own choice says nothing
     * for a hand-picked list, on a website that shows no stock, and on one that leaves them out everywhere.
     *
     * @param  array<array-key, mixed>  $props
     */
    public static function soldOut(array $props): string
    {
        $choice = SectionProps::choice($props, 'out_of_stock', SectionProps::PRODUCT_OUT_OF_STOCK);
        if ($choice === 'show' || SectionProps::choice($props, 'source', SectionProps::PRODUCT_SOURCES) === 'picked') {
            return 'show';
        }
        $mode = app(CatalogMode::class);

        return $mode->isBrochure() || $mode->hidesOutOfStock() ? 'show' : $choice;
    }

    /**
     * The id of the category the block names, or null for no category, a malformed key or another site's (one
     * small read through BelongsToSite). Read before the products: how large a category is decides how to read
     * them, and the planner knows that of an id, not of a ulid it has yet to look up.
     *
     * @param  array<string, mixed>  $props
     */
    private function categoryId(array $props): ?int
    {
        $key = $props['taxonomy_key'] ?? null;
        $id = is_string($key) && preg_match(SectionProps::ULID_PATTERN, $key) === 1
            ? Taxonomy::query()->where('ulid', strtoupper($key))->value('id')
            : null;

        return $id === null ? null : Cast::int($id);
    }

    /**
     * Keeps the products of the block's category: nothing without one, not every product under a wrong heading.
     *
     * @param  Builder<Product>  $products
     */
    private static function inCategory(Builder $products, string $source, ?int $category): void
    {
        if ($source !== 'category') {
            return;
        }
        $category === null
            ? $products->whereRaw('false')
            : $products->whereHas('taxonomies', static fn (Builder $query) => $query->whereKey($category));
    }

    /**
     * Each part in two: its products $first holds for, then the others.
     *
     * @param  non-empty-list<Builder<Product>>  $parts
     * @param  literal-string  $first  never null
     * @return non-empty-list<Builder<Product>>
     */
    private static function split(array $parts, string $first): array
    {
        $split = [];
        foreach ($parts as $part) {
            array_push($split, (clone $part)->whereRaw($first), (clone $part)->whereRaw("not {$first}"));
        }

        return $split;
    }

    /**
     * The first rows of the parts put one after the other, each in the order of $sort. Every part, cut to the rows
     * the list can reach, is one read that an index can walk; the parts are then ordered by their place, the value
     * and the id, so the rows skipped are counted over the whole list.
     *
     * One statement, in which a part is read only when those before it leave room. A part that holds nothing, as the
     * products out of stock of most websites, never fills up, so its read would go through every product.
     *
     * @param  non-empty-list<Builder<Product>>  $parts
     * @return Builder<Product>
     */
    private function inParts(array $parts, string $sort, string $locale, bool $onSale, int $offset, int $rows, CarbonImmutable $now): Builder
    {
        $byPrice = in_array($sort, SectionProps::PRICE_SORTS, true);
        $direction = in_array($sort, ['oldest', 'price_asc', 'title'], true) ? 'asc' : 'desc';

        $reach = $offset + $rows;
        [$named, $bindings, $listed] = [[], [], null];
        foreach ($parts as $place => $part) {
            $reads = [];
            foreach ($byPrice ? self::byPrice($part, $onSale, $now) : [[$part, $sort === 'title' ? 'version.name' : 'products.published_at']] as [$read, $value]) {
                if ($sort === 'title') {
                    $read->join('product_translations as version', static fn (JoinClause $join) => $join->on('version.product_id', '=', 'products.id')
                        ->on('version.site_id', '=', 'products.site_id')->where('version.locale', '=', $locale));
                }
                $reads[] = self::walked($read->select(['products.id', "{$value} as sorted_by"])->selectRaw('?::int as place', [$place]), $value, $direction)
                    ->limit($reach)->toBase();
            }
            $placed = self::allOf($reads);
            if ($listed !== null) {
                // says nothing of a row, so it is asked once, before the part is read; and around the part, not among
                // its own conditions, where the workers of a parallel read would be started first
                $placed = DB::query()->fromSub($placed, 'part')
                    ->where(static fn (QueryBuilder $query) => $query->fromSub($listed, 'earlier')->selectRaw('count(*)'), '<', $reach);
            }
            $named[] = "part_{$place} as ({$placed->toSql()})";
            array_push($bindings, ...$placed->getBindings());
            $listed = self::allOf([...($listed === null ? [] : [$listed]), DB::query()->from("part_{$place}")]);
        }

        $value = $sort === 'title' ? 'placed.sorted_by '.self::NAME_ORDER : 'placed.sorted_by';

        return Product::query()->joinSub('with '.implode(', ', $named).' '.$listed->toSql(), 'placed', 'placed.id', '=', 'products.id')
            ->addBinding($bindings, 'join')
            ->orderBy('placed.place')
            // products without a price are last either way
            ->orderByRaw($value.($direction === 'asc' ? ' asc' : ' desc').($byPrice ? ' nulls last' : ''))
            ->orderBy('products.id', $direction)
            ->when($offset > 0, static fn (Builder $query) => $query->offset($offset))
            ->limit($rows);
    }

    /**
     * The rows of every read, as one.
     *
     * @param  non-empty-list<QueryBuilder>  $reads
     */
    private static function allOf(array $reads): QueryBuilder
    {
        $all = array_shift($reads);
        foreach ($reads as $read) {
            $all->unionAll($read);
        }

        return $all;
    }

    /**
     * The products of $query in three reads, each with the column that holds the price a visitor sees: those on sale
     * now, those at their own price and those without one (only the first when the list holds only what is on sale).
     * That price depends on the time, so no index holds it, but one holds each column.
     *
     * @param  Builder<Product>  $query
     * @return non-empty-list<array{0: Builder<Product>, 1: literal-string}>
     */
    private static function byPrice(Builder $query, bool $onSale, CarbonImmutable $now): array
    {
        if ($onSale) {
            return [[$query, 'products.sale_price']];
        }
        [$sale, $bindings] = ProductPrice::onSaleSql($now);

        return [
            [(clone $query)->whereRaw($sale, $bindings), 'products.sale_price'],
            [(clone $query)->whereNotNull('products.price')->whereRaw("not {$sale}", $bindings), 'products.price'],
            [(clone $query)->whereNull('products.price'), 'products.price'],
        ];
    }

    /**
     * A read in the order of one column, ties by id in the same direction: a walk of an index.
     *
     * @param  Builder<Product>  $query
     * @param  literal-string  $column
     * @param  'asc'|'desc'  $direction
     * @return Builder<Product>
     */
    private static function walked(Builder $query, string $column, string $direction): Builder
    {
        return ($column === 'version.name' ? $query->orderByRaw($column.' '.self::NAME_ORDER) : $query->orderBy($column, $direction))
            ->orderBy('products.id', $direction);
    }

    /**
     * Whether which products the block draws changes when a sale starts or ends.
     *
     * @param  array<string, mixed>  $props
     */
    private static function followsPrices(array $props): bool
    {
        return (($props['on_sale_only'] ?? null) === true || in_array($props['sort'] ?? null, SectionProps::PRICE_SORTS, true))
            && app(CatalogMode::class)->showsPrice();
    }

    /**
     * The next moment a sale of the published products the block chooses from (its category's, else the website's)
     * starts (after $now) or ends (at $now or after: a sale holds up to and with its last moment), as `next_change`,
     * null for none. Reads only products that have a sale price, by their index.
     *
     * @return Builder<Product>
     */
    private function nextChange(string $source, ?int $category, CarbonImmutable $now): Builder
    {
        $after = ProductPrice::moment($now);

        return $this->published()
            ->tap(static fn (Builder $query) => self::inCategory($query, $source, $category))
            ->whereNotNull('products.sale_price')
            ->whereColumn('products.sale_price', '<', 'products.price')
            ->where(static fn (Builder $query) => $query->whereRaw('products.sale_starts_at > ?::timestamptz', [$after])->orWhereRaw('products.sale_ends_at >= ?::timestamptz', [$after]))
            ->selectRaw('min(least(case when products.sale_starts_at > ?::timestamptz then products.sale_starts_at end, case when products.sale_ends_at >= ?::timestamptz then products.sale_ends_at end)) as next_change', [$after, $after]);
    }

    /** The public address of the product read with its `version_path`. */
    private static function address(Product $product, string $locale): string
    {
        return app(PostsInLanguage::class)->url(Cast::string($product->getAttribute('version_path')), $locale);
    }

    /**
     * The card shape the shared card partial reads (no id leaves the server).
     *
     * @param  iterable<Product>  $products
     * @param  array<string, bool>  $parts
     * @return list<array{title: string, url: string, image: string, srcset: string|null, icon: string, excerpt: string, date: string, datetime: string, label: string, offer?: array{amount: int|null, price: string, was: string, state: 'in'|'out'|null, stock: string, off?: int}}>
     */
    private function cards(iterable $products, string $locale, array $parts, CarbonImmutable $now): array
    {
        $mode = app(CatalogMode::class);
        $cards = [];
        foreach ($products as $product) {
            $translation = $product->translationFor($locale);
            $media = $product->images->first()?->media;
            $key = $media?->storage_key;
            $category = $product->primaryCategory();
            $offer = self::narrowed($mode->offer($product, $now), $product->price, $parts);

            $cards[] = [
                'title' => $translation !== null ? $translation->name : '',
                'url' => self::address($product, $locale),
                'image' => is_string($key) && $key !== '' ? $this->media->url($key, self::CARD_WIDTH) : '',
                'srcset' => is_string($key) && $key !== '' ? $this->media->srcset($key, self::CARD_SRCSET_WIDTHS, $media->width) : null,
                'icon' => '',
                'excerpt' => $translation !== null ? ($translation->summary ?? '') : '',
                'date' => '',
                'datetime' => '',
                // The category's short card label when it has one, else its name (breadcrumbs and lists keep the name).
                'label' => $category?->translationFor($locale)?->cardLabel() ?? '',
                ...($offer !== null ? ['offer' => $offer] : []),
            ];
        }

        return $cards;
    }
}
