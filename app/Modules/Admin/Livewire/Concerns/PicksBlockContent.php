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
use Livewire\Attributes\Locked;

/**
 * The choices a block form offers in place of typed codes (board 27): the hand-picked products of a
 * grid and the icon of a list item. Used through EditsBlockList, whose write gate, blocks and list
 * helpers it relies on. Order and removal of chosen products are the list's own actions, with the focus kept on the list.
 */
trait PicksBlockContent
{
    /**
     * What is typed in a grid's product search, by block index.
     *
     * @var array<int|string, mixed>
     */
    public array $productQuery = [];

    /** The one grid whose product search is open: only it searches when the screen is drawn. */
    #[Locked]
    public ?int $productOpen = null;

    /** The product search got the focus: its results are listed, with nothing typed the newest products. */
    public function openProductSearch(int $index): void
    {
        $this->authorizeEditing();
        if (($this->blocks[$index]['type'] ?? null) !== 'product_grid') {
            return;
        }
        $this->productQuery = array_intersect_key($this->productQuery, [$index => true]);
        $this->productOpen = $index;
    }

    /**
     * Typing in a grid's search opens it and drops what was typed in any other. The browser sends the
     * whole list, with no key, when the grid is the first block (`['x']` in place of `[]`): the words are
     * then those of the search that got the focus.
     */
    public function updatedProductQuery(mixed $value, ?string $key = null): void
    {
        if ($key === null && is_array($value)) {
            $key = (string) (array_key_exists($this->productOpen ?? -1, $value) ? $this->productOpen : array_key_last($value));
            $value = $value[$key] ?? null;
        }
        if ($key === null || ! ctype_digit($key) || ! is_string($value)) {
            $this->closeProductSearch();

            return;
        }
        $this->productQuery = [(int) $key => $value];
        $this->productOpen = (int) $key;
    }

    /** Another block's form is opened, or this one closed: its search goes with it. */
    public function updatedOpenBlock(): void
    {
        $this->closeProductSearch();
    }

    /** ↑ ↓ on a chosen product: the focus goes with the row, on the same arrow or, at the end, the other. */
    public function movePickedProduct(int $index, int $item, int $step): void
    {
        $this->authorizeEditing();
        $list = $this->resolveList($index, 'product_keys');
        $to = $item + $step;
        if ($list === null || ($this->blocks[$index]['type'] ?? null) !== 'product_grid' || abs($step) !== 1
            || ! array_key_exists($item, $list['items']) || ! array_key_exists($to, $list['items'])) {
            return;
        }

        $this->swapItems($index, 'product_keys', $item, $to);
        $side = $step < 0 ? ($to === 0 ? 'down' : 'up') : ($to === count($list['items']) - 1 ? 'up' : 'down');
        $this->focusPicked("pp-{$index}-{$to}-{$side}");
    }

    /** ✕ on a chosen product: the focus goes to the row that took its place, else to the search. */
    public function removePickedProduct(int $index, int $item): void
    {
        $this->authorizeEditing();
        $list = $this->resolveList($index, 'product_keys');
        if ($list === null || ($this->blocks[$index]['type'] ?? null) !== 'product_grid' || ! array_key_exists($item, $list['items'])) {
            return;
        }

        $this->removeItem($index, 'product_keys', $item);
        $left = count($list['items']) - 1;
        // without the search (no right to see products) the last row's removal goes to the row above
        $this->focusPicked($item < $left ? "pp-{$index}-{$item}-del" : (app(ProductPicker::class)->allowed() ? "pp-{$index}" : "pp-{$index}-".($item - 1).'-del'));
    }

    /** The blocks changed places: what is typed and open belongs to a position, so it is dropped. */
    private function closeProductSearch(): void
    {
        $this->productQuery = [];
        $this->productOpen = null;
    }

    /** The builder's panel prefixes its ids with `pb-`; the one on screen takes the focus. */
    private function focusPicked(string $id): void
    {
        $this->js('setTimeout(() => '.json_encode(['pb-'.$id, $id]).'.map((i) => document.getElementById(i)).find((el) => el && el.getClientRects().length > 0)?.focus(), 30)');
    }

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
        $this->focusPicked("pp-{$index}");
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
