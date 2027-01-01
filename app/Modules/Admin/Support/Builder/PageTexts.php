<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Builder;

use App\Modules\Theme\Components\SectionProps;

/**
 * Which fields of a block are plain words a member may type on the page itself in «Trình dựng»
 * (board 27, .pb3-ie), from the blocks' own schemas: `heading`, `items.*.title`.
 * Only `text` and `textarea` fields that visitors read as they are written: formatted text, links,
 * numbers and their units, codes (a pattern) and names nobody reads (`translate` off) are never listed,
 * so the page's script never offers them (admin-builder-type.js fieldOf); nor is a list another prop has
 * taken the place of (`replaced`), nor the block's name in the contents bar (group `frame`), which is not
 * drawn in the block. Which of these fields a block
 * really draws, the page says itself (WordMarks).
 */
final class PageTexts
{
    /**
     * @param  array<string, array<string, array<string, mixed>>>  $schemas  each block type's schema
     * @return array<string, list<string>>
     */
    public static function of(array $schemas): array
    {
        $texts = [];
        foreach ($schemas as $type => $schema) {
            $fields = [];
            foreach ($schema as $prop => $spec) {
                array_push($fields, ...self::fields((string) $prop, $spec));
            }
            if ($fields !== []) {
                $texts[$type] = $fields;
            }
        }

        return $texts;
    }

    /**
     * @param  array<array-key, mixed>  $spec
     * @return list<string>
     */
    private static function fields(string $path, array $spec): array
    {
        if (($spec['replaced'] ?? false) === true || ($spec['group'] ?? null) === 'frame') {
            return [];
        }
        $type = $spec['type'] ?? null;
        if ($type === 'text' || $type === 'textarea') {
            return ($spec['translate'] ?? true) === false || isset($spec['pattern']) ? [] : [$path];
        }
        $of = $type === 'list' ? ($spec['of'] ?? null) : null;
        if (! is_array($of)) {
            return [];
        }
        // a list of plain values has one spec, a list of items one for each field
        if (is_string($of['type'] ?? null)) {
            return self::fields($path.'.*', $of);
        }
        $fields = [];
        foreach ($of as $field => $inner) {
            // the unit of a figure is drawn beside its number, never as words of its own, and what a picture
            // shows is read out, never seen
            if (is_array($inner) && $field !== 'alt' && ! ($field === 'suffix' && $of === SectionProps::STAT_ITEM)) {
                array_push($fields, ...self::fields($path.'.*.'.$field, $inner));
            }
        }

        return $fields;
    }
}
