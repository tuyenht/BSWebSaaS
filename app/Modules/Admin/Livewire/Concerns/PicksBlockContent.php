<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Concerns;

use App\Modules\Admin\Support\Builder\EntryPicker;
use App\Modules\Admin\Support\Builder\FieldGroups;
use App\Modules\Admin\Support\Builder\ProductPicker;
use App\Modules\Admin\Support\Catalog\ProductListQuery;
use App\Modules\Catalog\Models\Product;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Theme\Components\BlockIcons;
use App\Modules\Theme\Components\ComponentRegistry;
use App\Modules\Theme\Components\SectionProps;
use Livewire\Attributes\Locked;

/**
 * The choices a block form offers in place of typed codes (board 27): the hand-picked products of a
 * grid, those of an article grid (with the posts it skips) and the icon of a list item. Used through EditsBlockList, whose write gate, blocks and list
 * helpers it relies on. Order and removal of chosen items are the list's own actions, with the focus kept on the list.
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

    /**
     * What is typed in an article grid's search, by block index.
     *
     * @var array<int|string, mixed>
     */
    public array $entryQuery = [];

    /** The one article grid whose search is open; a product search and it are never both open. */
    #[Locked]
    public ?int $entryOpen = null;

    /** The product search got the focus: its results are listed, with nothing typed the newest products. */
    public function openProductSearch(int $index): void
    {
        $this->authorizeEditing();
        if (($this->blocks[$index]['type'] ?? null) !== 'product_grid') {
            return;
        }
        $typed = array_intersect_key($this->productQuery, [$index => true]);
        $this->closePickSearch();
        $this->productQuery = $typed;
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
            $this->closePickSearch();

            return;
        }
        $this->closePickSearch();
        $this->productQuery = [(int) $key => $value];
        $this->productOpen = (int) $key;
    }

    /** Another block's form is opened, or this one closed: its search goes with it. */
    public function updatedOpenBlock(): void
    {
        $this->closePickSearch();
    }

    /** The article search got the focus: its results are listed, with nothing typed the newest posts. */
    public function openEntrySearch(int $index): void
    {
        $this->authorizeEditing();
        if (($this->blocks[$index]['type'] ?? null) !== 'entry_grid') {
            return;
        }
        $typed = array_intersect_key($this->entryQuery, [$index => true]);
        $this->closePickSearch();
        $this->entryQuery = $typed;
        $this->entryOpen = $index;
    }

    /** Typing in an article grid's search: as updatedProductQuery, for posts. */
    public function updatedEntryQuery(mixed $value, ?string $key = null): void
    {
        if ($key === null && is_array($value)) {
            $key = (string) (array_key_exists($this->entryOpen ?? -1, $value) ? $this->entryOpen : array_key_last($value));
            $value = $value[$key] ?? null;
        }
        if ($key === null || ! ctype_digit($key) || ! is_string($value)) {
            $this->closePickSearch();

            return;
        }
        $this->closePickSearch();
        $this->entryQuery = [(int) $key => $value];
        $this->entryOpen = (int) $key;
    }

    /** ↑ ↓ on a chosen product: the focus goes with the row, on the same arrow or, at the end, the other. */
    public function movePickedProduct(int $index, int $item, int $step): void
    {
        $this->movePicked($index, $item, $step, 'product_grid', 'product_keys', 'pp');
    }

    /** ↑ ↓ on a chosen post. */
    public function movePickedEntry(int $index, int $item, int $step): void
    {
        $this->movePicked($index, $item, $step, 'entry_grid', 'entry_keys', 'ep');
    }

    /** ✕ on a chosen product: the focus goes to the row that took its place, else to the search. */
    public function removePickedProduct(int $index, int $item): void
    {
        $this->removePicked($index, $item, 'product_grid', 'product_keys', 'pp', static fn (): bool => app(ProductPicker::class)->allowed() && app(ProductPicker::class)->shown());
    }

    /** ✕ on a chosen post. */
    public function removePickedEntry(int $index, int $item): void
    {
        $this->removePicked($index, $item, 'entry_grid', 'entry_keys', 'ep', static fn (): bool => app(EntryPicker::class)->allowed());
    }

    private function movePicked(int $index, int $item, int $step, string $type, string $prop, string $prefix): void
    {
        $this->authorizeEditing();
        $list = $this->resolveList($index, $prop);
        $to = $item + $step;
        if ($list === null || ($this->blocks[$index]['type'] ?? null) !== $type || abs($step) !== 1
            || ! array_key_exists($item, $list['items']) || ! array_key_exists($to, $list['items'])) {
            return;
        }

        $this->swapItems($index, $prop, $item, $to);
        $side = $step < 0 ? ($to === 0 ? 'down' : 'up') : ($to === count($list['items']) - 1 ? 'up' : 'down');
        $this->focusPicked("{$prefix}-{$index}-{$to}-{$side}");
    }

    /** @param  \Closure(): bool  $searches  whether the member has the search under the list */
    private function removePicked(int $index, int $item, string $type, string $prop, string $prefix, \Closure $searches): void
    {
        $this->authorizeEditing();
        $list = $this->resolveList($index, $prop);
        if ($list === null || ($this->blocks[$index]['type'] ?? null) !== $type || ! array_key_exists($item, $list['items'])) {
            return;
        }

        $this->removeItem($index, $prop, $item);
        $left = count($list['items']) - 1;
        // without the search (no right to see them, or a plan that shows none) the last row's removal goes to
        // the row above, and the only row's to the list, which says it is empty
        $this->focusPicked(match (true) {
            $item < $left => "{$prefix}-{$index}-{$item}-del",
            $searches() => "{$prefix}-{$index}",
            $left > 0 => "{$prefix}-{$index}-".($item - 1).'-del',
            default => "{$prefix}-{$index}-list",
        });
    }

    /** The blocks changed places: what is typed and open belongs to a position, so it is dropped. */
    private function closePickSearch(): void
    {
        $this->productQuery = [];
        $this->productOpen = null;
        $this->entryQuery = [];
        $this->entryOpen = null;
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
            || preg_match(SectionProps::ULID_PATTERN, $key) !== 1 || ! $picker->allowed() || ! $picker->shown()) {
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

    public function addPickedEntry(int $index, string $key): void
    {
        $this->authorizeEditing();
        $list = $this->resolveList($index, 'entry_keys');
        if ($list === null || ($this->blocks[$index]['type'] ?? null) !== 'entry_grid' || preg_match(SectionProps::ULID_PATTERN, $key) !== 1) {
            return;
        }

        $key = strtoupper($key);
        $items = $list['items'];
        $held = array_map(static fn (mixed $item): string => strtoupper(Cast::string($item)), $items);
        if (in_array($key, $held, true) || ($list['max'] !== null && count($items) >= $list['max']) || ! app(EntryPicker::class)->mayPick($key)) {
            return;
        }

        $this->resetErrorBag('blocks');
        $items[] = $key;
        $this->putItems($index, 'entry_keys', $items);
        $this->focusPicked("ep-{$index}");
    }

    /** «Theo chuyên mục» or «Chọn từng bài» for an article grid; the other source's values stay saved. */
    public function setEntrySource(int $index, string $source): void
    {
        $this->authorizeEditing();
        if (($this->blocks[$index]['type'] ?? null) !== 'entry_grid' || ! in_array($source, SectionProps::ENTRY_SOURCES, true)) {
            return;
        }
        $this->closePickSearch();
        $this->resetErrorBag('blocks');
        $this->putProp($index, 'source', $source);
    }

    /** A switch of «Lọc» or «Gồm cả chuyên mục con»: only one the block has and its present source uses. */
    public function setListFilter(int $index, string $prop, bool $on): void
    {
        $this->authorizeEditing();
        $type = $this->blocks[$index]['type'] ?? null;
        $registry = app(ComponentRegistry::class);
        if (! is_string($type) || ! $registry->has($type)) {
            return;
        }
        $spec = $registry->schemaFor($type)[$prop] ?? null;
        $props = is_array($this->blocks[$index]['props'] ?? null) ? $this->blocks[$index]['props'] : [];
        if (! is_array($spec) || ! FieldGroups::filters($prop, $spec) || FieldGroups::idle($type, $prop, $props)) {
            return;
        }
        $this->resetErrorBag('blocks');
        $this->putProp($index, $prop, $on);
        // a switch with nothing left to say goes away once it is off: the focus takes the first of the group
        if (FieldGroups::idle($type, $prop, [$prop => $on] + $props)) {
            $this->focusPicked("lf-{$index}-featured_only");
        }
    }

    /** − / + on «Bỏ qua mấy … đầu» of a list block. At either end the button pressed goes off, so the focus takes the other. */
    public function stepListOffset(int $index, int $step): void
    {
        $this->authorizeEditing();
        $props = is_array($this->blocks[$index]['props'] ?? null) ? $this->blocks[$index]['props'] : [];
        $type = $this->blocks[$index]['type'] ?? null;
        if (! in_array($type, ['entry_grid', 'product_grid'], true) || abs($step) !== 1 || FieldGroups::idle($type, 'offset', $props)) {
            return;
        }
        $next = max(0, min(SectionProps::LIST_OFFSET_MAX, SectionProps::listOffset($props) + $step));
        $this->resetErrorBag('blocks');
        $this->putProp($index, 'offset', $next);
        if ($next === 0 || $next === SectionProps::LIST_OFFSET_MAX) {
            $this->focusPicked("lo-{$index}-".($next === 0 ? 'more' : 'less'));
        }
    }

    private function putProp(int $index, string $prop, string|int|bool $value): void
    {
        $blocks = $this->blocks;
        $props = is_array($blocks[$index]['props'] ?? null) ? $blocks[$index]['props'] : [];
        $props[$prop] = $value;
        $blocks[$index]['props'] = $props;
        $this->blocks = $blocks;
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
