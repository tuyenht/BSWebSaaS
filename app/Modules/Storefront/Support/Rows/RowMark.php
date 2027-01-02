<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Support\Rows;

/**
 * The place of a printed row, cell or item among the saved ones, which its partial prints as `data-ch` so the
 * admin's preview knows what somebody points at: `<row>`, `<row>.<cell>` or `<row>.<cell>.<item>`. The ids
 * are RowsParser's, unique in the header and in the footer, and hold no dot. What the printer adds by itself
 * (a menu button no row had) is nobody's to change and has none.
 */
final class RowMark
{
    /** The notice above the header, and the line every footer ends with: no row can have these ids. */
    public const string NOTICE = '_notice';

    public const string LAST = '_last';

    /** @return array{}|array{mark: string} nothing on a visitor's page */
    public static function of(bool $marked, string $row, ?int $cell = null, ?string $item = null): array
    {
        if (! $marked || $row === '' || $item === '') {
            return [];
        }

        return ['mark' => implode('.', array_filter([$row, $cell, $item], static fn (int|string|null $part): bool => $part !== null))];
    }
}
