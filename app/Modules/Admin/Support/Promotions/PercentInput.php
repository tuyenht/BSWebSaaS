<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Promotions;

/**
 * A percent as staff type it («60», «60%», «12,5», «0.01») and as a field shows it, held in basis points
 * (6000, 1250, 1): digits only, never a float. At most two decimals; anything else is null, never rounded.
 */
final class PercentInput
{
    public static function parse(string $typed): ?int
    {
        if (preg_match('/\A(\d{1,3})(?:[.,](\d{1,2}))?\s*%?\z/', trim($typed), $m) !== 1) {
            return null;
        }

        return (int) $m[1] * 100 + (int) str_pad($m[2] ?? '', 2, '0');
    }

    /** The number without its sign, with the comma or point of $locale. */
    public static function show(int $bp, string $locale = 'vi'): string
    {
        $decimals = rtrim(str_pad((string) ($bp % 100), 2, '0', STR_PAD_LEFT), '0');

        return intdiv($bp, 100).($decimals === '' ? '' : ($locale === 'vi' ? ',' : '.').$decimals);
    }
}
