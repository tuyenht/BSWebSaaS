<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Search;

/**
 * A group built from a short list already in memory (the screens and the settings sections the
 * member may open): exact counts, and «Xem thêm» going on after the key of the last row shown.
 */
final class ListedHits
{
    /**
     * @param  list<array{key: string, hit: SearchHit}>  $rows  every match, in order
     * @param  positive-int  $per
     */
    public static function group(string $key, string $label, array $rows, ?string $after, int $per, bool $count): SearchGroup
    {
        if ($after !== null) {
            $at = array_search($after, array_column($rows, 'key'), true);
            $rows = $at === false ? [] : array_slice($rows, $at + 1);
        }
        $shown = array_slice($rows, 0, $per);
        $more = count($rows) > $per && $shown !== [];

        return new SearchGroup(
            $key,
            $label,
            array_column($shown, 'hit'),
            $count ? min(count($rows), AdminSearch::CAP) : null,
            $count && count($rows) > AdminSearch::CAP,
            false,
            $more ? $shown[array_key_last($shown)]['key'] : null,
        );
    }
}
