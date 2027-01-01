<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Settings;

use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\Slugger;
use App\Modules\Theme\Chrome\StorefrontChrome;

/**
 * One place of «Địa điểm & chi nhánh» as its form shows it, to and from an item of the stored list
 * (BranchList). As SiteChromeDraft does: a stored value becomes what an input shows, and writing puts into
 * the stored item only the fields whose input differs from what it showed, so what the form cannot show
 * stays as stored. A number that does not read as one stays the typed string, which BranchList refuses.
 *
 * Pure: no query, no state.
 */
final class PlaceDraft
{
    /** The words of a place, one per language. */
    public const array TEXTS = ['title', 'full_name', 'locality', 'name', 'address'];

    /** What every language shares. */
    public const array VALUES = ['area_m2', 'phone', 'map_url', 'map_query', 'lat', 'lng'];

    /**
     * @param  list<string>  $locales
     * @param  array<int, string>  $pictures  library key by picture id
     * @return array{row: array<string, mixed>, image: string}
     */
    public static function row(mixed $item, array $locales, array $pictures): array
    {
        $item = Cast::arr($item);
        $row = [];
        foreach (self::TEXTS as $field) {
            $row[$field] = SiteChromeDraft::texts($item[$field] ?? null, $locales);
        }
        foreach (self::VALUES as $field) {
            $value = $item[$field] ?? null;
            // json_encode writes the shortest number that reads back the same (21.0655337), a cast does not
            $row[$field] = is_int($value) || is_float($value) ? (string) json_encode($value) : Cast::string($value);
        }
        $row['approximate'] = ($item['approximate'] ?? false) === true;
        $image = $item['image_media_id'] ?? null;

        return ['row' => $row, 'image' => is_int($image) ? ($pictures[$image] ?? '') : ''];
    }

    /**
     * A place as stored, with the row's changes in it (its key is newKey()'s to give).
     *
     * @param  array<array-key, mixed>  $stored  the item it was read from, [] for a new one
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>|null  $loaded  the row as it was read, null for a new one
     * @param  string|null  $image  the library key of a picture chosen on the screen, null when none was
     * @return array<string, mixed>
     */
    public static function item(array $stored, array $row, ?array $loaded, ?string $image, string $default): array
    {
        /** @var array<string, mixed> $item */
        $item = $stored;
        foreach (self::TEXTS as $field) {
            $was = Cast::arr($loaded[$field] ?? null);
            if (! SiteChromeDraft::same($row[$field] ?? null, $loaded[$field] ?? null)) {
                SiteChromeDraft::set($item, $field, SiteChromeDraft::mergeText($stored[$field] ?? null, Cast::arr($row[$field] ?? null), $was, $default));
            }
        }
        foreach (self::VALUES as $field) {
            if (SiteChromeDraft::same($row[$field] ?? null, $loaded[$field] ?? '')) {
                continue;
            }
            $value = trim(Cast::string($row[$field] ?? null));
            SiteChromeDraft::set($item, $field, match (true) {
                $value === '' => null,
                $field === 'area_m2' => SiteChromeDraft::whole($value),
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
     * A new place's key: its title as a slug, made unique among $taken.
     *
     * @param  list<string>  $taken
     */
    public static function newKey(mixed $title, array $taken, string $default): string
    {
        $words = SiteChromeDraft::current($title, $default, $default);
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
}
