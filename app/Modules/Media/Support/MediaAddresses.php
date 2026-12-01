<?php

declare(strict_types=1);

namespace App\Modules\Media\Support;

use App\Modules\Shared\Support\Cast;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\DB;

/**
 * From the pictures a stored formatted text shows by address (the `src` of its `img` tags) to the files
 * of the website they are. Read only: the text is never changed, and nothing of an address is kept, only
 * the id of the file it names.
 *
 * The forms an address of a website's own file takes, every one of them exact:
 *
 * - `{media base}/{key}` and its resized form `?w={n}` (MediaUrlResolver: the Worker and the plain
 *   files), and the signed imgproxy form, on the configured bases, http or https or neither;
 * - `files.{domain}/{key}` and `{domain}/media/{key}` on a verified domain of the website itself, and
 *   the same without a host, `/media/{key}`.
 *
 * Anything else names nothing: another host (also one that only starts or ends like these), a user or
 * port in the address, any other query string, an escaped or unclean path (MediaKey::CLEAN_PATH_PATTERN:
 * a stored key never needs escaping). The key is then looked up among the website's own rows alone: the
 * row that holds it, else the row that was moved away from it (`meta.moved_from`), the Trash included, so
 * another website's key finds nothing.
 *
 * Stateless (config and the database), so it is Octane-safe.
 */
final class MediaAddresses
{
    /** The most addresses asked about in one statement, and taken from one owner's texts. */
    public const int MAX = 2000;

    /** A longer address is never one of ours: a key is at most KEY_MAX, the rest is a host and a size. */
    private const int ADDRESS_MAX = 1024;

    /** media.storage_key (varchar). */
    private const int KEY_MAX = 255;

    /**
     * The addresses of pictures in these texts that have one of the forms above, each once, in the
     * order they stand in; no more than MAX. The texts are the stored (sanitized) HTML.
     *
     * @param  iterable<string|null>  $texts
     * @return list<string>
     */
    public static function in(iterable $texts): array
    {
        $found = [];
        foreach ($texts as $text) {
            if (! self::mayShowPictures($text)) {
                continue;
            }
            $document = HTMLDocument::createFromString('<!DOCTYPE html><html><body>'.$text.'</body></html>', LIBXML_NOERROR);
            foreach ($document->querySelectorAll('img[src]') as $image) {
                $address = (string) $image->getAttribute('src');
                if (! isset($found[$address]) && self::candidates($address) !== []) {
                    $found[$address] = true;
                    if (count($found) === self::MAX) {
                        break 2;
                    }
                }
            }
        }

        return array_map(strval(...), array_keys($found));
    }

    /** Whether a text can show a picture at all: without one nothing needs reading or writing. */
    public static function mayShowPictures(?string $text): bool
    {
        return $text !== null && stripos($text, '<img') !== false;
    }

    /**
     * Which file of the website each address is: one statement for every MAX addresses. An address
     * that is in none of the forms, or is on a domain nobody here owns, is in neither answer.
     *
     * @param  list<string>  $addresses
     * @return array{found: array<string, int>, missing: array<string, string>, elsewhere: list<string>} found: address => media id; missing: address => the key no file of the website has; elsewhere: on another website's domain
     */
    public static function find(int $siteId, array $addresses): array
    {
        $result = ['found' => [], 'missing' => [], 'elsewhere' => []];
        foreach (array_chunk(array_values(array_unique($addresses)), self::MAX) as $chunk) {
            $asked = ['key' => [], 'host' => []];
            $of = [];
            foreach ($chunk as $address) {
                foreach (self::candidates($address) as [$key, $host]) {
                    $of[] = $address;
                    $asked['key'][] = $key;
                    $asked['host'][] = $host;
                }
            }
            if ($of === []) {
                continue;
            }
            $ids = [];
            $missing = [];
            $elsewhere = [];
            foreach (self::look($siteId, $asked['key'], $asked['host']) as $row) {
                $address = $of[Cast::int($row['n'] ?? 0) - 1];
                if (($row['media_id'] ?? null) !== null) {
                    $ids[$address] ??= Cast::int($row['media_id']);
                } elseif (($row['ours'] ?? false) === true) {
                    $missing[$address] ??= Cast::string($row['key'] ?? '');
                } elseif (($row['theirs'] ?? false) === true) {
                    $elsewhere[$address] = $address;
                }
            }
            $result['found'] += $ids;
            $result['missing'] += array_diff_key($missing, $ids);
            array_push($result['elsewhere'], ...array_values(array_diff_key($elsewhere, $ids, $missing)));
        }

        return $result;
    }

    /**
     * What an address may name: pairs of a storage key and the domain the website must own for it to
     * count ('' = none: the address is on a configured media host, or has no host).
     *
     * @return list<array{0: string, 1: string}>
     */
    private static function candidates(string $address): array
    {
        if ($address === '' || strlen($address) > self::ADDRESS_MAX || preg_match('/[^\x21-\x7e]|[%\\\\]/', $address) === 1) {
            return [];
        }
        $address = explode('#', $address, 2)[0];
        if (preg_match('~^/media/([^?]+)(?:\?w=\d{1,5})?$~D', $address, $m) === 1) {
            return self::pairs([[$m[1], '']]);
        }
        if (preg_match('~^(?:https?:)?//([^/?]+)(/[^?]+)(\?w=\d{1,5})?$~iD', $address, $m) !== 1) {
            return [];
        }
        $authority = strtolower($m[1]);
        $path = $m[2];
        $pairs = [];

        $base = self::base('cloudflare');
        if ($base !== null && $authority === $base['authority'] && str_starts_with($path, $base['path'].'/')) {
            $pairs[] = [substr($path, strlen($base['path']) + 1), ''];
        }
        $proxy = self::base('imgproxy');
        $bucket = config('media.imgproxy.source_bucket');
        if ($proxy !== null && $authority === $proxy['authority'] && is_string($bucket) && ! isset($m[3])) {
            $form = '~^'.preg_quote($proxy['path'], '~').'/[A-Za-z0-9_-]{43}/rs:fit:\d{1,5}:0/plain/'.preg_quote(rtrim($bucket, '/'), '~').'/([^@]+)@webp$~D';
            if (preg_match($form, $path, $source) === 1) {
                $pairs[] = [$source[1], ''];
            }
        }

        // the website's own domains; whether one is, the statement that looks the keys up says
        if (preg_match('/^[a-z0-9-]+(?:\.[a-z0-9-]+)+$/D', $authority) === 1) {
            if (str_starts_with($authority, 'files.')) {
                $pairs[] = [substr($path, 1), substr($authority, strlen('files.'))];
            }
            if (str_starts_with($path, '/media/')) {
                $pairs[] = [substr($path, strlen('/media/')), $authority];
            }
        }

        return self::pairs($pairs);
    }

    /**
     * Only the pairs whose key could be a stored one.
     *
     * @param  list<array{0: string, 1: string}>  $pairs
     * @return list<array{0: string, 1: string}>
     */
    private static function pairs(array $pairs): array
    {
        return array_values(array_filter($pairs, static fn (array $pair): bool => strlen($pair[0]) <= self::KEY_MAX
            && preg_match(MediaKey::CLEAN_PATH_PATTERN, $pair[0]) === 1));
    }

    /**
     * The host (with its port, as configured) and the path of a media base; null when it is not set.
     *
     * @return array{authority: string, path: string}|null
     */
    private static function base(string $driver): ?array
    {
        $base = config("media.{$driver}.base");
        if (! is_string($base) || preg_match('~^(?:https?:)?//([^/?#]+)([^?#]*)$~i', $base, $m) !== 1) {
            return null;
        }

        return ['authority' => strtolower($m[1]), 'path' => rtrim($m[2], '/')];
    }

    /**
     * One row for every key asked about: whether it may be this website's (`ours`: no domain to own, or
     * one it owns), whether the domain is another website's (`theirs`), and the website's file it is.
     *
     * The key itself is looked up through the (site_id, storage_key) index; only for a key no row holds
     * and that is not under the website's own code (nothing was ever moved away from there) are the
     * website's rows read for `moved_from`. When two rows carry the same old key, the one outside the
     * Trash counts, then the older one.
     *
     * @param  list<string>  $keys
     * @param  list<string>  $hosts
     * @return list<array<array-key, mixed>>
     */
    private static function look(int $siteId, array $keys, array $hosts): array
    {
        $rows = DB::select(<<<'SQL'
            with wanted as materialized (
                select w.n, w.key,
                    w.host = '' or exists (select 1 from domains d where d.hostname = w.host::citext and d.site_id = ? and d.verified_at is not null) as ours,
                    w.host <> '' and exists (select 1 from domains d where d.hostname = w.host::citext and d.site_id <> ? and d.verified_at is not null) as theirs
                from unnest(?::text[], ?::text[]) with ordinality as w(key, host, n)
            ), stored as materialized (
                select w.key, m.id from (select distinct key from wanted where ours) w
                join media m on m.site_id = ? and m.storage_key = w.key
            ), rest as materialized (
                select distinct w.key from wanted w
                where w.ours and not exists (select 1 from stored s where s.key = w.key)
                    and split_part(w.key, '/', 1) <> coalesce((select s.code from sites s where s.id = ?), '')
            ), moved as materialized (
                select distinct on (r.key) r.key, m.id from rest r
                join media m on m.site_id = ? and m.meta->>'moved_from' = r.key
                where exists (select 1 from rest)
                order by r.key, (m.deleted_at is null) desc, m.id
            )
            select w.n, w.key, w.ours, w.theirs, coalesce(s.id, v.id) as media_id
            from wanted w
            left join stored s on w.ours and s.key = w.key
            left join moved v on w.ours and v.key = w.key
            order by w.n
            SQL, [$siteId, $siteId, self::pgArray($keys), self::pgArray($hosts), $siteId, $siteId, $siteId]);

        return array_map(static fn (mixed $row): array => (array) $row, array_values($rows));
    }

    /**
     * A PostgreSQL text[] literal. Keys and hosts are plain ASCII without quotes, backslashes, commas
     * or braces (candidates()), so quoting each is enough.
     *
     * @param  list<string>  $values
     */
    private static function pgArray(array $values): string
    {
        return '{'.implode(',', array_map(static fn (string $value): string => '"'.$value.'"', $values)).'}';
    }
}
