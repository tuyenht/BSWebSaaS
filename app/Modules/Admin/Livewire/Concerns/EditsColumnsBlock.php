<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Concerns;

use App\Modules\Admin\Support\Builder\ColumnsParts;
use App\Modules\Shared\Support\Cast;
use App\Modules\Theme\Components\SectionProps;
use Illuminate\Support\Facades\Lang;

/**
 * The actions of the «Bố cục cột» block's property panel (used by EditsBlockList). Its parts are one flat
 * list, each naming its column (ColumnsParts); the order within a column is the order of the list. Every
 * method is an endpoint: the block, the part, the kind and the column are checked here, and a call that
 * names none of this block changes nothing. Removing a part is removeItem().
 */
trait EditsColumnsBlock
{
    /** A new part of this kind at the end of this column; its place in the list, or null when refused. */
    public function addColumnPart(int $index, string $kind, int $col): ?int
    {
        $this->authorizeEditing();
        $block = $this->columnsBlock($index);
        if ($block === null || ! in_array($kind, SectionProps::COLUMNS_KINDS, true) || $col < 1 || $col > $block['cols']) {
            return null;
        }
        $items = ColumnsParts::settle($block['items'], $block['cols'])['items'];
        if (count($items) >= SectionProps::COLUMNS_MAX_ITEMS
            || count(ColumnsParts::view($items, $block['cols'])[$col]) >= SectionProps::COLUMNS_MAX_PARTS) {
            return null;
        }
        $items[] = $this->newColumnPart($kind, (string) $col);
        $this->resetErrorBag('blocks');
        $this->putItems($index, 'items', $items);
        $this->dispatch('bs-toast', text: Cast::string(__('entries.pb.col_added', ['kind' => Cast::string(__('entries.opt_kind_'.$kind))])));

        return count($items) - 1;
    }

    /**
     * One step of a part: `up` or `down` within its column, `left` or `right` to the end of the column
     * beside it. Its new place in the list, or null when it cannot go there.
     */
    public function moveColumnPart(int $index, int $itemIndex, string $way): ?int
    {
        $this->authorizeEditing();
        $block = $this->columnsBlock($index);
        if ($block === null || ! array_key_exists($itemIndex, $block['items']) || ! in_array($way, ['up', 'down', 'left', 'right'], true)) {
            return null;
        }
        $cols = $block['cols'];
        ['items' => $items, 'at' => $at] = ColumnsParts::settle($block['items'], $cols);
        $n = $at[$itemIndex];
        $view = ColumnsParts::view($items, $cols);
        $col = ColumnsParts::columnOf($items[$n], $cols);

        if ($way === 'up' || $way === 'down') {
            $place = (int) array_search($n, $view[$col], true);
            $to = $view[$col][$place + ($way === 'up' ? -1 : 1)] ?? null;
            if ($to === null) {
                return null;
            }
            [$items[$n], $items[$to]] = [$items[$to], $items[$n]];
        } else {
            $target = $col + ($way === 'left' ? -1 : 1);
            if ($target < 1 || $target > $cols || count($view[$target]) >= SectionProps::COLUMNS_MAX_PARTS) {
                return null;
            }
            $part = is_array($items[$n]) ? $items[$n] : [];
            $part['col'] = (string) $target;
            array_splice($items, $n, 1);
            $items[] = $part;
            $to = count($items) - 1;
            $this->dispatch('bs-toast', text: Cast::string(__('entries.pb.col_moved', ['n' => $target])));
        }
        $this->resetErrorBag('blocks');
        $this->putItems($index, 'items', $items);

        return $to;
    }

    /**
     * «Số cột». Fewer columns lose nothing: the parts of the dropped columns take the new last column, after
     * its own, and the member is told; refused when that column would pass its limit.
     */
    public function setColumnCount(int $index, string $cols): void
    {
        $this->authorizeEditing();
        $block = $this->columnsBlock($index);
        if ($block === null || ! in_array($cols, SectionProps::COLUMNS_COUNTS, true) || (int) $cols === $block['cols']) {
            return;
        }
        $new = (int) $cols;
        $items = $block['items'];

        if ($new < $block['cols']) {
            $view = ColumnsParts::view($items, $block['cols']);
            $moved = [];
            $from = [];
            for ($col = $new + 1; $col <= $block['cols']; $col++) {
                if ($view[$col] !== []) {
                    $moved = array_merge($moved, $view[$col]);
                    $from[] = $col;
                }
            }
            if (count($view[$new]) + count($moved) > SectionProps::COLUMNS_MAX_PARTS) {
                return;
            }
            $tail = [];
            foreach ($moved as $n) {
                $part = is_array($items[$n]) ? $items[$n] : [];
                $part['col'] = $cols;
                $tail[] = $part;
                unset($items[$n]);
            }
            $items = [...array_values($items), ...$tail];
            if ($moved !== []) {
                $this->dispatch('bs-toast', text: Cast::string(__('entries.pb.col_merged', ['count' => count($moved), 'from' => implode(', ', $from), 'to' => $new])));
            }
        }

        $props = $block['props'];
        $props['cols'] = $cols;
        $props['items'] = $items;
        $this->resetErrorBag('blocks');
        $this->setBlockProp("{$index}.props", $props);
    }

    /** @return array{props: array<array-key, mixed>, items: list<mixed>, cols: int}|null */
    private function columnsBlock(int $index): ?array
    {
        if (($this->blocks[$index]['type'] ?? null) !== 'columns') {
            return null;
        }
        $props = $this->blocks[$index]['props'] ?? null;
        $props = is_array($props) ? $props : [];

        return [
            'props' => $props,
            'items' => is_array($props['items'] ?? null) ? array_values($props['items']) : [],
            'cols' => ColumnsParts::count($props),
        ];
    }

    /**
     * A part to write over, with starter words in the language of the page.
     *
     * @return array<string, mixed>
     */
    private function newColumnPart(string $kind, string $col): array
    {
        return ['kind' => $kind, 'col' => $col] + match ($kind) {
            'heading' => ['text' => $this->pageWords('entries.pb.col_new_heading'), 'level' => 'h3'],
            'text' => ['text' => $this->pageWords('entries.pb.col_new_text')],
            'button' => ['label' => $this->pageWords('entries.pb.col_new_button'), 'url' => '/lien-he', 'style' => 'solid'],
            'image' => ['image' => null, 'alt' => '', 'url' => ''],
            'icon_box' => ['icon' => 'check', 'title' => $this->pageWords('entries.pb.col_new_box'), 'text' => $this->pageWords('entries.pb.col_new_box_text')],
            'spacer' => ['size' => 'm'],
            default => [],
        };
    }

    /**
     * What a new «Bố cục cột» block starts with: a heading, a text and a button in the first column, a
     * picture to choose in the second.
     *
     * @return list<array<string, mixed>>
     */
    private function newColumnsItems(): array
    {
        return [
            ['text' => $this->pageWords('entries.pb.col_start_heading')] + $this->newColumnPart('heading', '1'),
            ['text' => $this->pageWords('entries.pb.col_start_text')] + $this->newColumnPart('text', '1'),
            ['label' => $this->pageWords('entries.pb.col_start_button')] + $this->newColumnPart('button', '1'),
            $this->newColumnPart('image', '2'),
        ];
    }

    private function pageWords(string $key): string
    {
        $locale = Cast::string(data_get($this, 'locale'));

        return Cast::string(__($key, [], Lang::hasForLocale($key, $locale) ? $locale : null));
    }
}
