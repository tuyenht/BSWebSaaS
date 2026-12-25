<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Support;

use LogicException;

/**
 * Cuts the pieces of OldMarkup into parts that each fit an answer. Lengths are counted as the answer writes
 * them (AnswerLength). The parts put together are the whole text; the same pieces and lengths give the same
 * parts whichever of them is asked for. A cut comes between two pieces; a piece longer than a part is cut
 * after a space, or between two characters where there is none, never inside a tag or a character's code.
 */
final readonly class OldTextParts
{
    /**
     * @param  list<string>  $pieces
     * @param  int  $first  the most characters of the first part, and of each later one
     * @return non-empty-list<string>
     */
    public static function of(array $pieces, int $first, int $later): array
    {
        $parts = [];
        $part = '';
        $left = $first;
        foreach ($pieces as $piece) {
            $length = AnswerLength::ofText($piece);
            if ($length > $left && $part !== '') {
                $parts[] = $part;
                $part = '';
                $left = $later;
            }
            if ($length <= $left) {
                $part .= $piece;
                $left -= $length;

                continue;
            }
            foreach (self::tokens($piece) as $token) {
                $rest = $token;
                while (($size = AnswerLength::ofText($rest)) > $left) {
                    $head = $rest[0] === '<' ? '' : self::head($rest, $left);
                    // nothing goes in after what is there: a new part has room for any tag and any one character
                    if ($head === '' && $part === '') {
                        $head = $rest;
                    }
                    $part .= $head;
                    $rest = substr($rest, strlen($head));
                    $parts[] = $part;
                    $part = '';
                    $left = $later;
                    if ($rest === '') {
                        continue 2;
                    }
                }
                $part .= $rest;
                $left -= $size;
            }
        }

        return $part !== '' || $parts === [] ? [...$parts, $part] : $parts;
    }

    /** @return list<string> tags, and the texts between them */
    private static function tokens(string $piece): array
    {
        return array_values(preg_split('~(<[^>]*+>)~', $piece, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY)
            ?: throw new LogicException('A piece of a text could not be read.'));
    }

    /** The start of an escaped text that takes $most characters at most, cut after a space when it has one. */
    private static function head(string $text, int $most): string
    {
        $head = mb_substr($text, 0, max(0, $most), 'UTF-8');
        while ($head !== '' && ($over = AnswerLength::ofText($head) - $most) > 0) {
            $head = mb_substr($head, 0, -max(1, intdiv($over + 1, 2)), 'UTF-8');
        }
        $code = strrpos($head, '&');
        if ($code !== false && ! str_contains(substr($head, $code), ';')) {
            $head = substr($head, 0, $code);
        }
        $space = strrpos($head, ' ');

        return $space === false ? $head : substr($head, 0, $space + 1);
    }
}
