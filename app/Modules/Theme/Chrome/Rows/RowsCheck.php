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
