<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Writing;

/** The written post in short, for its titles, its excerpt and the rows that sum it up: each row's heading and the start of its text. */
final readonly class PostDigest
{
    /**
     * At most $chars characters, shared evenly by the rows, so a long first row never hides the last ones.
     *
     * @param  array<int, WrittenSection>  $sections  by row; a row not written stands with its heading alone
     */
    public static function of(PostOutline $outline, array $sections, int $chars): string
    {
        $share = max(1, intdiv($chars, max(1, count($outline->rows)))) - 1;
        $parts = [];
        foreach ($outline->rows as $i => $row) {
            $text = $row->heading."\n".(isset($sections[$i]) ? $sections[$i]->text() : '');
            $parts[] = trim(mb_substr($text, 0, $share));
        }

        return implode("\n", $parts);
    }
}
