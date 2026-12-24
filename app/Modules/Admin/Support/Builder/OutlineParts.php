<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Builder;

use App\Modules\Shared\Support\Cast;

/**
 * The parts of a block listed under its row in «Bố cục» of the page builder (board 27 `outline.kids`): its
 * titles, its text, its video, its lists (with how many items they hold), in the order of its schema. A part
 * is listed whether it is filled in or not; buttons, links, forms and settings are not parts.
 */
final class OutlineParts
{
    /** prop => [its name, its glyph] */
    private const array PARTS = [
        'heading' => ['entries.prop.heading', 'ri-heading'],
        'subheading' => ['entries.prop.subheading', 'ri-heading'],
        'paragraphs' => ['entries.prop.paragraphs', 'ri-align-left'],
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
     * @return list<array{prop: string, label: string, icon: string}>
     */
    public static function of(array $block, array $schema): array
    {
        $props = is_array($block['props'] ?? null) ? $block['props'] : [];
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
}
