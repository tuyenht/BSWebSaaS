<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Builder;

use App\Modules\Theme\Components\SectionProps;

/**
 * Which fields of a block a member may type on the page in «Trình dựng» though the page prints them in
 * another form than they are stored in, each with its kind (builder-figures.js reads what is typed):
 * `num` (a figure and the unit beside it), `price` (whole dong), `phone` and `email` (a contact block's
 * lines). The theme names them on the page itself, in the preview frame only (BuilderPreview::field); plain
 * words are PageTexts'. A contact block's Zalo number is not one: the page prints words in its place.
 */
final class PageFigures
{
    /**
     * @param  array<string, array<string, array<string, mixed>>>  $schemas  each block type's schema
     * @return array<string, array<string, 'num'|'price'|'phone'|'email'>>
     */
    public static function of(array $schemas): array
    {
        $figures = [];
        foreach ($schemas as $type => $schema) {
            foreach ($schema as $prop => $spec) {
                $of = ($spec['type'] ?? null) === 'list' && ($spec['replaced'] ?? false) !== true ? ($spec['of'] ?? null) : null;
                if ($of === SectionProps::STAT_ITEM) {
                    $figures[$type][$prop.'.*.value'] = 'num';
                } elseif ($type === 'pricing' && is_array($of) && isset($of['price'])) {
                    $figures[$type][$prop.'.*.price'] = 'price';
                } elseif ($type === 'contact' && ($prop === 'phone' || $prop === 'email')) {
                    $figures[$type][$prop] = $prop;
                }
            }
        }

        return $figures;
    }
}
