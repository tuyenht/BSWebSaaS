<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Catalog;

/**
 * One version of a product as a save of the product editor writes it (its values by name), and the rule
 * a save asks by before it replaces another person's.
 *
 * A print is one fingerprint per value, so what a form read can be kept with the form and compared with what
 * is stored by the time it saves. The values decide, never a timestamp: a view count, a content mark or a
 * background job changes none of them.
 */
final class ProductVersion
{
    /**
     * Values a save writes only when they were changed in its own form (the others keep what is stored), so
     * a change of one of these alone, like a sale lowering the stock, is nothing the save would replace.
     */
    public const array ONLY_WHEN_CHANGED = ['stock', 'sale_when', 'expires', 'featured', 'bestseller'];

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, string>
     */
    public static function print(array $values): array
    {
        return array_map(static fn (mixed $value): string => md5((string) json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE)), $values);
    }

    /**
     * The values another save changed since the form read them and this save would now replace. One this save
     * would store as it already is replaces nothing.
     *
     * @param  array<string, string>  $stored  what is stored now
     * @param  array<string, string>  $read  what the form read
     * @param  array<string, string>  $mine  what this save would store
     * @param  list<string>  $untouched  of ONLY_WHEN_CHANGED, those the form did not change
     * @return list<string>
     */
    public static function replaced(array $stored, array $read, array $mine, array $untouched): array
    {
        $names = [];
        foreach ($stored as $name => $print) {
            if (! in_array($name, $untouched, true) && $print !== ($read[$name] ?? null) && $print !== ($mine[$name] ?? null)) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * Whether $other holds the same as $stored for each of these values.
     *
     * @param  list<string>  $names
     * @param  array<string, string>  $stored
     * @param  array<string, string>  $other
     */
    public static function same(array $names, array $stored, array $other): bool
    {
        foreach ($names as $name) {
            if (($stored[$name] ?? null) !== ($other[$name] ?? null)) {
                return false;
            }
        }

        return true;
    }
}
