<?php

declare(strict_types=1);

namespace App\Modules\Theme\Chrome\Rows;

/**
 * The one way rows are made ready to be saved: anything unknown, misplaced, over a limit or not well
 * formed is refused, with every problem named; what is given back is what to store beside the setting's
 * other keys. Nothing chosen yet (a strip without pictures, a group of links not picked) may be saved;
 * it is not drawn. Whether what an item points at exists on this website is the caller's to check.
 */
final class RowsCheck
{
    /**
     * @param  array<array-key, mixed>  $value  rows_version, rows, phone_row and drawer, nothing else
     * @return array<string, mixed>
     *
     * @throws RowsRejected
     */
    public static function header(array $value, string $default): array
    {
        return self::accepted(RowsParser::header($value, $default));
    }

    /**
     * @param  array<array-key, mixed>  $value  rows_version and rows, nothing else
     * @return array<string, mixed>
     *
     * @throws RowsRejected
     */
    public static function footer(array $value, string $default): array
    {
        return self::accepted(RowsParser::footer($value, $default));
    }

    /**
     * The whole `storefront.notice` value. Its words in the default language are needed only while it is on.
     *
     * @param  array<array-key, mixed>  $value  on, texts, until, do and bg, nothing else
     * @return array<string, mixed>
     *
     * @throws RowsRejected
     */
    public static function notice(array $value, string $default): array
    {
        return self::accepted(RowsParser::notice($value, $default));
    }

    /**
     * The `copyright` and `credit` of `storefront.footer`, each to be stored whole.
     *
     * @param  array<array-key, mixed>  $value  copyright and credit, nothing else
     * @param  int  $thisYear  the year it is where the website is
     * @return array<string, mixed>
     *
     * @throws RowsRejected
     */
    public static function copyright(array $value, string $default, int $thisYear): array
    {
        return self::accepted(RowsParser::copyright($value, $default, $thisYear));
    }

    /**
     * @param  array{value: array<string, mixed>, problems: list<RowsProblem>}  $parsed
     * @return array<string, mixed>
     */
    private static function accepted(array $parsed): array
    {
        if ($parsed['problems'] !== []) {
            throw new RowsRejected($parsed['problems']);
        }

        return $parsed['value'];
    }
}
