<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Components;

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Support\CatalogMode;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Media\Services\MediaUrlResolver;
use App\Modules\Shared\Contracts\Component;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Entitlement\PlanWrites;
use App\Modules\Theme\Components\DrawsPickedList;
use App\Modules\Theme\Components\ListDisplay;
use App\Modules\Theme\Components\SectionProps;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * A DATA-BOUND grid of published catalog products, rendered as cards (image / name / summary) on the
 * shared grid section. Auto-scoped to the current site (RLS). Reuses the entry-grid card view — a
 * product card carries the same shape (title / url / image / short outcome) minus the sector badge.
 * URLs come from the STORED product routes in ONE batched lookup, so the grid links exactly where
 * the resolver serves (matching the entry grid, no N+1).
 *
 * The `overlay` variant shows each product as a photo card with its category over it (the shared
 * card partial); it adds the products' categories and their names to the same batch (two reads).
 * What a card shows of price and stock, and whether a product out of stock is listed, is CatalogMode's
 * answer, resolved per render (this object is registered once and outlives the request).
 */
final readonly class ProductGridComponent implements Component, DrawsPickedList
{
    /** Cards display ~480px wide; 640 (next Worker-whitelist width) keeps them crisp on retina. */
    private const int CARD_WIDTH = 640;

    /** The widths a card photo offers through srcset. */
    private const array CARD_SRCSET_WIDTHS = [320, 640, 768, 960, 1280];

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
        // `locale` is server-resolved (site default), not author-set → not in the schema.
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
        $locale = is_string($props['locale'] ?? null) ? $props['locale'] : 'vi';
        $variant = SectionProps::choice($props, 'variant', SectionProps::PRODUCT_GRID_VARIANTS);

        $source = SectionProps::choice($props, 'source', SectionProps::PRODUCT_SOURCES);
        $keys = $source === 'picked' ? self::keys($props['product_keys'] ?? null) : [];
        // A hand-picked list shows every product on it (at most the pick limit): its length is the count.
        if ($source === 'picked') {
            $limit = max(1, count($keys));
        }

        $products = $this->products($props, $source, $keys)
            ->with($variant === 'overlay' ? ['translations', 'images.media', 'taxonomies.translations'] : ['translations', 'images.media'])
            // One row more than shown when the block carries the display group: it tells "view all"
            // there is more, with no COUNT(*). A picked list has no "more".
            ->limit($limit + ($source !== 'picked' && ListDisplay::applies($props) ? 1 : 0))
            ->get();
        if ($source === 'picked') {
            // The list's own order; a product that is gone or not published is not in the result.
            $order = array_flip($keys);
            $products = $products->sortBy(fn (Product $product): int => $order[$product->ulid] ?? PHP_INT_MAX)->values();
        }

        $display = ListDisplay::plan($variant === 'overlay' ? 'product-overlay' : 'product', $props, $products->count(), $limit);
        if ($display !== null) {
            $products = $products->take($display['shown']);
        } elseif ($products->count() > $limit) {
            $products = $products->take($limit);
        }

        // Stored routes in one batched lookup (no N+1) — the grid links exactly where the resolver serves.
        $paths = SiteRoute::query()
            ->whereIn('product_id', $products->pluck('id'))
            ->where('locale', $locale)
            ->pluck('path', 'product_id');

        $parts = ListDisplay::cardParts('product_grid', $props);
        if ($variant === 'overlay') {
            return ['props' => $props, 'items' => $this->cards($products, $locale, $paths, $parts), 'variant' => $variant, 'display' => $display, 'cardParts' => $parts];
        }

        $mode = app(CatalogMode::class);
        $items = $products->map(function (Product $product) use ($locale, $paths, $mode, $parts): array {
            $translation = $product->translationFor($locale);
            $media = $product->images->first()?->media;
            $image = $media?->storage_key;
            $path = $paths->get($product->id);
            $offer = self::narrowed($mode->offer($product), $product->price, $parts);

            return [
                'title' => $translation !== null ? $translation->name : '',
                'url' => is_string($path) ? $path : '',
                'image' => is_string($image) && $image !== '' ? $this->media->url($image, self::CARD_WIDTH) : '',
                'srcset' => is_string($image) && $image !== '' ? $this->media->srcset($image, self::CARD_SRCSET_WIDTHS, $media->width) : null,
                'short_outcome' => $translation !== null ? ($translation->summary ?? '') : '',
                'sector' => '',
                ...($offer !== null ? ['offer' => $offer] : []),
            ];
        })->all();

        return ['props' => $props, 'items' => $items, 'variant' => $variant, 'display' => $display, 'cardParts' => $parts];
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
    public function listCount(array $props): int
    {
        $source = SectionProps::choice($props, 'source', SectionProps::PRODUCT_SOURCES);
        $keys = $source === 'picked' ? self::keys($props['product_keys'] ?? null) : [];
        $limit = $source === 'picked' ? max(1, count($keys)) : SectionProps::clampInt($props, 'limit', ListDisplay::LIMIT_MIN, ListDisplay::LIMIT_MAX, 6);
        $query = $this->products($props, $source, $keys);

        return count($query->limit($limit)->pluck($query->getModel()->getQualifiedKeyName())->all());
    }

    public function pickedKeys(mixed $saved): array
    {
        return self::keys($saved);
    }

    public function drawnKeys(array $keys): array
    {
        return $keys === [] ? [] : Cast::strings($this->products([], 'picked', $keys)->pluck('ulid')->all());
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
     * The published products of the block's source, in the block's order (a picked list is put in
     * its own order after the read). All through BelongsToSite, so another site's ulid finds nothing.
     *
     * @param  array<string, mixed>  $props
     * @param  list<string>  $keys
     * @return Builder<Product>
     */
    private function products(array $props, string $source, array $keys): Builder
    {
        $query = app(CatalogMode::class)->listed(Product::query())->where('status', 'published');
        if (! app(PlanWrites::class)->productsShown()) {
            return $query->whereRaw('false');   // the website's plan has no products: as with none published
        }

        if ($source === 'picked') {
            return $query->whereIn('ulid', $keys);
        }

        if ($source === 'category') {
            $key = $props['taxonomy_key'] ?? null;
            $key = is_string($key) && preg_match(SectionProps::ULID_PATTERN, $key) === 1 ? strtoupper($key) : null;
            // No (or a malformed) category: nothing, not the newest products under a wrong heading.
            $query = $key === null ? $query->whereRaw('false') : $query->whereHas('taxonomies', fn (Builder $category) => $category->where('taxonomies.ulid', $key));
        }

        return SectionProps::choice($props, 'sort', SectionProps::PRODUCT_SORTS) === 'oldest'
            ? $query->orderBy('published_at')->orderBy('id')
            : $query->orderByDesc('published_at')->orderByDesc('id');
    }

    /**
     * The card shape the shared card partial reads (no id leaves the server).
     *
     * @param  iterable<Product>  $products
     * @param  Collection<int|string, mixed>  $paths
     * @param  array<string, bool>  $parts
     * @return list<array{title: string, url: string, image: string, srcset: string|null, icon: string, excerpt: string, date: string, datetime: string, label: string, offer?: array{amount: int|null, price: string, was: string, state: 'in'|'out'|null, stock: string, off?: int}}>
     */
    private function cards(iterable $products, string $locale, Collection $paths, array $parts): array
    {
        $mode = app(CatalogMode::class);
        $cards = [];
        foreach ($products as $product) {
            $translation = $product->translationFor($locale);
            $media = $product->images->first()?->media;
            $key = $media?->storage_key;
            $path = $paths->get($product->id);
            $category = $product->primaryCategory();
            $offer = self::narrowed($mode->offer($product), $product->price, $parts);

            $cards[] = [
                'title' => $translation !== null ? $translation->name : '',
                'url' => is_string($path) ? $path : '',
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
