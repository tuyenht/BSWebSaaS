<?php

declare(strict_types=1);

namespace App\Modules\Theme\Chrome;

use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\MenuPath;
use App\Modules\Shared\Support\PlainText;
use App\Modules\Shared\Support\SafeLink;
use App\Modules\Shared\Support\Slugger;
use App\Modules\Tenancy\Context\OwnHosts;
use App\Modules\Tenancy\Support\BusinessHours;
use App\Modules\Theme\Chrome\Printing\RowItems;
use App\Modules\Theme\Chrome\Rows\RowOptions;
use Illuminate\Container\Container;
use Illuminate\Support\HtmlString;

/**
 * The storefront header, footer and notice bar settings (`storefront.header`, `storefront.footer`,
 * `storefront.notice`) turned into the plain shape the theme prints: each text picked in the page's
 * language and trimmed, every link validated (SafeLink), unknown keys dropped. A header or footer
 * text is capped here and falls back to the site's default language; the notice bar's is not capped
 * here (one that is too long is refused when it is saved) and never falls back. Views never read the
 * raw JSON. A setting that is absent stays null, and the theme then renders the classic header or
 * footer unchanged, and no notice bar. Pure: no query, no request state.
 */
final class StorefrontChrome
{
    /** Top-bar items, in the order shown. */
    public const int MAX_TOP_BAR_ITEMS = 4;

    public const int MAX_TOP_BAR_TEXT = 120;

    public const int MAX_FACTORIES = 6;

    /** The branches and factories a site may list (the footer shows the first MAX_FACTORIES). */
    public const int MAX_BRANCHES = 200;

    /** How many of them every page tells search engines about, in its structured data. */
    public const int MAX_LINKED_PLACES = 12;

    public const int MAX_MAP_QUERY = 200;

    /** A branch's key: a short slug, unique in the list. */
    public const string BRANCH_KEY_PATTERN = '/\A[a-z0-9][a-z0-9-]{0,39}\z/';

    /** What a footer item says to show every place, the head office alone or both: never the key of one place. */
    public const array RESERVED_PLACE_KEYS = RowOptions::BRANCH_PICKS;

    public const int MAX_FOOTER_TEXT = 300;

    /** In `storefront.footer`: the row only holds the website's places, its footer was never saved (hasFooter). */
    public const string PLACES_ONLY = 'places_only';

    /** Breakpoints an item may appear from (xs = always). */
    private const array BREAKPOINTS = ['xs', 'sm', 'md', 'lg'];

    private const array MOBILE_CORNERS = ['call', 'search', 'cart', 'none'];

    /** The phone menu's tone: auto follows the header bar (see drawerDark); light is the default. */
    public const array DRAWER_TONES = ['auto', 'light', 'dark'];

    /** The phone menu's accent: neutral (the default) or the brand colour. A third value, the secondary colour, comes here once a site can have one. */
    public const array DRAWER_ACCENTS = ['neutral', 'brand'];

    private const array TOP_BAR_KINDS = ['address', 'phone', 'email', 'link'];

    /** Social networks the footer has an icon for → their display name. Others are not shown. */
    public const array NETWORKS = [
        'facebook' => 'Facebook',
        'instagram' => 'Instagram',
        'linkedin' => 'LinkedIn',
        'youtube' => 'YouTube',
        'zalo' => 'Zalo',
        'tiktok' => 'TikTok',
        'x' => 'X',
    ];

    /** A theme region key (the same shape menus are bound to). */
    private const string REGION_PATTERN = '/\A[a-z][a-z0-9_-]{0,31}\z/';

    /** Pixels per label character (0.875rem semibold, measured 6.3–8.3, so on the wide side). */
    private const float MENU_CHAR = 7.5;

    /** An item's side padding (2 × 0.75rem). */
    private const int MENU_ITEM = 26;

    /** The split chevron button beside a parent's link (4px + 16px icon + 0.75rem). */
    private const int MENU_CHEVRON = 34;

    /** A 16px icon and its gap: the chevron of a heading-only parent, or an item's own icon. */
    private const int MENU_ICON = 21;

    /** A badge ("Mới", "Hot"…): its gap, padding and a short word. */
    private const int MENU_BADGE = 46;

    /** The gap between two items (0.25rem). */
    private const int MENU_GAP = 4;

    /** The menu's room in the bar at 1024px (see menuNeedsXl). */
    private const int MENU_ROOM_LG = 698;

    /** What the site search button takes from that room: a 4px gap, the 1px divider with 8px each side and the 44px button, as measured. */
    private const int MENU_SEARCH = 69;

    /**
     * @param  mixed  $raw  the stored `storefront.header` value (an array when set)
     * @return array{top_bar: list<array{kind: string, text: string, href: string|null, from: string, below: string|null, sync: bool|null}>, text_size: bool, sticky: bool, mobile_corner: string, drawer_products: bool, drawer_tone: string, drawer_accent: string, search: bool}|null
     */
    public static function header(mixed $raw, string $locale, string $default): ?array
    {
        if (! is_array($raw)) {
            return null;
        }

        $items = [];
        $stored = is_array($raw['top_bar'] ?? null) && is_array($raw['top_bar']['items'] ?? null) ? $raw['top_bar']['items'] : [];
        foreach ($stored as $item) {
            if (count($items) >= self::MAX_TOP_BAR_ITEMS) {
                break;
            }
            if (! is_array($item) || ! in_array($item['kind'] ?? null, self::TOP_BAR_KINDS, true)) {
                continue;
            }
            $kind = (string) $item['kind'];
            // «Lấy từ»: true = the company information, false = the words typed here, absent = an item
            // stored before the choice existed (withBusiness() decides).
            $sync = $kind !== 'link' && is_bool($item['sync'] ?? null) ? $item['sync'] : null;
            $text = self::text($item['text'] ?? null, $locale, $default, self::MAX_TOP_BAR_TEXT);
            if ($text === null && $sync !== true) {
                continue;
            }
            $text ??= '';

            $href = match ($kind) {
                'phone' => SafeLink::tel($item['value'] ?? null),
                'email' => SafeLink::mailto($item['value'] ?? null),
                'link' => self::own(SafeLink::href($item['url'] ?? null)),
                default => null,
            };
            if ($kind === 'link' && $href === null) {
                continue;   // a link item without a safe link is not shown at all
            }

            $from = in_array($item['from'] ?? null, self::BREAKPOINTS, true) ? (string) $item['from'] : 'xs';
            $below = in_array($item['phone_only_below'] ?? null, ['sm', 'md', 'lg'], true) ? (string) $item['phone_only_below'] : null;

            $items[] = ['kind' => $kind, 'text' => $text, 'href' => $href, 'from' => $from, 'below' => $below, 'sync' => $sync];
        }

        return [
            'top_bar' => $items,
            'text_size' => ($raw['text_size'] ?? false) === true,
            'sticky' => ($raw['sticky'] ?? true) !== false,
            // The phone menu's "Sản phẩm" tab: on unless the site switches it off.
            'drawer_products' => ($raw['drawer_products'] ?? true) !== false,
            // The phone menu's tone: auto (the header bar's), light or dark; missing or anything else is light.
            'drawer_tone' => in_array($raw['drawer_tone'] ?? null, self::DRAWER_TONES, true) ? (string) $raw['drawer_tone'] : 'light',
            // The phone menu's accent colour (icons, the selected tab's underline, the current row's bar): neutral unless set to the brand.
            'drawer_accent' => in_array($raw['drawer_accent'] ?? null, self::DRAWER_ACCENTS, true) ? (string) $raw['drawer_accent'] : 'neutral',
            // What the phone header's right corner offers: call, search, cart or nothing (search and cart draw nothing until the site has them).
            'mobile_corner' => in_array($raw['mobile_corner'] ?? null, self::MOBILE_CORNERS, true) ? (string) $raw['mobile_corner'] : 'call',
            // "Có tìm kiếm": the site search (header button, the 404 page's box, /tim-kiem) is on unless switched off.
            'search' => self::searchOn($raw),
        ];
    }

    /**
     * The top bar says what «Thông tin chung» says: an item that takes it from there, and among the
     * items with no choice stored the first address, phone and email, show the company's own value once
     * it is filled in, so changing it there changes the bar too. The label written before a colon
     * ("Hotline: …") stays; a phone or email item whose words hold no number or mailbox of their own
     * ("Gọi tư vấn") keeps them and only dials or writes to the company's. An item set to its own words, and any item with no company
     * value, stays as stored; one with neither is not shown.
     *
     * @param  array<string, mixed>  $header  a normalised header (header())
     * @param  array<string, mixed>|null  $business  the business identity in the page's language
     * @return array<string, mixed>
     */
    public static function withBusiness(array $header, ?array $business): array
    {
        $taken = [];
        $items = [];
        foreach (Cast::arr($header['top_bar'] ?? null) as $item) {
            $item = Cast::arr($item);
            $kind = Cast::string($item['kind'] ?? null);
            $sync = $item['sync'] ?? null;
            if ($business !== null && ($sync === true || ($sync === null && ! isset($taken[$kind])))) {
                $item = self::businessItem($item, $kind, $business);
            }
            $taken[$kind] = true;
            if (Cast::string($item['text'] ?? null) !== '') {
                $items[] = $item;
            }
        }
        $header['top_bar'] = $items;

        return $header;
    }

    /**
     * @param  array<array-key, mixed>  $item
     * @param  array<string, mixed>  $business
     * @return array<array-key, mixed>
     */
    private static function businessItem(array $item, string $kind, array $business): array
    {
        $value = match ($kind) {
            // The number the footer shows: the hotline, else the phone when the hotline cannot be dialled.
            'phone' => RowItems::phones([['number' => $business['hotline'] ?? null], ['number' => $business['phone'] ?? null]])[0]['number'] ?? null,
            'email', 'address' => $business[$kind] ?? null,
            default => null,
        };
        $value = PlainText::singleLine(Cast::string($value));
        if (! PlainText::hasVisible($value)) {
            return $item;
        }
        if ($kind !== 'address') {
            $href = $kind === 'phone' ? SafeLink::tel($value) : SafeLink::mailto($value);
            if ($href === null) {
                return $item;
            }
            $item['href'] = $href;
        }

        $text = Cast::string($item['text'] ?? null);
        $holdsValue = $text === '' || match ($kind) {
            // A number however it is grouped ("09 00 00 00 00", "1022"), opening hours set aside; "24/7" is not one.
            'phone' => preg_match('/\d(?:[\s.\-()]*\d){3,}/', (string) preg_replace('/\b\d{1,2}[:.h]\d{2}\b/u', '', $text)) === 1,
            'email' => str_contains($text, '@'),
            default => true,
        };
        if ($holdsValue) {
            $label = preg_match('/\A(?:[^:：]|(?<=\d):(?=\d\d(?!\d))){1,60}(?:(?<!\d)[:：]|[:：](?!\d\d(?!\d)))\s*/u', $text, $found) === 1 ? $found[0] : '';
            $item['text'] = $label.$value;
        }

        return $item;
    }

    /**
     * The notice bar's text for a page in `$locale` (the `storefront.notice` setting): null while the bar is
     * off or that language has no text. Another language's text is never shown in its place.
     *
     * @param  mixed  $raw  the stored `storefront.notice` value
     */
    public static function notice(mixed $raw, string $locale): ?string
    {
        if (! is_array($raw) || ($raw['on'] ?? null) !== true) {
            return null;
        }
        $text = PlainText::singleLine(Cast::string(Cast::arr($raw['texts'] ?? null)[$locale] ?? null));

        return PlainText::hasVisible($text) ? $text : null;
    }

    /**
     * Whether the website's search is on ("Có tìm kiếm", a key of the `storefront.header` setting): on
     * unless the stored value is exactly false, so a site with no header setting, or with a value
     * that is not a yes/no, keeps it.
     *
     * @param  mixed  $raw  the stored `storefront.header` value
     */
    public static function searchOn(mixed $raw): bool
    {
        return ! is_array($raw) || ($raw['search'] ?? true) !== false;
    }

    /**
     * Whether the phone menu is drawn dark. Light is the default; `auto` takes the header bar's tone, and the
     * bar is dark (--color-dark) on every site, so `auto` gives the dark drawer, as `dark` does.
     *
     * @param  array<string, mixed>  $header  a normalised header (header())
     */
    public static function drawerDark(array $header): bool
    {
        return in_array($header['drawer_tone'] ?? 'light', ['auto', 'dark'], true);
    }

    /**
     * Whether the website has a footer of its own, so the rich one shows; with none, the classic one does.
     * A row that only holds the website's places is none.
     */
    public static function hasFooter(mixed $raw): bool
    {
        return is_array($raw) && ($raw[self::PLACES_ONLY] ?? null) !== true;
    }

    /**
     * @param  mixed  $raw  the stored `storefront.footer` value (an array when set)
     * @param  list<string>  $mapHosts  hosts a map link may point at (empty = any web host)
     * @return array{about: string|null, region: string, columns_fallback: 'primary'|null, license_issuer: string|null, show_contact: bool, factories: list<array{title: string, area: int|null, name: string|null, address: string|null, map_url: string|null, directions_url: string|null}>, start_year: int|null, holder: string|null, credit: array{label: string, url: string|null}|null}|null
     */
    public static function footer(mixed $raw, string $locale, string $default, array $mapHosts = []): ?array
    {
        if (! is_array($raw) || ! self::hasFooter($raw)) {
            return null;
        }

        $legal = is_array($raw['legal'] ?? null) ? $raw['legal'] : [];
        $copyright = is_array($raw['copyright'] ?? null) ? $raw['copyright'] : [];
        $region = $raw['columns_menu_region'] ?? 'footer';

        $factories = [];
        foreach (is_array($raw['factories'] ?? null) ? $raw['factories'] : [] as $factory) {
            if (count($factories) >= self::MAX_FACTORIES) {
                break;
            }
            if (! is_array($factory)) {
                continue;
            }
            $title = self::text($factory['title'] ?? null, $locale, $default, self::MAX_FOOTER_TEXT);
            if ($title === null) {
                continue;
            }
            $area = $factory['area_m2'] ?? null;
            $query = $factory['map_query'] ?? null;
            $lat = self::degrees($factory['lat'] ?? null, 90);
            $lng = self::degrees($factory['lng'] ?? null, 180);
            $factories[] = [
                'title' => $title,
                'area' => is_int($area) && $area >= 1 && $area <= 10_000_000 ? $area : null,
                'name' => self::text($factory['name'] ?? null, $locale, $default, self::MAX_FOOTER_TEXT),
                'address' => self::text($factory['address'] ?? null, $locale, $default, self::MAX_FOOTER_TEXT),
                'map_url' => self::external($factory['map_url'] ?? null, $mapHosts),
                // Route planner to the factory's coordinates (else its map search text); null when it has neither.
                'directions_url' => BranchMap::urls([
                    'map_query' => is_string($query) && trim($query) !== '' && mb_strlen($query) <= self::MAX_MAP_QUERY && preg_match('/[\x00-\x1F\x7F]/u', $query) === 0 ? trim($query) : null,
                    'lat' => $lat !== null && $lng !== null ? $lat : null,
                    'lng' => $lat !== null && $lng !== null ? $lng : null,
                    'approximate' => false,
                ], $locale)['dir'] ?? null,
            ];
        }

        $credit = null;
        if (is_array($raw['credit'] ?? null)) {
            $label = self::text($raw['credit']['label'] ?? null, $locale, $default, self::MAX_FOOTER_TEXT);
            if ($label !== null) {
                $credit = ['label' => $label, 'url' => self::external($raw['credit']['url'] ?? null)];
            }
        }

        $startYear = $copyright['start_year'] ?? null;

        return [
            'about' => self::text($raw['about'] ?? null, $locale, $default, self::MAX_FOOTER_TEXT),
            'region' => is_string($region) && preg_match(self::REGION_PATTERN, $region) === 1 ? $region : 'footer',
            'columns_fallback' => ($raw['columns_fallback'] ?? null) === 'primary' ? 'primary' : null,
            'license_issuer' => self::text($legal['license_issuer'] ?? null, $locale, $default, self::MAX_FOOTER_TEXT),
            'show_contact' => ($legal['show_contact'] ?? true) !== false,
            'factories' => $factories,
            'start_year' => is_int($startYear) && $startYear >= 1900 && $startYear <= 9999 ? $startYear : null,
            'holder' => self::text($copyright['holder'] ?? null, $locale, $default, self::MAX_FOOTER_TEXT),
            'credit' => $credit,
        ];
    }

    /**
     * The link columns of a rich footer that falls back to the main menu (`columns_fallback: 'primary'`):
     * the menu of its area, else the main menu's top-level links in one column under $heading (what
     * the classic footer lists), so such a footer never loses its links. An item
     * with no page of its own links nowhere and is left out. Pure: no query.
     *
     * @param  array<mixed>  $menu  the resolved menu of the footer's area
     * @param  array<mixed>  $main  the resolved main menu
     * @return array<mixed>
     */
    public static function footerColumns(array $menu, array $main, string $heading): array
    {
        if ($menu !== []) {
            return $menu;
        }
        $links = [];
        foreach ($main as $item) {
            if (is_array($item) && ($item['url'] ?? '#') !== '#') {
                $links[] = ['children' => []] + $item;
            }
        }

        return $links === [] ? [] : [['label' => $heading, 'url' => '#', 'active' => false, 'children' => $links]];
    }

    /**
     * The list of places with a key of its own on each: what names a place wherever it is chosen, so a page that
     * shows «this place» still shows it after its name changed or the list was put in another order. A list
     * written before places had keys gets them here, the same ones each time it is read, until the next write
     * stores them (BranchList::stored). An item that is no place is left as it is. Pure.
     *
     * @param  array<array-key, mixed>  $items
     * @return list<mixed>
     */
    public static function keyed(array $items): array
    {
        $items = array_values($items);
        $taken = [];
        $without = [];
        foreach ($items as $i => $item) {
            if (! is_array($item)) {
                continue;
            }
            $key = $item['key'] ?? null;
            if (self::isPlaceKey($key) && ! isset($taken[$key])) {
                $taken[$key] = true;
            } else {
                $without[] = $i;
            }
        }
        foreach ($without as $i) {
            $item = Cast::arr($items[$i]);
            $title = $item['title'] ?? null;
            $words = is_array($title) ? array_find(array_map(Cast::string(...), $title), static fn (string $text): bool => trim($text) !== '') : $title;
            $item['key'] = self::placeKey(Cast::string($words), array_map(strval(...), array_keys($taken)));
            $taken[$item['key']] = true;
            $items[$i] = $item;
        }

        return array_values($items);
    }

    /** @phpstan-assert-if-true =string $key */
    public static function isPlaceKey(mixed $key): bool
    {
        return is_string($key) && preg_match(self::BRANCH_KEY_PATTERN, $key) === 1 && ! in_array($key, self::RESERVED_PLACE_KEYS, true);
    }

    /**
     * A key for a place: its name as a slug, made unique among $taken.
     *
     * @param  list<string>  $taken
     */
    public static function placeKey(string $name, array $taken): string
    {
        $base = Slugger::make($name, max: 36);
        $base = preg_match(self::BRANCH_KEY_PATTERN, $base) === 1 ? $base : 'chi-nhanh';
        $key = $base;
        for ($n = 2; in_array($key, $taken, true) || ! self::isPlaceKey($key); $n++) {
            $key = $base.'-'.$n;
        }

        return $key;
    }

    /**
     * The site's branches and factories with every field, for a branch map or card list: the same
     * `storefront.footer.factories` list the footer reads (the footer keeps its own shorter shape and
     * its first MAX_FACTORIES), up to MAX_BRANCHES, an item without a title left out as the footer
     * does. Each value is read defensively, as footer() does: texts in the page's language, a map
     * link that passes SafeLink, a key of the place's own (keyed()), a map search
     * text of at most MAX_MAP_QUERY characters, a phone number that can be dialled, coordinates only as an in-range pair, the picture as
     * the library id the settings check stored (resolved by the caller, in one query for the list).
     * Pure: no query.
     *
     * @param  mixed  $raw  the stored `storefront.footer` value (an array when set)
     * @param  list<string>  $mapHosts  hosts a map link may point at (empty = any web host)
     * @param  int  $limit  the first places alone, for a caller that shows no more
     * @return list<array{key: string, title: string, full_name: string|null, locality: string|null, area: int|null, name: string|null, address: string|null, phone: string|null, map_url: string|null, map_query: string|null, lat: float|null, lng: float|null, approximate: bool, image_media_id: int|null}>
     */
    public static function branches(mixed $raw, string $locale, string $default, array $mapHosts = [], int $limit = self::MAX_BRANCHES): array
    {
        $branches = [];
        foreach (self::keyed(is_array($raw) ? Cast::arr($raw['factories'] ?? null) : []) as $item) {
            if (count($branches) >= min($limit, self::MAX_BRANCHES)) {
                break;
            }
            if (! is_array($item)) {
                continue;
            }
            $title = self::text($item['title'] ?? null, $locale, $default, self::MAX_FOOTER_TEXT);
            if ($title === null) {
                continue;
            }

            $area = $item['area_m2'] ?? null;
            $query = $item['map_query'] ?? null;
            $query = is_string($query) && trim($query) !== '' && mb_strlen($query) <= self::MAX_MAP_QUERY && preg_match('/[\x00-\x1F\x7F]/u', $query) === 0 ? trim($query) : null;
            $lat = self::degrees($item['lat'] ?? null, 90);
            $lng = self::degrees($item['lng'] ?? null, 180);
            $image = $item['image_media_id'] ?? null;
            $phone = $item['phone'] ?? null;

            $branches[] = [
                'key' => Cast::string($item['key'] ?? null),
                'title' => $title,
                'full_name' => self::text($item['full_name'] ?? null, $locale, $default, self::MAX_FOOTER_TEXT),
                'locality' => self::text($item['locality'] ?? null, $locale, $default, self::MAX_FOOTER_TEXT),
                'area' => is_int($area) && $area >= 1 && $area <= 10_000_000 ? $area : null,
                'name' => self::text($item['name'] ?? null, $locale, $default, self::MAX_FOOTER_TEXT),
                'address' => self::text($item['address'] ?? null, $locale, $default, self::MAX_FOOTER_TEXT),
                'phone' => is_string($phone) && SafeLink::tel($phone) !== null ? trim($phone) : null,
                'map_url' => self::external($item['map_url'] ?? null, $mapHosts),
                'map_query' => $query,
                'lat' => $lat !== null && $lng !== null ? $lat : null,
                'lng' => $lat !== null && $lng !== null ? $lng : null,
                'approximate' => ($item['approximate'] ?? false) === true,
                'image_media_id' => is_int($image) && $image >= 1 ? $image : null,
            ];
        }

        return $branches;
    }

    /**
     * The stored `storefront.footer` value with the places alone that may have something to show on a map: an
     * address in the page's language or the main one, or a position that is not a guess. For a caller that wants the first few of those (branches()).
     */
    public static function located(mixed $raw, string $locale, string $default): mixed
    {
        if (! is_array($raw)) {
            return $raw;
        }
        $raw['factories'] = array_values(array_filter(Cast::arr($raw['factories'] ?? null), static fn (mixed $item): bool => is_array($item) && (
            (isset($item['lat'], $item['lng']) && ($item['approximate'] ?? false) !== true)
            || self::text($item['address'] ?? null, $locale, $default, 1) !== null
        )));

        return $raw;
    }

    /** A coordinate in degrees within ±$limit, as a float; null for anything else. */
    private static function degrees(mixed $value, int $limit): ?float
    {
        if (! is_int($value) && ! is_float($value)) {
            return null;
        }
        $value = (float) $value;

        return is_finite($value) && abs($value) <= $limit ? $value : null;
    }

    /**
     * The site's social profiles the footer can show: known networks with a safe web link, in the
     * order of NETWORKS. Zalo may be kept as a phone number or an Official Account id: it becomes
     * its zalo.me link.
     *
     * @return list<array{network: string, label: string, url: string, phone: bool}>
     */
    public static function socials(mixed $links): array
    {
        if (! is_array($links)) {
            return [];
        }

        $socials = [];
        foreach (self::NETWORKS as $network => $label) {
            $url = $network === 'zalo' ? self::zalo($links[$network] ?? null) : self::external($links[$network] ?? null);
            if ($url !== null) {
                // `phone`: a Zalo given as a mobile number (a chat link), not an Official Account or page.
                $socials[] = ['network' => $network, 'label' => $label, 'url' => $url,
                    'phone' => $network === 'zalo' && FloatingContact::clean('zalo', trim(Cast::string($links[$network]))) !== null];
            }
        }

        return $socials;
    }

    /**
     * The opening hours as one line in the page's language — "Thứ 2 – Thứ 6, 08:00 – 17:00",
     * "Theo lịch hẹn" — with the site's note after it; null when there is neither.
     */
    public static function hours(mixed $stored, mixed $note): ?string
    {
        $hours = BusinessHours::from($stored);
        $line = match (true) {
            $hours === null => null,
            $hours->byAppointment() => Cast::string(__('storefront.days.appointment')),
            default => Cast::string(__('storefront.hours_range', ['days' => Cast::string(__('storefront.days.'.$hours->days)), 'opens' => $hours->opens, 'closes' => $hours->closes])),
        };
        $note = is_string($note) && trim($note) !== '' ? trim($note) : null;

        return match (true) {
            $line !== null && $note !== null => Cast::string(__('storefront.hours_note', ['hours' => $line, 'note' => $note])),
            default => $line ?? $note,
        };
    }

    /**
     * A Zalo contact as its link: a Vietnamese mobile number or a zalo.me link (the floating
     * contact button's rule), or an Official Account id (digits, not a phone number) — null for
     * anything else.
     */
    public static function zalo(mixed $value): ?string
    {
        if (! is_string($value) || ($value = trim($value)) === '') {
            return null;
        }
        $clean = FloatingContact::clean('zalo', $value);
        if ($clean !== null) {
            return FloatingContact::href('zalo', $clean);
        }

        if (preg_match('~\Ahttps://(?:www\.)?zalo\.me/\S+\z~i', $value) === 1) {
            return self::external($value);   // a group or other zalo.me page
        }

        return preg_match('/\A[1-9]\d{5,19}\z/', $value) === 1 ? 'https://zalo.me/'.$value : null;
    }

    /** Languages written right to left (the base language code). */
    private const array RTL_LANGUAGES = ['ar', 'he', 'fa', 'ur', 'ps', 'sd', 'ug', 'yi', 'dv', 'ckb'];

    /**
     * The language switch: one entry per language the site has published (SiteLocale::public(), the
     * default first), each in its own language ("Tiếng Việt", "English", "日本語"). A language the
     * page itself has no translation in still gets its entry, pointing at that language's home page
     * (`fallback`), so a visitor on a page that exists in one language can still find the others.
     * Links come from the hreflang alternates (translated pages) or $home (PathBuilder's address of a
     * language's home page); none when the site has one public language.
     *
     * @param  list<array{hreflang: string, href: string}>  $alternates  the page's real translations
     * @param  list<string>  $public  the site's public languages, default first
     * @param  callable(string): string  $home  a language's home page address
     * @return list<array{locale: string, name: string, href: string, current: bool, fallback: bool, dir: string}>
     */
    public static function languages(array $alternates, string $current, array $public, callable $home): array
    {
        $hrefs = [];
        foreach ($alternates as $alternate) {
            if ($alternate['hreflang'] !== 'x-default') {
                $hrefs[$alternate['hreflang']] = $alternate['href'];
            }
        }

        $languages = [];
        foreach (array_values(array_unique($public)) as $locale) {
            $languages[] = [
                'locale' => $locale,
                'name' => self::languageName($locale),
                'href' => $hrefs[$locale] ?? $home($locale),
                'current' => $locale === $current,
                'fallback' => ! isset($hrefs[$locale]) && $locale !== $current,
                'dir' => self::dir($locale),
            ];
        }

        return count($languages) > 1 ? $languages : [];
    }

    /** A language's name in that language, first letter capitalised ("Tiếng Việt", "English", "日本語"). */
    public static function languageName(string $locale): string
    {
        $name = class_exists(\Locale::class) ? \Locale::getDisplayName($locale, $locale) : '';
        if (! is_string($name) || $name === '' || $name === $locale) {
            return strtoupper($locale);
        }

        return mb_strtoupper(mb_substr($name, 0, 1)).mb_substr($name, 1);
    }

    /**
     * A language's name in the page's language ("Tiếng Anh", "Tiếng Nhật" on a Vietnamese page), shown small under
     * its own name in the phone menu's language list so a visitor who cannot read the script still finds it. Null when it would say
     * nothing new (the same as the language's own name) or ICU has no name for the code.
     */
    public static function languageGloss(string $locale, string $ownName, string $in = 'vi'): ?string
    {
        if (! class_exists(\Locale::class)) {
            return null;
        }
        $name = \Locale::getDisplayName($locale, $in);
        if (! is_string($name) || strcasecmp($name, $locale) === 0 || mb_strtolower($name) === mb_strtolower($ownName)) {
            return null;
        }

        return mb_strtoupper(mb_substr($name, 0, 1)).mb_substr($name, 1);
    }

    /** The text direction of a language: "rtl" for Arabic, Hebrew, Persian…, else "ltr". */
    public static function dir(string $locale): string
    {
        $base = strtolower(strtok(str_replace('_', '-', $locale), '-') ?: $locale);

        return in_array($base, self::RTL_LANGUAGES, true) ? 'rtl' : 'ltr';
    }

    /**
     * The `og:locale` of a language: language_TERRITORY ("vi_VN", "en_US", "ja_JP"), the territory
     * taken from the code ("en-GB" → "en_GB") or, when it has none, from the language's most likely
     * one (ICU). A code ICU cannot place is returned as given.
     */
    public static function ogLocale(string $locale): string
    {
        $tag = str_replace('_', '-', $locale);
        if (! class_exists(\Locale::class)) {
            return $locale;
        }
        $region = \Locale::getRegion($tag);
        if ($region === '') {
            $likely = \Locale::addLikelySubtags($tag);
            $region = is_string($likely) ? \Locale::getRegion($likely) : '';
        }
        $language = \Locale::getPrimaryLanguage($tag);

        return $region !== '' && $language !== '' ? $language.'_'.$region : $locale;
    }

    /**
     * Whether a menu item is on the way to the current page: it links to a level above the page
     * (marked by withTrail), or something below it is the current page or such a level. The
     * parent of the active page is highlighted too.
     *
     * @param  array<mixed>  $item  a resolved menu node {label, url, active, trail?, children}
     */
    public static function inTrail(array $item): bool
    {
        if (! empty($item['trail'])) {
            return true;
        }
        foreach (is_array($item['children'] ?? null) ? $item['children'] : [] as $child) {
            if (is_array($child) && (! empty($child['active']) || self::inTrail($child))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The menus of a page with the items that link to a level above it marked (`trail`): the
     * levels of its breadcrumb between the home page and the page itself, so a post or product
     * marks the section it sits in ("Dự án" on a project, "Tin tức" on a news post) even when its
     * own address is not in the menu. The home link and the page itself are left out (the page is
     * already `active`). Pure: no query.
     *
     * @param  array<string, mixed>  $extra  the page's layout variables (menu, mobileMenu, headerRows, breadcrumb)
     * @param  string|null  $host  the request's host (links on it count as paths of this site); null = the current request's
     * @return array<string, mixed>
     */
    public static function withTrail(array $extra, ?string $host = null): array
    {
        $host ??= self::requestHost();
        $crumbs = is_array($extra['breadcrumb'] ?? null) ? array_values($extra['breadcrumb']) : [];
        $paths = [];
        foreach (array_slice($crumbs, 1, -1) as $crumb) {
            $path = is_array($crumb) && is_string($crumb['href'] ?? null) ? MenuPath::normalize($crumb['href'], $host) : null;
            if ($path !== null) {
                $paths[$path] = true;
            }
        }
        if ($paths === []) {
            return $extra;
        }
        foreach (['menu', 'mobileMenu'] as $key) {
            if (is_array($extra[$key] ?? null)) {
                $extra[$key] = self::markTrail($extra[$key], $paths, $host);
            }
        }
        if (is_array($extra['headerRows'] ?? null)) {
            $extra['headerRows'] = self::markRows($extra['headerRows'], $paths, $host);
        }

        return $extra;
    }

    /**
     * The same marks on the main menu inside a header made of rows, wherever a row or its copy over a picture holds it.
     *
     * @param  array<mixed>  $part
     * @param  array<string, true>  $paths
     * @return array<mixed>
     */
    private static function markRows(array $part, array $paths, string $host): array
    {
        foreach ($part as $key => $value) {
            if (is_array($value)) {
                $part[$key] = $key === 'rwMenu' ? self::markTrail($value, $paths, $host) : self::markRows($value, $paths, $host);
            }
        }

        return $part;
    }

    /**
     * @param  array<mixed>  $items
     * @param  array<string, true>  $paths  normalised paths (MenuPath)
     * @return array<mixed>
     */
    private static function markTrail(array $items, array $paths, string $host): array
    {
        foreach ($items as $i => $item) {
            if (! is_array($item)) {
                continue;
            }
            $path = is_string($item['url'] ?? null) ? MenuPath::normalize($item['url'], $host) : null;
            if ($path !== null && isset($paths[$path]) && empty($item['active'])) {
                $item['trail'] = true;
            }
            if (is_array($item['children'] ?? null) && $item['children'] !== []) {
                $item['children'] = self::markTrail($item['children'], $paths, $host);
            }
            $items[$i] = $item;
        }

        return $items;
    }

    /**
     * Whether the rich header's desktop menu is too wide for a 1024px laptop, so the header keeps
     * the menu button up to 1280px (`sf-header--menu-xl`); a shorter menu shows from 1024px.
     * Decided from the menu alone, before any browser measures it: the top-level items a laptop
     * shows, by their label length plus what each draws beside it (padding, chevron, icon, badge).
     * Calibrated on Chromium at the default text size: An Vinh's nine items (71 label characters,
     * one heading-only parent, two parents with a page) measure 837px and estimate 887px; the room
     * at 1024px is 698px (1024 less a 15px scroll bar, the 2rem side padding, a 200px logo, the
     * 1rem gap and the menu's 1.5rem offset). With the site search on, its button at the end of the
     * menu row takes 69px of that room (698 → 629px).
     * An item that only opens a large panel is not in the phone menu, where a laptop could not reach it:
     * it is left out of the sum, so that it is never what folds the menu. The links beside it still can.
     *
     * @param  mixed  $menu  the resolved desktop menu (a list of menu nodes)
     * @param  bool  $search  whether the menu row also carries the search button
     */
    public static function menuNeedsXl(mixed $menu, bool $search = false): bool
    {
        $listed = array_filter(is_array($menu) ? $menu : [], static fn (mixed $item): bool => ! is_array($item)
            || ($item['url'] ?? '#') !== '#' || ! empty($item['children']));

        return self::menuWidth($listed) > self::MENU_ROOM_LG - ($search ? self::MENU_SEARCH : 0);
    }

    /** How wide the desktop menu is on one line, in pixels, worked out from its words. */
    public static function menuWidth(mixed $menu): float
    {
        $width = 0.0;
        $count = 0;
        foreach (is_array($menu) ? $menu : [] as $item) {
            if (! is_array($item) || ($item['device'] ?? 'all') === 'phone') {
                continue;
            }
            // a list and a large panel both open from a chevron; a leaf that links nowhere and opens nothing is not drawn
            $opens = ! empty($item['children']) || ! empty($item['panel']);
            if (($item['url'] ?? '#') === '#' && ! $opens) {
                continue;
            }
            $count++;
            $width += self::MENU_CHAR * mb_strlen(is_string($item['label'] ?? null) ? $item['label'] : '') + self::MENU_ITEM;
            if ($opens) {
                $width += ($item['url'] ?? '#') === '#' ? self::MENU_ICON : self::MENU_CHEVRON;
            }
            if (is_string($item['icon'] ?? null)) {
                $width += self::MENU_ICON;
            }
            if (is_string($item['badge'] ?? null)) {
                $width += self::MENU_BADGE;
            }
        }

        return $width + self::MENU_GAP * max(0, $count - 1);
    }

    /**
     * The classes a menu item adds to its list row: " sf-only-desk" / " sf-only-mob" for an item
     * shown only on a computer or only on a phone ("Hiện trên"), and the class a header row gives it, else nothing.
     *
     * @param  array<mixed>  $item  a resolved menu node
     */
    public static function menuItemClass(array $item): string
    {
        return match ($item['device'] ?? 'all') {
            'desktop' => ' sf-only-desk',
            'phone' => ' sf-only-mob',
            default => '',
        }.(is_string($item['row_class'] ?? null) ? ' '.$item['row_class'] : '');
    }

    /**
     * Whether a page opens with a large picture, so a header row may lie over it: its first block is a band
     * that draws one (a hero, a slider, a title band) and its picture is there. Not a slider with a list or
     * photos beside it (.sf-hs): the row would cover them (as PageFrame::liesUnder()).
     *
     * @param  string|null  $lead  the type of the page's first block
     * @param  string  $html  that block as it is printed, with what follows it
     */
    public static function opensWithPicture(?string $lead, string $html): bool
    {
        $first = in_array($lead, ['hero', 'hero_slider', 'page_header'], true) ? (string) strstr($html, '</section>', true) : '';

        return str_contains($first, '<img') && ! str_contains($first, '<div class="sf-hs ');
    }

    /**
     * One menu item's text, for every menu the theme draws: the optional icon (only names of the
     * website's own set reach a node), the label, a badge ("Mới", "Hot"…, which the resolver drops
     * once past its end date) and, where the area shows one ($withDesc), the short description.
     * Every value is escaped; the description is plain text. An item with none of these is its
     * bare label, exactly as before they existed. In the phone menu ($drawer) the text, description and
     * badge always sit in one `sf-nav__t` span after the icon: the label column every row lines up on.
     *
     * @param  array<mixed>  $item  a resolved menu node
     */
    public static function menuLabel(array $item, bool $withDesc = false, bool $drawer = false): HtmlString
    {
        $label = e(is_string($item['label'] ?? null) ? $item['label'] : '');
        $icon = self::menuIcon($item, $drawer);
        $badge = is_string($item['badge'] ?? null) ? $item['badge'] : null;
        $desc = $withDesc && is_string($item['description'] ?? null) && $item['description'] !== '' ? $item['description'] : null;
        if (! $drawer && $icon === null && $badge === null && $desc === null) {
            return new HtmlString($label);
        }

        // The phone menu draws the icon at 20px with its own class (its colour follows the row's state there).
        $html = $icon === null ? '' : trim(view('theme::partials.sf-icon', $drawer ? ['name' => $icon, 'size' => 20, 'iconClass' => 'sf-nav__ic'] : ['name' => $icon, 'size' => 16])->render());
        $text = match (true) {
            $desc !== null => '<span class="sf-menu__text"><span>'.$label.'</span><span class="sf-menu__desc">'.e($desc).'</span></span>',
            $drawer => $label,
            default => '<span>'.$label.'</span>',
        };
        if ($badge !== null) {
            $text .= '<span class="sf-menu__badge">'.e(__('storefront.menu_badge_'.$badge)).'</span>';
        }

        return new HtmlString($html.($drawer ? '<span class="sf-nav__t">'.$text.'</span>' : $text));
    }

    /**
     * A menu item's own icon: a name of the website's set, else null. In the phone menu ($drawer) a row
     * with none of its own gets the automatic one the resolver picked ('auto_icon'); the desktop menu never does.
     *
     * @param  array<mixed>  $item  a resolved menu node
     */
    public static function menuIcon(array $item, bool $drawer = false): ?string
    {
        foreach ($drawer ? ['icon', 'auto_icon'] : ['icon'] as $key) {
            if (is_string($item[$key] ?? null) && StorefrontIcons::has($item[$key])) {
                return $item[$key];
            }
        }

        return null;
    }

    /**
     * Whether the phone menu draws an icon column: some top-level row (not a call-to-action button) has an
     * icon, its own or the automatic one. Without one every label starts on the 24px column.
     *
     * @param  array<mixed>  $menu  a resolved menu tree
     */
    public static function drawerHasIcons(array $menu): bool
    {
        foreach ($menu as $item) {
            if (is_array($item) && empty($item['cta']) && self::menuIcon($item, true) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * The "Tổng quan <name>" row a phone-menu group starts with: the group's own page, when it has one
     * and none of its children links the same address already (the same exact-address test that marks
     * the current page). Null when no such row is drawn.
     *
     * @param  array<mixed>  $item  a resolved menu node with children
     * @return array{label: string, url: string, active: bool, attrs: array<mixed>}|null
     */
    public static function drawerOverview(array $item, ?string $host = null): ?array
    {
        $host ??= self::requestHost();
        $url = is_string($item['url'] ?? null) ? $item['url'] : '#';
        if ($url === '#') {
            return null;
        }
        foreach (is_array($item['children'] ?? null) ? $item['children'] : [] as $child) {
            if (is_array($child) && is_string($child['url'] ?? null) && MenuPath::same($child['url'], $url, $host)) {
                return null;
            }
        }

        return [
            'label' => Cast::string(__('storefront.menu_overview', ['label' => is_string($item['label'] ?? null) ? $item['label'] : ''])),
            'url' => $url,
            'active' => ! empty($item['active']),
            'attrs' => is_array($item['attrs'] ?? null) ? $item['attrs'] : [],
        ];
    }

    /**
     * The phone menu shows three levels at most (a menu may be five deep): a row on the third level is
     * never a parent, so the rows below it (levels four and five) follow it as third-level rows, depth
     * first, and no link is lost. A third-level heading without a page ("#") goes with its group: it would
     * be a row that opens nothing. The desktop menu keeps its depth: only the drawer is passed through here.
     *
     * @param  array<mixed>  $items  menu nodes {label, url, children, …}
     * @return list<array<mixed>>
     */
    public static function drawerCapDepth(array $items, int $level = 1): array
    {
        $out = [];
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $children = is_array($item['children'] ?? null) ? array_values($item['children']) : [];
            if ($level < 3) {
                $item['children'] = self::drawerCapDepth($children, $level + 1);
                $out[] = $item;

                continue;
            }
            $item['children'] = [];
            // A heading with no page of its own ("#") only named its group: with the group moved up it has nothing to open.
            if (($item['url'] ?? null) !== '#' || $children === []) {
                $out[] = $item;
            }
            foreach (self::drawerCapDepth($children, 3) as $below) {
                $out[] = $below;
            }
        }

        return $out;
    }

    /** The current request's host, or '' where no request is bound (a unit test): then only plain paths match. */
    private static function requestHost(): string
    {
        $container = Container::getInstance();

        return $container->bound('request') ? $container->make('request')->getHost() : '';
    }

    /** Whether any item of a menu tree has children (it then needs the disclosure script). */
    public static function hasSubmenus(mixed $menu): bool
    {
        foreach (is_array($menu) ? $menu : [] as $item) {
            if (is_array($item) && ! empty($item['children'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The page scripts the menu's large panels need (MenuResolver puts them on each panel's item), as
     * the view flags the head reads.
     *
     * @return array<string, true>
     */
    public static function panelScripts(mixed $menu): array
    {
        $flags = [];
        foreach (is_array($menu) ? $menu : [] as $item) {
            if (is_array($item) && is_array($item['panel_scripts'] ?? null)) {
                foreach ($item['panel_scripts'] as $flag => $on) {
                    if (is_string($flag) && $on === true) {
                        $flags[$flag] = true;
                    }
                }
            }
        }

        return $flags;
    }

    /**
     * The visitor's saved text size (Vừa / Lớn / Cực lớn), applied before the first paint. It is
     * inlined in the head so it costs no request, and the storefront CSP allows exactly this text
     * by its hash (see textSizeBootHash()), so no other inline script can run.
     */
    public const string TEXT_SIZE_BOOT = "try{var s=localStorage.getItem('sf-fs');if(s==='l'||s==='xl')document.documentElement.setAttribute('data-fs',s)}catch(e){}";

    /** The CSP source that allows TEXT_SIZE_BOOT and nothing else. */
    public static function textSizeBootHash(): string
    {
        return "'sha256-".base64_encode(hash('sha256', self::TEXT_SIZE_BOOT, true))."'";
    }

    /**
     * The header of a page that shows it only once the visitor scrolls (theme::partials.header prints this inside
     * the header's box, before the header): hides it (--on) before the first paint and shows it (--in) past 60% of
     * the window, or past half of what a shorter page can scroll, and always at the page's end (a phone whose
     * address bar has gone shows more of the page, which then scrolls less); it slides (--go) from the first
     * scroll on, never as the page opens. A page that cannot scroll has the website's own header in its place: the scroll that
     * header itself adds does not hide it again. Counted anew whenever the page or the window changes its height.
     * It is the whole behaviour, so a browser that does not run it has the website's own header. Double
     * quotes only, no backslash: tests/js/sf-late.test.mjs reads it from here.
     */
    public const string LATE_HEADER_BOOT = 'try{(function(h,d,c,f){c.add("sf-late--on");f=function(e){var m=d.scrollHeight-d.clientHeight,t=h.offsetHeight;document.readyState=="loading"||c.toggle("sf-late--on",m>(c.contains("sf-late--on")?1:t+1));c.toggle("sf-late--in",m>1&&(scrollY>Math.min(innerHeight*.6,m/2)||scrollY+innerHeight>=d.scrollHeight-1));e.type=="scroll"&&c.add("sf-late--go");t&&d.style.setProperty("--sf-late",t+"px")};addEventListener("scroll",f,{passive:true});addEventListener("resize",f);document.addEventListener("readystatechange",f);new ResizeObserver(f).observe(d)})(document.currentScript.parentNode,document.documentElement,document.currentScript.parentNode.classList)}catch(e){}';

    /** The CSP source that allows LATE_HEADER_BOOT and nothing else. */
    public static function lateHeaderBootHash(): string
    {
        return "'sha256-".base64_encode(hash('sha256', self::LATE_HEADER_BOOT, true))."'";
    }

    /**
     * Shows the consent bar before the first paint (theme::partials.consent-bar prints it right after
     * the hidden bar): unhides the bar when the visitor's consent cookie holds no answer for this page's
     * notice, by the rules resources/js/sf-consent.js reads it with, measures it (the height it needs
     * for its title, two lines and buttons into --sf-cookie-min, by the module's own sum, and marks stacked
     * buttons data-sf-stacked, as the module does, so where
     * scrollbars take no width the bar does not grow once it is seen; then its height into
     * --sf-consent-h) and keeps a tap on one of its buttons that lands before that module attaches
     * (data-sf-consent-wait, which the module takes and replays). It decides nothing else: the module
     * stays the judge of consent and hides or shows the bar again when it disagrees. When the page has
     * loaded (module scripts have run by then) and the module never marked it (data-sf-consent-ready on
     * <html>: blocked, no network, an old browser), it hides the bar it showed again, so no button that
     * does nothing stays.
     *
     * Fixed bytes, so the storefront CSP allows it by one hash (consentBarBootHash()) on every website
     * and the edge keeps one copy of the page: what differs per page rides attributes of the script
     * (data-sf-consent-boot = `<locale>:<version>` of the notice shown; data-s on a platform subdomain,
     * where only the `__Host-` cookie counts, even over plain HTTP). Double quotes only inside, so this
     * PHP literal holds the script byte for byte (tests/js/sf-consent.test.mjs reads it from here).
     */
    public const string CONSENT_BAR_BOOT = 'try{var r=document.documentElement,s=document.currentScript,b=s.previousElementSibling,h=s.getAttribute("data-sf-consent-boot"),n=(location.protocol==="http:"&&!s.hasAttribute("data-s")?"bs_consent":"__Host-bs_consent")+"=",c=document.cookie.split(";").map(function(x){return x.trim()}).filter(function(x){return x.indexOf(n)===0}),m=c.length===1&&/^v2\.[01]{3}\.([^;\s]+)$/.exec(c[0].slice(n.length));if(!(m&&m[1].split("~").indexOf(h)>=0)){b.hidden=false;var q=function(x){return b.querySelector(".sf-cookie__"+x)},y=q("body");b.style.setProperty("--sf-cookie-min",Math.ceil(y.offsetTop-q("title").offsetTop+2*parseFloat(getComputedStyle(y).lineHeight)+q("actions").offsetHeight)+"px");if(getComputedStyle(q("actions")).flexDirection==="column"){b.setAttribute("data-sf-stacked","")}r.style.setProperty("--sf-consent-h",b.offsetHeight+"px");b.setAttribute("data-sf-consent-wait","");b.addEventListener("click",function(e){var t=b.hasAttribute("data-sf-consent-wait")&&e.target.closest("[data-sf-consent-do]");if(t){b.setAttribute("data-sf-consent-wait",t.getAttribute("data-sf-consent-do"))}},true);addEventListener("load",function(){if(!r.hasAttribute("data-sf-consent-ready")){b.hidden=true;r.style.removeProperty("--sf-consent-h")}})}}catch(e){}';

    /** The CSP source that allows CONSENT_BAR_BOOT and nothing else. */
    public static function consentBarBootHash(): string
    {
        return "'sha256-".base64_encode(hash('sha256', self::CONSENT_BAR_BOOT, true))."'";
    }

    /**
     * A text in the page's language: a plain string, or a {locale: text} map read in the page
     * language and then the site's default one. Trimmed; capped at $max characters; blank = null.
     */
    private static function text(mixed $value, string $locale, string $default, int $max): ?string
    {
        if (is_array($value)) {
            $value = is_string($value[$locale] ?? null) && trim($value[$locale]) !== '' ? $value[$locale] : ($value[$default] ?? null);
        }
        if (! is_string($value)) {
            return null;
        }
        $value = trim($value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }

    /** A typed address on one of the site's own hostnames as a path on the site (OwnHosts); anything else as it is. */
    private static function own(?string $href): ?string
    {
        return $href === null ? null : OwnHosts::path($href);
    }

    /**
     * An absolute web link (never a site path) that passes SafeLink.
     *
     * @param  list<string>  $hosts
     */
    private static function external(mixed $url, array $hosts = []): ?string
    {
        $href = SafeLink::href($url, $hosts);

        return $href !== null && ! str_starts_with($href, '/') ? $href : null;
    }
}
