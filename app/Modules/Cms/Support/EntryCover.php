<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

use App\Modules\Cms\Models\Entry;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Support\MediaRefs;
use Illuminate\Database\Eloquent\Builder;
use LogicException;

/**
 * An entry's cover (its featured / share picture) as every reader sees it: with
 * `entries.cover_media_id` set, the website's file outside the Trash that it names; with it NULL, the
 * glyph name or the outside https address meta.image_url may hold; else none. The value comes back as
 * one string: the named file's storage key, a glyph, an address or ''.
 *
 * A file is named by its row only: a storage key inside meta.image_url names nothing (metaValue), so
 * an entry that still holds one has no cover.
 *
 * A cover_media_id that is set decides on its own: when it names no live file of this website
 * (trashed, purged, another website's) the entry has no cover, and meta.image_url is never read.
 * The meta's glyph or address counts only while cover_media_id is NULL.
 *
 * Three ways to read it, each at the reader's existing query cost:
 *  - a correlated subselect in the reader's own query (keySubquery / keySql, read back by value());
 *  - one MediaRefs batch for a page of entries (refs, then value($entry, $refs));
 *  - shared fields of a draft, revision or pending change (resolve).
 *
 * Stateless, so it is Octane-safe.
 */
final class EntryCover
{
    /** The column the subselect adds: the storage key the row's cover_media_id names. */
    public const string KEY = 'cover_key';

    /**
     * The storage key of the live file of the current website that entries.cover_media_id names,
     * for addSelect([EntryCover::KEY => EntryCover::keySubquery()]). The Media scopes add
     * site_id = ? and deleted_at IS NULL; the lookup is the media primary key.
     *
     * @return Builder<Media>
     */
    public static function keySubquery(string $table = 'entries'): Builder
    {
        return Media::query()
            ->select('media.storage_key')
            ->whereColumn('media.id', $table.'.cover_media_id')
            ->whereColumn('media.site_id', $table.'.site_id')
            ->limit(1);
    }

    /**
     * The same subselect in raw SQL for hand-written queries, $alias being the entries alias.
     * The site comes from the entry row; RLS keeps both sides to the current website.
     *
     * @param  literal-string  $alias
     * @return literal-string
     */
    public static function keySql(string $alias): string
    {
        return "(select m.storage_key from media m where m.site_id = {$alias}.site_id and m.id = {$alias}.cover_media_id and m.deleted_at is null)";
    }

    /**
     * The whole cover in raw SQL, as value() returns it: the key keySql() finds when cover_media_id
     * is set (NULL when it names no live file: no cover), else meta.image_url unless it has the shape
     * of a storage key (NULL: no cover).
     *
     * @param  literal-string  $alias
     * @return literal-string
     */
    public static function valueSql(string $alias): string
    {
        $old = "{$alias}.meta->>'image_url'";

        return "(case when {$alias}.cover_media_id is not null then ".self::keySql($alias).' when '.MediaRefs::looksLikeKeySql($old)." then null else {$old} end)";
    }

    /**
     * Whether the entry has a cover, as value() !== '' says it, in raw SQL: the live file cover_media_id names, else a
     * glyph or an address in meta.image_url (a text, not blank, not of the shape of a storage key).
     *
     * @param  literal-string  $alias
     * @return literal-string
     */
    public static function existsSql(string $alias): string
    {
        $old = "{$alias}.meta->>'image_url'";

        return "(case when {$alias}.cover_media_id is not null then ".self::keySql($alias).' is not null'
            ." when jsonb_typeof({$alias}.meta->'image_url') is distinct from 'string' or {$old} = '' then false"
            .' else not ('.MediaRefs::looksLikeKeySql($old).') end)';
    }

    /**
     * The one batch for a page of entries: the file every cover_media_id names. No query when none
     * names one.
     *
     * @param  iterable<Entry>  $entries
     */
    public static function refs(iterable $entries): MediaRefs
    {
        $ids = [];
        foreach ($entries as $entry) {
            $ids[] = $entry->getAttribute('cover_media_id');
        }

        return MediaRefs::rows($ids);
    }

    /**
     * The entry's cover as one string. With cover_media_id set: the key of the live file it names
     * (from $refs, else from the KEY subselect the reader's query added), '' when it names none. With
     * cover_media_id NULL: the glyph or address in meta.image_url.
     *
     * A reader that adds the KEY subselect must also select entries.cover_media_id, or the id could
     * not be told apart from no id: that mistake throws in local and testing (CI catches it) and, in
     * production, is reported and draws no cover, so a missing picture never takes a page down.
     */
    public static function value(Entry $entry, ?MediaRefs $refs = null): string
    {
        $attributes = $entry->getAttributes();
        if ($refs === null && array_key_exists(self::KEY, $attributes) && ! array_key_exists('cover_media_id', $attributes)) {
            return self::misuse('A query that reads EntryCover::KEY must also select entries.cover_media_id.');
        }
        $id = $attributes['cover_media_id'] ?? null;
        if (! self::named($id)) {
            return self::metaValue($entry->getAttribute('meta'));
        }
        if ($refs !== null) {
            return self::live($refs->byId($id));
        }
        if (! array_key_exists(self::KEY, $attributes)) {
            return self::misuse('An entry cover named by id needs the EntryCover::KEY subselect or a MediaRefs batch.');
        }
        $key = $attributes[self::KEY];

        return is_string($key) ? $key : '';
    }

    /**
     * A cover from stored shared fields (an entry, a draft, a revision snapshot, a pending change):
     * with an id, the key of the live file it names, else ''; with none, the meta's glyph or address.
     */
    public static function resolve(mixed $coverMediaId, mixed $meta, MediaRefs $refs): string
    {
        return self::named($coverMediaId) ? self::live($refs->byId($coverMediaId)) : self::metaValue($meta);
    }

    /** Whether a stored cover_media_id names a row (any value but NULL), so meta.image_url is not read. */
    public static function named(mixed $coverMediaId): bool
    {
        return $coverMediaId !== null && $coverMediaId !== '';
    }

    /**
     * The picture a stored pair names, as one comparable value: '#<id>' with cover_media_id set (the
     * id decides alone), else the meta's glyph or address ('' for none). No query.
     */
    public static function identity(mixed $coverMediaId, mixed $meta): string
    {
        return self::named($coverMediaId) ? '#'.(is_scalar($coverMediaId) ? (string) $coverMediaId : '?') : self::metaValue($meta);
    }

    /**
     * Whether two stored pairs name the same picture: the same identity. No query.
     */
    public static function same(mixed $idA, mixed $metaA, mixed $idB, mixed $metaB): bool
    {
        return self::identity($idA, $metaA) === self::identity($idB, $metaB);
    }

    /**
     * The shape a writer stores: with cover_media_id set, meta.image_url is removed (the id decides
     * alone) and the id is kept only while it names a file of this website (the Trash included: the same
     * file, which a restore from the Trash brings back), else the entry gets no cover. With none, a glyph
     * name or an outside address stays in the meta as it is, and a value with the shape of a storage key
     * leaves it (glyphOrAddressOnly): a file is named by its row only. One read on the media primary key,
     * none without an id; FOR KEY SHARE when $lock, so a purge of the file waits for the caller's
     * transaction (and then finds the entry through its `cover` usage row).
     *
     * @param  array<array-key, mixed>  $meta
     * @return array{0: int|null, 1: array<array-key, mixed>}
     */
    public static function stored(mixed $coverMediaId, array $meta, bool $lock = false): array
    {
        if (self::named($coverMediaId)) {
            unset($meta['image_url']);
            $id = MediaRefs::id($coverMediaId);
            $found = $id === null ? null : Media::withTrashed()->whereKey($id)->when($lock, fn (Builder $query) => $query->lock('for key share'))->value('id');

            return [MediaRefs::id($found), $meta];
        }

        return [null, self::glyphOrAddressOnly($meta)];
    }

    /**
     * A meta array as every writer stores it: meta.image_url keeps a glyph name or an outside address,
     * never a storage key (no reader shows one).
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, mixed>  $meta
     * @return array<TKey, mixed>
     */
    public static function glyphOrAddressOnly(array $meta): array
    {
        if (MediaRefs::looksLikeKey($meta['image_url'] ?? null)) {
            unset($meta['image_url']);
        }

        return $meta;
    }

    /** The live row's key, '' for a cover id that names no live file. */
    private static function live(?Media $row): string
    {
        return $row !== null ? $row->storage_key : '';
    }

    /** The glyph name or outside address inside a meta array, '' for none or for a storage key. */
    public static function metaValue(mixed $meta): string
    {
        $value = is_array($meta) ? ($meta['image_url'] ?? null) : null;

        return is_string($value) && ! MediaRefs::looksLikeKey($value) ? $value : '';
    }

    /** A reader built the query wrong: loud where tests run, a reported error and no cover elsewhere. */
    private static function misuse(string $message): string
    {
        $error = new LogicException($message);
        if (app()->environment('local', 'testing')) {
            throw $error;
        }
        report($error);

        return '';
    }
}
