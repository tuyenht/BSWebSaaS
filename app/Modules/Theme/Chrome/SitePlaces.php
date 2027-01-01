<?php

declare(strict_types=1);

namespace App\Modules\Theme\Chrome;

use App\Modules\Shared\Support\Cast;
use App\Modules\Theme\Chrome\Rows\RowOptions;

/**
 * The places of the business, for everything that shows them: the footer, the map beside the contact form,
 * the «Địa điểm, chi nhánh» block and the structured data. Two sources, each typed in one screen only: the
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
     * @param  int  $limit  the first places alone, for a caller that shows no more
     * @return list<Place>
     */
    public static function of(mixed $footer, ?array $business, string $pick, string $locale, string $default, array $mapHosts = [], int $limit = StorefrontChrome::MAX_BRANCHES): array
    {
        $office = $pick === 'hq' || $pick === 'allhq' ? self::headOffice($business, $locale) : null;
        if ($pick === 'hq') {
            return $office === null ? [] : [$office];
        }
        $places = StorefrontChrome::branches($footer, $locale, $default, $mapHosts, in_array($pick, RowOptions::BRANCH_PICKS, true) ? $limit : StorefrontChrome::MAX_BRANCHES);
        if ($pick === 'all') {
            return $places;
        }
        if ($pick !== 'allhq') {
            return array_values(array_filter($places, static fn (array $place): bool => $place['key'] === $pick));
        }

        return $office === null ? $places : array_slice([$office, ...$places], 0, $limit);
    }

    /**
     * The address of «Thông tin chung» as a place, null while none is filled in. It has no number of its own:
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
            'map_query' => $address,
            'lat' => null,
            'lng' => null,
            'approximate' => false,
            'image_media_id' => null,
        ];
    }

    /**
     * Whether a place of the list is the head office typed a second time, as a website did before the head office
     * had a place of its own: its address, alone or with its area, is the whole address, or it is the street alone
     * and the area it gives is a part of the whole address. Letters and digits only are compared. The same street
     * in another province is another place. Said to whoever edits the list; a page leaves neither out, since two
     * places can share an address.
     *
     * @param  string  $address  the place's address in the language of $business
     * @param  string  $locality  its area, '' when it gives none
     * @param  array<array-key, mixed>  $business  SiteIdentity::for()
     */
    public static function isHeadOffice(string $address, string $locality, array $business): bool
    {
        $address = self::plain($address);
        $area = self::plain($locality);
        $whole = self::plain(Cast::string($business['address'] ?? null));
        if ($address === '' || $whole === '') {
            return false;
        }

        return $address === $whole || ($area !== '' && $address.$area === $whole)
            || ($address === self::plain(Cast::string($business['address_line'] ?? null)) && ($area === '' || str_contains($whole, $area)));
    }

    private static function plain(string $text): string
    {
        $composed = \Normalizer::normalize($text, \Normalizer::FORM_C);

        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower(is_string($composed) ? $composed : $text));
    }
}
