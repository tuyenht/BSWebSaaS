<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Settings;

use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\Slugger;
use App\Modules\Theme\Chrome\StorefrontChrome;

/**
 * The «Đầu trang & chân trang» screen's form, to and from what `storefront.header` and
 * `storefront.footer` hold. Reading turns every stored value into what an input shows (strings, one
 * text per language); writing starts from the stored item and puts in only the fields whose input
 * differs from what it showed, so what the form cannot show (other keys, other languages, a value in
 * an older shape) stays as stored. A number that does not read as one stays the typed string, which
 * the checks of the write refuse: it is never cast to something else.
 *
 * Pure: no query, no state.
 */
final class SiteChromeDraft
{
    public const array KINDS = ['address', 'phone', 'email', 'link'];

    public const array CORNERS = ['call', 'search', 'cart', 'none'];

    /** «Hiện trên»: each choice → [from, phone_only_below]. A stored pair that is none of them reads as SHOW_OTHER. */
    public const array SHOWS = ['xs' => ['xs', null], 'sm' => ['sm', null], 'md' => ['md', null], 'lg' => ['lg', null], 'lg+md' => ['lg', 'md']];

    public const string SHOW_OTHER = 'other';

    public const array BRANCH_TEXTS = ['title', 'full_name', 'locality', 'name', 'address'];

    public const array BRANCH_VALUES = ['area_m2', 'phone', 'map_url', 'map_query', 'lat', 'lng'];

    /** The form's footer texts → where the setting keeps them. */
    public const array FOOTER_TEXTS = ['about' => 'about', 'issuer' => 'legal.license_issuer', 'holder' => 'copyright.holder', 'credit' => 'credit.label'];

    /** Longer input than this is cut before it is checked (every limit is far below it). */
    private const int MAX_INPUT = 2000;

    /** @return array{sticky: bool, text_size: bool, mobile_corner: string} */
    public static function header(mixed $stored): array
    {
        $stored = Cast::arr($stored);
        $corner = $stored['mobile_corner'] ?? null;

        return [
            'sticky' => ($stored['sticky'] ?? true) !== false,
            'text_size' => ($stored['text_size'] ?? false) === true,
            'mobile_corner' => is_string($corner) && in_array($corner, self::CORNERS, true) ? $corner : 'call',
        ];
    }

    /**
     * @param  list<string>  $locales
     * @return array{about: array<string, string>, issuer: array<string, string>, holder: array<string, string>, credit: array<string, string>, year: string, credit_url: string, show_contact: bool}
     */
    public static function footer(mixed $stored, array $locales): array
    {
        $stored = Cast::arr($stored);
        $year = data_get($stored, 'copyright.start_year');

        return [
            'about' => self::texts($stored['about'] ?? null, $locales),
            'issuer' => self::texts(data_get($stored, 'legal.license_issuer'), $locales),
            'holder' => self::texts(data_get($stored, 'copyright.holder'), $locales),
            'credit' => self::texts(data_get($stored, 'credit.label'), $locales),
            'year' => is_int($year) || is_string($year) ? (string) $year : '',
            'credit_url' => Cast::string(data_get($stored, 'credit.url')),
            'show_contact' => data_get($stored, 'legal.show_contact', true) !== false,
        ];
    }

    /**
     * The top bar's stored items as rows, by their place in the list.
     *
     * @param  list<string>  $locales
     * @return array<int, array{kind: string, sync: string, show: string, text: array<string, string>, value: string}>
     */
    public static function topRows(mixed $items, array $locales, string $default): array
    {
        $rows = [];
        $syncs = self::shownSync($items, $default);
        foreach (array_values(Cast::arr($items)) as $i => $item) {
            if (! is_array($item)) {
                continue;
            }
            $kind = Cast::string($item['kind'] ?? null);
            $rows[$i] = [
                'kind' => $kind,
                'sync' => ($syncs[$i] ?? false) ? '1' : '0',
                'show' => self::show($item),
                'text' => self::texts($item['text'] ?? null, $locales),
                'value' => Cast::string($item[$kind === 'link' ? 'url' : 'value'] ?? null),
            ];
        }

        return $rows;
    }

    /**
     * Whether the storefront takes each item from the company information, by its place: the item's
     * own choice, or with none stored, the first shown item of its kind (StorefrontChrome::withBusiness).
     *
     * @return array<int, bool>
     */
    private static function shownSync(mixed $items, string $default): array
    {
        $out = [];
        $taken = [];
        foreach (array_values(Cast::arr($items)) as $i => $item) {
            $item = Cast::arr($item);
            $kind = Cast::string($item['kind'] ?? null);
            $sync = $kind !== 'link' && is_bool($item['sync'] ?? null) ? $item['sync'] : null;
            $out[$i] = $sync ?? ($kind !== 'link' && ! isset($taken[$kind]));
            // one with no words and no «sync» is not on the page, so it takes no one's place
            if ($sync === true || self::current($item['text'] ?? null, $default, $default) !== '') {
                $taken[$kind] = true;
            }
        }

        return $out;
    }

    /**
     * @param  list<string>  $locales
     * @param  array<int, string>  $pictures  library key by picture id
     * @return array{row: array<string, mixed>, image: string}
     */
    public static function branchRow(mixed $item, array $locales, array $pictures): array
    {
        $item = Cast::arr($item);
        $row = [];
        foreach (self::BRANCH_TEXTS as $field) {
            $row[$field] = self::texts($item[$field] ?? null, $locales);
        }
        foreach (self::BRANCH_VALUES as $field) {
            $value = $item[$field] ?? null;
            // json_encode writes the shortest number that reads back the same (21.0655337), a cast does not
            $row[$field] = is_int($value) || is_float($value) ? (string) json_encode($value) : Cast::string($value);
        }
        $row['approximate'] = ($item['approximate'] ?? false) === true;
        $image = $item['image_media_id'] ?? null;

        return ['row' => $row, 'image' => is_int($image) ? ($pictures[$image] ?? '') : ''];
    }

    /**
     * What the browser sent for a row, in the shape of $shape: only its fields, each of its type.
     *
     * @param  array<string, mixed>  $shape
     * @return array<string, mixed>
     */
    public static function clean(mixed $row, array $shape): array
    {
        $row = Cast::arr($row);
        $out = [];
        foreach ($shape as $field => $was) {
            $value = $row[$field] ?? null;
            if (is_array($was)) {
                $value = Cast::arr($value);
                $out[$field] = [];
                foreach (array_keys($was) as $locale) {
                    $out[$field][$locale] = mb_substr(Cast::string($value[$locale] ?? null), 0, self::MAX_INPUT);
                }
            } else {
                $out[$field] = is_bool($was) ? $value === true : mb_substr(Cast::string($value), 0, self::MAX_INPUT);
            }
        }

        return $out;
    }

    /** Two inputs that hold the same thing, spaces around the words aside. */
    public static function same(mixed $a, mixed $b): bool
    {
        return self::trimmed($a) === self::trimmed($b);
    }

    private static function trimmed(mixed $value): mixed
    {
        return match (true) {
            is_array($value) => array_map(self::trimmed(...), $value),
            is_string($value) => trim($value),
            default => $value,
        };
    }

    /**
     * The header keys whose choice changed.
     *
     * @param  array<string, mixed>  $draft
     * @param  array<string, mixed>  $loaded
     * @return array<string, mixed>
     */
    public static function headerChanges(array $draft, array $loaded): array
    {
        return array_filter($draft, static fn (mixed $value, string $key): bool => $value !== ($loaded[$key] ?? null), ARRAY_FILTER_USE_BOTH);
    }

    /**
     * The footer paths whose input changed, with their new stored value (null = the key goes away). Words
     * come as the changed languages alone (textChanges), for the write to put into the text as it is then.
     *
     * @param  array<string, mixed>  $draft
     * @param  array<string, mixed>  $loaded
     * @return array<string, mixed>
     */
    public static function footerChanges(array $draft, array $loaded): array
    {
        $out = [];
        foreach (self::FOOTER_TEXTS as $field => $path) {
            if (! self::same($draft[$field] ?? null, $loaded[$field] ?? null)) {
                $out[$path] = self::textChanges(Cast::arr($draft[$field] ?? null), Cast::arr($loaded[$field] ?? null));
            }
        }
        if (! self::same($draft['year'] ?? null, $loaded['year'] ?? null)) {
            $year = trim(Cast::string($draft['year'] ?? null));
            $out['copyright.start_year'] = $year === '' ? null : self::whole($year);
        }
        if (! self::same($draft['credit_url'] ?? null, $loaded['credit_url'] ?? null)) {
            $url = trim(Cast::string($draft['credit_url'] ?? null));
            $out['credit.url'] = $url === '' ? null : $url;
        }
        if (($draft['show_contact'] ?? null) !== ($loaded['show_contact'] ?? null)) {
            $out['legal.show_contact'] = ($draft['show_contact'] ?? null) === true;
        }

        return $out;
    }

    /**
     * A top bar item as stored, with the row's changes in it.
     *
     * @param  array<array-key, mixed>  $stored  the item it was read from, [] for a new one
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>|null  $loaded  the row as it was read, null for a new one
     * @return array<string, mixed>
     */
    public static function topItem(array $stored, array $row, ?array $loaded, string $default): array
    {
        /** @var array<string, mixed> $item */
        $item = $stored;
        $kind = Cast::string($row['kind'] ?? null);
        $changed = static fn (string $field): bool => $loaded === null || ! self::same($row[$field] ?? null, $loaded[$field] ?? null);

        $newKind = $changed('kind');
        if ($newKind) {
            unset($item['value'], $item['url'], $item['sync']);
            $item['kind'] = $kind;
        }
        if ($changed('text')) {
            self::set($item, 'text', self::mergeText($stored['text'] ?? null, Cast::arr($row['text'] ?? null), Cast::arr($loaded['text'] ?? null), $default));
        }
        if ($kind !== 'address' && ($newKind || $changed('value'))) {
            $value = trim(Cast::string($row['value'] ?? null));
            self::set($item, $kind === 'link' ? 'url' : 'value', $value === '' ? null : $value);
        }
        if ($changed('show')) {
            $pair = self::SHOWS[Cast::string($row['show'] ?? null)] ?? ['xs', null];
            $item['from'] = $pair[0];
            self::set($item, 'phone_only_below', $pair[1]);
        }
        if ($kind !== 'link' && ($newKind || $changed('sync'))) {
            $item['sync'] = ($row['sync'] ?? null) === '1';
        }

        return $item;
    }

    /**
     * An item with no «Lấy từ» stored follows its place in the list. Where a move or a removal would
     * change what the row shows, the shown choice is stored, so the site keeps matching the screen.
     *
     * @param  list<array<string, mixed>>  $items
     * @param  list<bool>  $shown  what each row shows
     * @return list<array<string, mixed>>
     */
    public static function settleSync(array $items, array $shown, string $default): array
    {
        foreach ($items as $i => $item) {
            if (($item['kind'] ?? null) === 'link' || is_bool($item['sync'] ?? null)) {
                continue;
            }
            if ((self::shownSync($items, $default)[$i] ?? false) !== ($shown[$i] ?? false)) {
                $items[$i]['sync'] = $shown[$i] ?? false;
            }
        }

        return $items;
    }

    /**
     * A branch as stored, with the row's changes in it (its key is newKey()'s to give).
     *
     * @param  array<array-key, mixed>  $stored  the item it was read from, [] for a new one
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>|null  $loaded  the row as it was read, null for a new one
     * @param  string|null  $image  the library key of a picture chosen on the screen, null when none was
     * @return array<string, mixed>
     */
    public static function branchItem(array $stored, array $row, ?array $loaded, ?string $image, string $default): array
    {
        /** @var array<string, mixed> $item */
        $item = $stored;
        foreach (self::BRANCH_TEXTS as $field) {
            $was = Cast::arr($loaded[$field] ?? null);
            if (! self::same($row[$field] ?? null, $loaded[$field] ?? null)) {
                self::set($item, $field, self::mergeText($stored[$field] ?? null, Cast::arr($row[$field] ?? null), $was, $default));
            }
        }
        foreach (self::BRANCH_VALUES as $field) {
            if (self::same($row[$field] ?? null, $loaded[$field] ?? '')) {
                continue;
            }
            $value = trim(Cast::string($row[$field] ?? null));
            self::set($item, $field, match (true) {
                $value === '' => null,
                $field === 'area_m2' => self::whole($value),
                $field === 'lat', $field === 'lng' => preg_match('/\A-?\d{1,3}(?:\.\d{1,7})?\z/', $value) === 1 ? (float) $value : $value,
                default => $value,
            });
        }
        if (($row['approximate'] ?? false) !== ($loaded['approximate'] ?? false)) {
            $item['approximate'] = ($row['approximate'] ?? null) === true;
        }
        if ($image !== null) {
            $item['image_media_id'] = $image;
        }

        return $item;
    }

    /**
     * A new branch's key: its title as a slug, made unique among $taken.
     *
     * @param  list<string>  $taken
     */
    public static function newKey(mixed $title, array $taken, string $default): string
    {
        $words = self::current($title, $default, $default);
        if ($words === '') {
            foreach (Cast::arr($title) as $text) {
                $words = $words !== '' ? $words : trim(Cast::string($text));
            }
        }
        $base = Slugger::make($words, $default, 36);
        $base = preg_match(StorefrontChrome::BRANCH_KEY_PATTERN, $base) === 1 ? $base : 'chi-nhanh';
        $key = $base;
        for ($n = 2; in_array($key, $taken, true); $n++) {
            $key = $base.'-'.$n;
        }

        return $key;
    }

    /** The words a page in $locale shows (as StorefrontChrome reads them), '' for none. */
    public static function current(mixed $text, string $locale, string $default): string
    {
        if (is_array($text)) {
            $own = trim(Cast::string($text[$locale] ?? null));

            return $own !== '' ? $own : trim(Cast::string($text[$default] ?? null));
        }

        return is_string($text) ? trim($text) : '';
    }

    /**
     * One input per language. Words stored without a language are every language's.
     *
     * @param  list<string>  $locales
     * @return array<string, string>
     */
    private static function texts(mixed $stored, array $locales): array
    {
        $out = [];
        foreach ($locales as $locale) {
            $out[$locale] = is_array($stored) ? Cast::string($stored[$locale] ?? null) : (is_string($stored) ? $stored : '');
        }

        return $out;
    }

    /**
     * The stored text with the edited languages in it; null when no words are left.
     *
     * @param  array<array-key, mixed>  $draft
     * @param  array<array-key, mixed>  $loaded
     * @return array<array-key, mixed>|null
     */
    private static function mergeText(mixed $stored, array $draft, array $loaded, string $default): ?array
    {
        return self::putText($stored, self::textChanges($draft, $loaded), $default);
    }

    /**
     * The languages whose words were edited, with their new words ('' = the language's words go away).
     *
     * @param  array<array-key, mixed>  $draft
     * @param  array<array-key, mixed>  $loaded
     * @return array<string, string>
     */
    private static function textChanges(array $draft, array $loaded): array
    {
        $out = [];
        foreach ($draft as $locale => $new) {
            $new = trim(Cast::string($new));
            if ($new !== trim(Cast::string($loaded[$locale] ?? null))) {
                $out[(string) $locale] = $new;
            }
        }

        return $out;
    }

    /**
     * A stored text with textChanges() put in, every other language as stored; null when no words are left.
     *
     * @param  array<array-key, mixed>  $changes
     * @return array<array-key, mixed>|null
     */
    public static function putText(mixed $stored, array $changes, string $default): ?array
    {
        $text = is_array($stored) ? $stored : (is_string($stored) && trim($stored) !== '' ? [$default => $stored] : []);
        foreach ($changes as $locale => $words) {
            $words = trim(Cast::string($words));
            if ($words === '') {
                unset($text[$locale]);
            } else {
                $text[$locale] = $words;
            }
        }

        return $text === [] ? null : $text;
    }

    /** @param  array<array-key, mixed>  $item */
    private static function show(array $item): string
    {
        $from = in_array($item['from'] ?? null, ['xs', 'sm', 'md', 'lg'], true) ? $item['from'] : 'xs';
        $below = in_array($item['phone_only_below'] ?? null, ['sm', 'md', 'lg'], true) ? $item['phone_only_below'] : null;
        $found = array_search([$from, $below], self::SHOWS, true);

        return is_string($found) ? $found : self::SHOW_OTHER;
    }

    /** A whole number as typed, or the typed words for the check to refuse. */
    private static function whole(string $value): int|string
    {
        return preg_match('/\A\d{1,9}\z/', $value) === 1 ? (int) $value : $value;
    }

    /** @param  array<string, mixed>  $item */
    private static function set(array &$item, string $field, mixed $value): void
    {
        if ($value === null) {
            unset($item[$field]);
        } else {
            $item[$field] = $value;
        }
    }
}
