<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Search;

use App\Modules\Shared\Support\VietnameseFold;

/**
 * The parts of a row's title the results page marks (<mark>), as the board «Kết quả tìm kiếm» does:
 * what was typed, found in the title with accents and case aside («khuon» marks «Khuôn»), each place
 * it occurs. When the whole text typed is not in the title (the search matches words in any order),
 * each typed word of two letters or more is marked on its own. The title is cut into pieces in its own
 * letters: only where the pieces start and end comes from the folded text.
 */
final class SearchHighlight
{
    /** Shortest typed word marked on its own (one letter would mark half the title). */
    public const int MIN_WORD = 2;

    /**
     * @return list<array{s: string, hit: bool}>
     */
    public static function parts(string $text, string $typed): array
    {
        $composed = class_exists('Normalizer') ? \Normalizer::normalize($text, \Normalizer::FORM_C) : false;
        $chars = mb_str_split(is_string($composed) ? $composed : $text);
        $phrase = VietnameseFold::text(SearchQuery::squeeze($typed));
        if ($chars === [] || $phrase === '') {
            return [['s' => $text, 'hit' => false]];
        }

        // the title folded letter by letter, each folded letter knowing which letter of the title it came from
        $folded = '';
        $from = [];
        foreach ($chars as $i => $char) {
            foreach (mb_str_split(VietnameseFold::text($char)) as $piece) {
                $folded .= $piece;
                $from[] = $i;
            }
        }

        $needles = mb_strpos($folded, $phrase) !== false
            ? [$phrase]
            : array_values(array_filter(array_unique(explode(' ', $phrase)), static fn (string $w): bool => mb_strlen($w) >= self::MIN_WORD));

        $marked = array_fill(0, count($chars), false);
        foreach ($needles as $needle) {
            $length = mb_strlen($needle);
            $at = 0;
            while (($found = mb_strpos($folded, $needle, $at)) !== false) {
                for ($k = $found; $k < $found + $length; $k++) {
                    $marked[$from[$k]] = true;
                }
                $at = $found + $length;
            }
        }

        $parts = [];
        foreach ($chars as $i => $char) {
            $last = array_key_last($parts);
            if ($last !== null && $parts[$last]['hit'] === $marked[$i]) {
                $parts[$last]['s'] .= $char;
            } else {
                $parts[] = ['s' => $char, 'hit' => $marked[$i]];
            }
        }

        return $parts;
    }
}
