<?php

namespace App\Modules\Admin\Support;

/** Which choices of a list's filter are worth offering. */
final class FilterChoices
{
    /**
     * Leaves out the options whose count is 0: choosing one could only empty the list. Kept all the same: a value in
     * $keep (chosen now, or the "all" choice), and a parent that still has a child below it with results. An option
     * without a count stays, and no count is ever read here.
     *
     * @param  list<array<string, mixed>>  $options  in tree order, `depth` saying how far each is indented
     * @param  array<int, string|null>  $keep
     * @return list<array<string, mixed>>
     */
    public static function withResults(array $options, array $keep = []): array
    {
        $kept = [];
        // the depth of the kept option nearest below, so a parent is seen after its children
        $below = 0;
        foreach (array_reverse($options) as $option) {
            $depth = is_int($option['depth'] ?? null) ? $option['depth'] : 0;
            $value = $option['value'] ?? null;
            $offer = ($option['count'] ?? null) !== 0
                || (is_scalar($value) && in_array((string) $value, $keep, true))
                || $below > $depth;
            if ($offer) {
                $kept[] = $option;
                $below = $depth;
            }
        }

        return array_reverse($kept);
    }
}
