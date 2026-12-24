<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Writing;

/**
 * The order a post's rows are written in, and what each is written from beside the brief: the end of the
 * row before it, and for a row that sums the post up (PostExtra::sumsUp) the digest of the others, which is
 * why such rows come last. Holds no state.
 */
final class PostSteps
{
    /** @return list<int> the rows (from 0), in the order they are written */
    public static function order(PostOutline $outline): array
    {
        $summing = array_filter($outline->rows, static fn (PostOutlineRow $row): bool => $row->extra?->sumsUp() === true);

        return [...array_keys(array_diff_key($outline->rows, $summing)), ...array_keys($summing)];
    }

    /** @param  array<int, WrittenSection>  $sections  by row */
    public static function previous(array $sections, int $row, PostBriefLimits $limits): string
    {
        return isset($sections[$row - 1]) ? $sections[$row - 1]->ending($limits->previous) : '';
    }

    /**
     * What a row that sums the post up is written from; empty for any other. The row's own text, when it is
     * written anew, is not in it.
     *
     * @param  array<int, WrittenSection>  $sections  by row
     */
    public static function digest(PostOutline $outline, array $sections, int $row, PostBriefLimits $limits): string
    {
        if ($outline->rows[$row]->extra?->sumsUp() !== true) {
            return '';
        }
        unset($sections[$row]);

        return PostDigest::of($outline, $sections, $limits->digest);
    }
}
