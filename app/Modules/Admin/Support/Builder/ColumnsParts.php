<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Builder;

use App\Modules\Shared\Support\Cast;
use App\Modules\Theme\Components\SectionProps;

/**
 * The parts of a `columns` block as the builder shows and moves them: one flat list (`items`), each part
 * naming its column, read as the storefront reads it — no column is the first, no kind is text, and a part
 * set past the last column stands at the end of that column, after its own parts.
 */
final class ColumnsParts
{
    /** @param  array<array-key, mixed>  $props */
    public static function count(array $props): int
    {
        return (int) SectionProps::choice($props, 'cols', SectionProps::COLUMNS_COUNTS);
    }

    public static function kind(mixed $item): string
    {
        return SectionProps::choice(is_array($item) ? $item : [], 'kind', SectionProps::COLUMNS_KINDS, 'text');
    }

    /** The column the part is stored in, which may be past the last one. */
    private static function stored(mixed $item): int
    {
        return (int) SectionProps::choice(is_array($item) ? $item : [], 'col', SectionProps::COLUMNS_PLACES);
    }

    /**
     * Each column's parts, as their places in the flat list.
     *
     * @param  array<array-key, mixed>  $items  a list
     * @return array<int, list<int>> by column, 1 to $cols
     */
    public static function view(array $items, int $cols): array
    {
        $view = array_fill(1, $cols, []);
        $past = [];
        foreach (array_values($items) as $n => $item) {
            $col = self::stored($item);
            if ($col > $cols) {
                $past[] = $n;
            } else {
                $view[$col][] = $n;
            }
        }
        $view[$cols] = array_merge($view[$cols], $past);

        return $view;
    }

    /**
     * The list with the parts set past the last column moved to its end and into that column: each column
     * then reads in the order of the list, so parts can be moved. The page draws the same.
     *
     * @param  array<array-key, mixed>  $items  a list
     * @return array{items: list<mixed>, at: array<int, int>} the list, and where each old place went
     */
    public static function settle(array $items, int $cols): array
    {
        $own = [];
        $past = [];
        foreach (array_values($items) as $n => $item) {
            if (self::stored($item) > $cols) {
                $past[$n] = array_replace(is_array($item) ? $item : [], ['col' => (string) $cols]);
            } else {
                $own[$n] = $item;
            }
        }
        $all = $own + $past;

        return ['items' => array_values($all), 'at' => array_flip(array_keys($all))];
    }

    /** The column (1 to $cols) a part stands in. */
    public static function columnOf(mixed $item, int $cols): int
    {
        return min(self::stored($item), $cols);
    }

    /** The line a part is listed with: what it says, or what it holds. */
    public static function summary(mixed $item): string
    {
        $item = is_array($item) ? $item : [];
        $said = static fn (string $key, string $blank): string => ($text = trim(Cast::string($item[$key] ?? ''))) !== ''
            ? mb_substr($text, 0, 40)
            : Cast::string(__($blank));

        return match (self::kind($item)) {
            'heading', 'text' => $said('text', 'entries.pb.col_no_text'),
            'button' => $said('label', 'entries.pb.col_no_text'),
            'icon_box' => $said('title', 'entries.pb.col_no_title'),
            'image' => Cast::string(__(($item['image'] ?? null) !== null ? 'entries.pb.col_picture' : 'entries.pb.col_no_picture')),
            'spacer' => Cast::string(__('entries.opt_size_'.SectionProps::choice($item, 'size', SectionProps::COLUMNS_SIZES, 'm'))),
            default => '',
        };
    }

    public static function glyph(string $kind): string
    {
        return [
            'heading' => 'ri-heading',
            'text' => 'ri-text',
            'button' => 'ri-radio-button',
            'image' => 'ri-image',
            'icon_box' => 'ri-layout-grid',
            'divider' => 'ri-separator',
            'spacer' => 'ri-space',
        ][$kind] ?? 'ri-checkbox-blank';
    }
}
