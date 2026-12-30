<?php

declare(strict_types=1);

namespace App\Modules\Theme\Components;

use App\Modules\Shared\Support\Cast;

/**
 * The fields one item of a list uses. A list whose items are of several kinds names them in its schema:
 * `uses => [the field that holds the kind, [kind => its fields]]`. A field that belongs to other kinds only
 * is never drawn for this item, so a reader of what the page says leaves it out; the stored value stays.
 */
final class ItemFields
{
    /**
     * @param  array<array-key, mixed>  $list  the list's own spec, with `of` a map of fields
     * @param  array<array-key, mixed>  $item
     * @return array<array-key, mixed> the specs of the fields the item uses
     */
    public static function of(array $list, array $item): array
    {
        $fields = is_array($list['of'] ?? null) ? $list['of'] : [];
        $uses = is_array($list['uses'] ?? null) ? $list['uses'] : [];
        $field = $uses[0] ?? null;
        $kinds = $uses[1] ?? null;
        if (! is_string($field) || ! is_array($kinds)) {
            return $fields;
        }
        $kind = $item[$field] ?? null;
        // an unset or unknown kind is drawn as the default one
        if (! is_string($kind) || ! isset($kinds[$kind])) {
            $kind = is_array($fields[$field] ?? null) ? Cast::string($fields[$field]['default'] ?? '') : '';
        }
        $own = is_array($kinds[$kind] ?? null) ? $kinds[$kind] : [];
        $ofKinds = array_merge(...array_values(array_filter($kinds, is_array(...))));

        return array_filter(
            $fields,
            static fn (int|string $name): bool => in_array($name, $own, true) || ! in_array($name, $ofKinds, true),
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * The props of a block without the values its items do not use, for a reader that walks the values
     * without the schema.
     *
     * @param  array<array-key, mixed>  $schema  the block's own
     * @param  array<array-key, mixed>  $props
     * @return array<array-key, mixed>
     */
    public static function used(array $schema, array $props): array
    {
        foreach ($schema as $key => $spec) {
            if (! is_array($spec) || ! isset($spec['uses']) || ! is_array($spec['of'] ?? null) || ! is_array($props[$key] ?? null)) {
                continue;
            }
            $props[$key] = array_map(static function (mixed $item) use ($spec): mixed {
                if (! is_array($item)) {
                    return $item;
                }
                $unused = array_keys(array_diff_key($spec['of'], self::of($spec, $item)));

                return array_diff_key($item, array_flip([...$unused, ...array_map(static fn (int|string $name): string => $name.ButtonLink::SUFFIX, $unused)]));
            }, $props[$key]);
        }

        return $props;
    }
}
