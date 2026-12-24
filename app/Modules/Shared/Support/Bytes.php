<?php

declare(strict_types=1);

namespace App\Modules\Shared\Support;

use Illuminate\Support\Number;

/**
 * Sizes in bytes as people read them, in the number format of the page's language: Vietnamese
 * «1,5 MB» and «1.024 KB», English «1.5 MB». The unit words come from the language files
 * (`bytes.kb` / `bytes.mb` / `bytes.gb`), the number from the locale.
 *
 * - size(): a file's size, as the media boards draw it (boards 12 and 13): from one mebibyte up in
 *   megabytes to one decimal («2,4 MB», «1,0 MB»), below it in whole kilobytes, at least «1 KB».
 * - megabytes(): a total against a plan's megabytes, to $decimals places at most, with no «,0»
 *   («312,4 MB», «500 MB»).
 * - ofPlan(): a part of a plan's room, or the room itself: megabytes to one decimal below a gigabyte
 *   («35,1 MB»), gigabytes to two decimals from there («1,24 GB», «20 GB»). Plans are written in
 *   megabytes, some by 1.024 to the gigabyte (20.480) and some by 1.000 (5.000): the plan's own number
 *   says which, so both read as the whole gigabytes they were sold as, and what is used or left counts
 *   by the same measure as the plan it stands beside. A part of the plan short of it never reads as the
 *   whole («19,99 GB» of «20 GB»).
 */
final class Bytes
{
    private const int KB = 1024;

    private const int MB = 1048576;

    public static function size(int $bytes, ?string $locale = null): string
    {
        $locale ??= app()->getLocale();

        if ($bytes < self::MB) {
            return __('bytes.kb', ['n' => self::number(max(1, (int) round(max(0, $bytes) / self::KB)), $locale, 0, null)]);
        }

        return __('bytes.mb', ['n' => self::number($bytes / self::MB, $locale, 1, null)]);
    }

    public static function megabytes(int $bytes, int $decimals = 1, ?string $locale = null): string
    {
        return __('bytes.mb', ['n' => self::number(round($bytes / self::MB, $decimals), $locale ?? app()->getLocale(), null, $decimals)]);
    }

    public static function ofPlan(int $bytes, int $planBytes, ?string $locale = null): string
    {
        $megabytes = round($bytes / self::MB, 1);
        $plan = round($planBytes / self::MB, 1);
        $perGigabyte = $planBytes > 0 && $planBytes % (1024 * self::MB) === 0 ? 1024 : 1000;
        $gigabytes = round($megabytes / $perGigabyte, 2);
        if ($megabytes < $plan) {
            $gigabytes = min($gigabytes, round($plan / $perGigabyte, 2) - 0.01);
        }

        return $megabytes < $perGigabyte
            ? self::megabytes($bytes, 1, $locale)
            : __('bytes.gb', ['n' => self::number($gigabytes, $locale ?? app()->getLocale(), null, 2)]);
    }

    private static function number(int|float $value, string $locale, ?int $precision, ?int $maxPrecision): string
    {
        return Cast::string(Number::format($value, precision: $precision, maxPrecision: $maxPrecision, locale: $locale));
    }
}
