<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Support;

use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\SafeLink;
use Illuminate\Support\Str;

/**
 * The website's phone numbers beside its main one, as stored in site_profiles.more_phones: a list in the order
 * shown, each with a key of its own, the number, and the name said before it per language («Bán hàng», «Kho»).
 * The main number is not here: it stays `phone` / `hotline`, its name the translation's phone_label.
 *
 * The key is given once and never changes, so a part of the header or the footer that shows one number still
 * shows it after the list was put in another order; the key of a number taken away is not given to another.
 * The one place the stored shape is read: an entry it does not allow is left out.
 */
final class MorePhones
{
    public const int MAX = 20;

    public const int MAX_LABEL = 60;

    /** The longest number there is, its country code included (E.164). */
    private const int MAX_DIGITS = 15;

    /** What a header or footer part says for the main number, and for every number: never the key of one. */
    public const array RESERVED_KEYS = ['main', 'all'];

    /**
     * @return list<array{key: string, number: string, label: array<string, string>}>
     */
    public static function from(mixed $stored): array
    {
        $phones = [];
        $taken = [];
        foreach (array_values(Cast::arr($stored)) as $item) {
            $item = Cast::arr($item);
            $key = $item['key'] ?? null;
            $number = trim(Cast::string($item['number'] ?? null));
            if (! self::isKey($key) || isset($taken[$key]) || ! self::isNumber($number) || count($phones) >= self::MAX) {
                continue;
            }
            $taken[$key] = true;
            $label = [];
            foreach (Cast::arr($item['label'] ?? null) as $locale => $text) {
                $text = is_string($text) ? trim($text) : '';
                if ($text !== '' && mb_strlen($text) <= self::MAX_LABEL) {
                    $label[(string) $locale] = $text;
                }
            }
            $phones[] = ['key' => $key, 'number' => $number, 'label' => $label];
        }

        return $phones;
    }

    /**
     * The numbers as a page in $locale shows them: the name in that language, else in the main one, else none.
     *
     * @return list<array{key: string, number: string, label: string|null}>
     */
    public static function in(mixed $stored, string $locale, string $default): array
    {
        return array_map(static fn (array $phone): array => [
            'key' => $phone['key'], 'number' => $phone['number'],
            'label' => $phone['label'][$locale] ?? $phone['label'][$default] ?? null,
        ], self::from($stored));
    }

    /** @phpstan-assert-if-true =string $key */
    public static function isKey(mixed $key): bool
    {
        return is_string($key) && preg_match('/\A[a-z0-9]{1,20}\z/', $key) === 1 && ! in_array($key, self::RESERVED_KEYS, true);
    }

    /** A key no number has had: drawn, not counted, so a part that showed a number taken away never shows the next one added. */
    public static function newKey(): string
    {
        return 'p'.Str::lower(Str::random(9));
    }

    /** One number somebody can dial: of a phone number's shape, and no longer than any number in the world (two typed in one field would dial neither). */
    public static function isNumber(mixed $value): bool
    {
        return self::hasPhoneShape($value) && strlen((string) preg_replace('/\D/', '', $value)) <= self::MAX_DIGITS;
    }

    /**
     * Digits with the usual separators, a short service number (1900…) too; no letters: tel: would silently drop them.
     *
     * @phpstan-assert-if-true =string $value
     */
    public static function hasPhoneShape(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A\+?[0-9 .()\-]{3,30}\z/', trim($value)) === 1 && SafeLink::tel($value) !== null;
    }
}
