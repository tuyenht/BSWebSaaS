<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Tracking\Leads;

/**
 * How a lead's email and phone are normalised and hashed before they leave the request: the ad
 * platforms match a SHA-256 of the normalised value (lower-case hex), never the value itself, and the
 * queue only ever holds the hash.
 *
 *  - Email: trimmed, lower case (Meta «Customer information parameters»; TikTok the same). Only a
 *    well-formed address is hashed.
 *  - Phone: E.164 digits with the country code and no symbols, so a Vietnamese 0912 345 678 becomes
 *    84912345678 (Meta: «Remove symbols, letters, and any leading zeros… include a country code»).
 *    A number written without a country code is taken as Vietnamese (a leading 0 is the national
 *    prefix); `+…` and `00…` keep the country they name; anything that does not come out as 8–15
 *    digits is not hashed. TikTok matches the E.164 form with its leading `+`, hashed apart.
 */
final class LeadHashes
{
    private const string COUNTRY = '84';

    public static function email(?string $email): ?string
    {
        $normal = $email === null ? '' : mb_strtolower(trim($email));
        if ($normal === '' || filter_var($normal, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }

        return self::sha256($normal);
    }

    /** The phone as E.164 digits without the plus (84912345678), or null when it cannot be one. */
    public static function phoneDigits(?string $phone): ?string
    {
        $raw = $phone === null ? '' : trim($phone);
        if ($raw === '') {
            return null;
        }
        $digits = (string) preg_replace('/\D+/', '', $raw);

        $e164 = match (true) {
            str_starts_with($raw, '+') => $digits,
            str_starts_with($digits, '00') => substr($digits, 2),
            str_starts_with($digits, '0') => self::COUNTRY.substr($digits, 1),
            str_starts_with($digits, self::COUNTRY) && strlen($digits) >= 11 => $digits,
            default => '',
        };
        // «+84 (0)912…»: the national prefix written after the country code
        if (str_starts_with($e164, self::COUNTRY.'0')) {
            $e164 = self::COUNTRY.substr($e164, 3);
        }

        return preg_match('/\A[1-9]\d{7,14}\z/', $e164) === 1 ? $e164 : null;
    }

    /** SHA-256 of the phone as E.164 digits without the plus (Meta's form). */
    public static function phone(?string $phone): ?string
    {
        $digits = self::phoneDigits($phone);

        return $digits === null ? null : self::sha256($digits);
    }

    /** SHA-256 of the phone in E.164 with its plus, +84912345678 (TikTok's form). */
    public static function phoneWithPlus(?string $phone): ?string
    {
        $digits = self::phoneDigits($phone);

        return $digits === null ? null : self::sha256('+'.$digits);
    }

    private static function sha256(string $value): string
    {
        return hash('sha256', $value);
    }
}
