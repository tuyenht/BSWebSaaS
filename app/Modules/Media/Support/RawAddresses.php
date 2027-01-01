<?php

declare(strict_types=1);

namespace App\Modules\Media\Support;

use App\Modules\Tenancy\Context\CurrentSite;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Where a website's own texts hold the address of a file as plain text: a picture in a product's
 * description, a file link pasted into a post, a menu, an e-mail. Such a place names no row, so it
 * does not follow the row to a new file, and shows nothing once the object behind it is deleted.
 *
 * The search looks for the file's name in the address, its last segment (`{slug}-{hash}.{ext}`): the
 * same whatever the host, the resizing in front of it or the escaping of its slashes. It may find more
 * than there is (a longer name that ends alike), never less. strpos(), so no character of the name is
 * a pattern. One statement, one part per table, each naming the website besides RLS and stopped by
 * the limit and by a time of its own; it reads that website's rows of PLACES, with no index to help.
 *
 * Tables of other modules are named here as data (as media:rekey-site does): Media depends on none.
 */
final class RawAddresses
{
    /** More places than this are not counted one by one. */
    public const int LIMIT = 50;

    /**
     * Table => its columns that people or the platform write texts, links or settings into, and that a
     * page, an e-mail or a form turns into a picture or a link.
     *
     * @var array<string, list<string>>
     */
    public const array PLACES = [
        'product_translations' => ['description', 'summary'],
        'product_translation_drafts' => ['description', 'summary'],
        'products' => ['meta'],
        'entry_translations' => ['body', 'excerpt'],
        'entries' => ['meta'],
        'entry_drafts' => ['content'],
        'content_block_translations' => ['body'],
        'site_settings' => ['value'],
        'menu_items' => ['url', 'meta'],
        'menus' => ['meta'],
        'taxonomy_translations' => ['description'],
        'taxonomies' => ['meta'],
        'content_sections' => ['meta'],
        'mail_templates' => ['body'],
        'site_profiles' => ['social_links', 'moit_url', 'meta'],
        'site_profile_translations' => ['description', 'short_description', 'license_text', 'opening_hours_text'],
        'redirects' => ['to_path'],
        'forms' => ['settings', 'success_message'],
        'form_fields' => ['label', 'options', 'validation'],
        'site_modules' => ['settings'],
    ];

    /** Older versions a person may bring back: they keep the object, but are no place anyone sees now. */
    public const array HISTORY = [
        'entry_revisions' => ['snapshot'],
        'site_chrome_versions' => ['header', 'footer'],
    ];

    /**
     * How many places of the current website hold the address of one of $keys now, up to $limit; null
     * when that could not be found out in $milliseconds. Inside a transaction, whose own limit of time
     * is back afterwards.
     *
     * @param  list<string>  $keys
     */
    public static function count(array $keys, int $milliseconds, int $limit = self::LIMIT): ?int
    {
        return self::search(self::PLACES, $keys, $milliseconds, $limit);
    }

    /**
     * Whether any text of the current website, an older version too, holds the address of one of
     * $keys; null when that could not be found out in $milliseconds.
     *
     * @param  list<string>  $keys
     */
    public static function held(array $keys, int $milliseconds): ?bool
    {
        $found = self::search(self::PLACES + self::HISTORY, $keys, $milliseconds, 1);

        return $found === null ? null : $found > 0;
    }

    /**
     * The stored objects a row's file has an address for: its own, and the older one a moved row keeps.
     *
     * @param  array<array-key, mixed>  $meta
     * @return list<string>
     */
    public static function addressesOf(string $storageKey, array $meta): array
    {
        $moved = $meta['moved_from'] ?? null;

        return is_string($moved) && $moved !== '' ? [$storageKey, $moved] : [$storageKey];
    }

    /**
     * @param  array<string, list<string>>  $places
     * @param  list<string>  $keys
     */
    private static function search(array $places, array $keys, int $milliseconds, int $limit): ?int
    {
        $names = array_values(array_unique(array_filter(array_map(basename(...), $keys), static fn (string $name): bool => $name !== '')));
        if ($names === []) {
            return 0;
        }
        $site = app(CurrentSite::class)->id();

        $parts = [];
        $bindings = [];
        foreach ($places as $table => $columns) {
            $text = "concat_ws(' ', ".implode(', ', $columns).')';
            $match = implode(' or ', array_fill(0, count($names), "strpos({$text}, ?) > 0"));
            $parts[] = "(select 1 from {$table} where site_id = ? and ({$match}) limit {$limit})";
            array_push($bindings, $site, ...$names);
        }
        $sql = 'select count(*) as n from (select 1 from ('.implode(' union all ', $parts).") as p limit {$limit}) as f";

        try {
            // a savepoint of its own: a search stopped by its time must not abort the caller's transaction
            return DB::transaction(static function () use ($sql, $bindings, $milliseconds): int {
                $before = DB::scalar("select current_setting('statement_timeout')");
                DB::select("select set_config('statement_timeout', ?, true)", [(string) $milliseconds]);
                $found = DB::scalar($sql, $bindings);
                DB::select("select set_config('statement_timeout', ?, true)", [is_string($before) ? $before : '0']);

                return is_numeric($found) ? (int) $found : 0;
            });
        } catch (QueryException $e) {
            if ((string) $e->getCode() === '57014') {
                return null; // stopped by its time
            }

            throw $e;
        }
    }
}
