<?php

declare(strict_types=1);

namespace App\Modules\Cms\Navigation;

/**
 * The code of each top-level row of a menu, by which a footer names the group of links it shows:
 * `menu_items.meta.code`, kept for good once saved. A row saved before the codes reads as `g<n>`, n
 * being its place among the top-level rows, or the next number no other row has. A second row with a
 * code already held (a copied row) reads as one without. Pure: no query.
 */
final class MenuGroupCodes
{
    /** What a code looks like; anything else stored there is no code. */
    private const string PATTERN = '/\A[A-Za-z0-9][A-Za-z0-9_-]{0,63}\z/';

    /**
     * @param  array<int, mixed>  $metas  the `meta` of every top-level row by its id, in the menu's order, the hidden ones too
     * @return array<int, string> the same ids, each with its code
     */
    public static function of(array $metas): array
    {
        $saved = [];
        foreach ($metas as $id => $meta) {
            $code = is_array($meta) ? ($meta['code'] ?? null) : null;
            if (is_string($code) && preg_match(self::PATTERN, $code) === 1 && ! in_array($code, $saved, true)) {
                $saved[$id] = $code;
            }
        }

        $codes = [];
        $place = 0;
        foreach (array_keys($metas) as $id) {
            $place++;
            $code = $saved[$id] ?? null;
            if ($code === null) {
                $number = $place;
                while (in_array('g'.$number, $saved, true) || in_array('g'.$number, $codes, true)) {
                    $number++;
                }
                $code = 'g'.$number;
            }
            $codes[$id] = $code;
        }

        return $codes;
    }
}
