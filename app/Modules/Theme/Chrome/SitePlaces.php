<?php

declare(strict_types=1);

namespace App\Modules\Theme\Chrome;

use App\Modules\Shared\Support\Cast;
use App\Modules\Theme\Chrome\Rows\RowOptions;

/**
 * The places of the business, for whoever shows them: the map beside the contact form, the «Địa điểm, chi
 * nhánh» block, the structured data and the footer's rows. (The older footer reads the same two sources itself.) Two sources, each typed in one screen only: the
 * head office is the address of «Thông tin chung» (the business identity), the others are the list of
 * «Địa điểm & chi nhánh» (StorefrontChrome::branches()). Both come in one shape, so whoever draws a place
 * does not ask which it is.
 *
 * What to show is one of RowOptions::BRANCH_PICKS or the key of one place:
 *   all    the places of the list;
 *   allhq  the head office, then the places of the list;
 *   hq     the head office alone.
 * A key no place has gives none: a page never shows another place in the stead of one taken away.
 *
 * Pure: no query. The caller hands over what the page has already read.
 *
 * @phpstan-type Place array{key: string, title: string, full_name: string|null, locality: string|null, area: int|null, name: string|null, address: string|null, phone: string|null, map_url: string|null, map_query: string|null, lat: float|null, lng: float|null, approximate: bool, image_media_id: int|null}
 */
final class SitePlaces
{
    /** The head office's own key, which no place of the list can have (StorefrontChrome::isPlaceKey()). */
    public const string HEAD_OFFICE = 'hq';

    /**
     * @param  mixed  $footer  the stored `storefront.footer` value, which holds the list
     * @param  array<array-key, mixed>|null  $business  the business identity in $locale (SiteIdentity::for())
     * @param  string  $pick  one of RowOptions::BRANCH_PICKS, or the key of one place
     * @param  list<string>  $mapHosts  hosts a map link may point at
     * @param  int|null  $limit  the first places alone, for a caller that shows no more; null for all of them
     * @return list<Place>
     */
    public static function of(mixed $footer, ?array $business, string $pick, string $locale, string $default, array $mapHosts = [], ?int $limit = null): array
    {
        $office = $pick === 'hq' || $pick === 'allhq' ? self::headOffice($business, $locale) : null;
        if ($pick === 'hq') {
            return $office === null ? [] : [$office];
        }
        $places = StorefrontChrome::branches($footer, $locale, $default, $mapHosts, in_array($pick, RowOptions::BRANCH_PICKS, true) ? $limit ?? StorefrontChrome::MAX_BRANCHES : StorefrontChrome::MAX_BRANCHES);
        if ($pick === 'all') {
            return $places;
        }
        if ($pick !== 'allhq') {
            return array_values(array_filter($places, static fn (array $place): bool => $place['key'] === $pick));
        }

        return $office === null ? $places : array_slice([$office, ...$places], 0, $limit);
    }

    /**
     * The address of «Thông tin chung» as a place, null while none is filled in. Without a street (a province
     * alone) it is a place a map cannot show: the middle of a province is nobody's door. It has no number of its own:
     * the business's main one is shown where a place without a number shows one.
     *
     * @param  array<array-key, mixed>|null  $business
     * @return Place|null
     */
    private static function headOffice(?array $business, string $locale): ?array
    {
        $address = trim(Cast::string($business['address'] ?? null));
        if ($address === '') {
            return null;
        }
        $name = trim(Cast::string($business['address_label'] ?? null));
        $units = array_filter([trim(Cast::string($business['ward'] ?? null)), trim(Cast::string($business['province'] ?? null))], static fn (string $unit): bool => $unit !== '');

        return [
            'key' => self::HEAD_OFFICE,
            'title' => $name !== '' ? $name : Cast::string(__('storefront.head_office', [], $locale)),
            'full_name' => null,
            'locality' => trim(Cast::string($business['province'] ?? null)) ?: null,
            'area' => null,
            'name' => null,
            'address' => $address,
            'phone' => null,
            'map_url' => null,
            'map_query' => $units !== [] && in_array($address, [implode(', ', $units), ...$units], true) ? null : $address,
            'lat' => null,
            'lng' => null,
            'approximate' => false,
            'image_media_id' => null,
        ];
    }

    /**
     * Whether a place of the list is the head office typed a second time, as a website did before the head office
     * had a place of its own: its address, with its area, is the whole address, or it is the street and every
     * area written after it, in the address or beside it, is one of the office's own: the same whole name, of the
     * same kind where both say one. A last area without its kind is read as the province, whose name a ward
     * elsewhere can carry («Phú Thọ»). A house number counts as it is written, so 1/2 is not 12. In doubt the
     * answer is no. Said to whoever edits the list; a page leaves neither out, since two places can share an address.
     *
     * @param  string  $address  the place's address in the language of $business
     * @param  string  $locality  its area, '' when it gives none
     * @param  array<array-key, mixed>  $business  SiteIdentity::for()
     */
    public static function isHeadOffice(string $address, string $locality, array $business): bool
    {
        $typed = self::words($address);
        $whole = self::words(Cast::string($business['address'] ?? null));
        if ($typed === '' || $whole === '') {
            return false;
        }
        if ($typed === $whole || trim($typed.' '.self::words($locality)) === $whole) {
            return true;
        }

        $line = Cast::string($business['address_line'] ?? null);
        $street = self::words($line);
        $areas = self::areas(array_slice(explode(',', Cast::string($business['address'] ?? null)), count(explode(',', $line))));
        $parts = explode(',', $address);
        for ($i = 1; $street !== '' && $i <= count($parts); $i++) {
            if (self::words(implode(',', array_slice($parts, 0, $i))) === $street) {
                $said = self::areas([...array_slice($parts, $i), ...explode(',', $locality)]);
                $last = array_key_last($said);

                return array_all($said, static fn (array $area, int $at): bool => array_any(
                    $at === $last && $area[0] === '' ? array_slice($areas, -1) : $areas,
                    static fn (array $own): bool => $own[1] === $area[1] && ($own[0] === $area[0] || $own[0] === '' || $area[0] === ''),
                ));
            }
        }

        return false;
    }

    /**
     * The areas of an address, each as its kind ('' when it says none; a city counts as a province) and its name.
     *
     * @param  list<string>  $parts
     * @return list<array{string, string}>
     */
    private static function areas(array $parts): array
    {
        $areas = [];
        foreach ($parts as $part) {
            if (preg_match('~^(?:(tỉnh|thành phố|phường|xã|thị trấn|thị xã|quận|huyện|đặc khu)(?= ))?(.*)$~u', self::letters($part), $found) === 1 && $found[2] !== '') {
                $areas[] = [$found[1] === 'thành phố' ? 'tỉnh' : $found[1], trim($found[2])];
            }
        }

        return $areas;
    }

    /** An address as words to compare whole: its letters, the words «tỉnh» and «thành phố» left out. */
    private static function words(string $text): string
    {
        return trim((string) preg_replace(['~(?<!\S)(?:thành phố|tỉnh)(?!\S)~u', '~\s+~u'], ['', ' '], self::letters($text)));
    }

    /**
     * Small letters, one space between words, the stroke or dash inside a house number kept (1/2, 12-14), the tone
     * mark in one of its two customary places (hoà, hòa), and the usual short forms of an area written out.
     */
    private static function letters(string $text): string
    {
        $composed = \Normalizer::normalize($text, \Normalizer::FORM_C);
        $text = strtr(mb_strtolower(is_string($composed) ? $composed : $text), [
            'oà' => 'òa', 'oá' => 'óa', 'oả' => 'ỏa', 'oã' => 'õa', 'oạ' => 'ọa', 'oè' => 'òe', 'oé' => 'óe', 'oẻ' => 'ỏe', 'oẽ' => 'õe', 'oẹ' => 'ọe',
            'uỳ' => 'ùy', 'uý' => 'úy', 'uỷ' => 'ủy', 'uỹ' => 'ũy', 'uỵ' => 'ụy',
        ]);
        $text = (string) preg_replace(['~(?<=\d)\s*([/-])\s*(?=\d)~u', '~(?<!\d)[/-]|[/-](?!\d)|[^\p{L}\p{N}/-]+~u'], ['$1', ' '], $text);
        $short = ['tp' => 'thành phố', 'tphcm' => 'thành phố hồ chí minh', 'hcm' => 'hồ chí minh', 'p' => 'phường', 'q' => 'quận'];

        return implode(' ', array_map(static fn (string $word): string => $short[$word] ?? $word, preg_split('~\s+~u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: []));
    }
}
