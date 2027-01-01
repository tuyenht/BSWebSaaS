<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai\Console;

use Illuminate\Support\Number;

/** Micro-USD (integer, as stored) as words for the console. Integer arithmetic only: no float. */
final class AiMoney
{
    /** 100,000 USD, the most a person may type: a higher ceiling of a day's AI would stop nothing, so it is a slip. */
    public const int MOST = 100_000_000_000;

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

    /**
     * An amount a person typed in USD, exact: whole digits and at most six decimals after ONE mark, `.` or `,`
     * whatever the language. Null when nothing was typed, false when it is no amount or could be read as another one:
     * exactly three digits after the mark of a number of one to three digits (`1.000`, `1,000`, `12.500`) may be
     * thousands, a thousand times the decimal, so it is refused; `1000`, `1.0000` and `0.125` can be read one way only.
     */
    public static function micro(string $typed): int|false|null
    {
        $typed = mb_trim($typed);
        if ($typed === '') {
            return null;
        }
        // nine digits are far from an integer's end
        if (preg_match('/\A([0-9]{1,9})(?:[.,]([0-9]{1,6}))?\z/', $typed, $parts) !== 1 || preg_match('/\A[1-9][0-9]{0,2}[.,][0-9]{3}\z/', $typed) === 1) {
            return false;
        }
        $micro = (int) $parts[1] * 1_000_000 + (int) str_pad($parts[2] ?? '', 6, '0');

        return $micro <= self::MOST ? $micro : false;
    }

    /** An amount as micro() reads it back, for the field it is typed in: exact, no thousands mark, never three decimals. */
    public static function typed(int $micro): string
    {
        $fraction = rtrim(str_pad((string) ($micro % 1_000_000), 6, '0', STR_PAD_LEFT), '0');
        if (strlen($fraction) === 3) {
            $fraction .= '0';
        }

        return intdiv($micro, 1_000_000).($fraction === '' ? '' : self::mark().$fraction);
    }

    private static function mark(): string
    {
        return app()->getLocale() === 'vi' ? ',' : '.';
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

        return $fraction === '' ? $whole : $whole.self::mark().$fraction;
    }
}
