<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Builder;

use App\Modules\Catalog\Components\ProductGridComponent;
use App\Modules\Cms\Components\EntryGridComponent;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Theme\Chrome\BranchMap;
use App\Modules\Theme\Components\ListDisplay;
use App\Modules\Theme\Components\SectionProps;

/**
 * How many items the page draws in a list block, asked where the page asks: the block's own items
 * (no query), the website's branches (its settings), or one read of the ids of its posts or products.
 * The builder draws the form of every block each time, so what was read is kept for the request: blocks
 * that name the same category, or the same products, share one read. Bound as scoped.
 */
final class ListCount
{
    /** @var array<string, int|null> the category a block names, per site and language */
    private array $categories = [];

    /** @var array<string, bool> whether a category's sub-categories make tabs */
    private array $tabs = [];

    /** @var array<string, int> */
    private array $counts = [];

    public function __construct(
        private readonly CurrentSite $current,
        private readonly EntryGridComponent $posts,
        private readonly ProductGridComponent $products,
        private readonly BranchMap $branches,
    ) {}

    /** @param  array<string, mixed>  $props */
    public function of(string $type, array $props, string $locale): int
    {
        return match ($type) {
            'entry_grid' => $this->posts($props, $locale),
            'product_grid' => $this->counts[$this->key('products', $locale, $props['source'] ?? null, $props['taxonomy_key'] ?? null, $props['product_keys'] ?? null, $props['limit'] ?? null, $props['offset'] ?? null, $props['sort'] ?? null, $props['featured_only'] ?? null, $props['on_sale_only'] ?? null, $props['out_of_stock'] ?? null)] ??= $this->products->listCount($props, $locale),
            'branches' => $this->branches->count($locale),
            default => ListDisplay::most($type, $props),
        };
    }

    /**
     * Whether the page draws an article grid's tabs (EntryGridComponent::drawsTabs).
     *
     * @param  array<string, mixed>  $props
     */
    public function drawsTabs(array $props, string $locale): bool
    {
        if (! EntryGridComponent::asksForTabs($props)) {
            return false;
        }
        $category = $this->category($props, $locale);

        $offset = SectionProps::listOffset($props);

        return $category !== null && ($this->tabs[$this->key($category, $locale, $offset, $props['has_cover'] ?? null)] ??= $this->posts->tabsIn($category, $locale, $offset, $props));
    }

    /** @param  array<string, mixed>  $props */
    private function posts(array $props, string $locale): int
    {
        if (EntryGridComponent::picked($props)) {
            return $this->counts[$this->key('picked', $locale, $props['entry_keys'] ?? null)] ??= $this->posts->countPicked($props['entry_keys'] ?? null, $locale);
        }
        $category = $this->category($props, $locale);
        if ($category === null) {
            return 0;
        }
        $limit = SectionProps::clampInt($props, 'limit', ListDisplay::LIMIT_MIN, ListDisplay::LIMIT_MAX, 6);

        $offset = SectionProps::listOffset($props);

        return $this->counts[$this->key('posts', $category, $locale, $limit, $offset, EntryGridComponent::includesChildren($props), $props['include_children'] ?? null, $props['has_cover'] ?? null)] ??= $this->posts->countIn($category, $locale, $limit, $offset, $props);
    }

    /** @param  array<string, mixed>  $props */
    private function category(array $props, string $locale): ?int
    {
        $key = $this->key($props['taxonomy_key'] ?? null, $props['taxonomy_slug'] ?? null, $locale);
        if (! array_key_exists($key, $this->categories)) {
            $this->categories[$key] = $this->posts->listCategory($props, $locale);
        }

        return $this->categories[$key];
    }

    private function key(mixed ...$parts): string
    {
        return md5(serialize([$this->current->hasId() ? $this->current->id() : 0, ...$parts]));
    }
}
