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
 * The forms an address of a website's own file takes:
 *
 * - `{media base}/{key}` (MediaUrlResolver: the Worker and the plain files) and the signed imgproxy
 *   form, on the configured bases, http or https or neither;
 * - `files.{domain}/{key}` and `{domain}/media/{key}` on a verified domain of the website itself, and
 *   the same without a host, `/media/{key}`.
 *
 * The key is read as the file server reads it (deploy/media-worker): tabs and line breaks are dropped
 * first, as a browser drops them from an address (URL standard), a query string and a fragment do
 * not choose the file, and the path is decoded exactly once, then it must be a clean key
 * (MediaKey::CLEAN_PATH_PATTERN). The signed imgproxy form alone is matched as it is written.
 *
 * Anything else names nothing: another host (also one that only starts or ends like these), a user or
 * port in the address, `..` or an empty segment, a path still escaped after that one decoding, a
 * backslash, any other control character (NUL too), text that is not UTF-8. The key is then looked up among the website's
 * own rows alone: the row that holds it, else the row that was moved away from it (`meta.moved_from`),
 * the Trash included, so another website's key finds nothing.
 *
 * What an address names therefore changes without the text: with the website's media rows, its
 * verified domains and the configured media base. Whoever stores the answer makes it again then
 * (ProductDescriptionUsage says when).
 *
 * Stateless (config and the database), so it is Octane-safe.
 */
final class MediaAddresses
{
    /**
     * The most addresses asked about in one statement, and the most pictures taken from one owner's
     * texts: of those on a configured media host or without a host, and as many again of those on a
     * domain only the database can tell the owner of.
     */
    public const int MAX = 2000;

    /** A longer address is never one of ours: a key is at most KEY_MAX, the rest is a host and a size. */
    private const int ADDRESS_MAX = 1024;

    /** media.storage_key (varchar). */
    private const int KEY_MAX = 255;

    /**
     * The addresses of pictures in these texts that have one of the forms above, in the order they
     * stand in, without query string and fragment; one for each picture, however many spellings and
     * sizes it stands in. `cut`: there were more than MAX, and some of them are not in the answer (a
     * picture on a foreign domain never takes the place of one on a configured host). The texts are the
     * stored (sanitized) HTML.
     *
     * @param  iterable<string|null>  $texts
     * @return array{addresses: list<string>, cut: bool}
     */
    public static function in(iterable $texts): array
    {
        $found = [];
        $room = ['sure' => self::MAX, 'unsure' => self::MAX];
        $cut = false;
        foreach ($texts as $text) {
            if (! self::mayShowPictures($text)) {
                continue;
            }
            $document = HTMLDocument::createFromString('<!DOCTYPE html><html><body>'.$text.'</body></html>', LIBXML_NOERROR);
            foreach ($document->querySelectorAll('img[src]') as $image) {
                $address = self::asBrowsersRead((string) $image->getAttribute('src'));
                $names = self::candidates($address);
                $picture = serialize($names);
                if ($names === [] || isset($found[$picture])) {
                    continue;
                }
                $kind = in_array('', array_column($names, 1), true) ? 'sure' : 'unsure';
                if ($room[$kind] === 0) {
                    $cut = true;

                    continue;
                }
                $room[$kind]--;
                $found[$picture] = self::withoutQuery($address);
            }
        }

        return ['addresses' => array_values($found), 'cut' => $cut];
    }

    /** Whether a text can show a picture at all: without one nothing needs reading or writing. */
    public static function mayShowPictures(?string $text): bool
    {
        return $text !== null && stripos($text, '<img') !== false;
    }

    /**
     * Which file of the website each address is: one statement for every MAX addresses. An address
     * that is in none of the forms, or is on a domain nobody here owns, is in neither answer. With
     * $moved (movedKeys(), for a caller that asks again and again) the old keys are looked up in it
     * instead of the website's rows.
     *
     * @param  list<string>  $addresses
     * @param  array<array-key, int>|null  $moved  old key => media id
     * @return array{found: array<string, int>, missing: array<string, string>, elsewhere: list<string>} found: address => media id; missing: address => the key no file of the website has; elsewhere: on another website's domain
     */
    public static function find(int $siteId, array $addresses, ?array $moved = null): array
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
            foreach (self::look($siteId, $asked['key'], $asked['host'], $moved === null) as $row) {
                $address = $of[Cast::int($row['n'] ?? 0) - 1];
                $ours = ($row['ours'] ?? false) === true;
                $key = Cast::string($row['key'] ?? '');
                $id = $row['media_id'] ?? ($ours ? $moved[$key] ?? null : null);
                if ($id !== null) {
                    $ids[$address] ??= Cast::int($id);
                } elseif ($ours) {
                    $missing[$address] ??= $key;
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
     * Every old key of the website's moved files, by the rule find() reads them by: one statement, for
     * a caller that asks about many batches of addresses. Only files stored before website codes were
     * ever moved, so it stays small.
     *
     * @return array<array-key, int> old key => media id
     */
    public static function movedKeys(int $siteId): array
    {
        $mayBeMoved = self::mayBeMoved("m.meta->>'moved_from'");
        $rows = DB::select(<<<SQL
            select distinct on (m.meta->>'moved_from') m.meta->>'moved_from' as key, m.id
            from media m
            where m.site_id = ? and m.meta->>'moved_from' is not null and {$mayBeMoved}
            order by m.meta->>'moved_from', (m.deleted_at is null) desc, m.id
            SQL, [$siteId, self::codePattern()]);
        $keys = [];
        foreach ($rows as $row) {
            $row = (array) $row;
            $keys[Cast::string($row['key'] ?? '')] = Cast::int($row['id'] ?? 0);
        }

        return $keys;
    }

    /**
     * What an address may name: pairs of a storage key and the domain the website must own for it to
     * count ('' = none: the address is on a configured media host, or has no host).
     *
     * @return list<array{0: string, 1: string}>
     */
    private static function candidates(string $address): array
    {
        $address = self::asBrowsersRead($address);
        $bare = self::withoutQuery($address);
        if (strlen($bare) > self::ADDRESS_MAX || ! mb_check_encoding($address, 'UTF-8') || preg_match('/[\x00-\x1f\x7f]/', $address) === 1) {
            return [];
        }
        if (str_starts_with($bare, '/media/')) {
            return self::pairs([[rawurldecode(substr($bare, strlen('/media/'))), '']]);
        }
        if (preg_match('~^(?:https?:)?//([^/]+)(/.+)$~iD', $bare, $m) !== 1) {
            return [];
        }
        $authority = strtolower($m[1]);
        $path = $m[2];
        $queried = str_contains(explode('#', $address, 2)[0], '?');
        $pairs = [];

        $base = self::base('cloudflare');
        if ($base !== null && $authority === $base['authority'] && str_starts_with($path, $base['path'].'/')) {
            $pairs[] = [rawurldecode(substr($path, strlen($base['path']) + 1)), ''];
        }
        $proxy = self::base('imgproxy');
        $bucket = config('media.imgproxy.source_bucket');
        if ($proxy !== null && $authority === $proxy['authority'] && is_string($bucket) && ! $queried) {
            $form = '~^'.preg_quote($proxy['path'], '~').'/[A-Za-z0-9_-]{43}/rs:fit:\d{1,5}:0/plain/'.preg_quote(rtrim($bucket, '/'), '~').'/([^@]+)@webp$~D';
            if (preg_match($form, $path, $source) === 1) {
                $pairs[] = [$source[1], ''];
            }
        }

        // the website's own domains; whether one is, the statement that looks the keys up says
        if (preg_match('/^[a-z0-9-]+(?:\.[a-z0-9-]+)+$/D', $authority) === 1) {
            if (str_starts_with($authority, 'files.')) {
                $pairs[] = [rawurldecode(substr($path, 1)), substr($authority, strlen('files.'))];
            }
            if (str_starts_with($path, '/media/')) {
                $pairs[] = [rawurldecode(substr($path, strlen('/media/'))), $authority];
            }
        }

        return self::pairs($pairs);
    }

    /** An address as a browser reads it: without the tabs and line breaks it drops wherever they stand. */
    private static function asBrowsersRead(string $address): string
    {
        return str_replace(["\t", "\n", "\r"], '', $address);
    }

    /** An address as far as it chooses the file: the query string and the fragment do not. */
    private static function withoutQuery(string $address): string
    {
        return substr($address, 0, strcspn($address, '?#'));
    }

    /**
     * Only the pairs whose key could be a stored one: a decoded path is trusted from here on, and only
     * because it is a clean one.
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
     * The key itself is looked up through the (site_id, storage_key) index; with $readMoved, only for a
     * key no row holds and that something may have been moved away from (mayBeMoved()) are the website's
     * rows read for `moved_from`. When two rows carry the same old key, the one outside the Trash counts,
     * then the older one.
     *
     * @param  list<string>  $keys
     * @param  list<string>  $hosts
     * @return list<array<array-key, mixed>>
     */
    private static function look(int $siteId, array $keys, array $hosts, bool $readMoved): array
    {
        $mayBeMoved = $readMoved ? self::mayBeMoved('w.key') : '?::text is null';
        $rows = DB::select(<<<SQL
            with wanted as materialized (
                select w.n, w.key,
                    w.host = '' or exists (select 1 from domains d where d.hostname = w.host::citext and d.site_id = ? and d.verified_at is not null) as ours,
                    w.host <> '' and exists (select 1 from domains d where d.hostname = w.host::citext and d.site_id <> ? and d.verified_at is not null) as theirs
                from unnest(?::text[], ?::text[]) with ordinality as w(key, host, n)
            ), stored as materialized (
                select w.key, m.id from (select distinct key from wanted) w
                join media m on m.site_id = ? and m.storage_key = w.key
            ), rest as materialized (
                select distinct w.key from wanted w
                where w.ours and not exists (select 1 from stored s where s.key = w.key)
                    and {$mayBeMoved}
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
            SQL, [$siteId, $siteId, self::pgArray($keys), self::pgArray($hosts), $siteId, self::codePattern(), $siteId]);

        return array_map(static fn (mixed $row): array => (array) $row, array_values($rows));
    }

    /**
     * The condition under which a file can have been moved away from the key in this column (one
     * binding: codePattern()): its first folder is not a website code, or it is an old folder that only
     * looks like one. media:rekey-site moves a row from a folder other than its website's code, and the
     * database lets a row stand under such a folder only when it is an old one, which is kept in
     * `reserved_site_codes` for ever, its owner removed or not; no code is ever issued under the name of
     * an old folder. The codes of removed websites are kept there too, and are the reason left out: nothing
     * was moved from under a code.
     *
     * @param  literal-string  $key
     * @return literal-string
     */
    private static function mayBeMoved(string $key): string
    {
        return "(split_part({$key}, '/', 1) !~ ? or exists (select 1 from reserved_site_codes r where r.code = split_part({$key}, '/', 1) and r.reason <> 'deleted_site'))";
    }

    /** A website code as the database matches it. */
    private static function codePattern(): string
    {
        return trim(MediaKey::CODE_PATTERN, '/D');
    }

    /**
     * A PostgreSQL text[] literal. A key here matched MediaKey::CLEAN_PATH_PATTERN after its decoding
     * (pairs()) and a host is a plain name (candidates()): neither has a quote, a backslash, a comma or a
     * brace, so quoting each is enough.
     *
     * @param  list<string>  $values
     */
    private static function pgArray(array $values): string
    {
        return '{'.implode(',', array_map(static fn (string $value): string => '"'.$value.'"', $values)).'}';
    }
}
