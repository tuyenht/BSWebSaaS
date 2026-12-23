<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Pricing;

use App\Modules\Billing\Actions\SchedulePrice;
use App\Modules\Tenancy\Registry\FeatureRegistry;

/**
 * A whole number typed the Vietnamese way on «Giá & bán hàng»: an amount of đồng («1.200.000», «1 200 000»,
 * «1200000», with or without «₫») or a count («50.000» từ). Every amount and count field of the page reads
 * through here, so none of them strips what it does not understand: «1.200.000,00», «12,5», «490000.0»
 * or «1.2000» is a mistake to show on the field, never a number with its comma or decimal part dropped.
 */
final class MoneyInput
{
    /** The most đồng a price may be, the catalog's own bound. */
    public const int MAX_PRICE = SchedulePrice::MAX_PRICE;

    /** The most a count may be: what a feature's limit takes (a plan's counts become limits; an AI pack's units keep the same maximum). */
    public const int MAX_COUNT = FeatureRegistry::LIMIT_MAX;

    /** Digits alone, or groups of three after the first one to three, all split by dots or all by spaces. */
    private const string SHAPE = '/^(?:\d+|\d{1,3}(?:\.\d{3})+|\d{1,3}(?: \d{3})+)$/';

    /** The number typed; null when nothing is typed, the shape is not a whole number, or it is too long to hold. */
    public static function parse(string $typed): ?int
    {
        $digits = self::digits($typed);

        return $digits === null || strlen($digits) > 15 ? null : (int) $digits;
    }

    /**
     * What is wrong with what was typed: null when it is a whole number within $max (or nothing is
     * typed), "shape" when it is not a whole number written as above, "max" when it is larger than $max.
     *
     * @return 'shape'|'max'|null
     */
    public static function problem(string $typed, int $max = self::MAX_PRICE): ?string
    {
        if (self::blank($typed)) {
            return null;
        }
        $digits = self::digits($typed);
        if ($digits === null) {
            return 'shape';
        }

        return strlen(ltrim($digits, '0')) > strlen((string) $max) || (int) $digits > $max ? 'max' : null;
    }

    public static function blank(string $typed): bool
    {
        return self::clean($typed) === '';
    }

    /** The digits of a well-formed number, or null. */
    private static function digits(string $typed): ?string
    {
        $clean = self::clean($typed);
        if ($clean === '' || preg_match(self::SHAPE, $clean) !== 1) {
            return null;
        }

        return str_replace(['.', ' '], '', $clean);
    }

    /** Trimmed, with a closing «₫» / «đ» taken off and any kind of space read as a plain one. */
    private static function clean(string $typed): string
    {
        $text = (string) preg_replace('/[\x{00A0}\x{202F}\x{2009}]/u', ' ', $typed);
        $text = (string) preg_replace('/\s*(?:₫|đ|Đ)$/u', '', trim($text));

        return trim($text);
    }
}
