<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai\Console;

use Illuminate\Support\Number;

/** Micro-USD (integer, as stored) as words for the console. Integer arithmetic only: no float. */
final class AiMoney
{
    /** An amount spent, rounded for reading: four decimals under one cent, three under a dollar, else at most two. */
    public static function usd(int $micro): string
    {
        if ($micro > 0 && $micro < 100) {
            return __('admin.aic.under_usd', ['n' => self::decimal(100, 4)]);
        }

        return __('admin.aic.usd', ['n' => $micro === 0 ? '0' : self::decimal($micro, $micro < 10_000 ? 4 : ($micro < 1_000_000 ? 3 : 2))]);
    }

    /** A list price, exact (up to the stored six decimals). */
    public static function exact(int $micro): string
    {
        return self::decimal($micro, 6);
    }

    private static function decimal(int $micro, int $digits): string
    {
        $unit = 10 ** (6 - $digits);
        $scale = 10 ** $digits;
        $rounded = intdiv($micro + intdiv($unit, 2), $unit);
        $fraction = str_pad((string) ($rounded % $scale), $digits, '0', STR_PAD_LEFT);
        if ($digits === 2 || $digits === 6 || (int) $fraction === 0) {
            $fraction = rtrim($fraction, '0');
        }
        $locale = app()->getLocale();
        $whole = (string) Number::format(intdiv($rounded, $scale), locale: $locale);

        return $fraction === '' ? $whole : $whole.($locale === 'vi' ? ',' : '.').$fraction;
    }
}
