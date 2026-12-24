<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Concerns;

use App\Modules\Admin\Support\Builder\ProductPicker;
use App\Modules\Admin\Support\Catalog\ProductListQuery;
use App\Modules\Catalog\Models\Product;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Theme\Components\BlockIcons;
use App\Modules\Theme\Components\SectionProps;

/**
 * The choices a block form offers in place of typed codes (board 27): the hand-picked products of a
 * grid and the icon of a list item. Used through EditsBlockList, whose write gate, blocks and list
 * helpers it relies on. Order and removal of chosen products are the list's own actions.
 */
trait PicksBlockContent
{
    /**
     * What is typed in a grid's product search, by block index.
     *
     * @var array<int|string, mixed>
     */
    public array $productQuery = [];

    public function addPickedProduct(int $index, string $key): void
    {
        $this->authorizeEditing();
        $list = $this->resolveList($index, 'product_keys');
        $picker = app(ProductPicker::class);
        if ($list === null || ($this->blocks[$index]['type'] ?? null) !== 'product_grid'
            || preg_match(SectionProps::ULID_PATTERN, $key) !== 1 || ! $picker->allowed()) {
            return;
        }

        $key = strtoupper($key);
        $items = $list['items'];
        $held = array_map(static fn (mixed $item): string => strtoupper(Cast::string($item)), $items);
        if (in_array($key, $held, true) || ($list['max'] !== null && count($items) >= $list['max'])) {
            return;
        }

        $product = Product::query()->where('products.ulid', $key)->where('status', 'published');
        $within = $picker->within();
        if ($within !== null) {
            ProductListQuery::whereMainCategoryIn($product, app(CurrentSite::class)->id(), $within);
        }
        if (! $product->exists()) {
            return;
        }

        $this->resetErrorBag('blocks');
        $items[] = $key;
        $this->putItems($index, 'product_keys', $items);
    }

    public function setBlockIcon(int $index, string $prop, int $itemIndex, string $icon): void
    {
        $this->authorizeEditing();
        $list = $this->resolveList($index, $prop);
        $set = BlockIcons::setFor(Cast::string($this->blocks[$index]['type'] ?? null), $prop);
        if ($list === null || $set === null || ! BlockIcons::allows($set, $icon)) {
            return;
        }
        $item = $list['items'][$itemIndex] ?? null;
        if (! is_array($item)) {
            return;
        }

        $this->resetErrorBag('blocks');
        $items = $list['items'];
        $item['icon'] = $icon;
        $items[$itemIndex] = $item;
        $this->putItems($index, $prop, $items);
    }
}
