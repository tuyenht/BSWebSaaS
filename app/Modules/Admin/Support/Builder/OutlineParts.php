<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Builder;

use App\Modules\Shared\Support\Cast;

/**
 * The parts of a block listed under its row in «Bố cục» of the page builder (board 27 `outline.kids`): its
 * titles, its text, its video, its lists (with how many items they hold), in the order of its schema. A part
 * is listed whether it is filled in or not; buttons, links, forms and settings are not parts.
 * A columns block is listed part by part, each with its column, column after column.
 */
final class OutlineParts
{
    /** prop => [its name, its glyph] */
    private const array PARTS = [
        'heading' => ['entries.prop.heading', 'ri-heading'],
        'subheading' => ['entries.prop.subheading', 'ri-heading'],
        'html' => ['entries.pb.part_html', 'ri-text'],
        'poster' => ['entries.pb.part_poster', 'ri-image'],
        'url' => ['entries.pb.part_url', 'ri-links'],
        'items' => ['entries.pb.part_items', 'ri-list-check'],
        'plans' => ['entries.prop.plans', 'ri-list-check'],
        'steps' => ['entries.prop.steps', 'ri-list-check'],
        'members' => ['entries.prop.members', 'ri-list-check'],
        'logos' => ['entries.pb.part_logos', 'ri-list-check'],
        'images' => ['entries.pb.part_images', 'ri-image'],
    ];

    /**
     * @param  array<array-key, mixed>  $block
     * @param  array<array-key, mixed>  $schema
     * @return list<array{prop: string, label: string, icon: string, item?: int}> `item`: the part's place in the list
     */
    public static function of(array $block, array $schema): array
    {
        $props = is_array($block['props'] ?? null) ? $block['props'] : [];
        if (($block['type'] ?? null) === 'columns') {
            return self::columns($props);
        }
        $parts = [];
        foreach ($schema as $prop => $spec) {
            $prop = (string) $prop;
            if (! isset(self::PARTS[$prop])) {
                continue;
            }
            [$name, $icon] = self::PARTS[$prop];
            $label = Cast::string(__($name));
            if (is_array($spec) && ($spec['type'] ?? null) === 'list' && is_array($props[$prop] ?? null)) {
                $label .= ' ('.count($props[$prop]).')';
            }
            $parts[] = ['prop' => $prop, 'label' => $label, 'icon' => $icon];
        }

        return $parts;
    }

    /**
     * @param  array<array-key, mixed>  $props
     * @return list<array{prop: string, label: string, icon: string, item: int}>
     */
    private static function columns(array $props): array
    {
        $items = is_array($props['items'] ?? null) ? array_values($props['items']) : [];
        $parts = [];
        foreach (ColumnsParts::view($items, ColumnsParts::count($props)) as $col => $places) {
            foreach ($places as $n) {
                $kind = ColumnsParts::kind($items[$n]);
                $parts[] = [
                    'prop' => 'items.'.$n,
                    'label' => Cast::string(__('entries.pb.col_part', ['n' => $col, 'kind' => Cast::string(__('entries.opt_kind_'.$kind))])),
                    'icon' => ColumnsParts::glyph($kind),
                    'item' => $n,
                ];
            }
        }

        return $parts;
    }
}
