<?php

declare(strict_types=1);

namespace App\Modules\Theme\Components;

/**
 * The items of a block are always a list: every `list` prop of a section's §E7 schema (an item's own
 * lists too), and the block list itself, has the keys 0..n-1 in the order of the items. The forms name
 * an item by its place ("0.props.items.2.title") and the page draws the items in order, so no other
 * key means anything. blocks() and props() renumber (what is read into an editor or stored);
 * ordered() is what the check of a body asks (ValidPageJson). Handles depth like SchemaHtml. Only the
 * keys of lists change: an item, any other prop and a value that is no array stay as they are. Holds
 * no state; no query.
 */
final class BlockLists
{
    /**
     * The blocks as a list, each with its list props renumbered. A block of a type the registry does
     * not know, and anything that is no block, is kept as it is.
     *
     * @param  array<array-key, mixed>  $blocks
     * @return list<mixed>
     */
    public static function blocks(array $blocks): array
    {
        $registry = app(ComponentRegistry::class);
        $list = [];
        foreach ($blocks as $block) {
            $type = is_array($block) ? ($block['type'] ?? null) : null;
            if (is_array($block) && is_string($type) && $registry->has($type) && is_array($block['props'] ?? null)) {
                $block['props'] = self::props($block['props'], $registry->schemaFor($type));
            }
            $list[] = $block;
        }

        return $list;
    }

    /**
     * $props with the items of every list prop, at any depth, renumbered in their order.
     *
     * @param  array<array-key, mixed>  $props
     * @param  array<array-key, mixed>  $schema
     * @return array<array-key, mixed>
     */
    public static function props(array $props, array $schema): array
    {
        foreach (self::listsOf($schema) as $prop => $fields) {
            if (! is_array($props[$prop] ?? null)) {
                continue;
            }
            $items = array_values($props[$prop]);
            foreach ($fields === [] ? [] : $items as $i => $item) {
                if (is_array($item)) {
                    $items[$i] = self::props($item, $fields);
                }
            }
            $props[$prop] = $items;
        }

        return $props;
    }

    /**
     * Whether every list prop, at any depth, already has the keys 0..n-1.
     *
     * @param  array<array-key, mixed>  $props
     * @param  array<array-key, mixed>  $schema
     */
    public static function ordered(array $props, array $schema): bool
    {
        foreach (self::listsOf($schema) as $prop => $fields) {
            $items = $props[$prop] ?? null;
            if (! is_array($items)) {
                continue;
            }
            if (! array_is_list($items)
                || ($fields !== [] && ! array_all($items, static fn (mixed $item): bool => ! is_array($item) || self::ordered($item, $fields)))) {
                return false;
            }
        }

        return true;
    }

    /**
     * The list props a schema declares, each with the fields of its items (none for a list of plain
     * values: `of => ['type' => '<string>']`, the same disambiguation as SchemaImages).
     *
     * @param  array<array-key, mixed>  $schema
     * @return array<array-key, array<array-key, mixed>>
     */
    private static function listsOf(array $schema): array
    {
        $lists = [];
        foreach ($schema as $prop => $spec) {
            if (is_array($spec) && ($spec['type'] ?? null) === 'list') {
                $of = $spec['of'] ?? null;
                $lists[$prop] = is_array($of) && ! is_string($of['type'] ?? null) ? $of : [];
            }
        }

        return $lists;
    }
}
