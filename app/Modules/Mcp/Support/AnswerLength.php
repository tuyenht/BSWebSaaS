<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Support;

/**
 * How long something is in an answer: in characters, written as the answer writes it. An application refuses an
 * answer it finds too long, and could then not get past it, the place to go on from being inside.
 */
final readonly class AnswerLength
{
    /** The most characters of a whole answer. */
    public const int MOST = 24_000;

    public static function of(mixed $value): int
    {
        return mb_strlen(json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'UTF-8');
    }

    /** Without the quotes around it, so that the lengths of two texts add up to that of both together. */
    public static function ofText(string $text): int
    {
        return self::of($text) - 2;
    }

    /**
     * The first of $rows, as many as $most characters have room for beside $rest; always one at least. $rest is
     * the answer with an empty list where the rows go.
     *
     * @template TRow
     *
     * @param  list<TRow>  $rows
     * @return list<TRow>
     */
    public static function fitting(array $rows, mixed $rest = [], int $most = self::MOST): array
    {
        $length = self::of($rest) - 1;
        foreach ($rows as $place => $row) {
            $length += self::of($row) + 1;
            if ($length > $most && $place > 0) {
                return array_slice($rows, 0, $place);
            }
        }

        return $rows;
    }
}
