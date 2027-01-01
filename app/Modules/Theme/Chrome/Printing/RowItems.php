<?php

declare(strict_types=1);

namespace App\Modules\Theme\Chrome\Printing;

use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\SafeLink;
use App\Modules\Theme\Chrome\BranchMap;

/**
 * What the site has, in the plain shape the partials of a header or footer row print
 * (theme::partials.rows.*). An entry without the data it is made of is left out, so a row never
 * shows an empty place, a number that cannot be dialled or a broken picture. Pure: no query.
 */
final class RowItems
{
    /** Languages with a flag picture of ours (public/images/admin/flags). */
    private const array FLAGS = ['vi', 'en', 'ja', 'zh'];

    /**
     * The places: each with its address (else its province), the number that reaches it and a link to
     * it on a map (the site's own link, else its map search or position).
     *
     * @param  list<array<string, mixed>>  $branches  StorefrontChrome::branches()
     * @return list<array{title: string, address: string|null, phone: string|null, tel: string|null, map: string|null}>
     */
    public static function places(array $branches, string $locale): array
    {
        $places = [];
        foreach ($branches as $branch) {
            $title = self::text($branch['title'] ?? null);
            if ($title === null) {
                continue;
            }
            $phone = self::text($branch['phone'] ?? null);
            $tel = SafeLink::tel($phone);
            $query = self::text($branch['map_query'] ?? null);
            $lat = $branch['lat'] ?? null;
            $lng = $branch['lng'] ?? null;
            $hasPosition = is_float($lat) && is_float($lng);
            $places[] = [
                'title' => $title,
                'address' => self::text($branch['address'] ?? null) ?? self::text($branch['locality'] ?? null),
                'phone' => $tel === null ? null : $phone,
                'tel' => $tel,
                'map' => self::text($branch['map_url'] ?? null) ?? BranchMap::urls([
                    'map_query' => $query,
                    'lat' => $hasPosition ? $lat : null,
                    'lng' => $hasPosition ? $lng : null,
                    'approximate' => ($branch['approximate'] ?? false) === true,
                ], $locale)['open'] ?? null,
            ];
        }

        return $places;
    }

    /**
     * The phone numbers that can be dialled, each with its name when it has one, in the order given.
     *
     * @param  list<array{label?: mixed, number?: mixed}>  $numbers
     * @return list<array{label: string|null, number: string, href: string}>
     */
    public static function phones(array $numbers): array
    {
        $phones = [];
        foreach ($numbers as $entry) {
            $number = self::text($entry['number'] ?? null);
            $href = SafeLink::tel($number);
            if ($number !== null && $href !== null) {
                $phones[] = ['label' => self::text($entry['label'] ?? null), 'number' => $number, 'href' => $href];
            }
        }

        return $phones;
    }

    /** The flag of a language, or null when there is no picture of one. */
    public static function flag(string $locale): ?string
    {
        $base = strtolower(strtok(str_replace('_', '-', $locale), '-') ?: $locale);

        return in_array($base, self::FLAGS, true) ? '/images/admin/flags/'.$base.'.svg' : null;
    }

    /**
     * Whether every language has a flag (flags are shown for all of them or for none).
     *
     * @param  list<array{locale: string, ...}>  $languages  StorefrontChrome::languages()
     */
    public static function everyFlag(array $languages): bool
    {
        foreach ($languages as $language) {
            if (self::flag($language['locale']) === null) {
                return false;
            }
        }

        return true;
    }

    /**
     * The logo for a row: the one made for its background, else the other one on a small plate of the
     * background it was made for, so it is always seen; null when the site has no logo (the row then
     * prints the website's name).
     *
     * @param  array<string, mixed>|null  $brand  the business identity with its images (BrandImages::apply)
     * @param  bool  $dark  the row is dark (RowTones)
     * @return array{src: string, width: int, height: int, plate: 'light'|'dark'|null}|null
     */
    public static function logo(?array $brand, bool $dark): ?array
    {
        $logos = Cast::arr($brand['logos'] ?? null);
        $fits = Cast::arr($logos[$dark ? 'logo_dark' : 'logo'] ?? null);
        $logo = $fits !== [] ? $fits : Cast::arr($logos[$dark ? 'logo' : 'logo_dark'] ?? null);
        $src = self::text($logo['src'] ?? null);
        if ($src === null) {
            return null;
        }
        $width = $logo['width'] ?? null;
        $height = $logo['height'] ?? null;
        $known = is_int($width) && $width > 0 && is_int($height) && $height > 0;

        return [
            'src' => $src,
            'width' => $known ? $width : 156,
            'height' => $known ? $height : 40,
            'plate' => $fits !== [] ? null : ($dark ? 'light' : 'dark'),
        ];
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
