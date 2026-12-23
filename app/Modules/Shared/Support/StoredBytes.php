<?php

declare(strict_types=1);

namespace App\Modules\Shared\Support;

use Stringable;

/**
 * How many bytes a column's value takes, measured the same way in PHP (the value a model is about to
 * write or has just read) and in SQL (sql(), the stored column), so a total kept with the first is
 * confirmed by a recount made with the second:
 *
 *  - TEXT: the length of the text in bytes; NULL is 0.
 *  - JSONB: the length of the text PostgreSQL gives the value back as (octet_length(column::text)).
 *    That is not the text that was sent: jsonb puts one space after every ":" and ",", keeps the last
 *    of two equal keys, stores accents, emoji and slashes unescaped, and writes a number out in full
 *    (1.0e+25 is 26 digits). jsonb() works that length out from the decoded value.
 *
 * What jsonb() cannot see is what decoding a number loses: how it was spelled (1.50 is 1.5), the digits
 * of an integer past PHP's range or of a decimal longer than a float holds, and a number past a float's
 * range (1e400). json_encode writes none of them, only hand-written JSON does; the nightly recount
 * corrects such a row.
 */
final class StoredBytes
{
    public const string TEXT = 'text';

    public const string JSONB = 'jsonb';

    private const int ENCODE = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS;

    /** The bytes of one column of kind $kind, from its raw attribute (jsonb: the JSON text). */
    public static function of(string $kind, mixed $value): int
    {
        return $kind === self::JSONB ? self::jsonb(is_string($value) ? $value : null) : self::text($value);
    }

    public static function text(mixed $value): int
    {
        return is_scalar($value) || $value instanceof Stringable ? strlen((string) $value) : 0;
    }

    /** The bytes jsonb gives back for this JSON text; 0 for null (a NULL column). */
    public static function jsonb(?string $json): int
    {
        if ($json === null) {
            return 0;
        }
        // objects, not arrays: {} and [] stay apart, and an object with the keys "0", "1" stays one
        $value = json_decode($json);
        $text = $value === null ? false : json_encode($value, self::ENCODE);
        if (! is_string($text)) {
            return strlen(trim($json)); // the word null, or not JSON at all, which PostgreSQL refuses
        }

        return strlen($text) + self::added($value);
    }

    /**
     * The SQL expression of the bytes of these columns of table (or alias) $table, for one row.
     *
     * @param  array<string, string>  $columns  column => TEXT or JSONB
     */
    public static function sql(string $table, array $columns): string
    {
        return implode(' + ', array_map(static fn (string $column): string => "coalesce(octet_length({$table}.{$column}::text), 0)", array_keys($columns)));
    }

    /** What jsonb's text of $value has more than json_encode's: the spaces, and the numbers written out in full. */
    private static function added(mixed $value): int
    {
        if (is_float($value)) {
            $text = (string) json_encode($value);

            return self::numeric($text) - strlen($text);
        }
        if (is_object($value)) {
            $value = get_object_vars($value);
            $added = count($value); // one after each ":"
        } elseif (is_array($value)) {
            $added = 0;
        } else {
            return 0;
        }
        $added += max(0, count($value) - 1); // one after each ","
        foreach ($value as $item) {
            if (is_array($item) || is_object($item) || is_float($item)) {
                $added += self::added($item);
            }
        }

        return $added;
    }

    /** The length of this JSON number as PostgreSQL's numeric prints it: no exponent, no minus on a zero. */
    private static function numeric(string $number): int
    {
        if (preg_match('/^(-?)(\d+)(?:\.(\d+))?(?:e([+-]?\d+))?$/i', $number, $part) !== 1) {
            return strlen($number);
        }
        $decimals = strlen($part[3] ?? '');
        $exponent = (int) ($part[4] ?? 0);
        $zero = trim($part[2].($part[3] ?? ''), '0') === '';
        $scale = max(0, $decimals - $exponent);
        $whole = $zero ? 1 : max(1, strlen($part[2]) + $exponent);

        return ($part[1] === '-' && ! $zero ? 1 : 0) + $whole + ($scale > 0 ? 1 + $scale : 0);
    }
}
