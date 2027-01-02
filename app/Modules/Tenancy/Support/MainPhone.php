<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Support;

/**
 * The website's main number is kept twice, `phone` and `hotline`, and its screens have one field for it. What the
 * second becomes when the first is changed is said here alone, for the save and for a preview of it.
 */
final class MainPhone
{
    /**
     * The hotline once $phone is the number in the field. One number, compared by its digits ("0915 66 83 83" is
     * "0915668383", and "+84 915…" is "0915…": the country code counts as the leading 0, as the phone check does).
     * A hotline of its own is kept; one that was the phone keeps its wording while the phone stays the same number,
     * and follows the phone once it changes.
     *
     * @param  string  $shownPhone  as the pages show it now, '' = none
     * @param  string  $shownHotline  the same
     * @param  string|null  $phone  the new number, null = none
     */
    public static function hotline(string $shownPhone, string $shownHotline, ?string $phone): ?string
    {
        $digits = static fn (?string $value): string => (string) preg_replace('/\A84/', '0', (string) preg_replace('/\D+/', '', (string) $value));
        $both = $shownPhone !== '' && $shownHotline !== '';
        $own = $both && $digits($shownHotline) !== $digits($shownPhone);
        $same = $both && $digits($phone) === $digits($shownPhone);

        return $own || $same ? $shownHotline : $phone;
    }
}
