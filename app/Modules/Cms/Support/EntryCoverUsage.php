<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

use App\Modules\Cms\Models\Entry;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Models\Mediable;
use App\Modules\Media\Support\MediaRefs;
use Illuminate\Support\Facades\DB;

/**
 * The library's "in use" row of an entry's featured / share picture (`mediables`, collection
 * `cover`, owner the entry). The picture is named by entries.cover_media_id alone (EntryCover). The
 * library's use chips, its «Đang dùng / Chưa dùng» filter and the drawer read this row, as
 * BlockMediaUsage keeps one for block pictures, so a picture kept only by an entry in the Trash or by a
 * cover in the Trash still has its use.
 *
 * sync() makes the entry's cover rows say what its cover says now: none without a picture, else
 * the one row naming the site's media with that id (the Trash included, so a restorable picture
 * keeps its use). The Entry observer calls it when an entry is created with a picture or its
 * picture changes or it comes back from the Trash, inside that save's transaction, so every road that saves an entry (the editor,
 * an approval, a revision restore, a copy, the content pack) keeps it; media:reconcile-content-usage
 * rebuilds it for content written past the model. An unchanged save writes nothing.
 *
 * Stateless, so it is Octane-safe.
 */
final class EntryCoverUsage
{
    public const string COLLECTION = 'cover';

    /**
     * The id of the site's file an entry `e` names as its cover, the Trash included (NULL without one,
     * or when it names a purged file or another site's).
     */
    private const string COVER_ID_SQL = '(SELECT m.id FROM media m WHERE m.site_id = e.site_id AND m.id = e.cover_media_id)';

    public static function sync(Entry $entry): void
    {
        $id = MediaRefs::id($entry->getAttribute('cover_media_id'));
        $rows = Mediable::query()
            ->where('mediable_type', 'entry')
            ->where('mediable_id', $entry->id)
            ->where('collection', self::COLLECTION);

        if ($id === null) {
            $rows->delete();

            return;
        }

        $match = Media::withTrashed()->whereKey($id)->first(['id']);
        if ($match === null) {
            $rows->delete(); // it names no file of this site (a file purged since, another site's id)

            return;
        }
        $media = $match->id;

        $rows->where(fn ($query) => $query->whereNull('media_id')->orWhere('media_id', '!=', $media))->delete();
        DB::table('mediables')->insertOrIgnore([
            'media_id' => $media,
            'mediable_type' => 'entry',
            'mediable_id' => $entry->id,
            'site_id' => $entry->site_id,
            'collection' => self::COLLECTION,
            'sort_order' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Rebuilds the current site's cover rows from its entries' covers in two set-based statements,
     * the Trash included on both sides (a post in the Trash still reserves its picture, and a
     * picture in the Trash still has its use): one INSERT … SELECT finding each entry's file by
     * cover_media_id (primary key) adds the rows that are missing, then one DELETE drops every cover row
     * that the entry's current cover no longer names (another file, no picture, a gone entry, a
     * purged file's NULL). Not chunked: each statement is a single join over the site's entries
     * (site_id index) and media (primary key), cheap next to a round trip per entry.
     *
     * Insert first, delete second, each reading the covers as they are when that statement starts: a
     * cover changed by a save that commits meanwhile is never undone (its new row is not visible
     * to an earlier snapshot, so the DELETE cannot take it, and its old row is dropped by that save
     * or by the DELETE). The worst a race leaves is one extra row for the old picture, which keeps
     * that file "used" until the next save or run, never a picture unprotected.
     *
     * Runs inside the site's tenancy transaction (RLS); the explicit site_id keeps the indexes in
     * play and matches the global scope's contract.
     *
     * @return array{inserted: int, deleted: int}
     */
    public static function reconcileSite(int $siteId): array
    {
        $cover = self::COVER_ID_SQL;
        $inserted = DB::affectingStatement(<<<SQL
            INSERT INTO mediables (media_id, mediable_type, mediable_id, site_id, collection, sort_order, created_at, updated_at)
            SELECT c.media_id, 'entry', c.id, c.site_id, ?, 0, now(), now()
            FROM (
                SELECT e.id, e.site_id, {$cover} AS media_id
                FROM entries e
                WHERE e.site_id = ? AND e.cover_media_id IS NOT NULL
            ) c
            WHERE c.media_id IS NOT NULL
            ON CONFLICT DO NOTHING
            SQL, [self::COLLECTION, $siteId]);

        $deleted = DB::affectingStatement(<<<SQL
            DELETE FROM mediables mb
            WHERE mb.site_id = ? AND mb.mediable_type = 'entry' AND mb.collection = ?
              AND NOT EXISTS (
                SELECT 1 FROM entries e
                WHERE e.id = mb.mediable_id AND e.site_id = mb.site_id AND {$cover} = mb.media_id
              )
            SQL, [$siteId, self::COLLECTION]);

        return ['inserted' => $inserted, 'deleted' => $deleted];
    }

    /**
     * A file deleted for good (the Trash purge, «Xóa vĩnh viễn»): the entries of its website that name it
     * as their cover lose the id, and a value left beside it in meta.image_url, in the purge's transaction (the same-site
     * foreign key's ON DELETE SET NULL would clear the id alone, and only after this runs). They are found through the file's `cover` usage rows, the
     * mediables UNIQUE (media_id, mediable_type, mediable_id, collection) index, then the entries
     * primary key: no scan of the site's entries. Runs at `forceDeleting`, before MediaObserver drops
     * those rows (CmsServiceProvider boots before MediaServiceProvider).
     *
     * The file's row is locked first (FOR UPDATE): a save that names it as a cover takes it FOR KEY
     * SHARE (EntryCover::stored, the editor), so either that save commits first and its usage row is
     * seen here, or it waits and then finds the file gone. Written past the model: no updated_at, no
     * revision, no content mark (a file in the Trash already showed as no cover). The entry is left with
     * no cover at all: meta.image_url goes in the same statement (writers never keep one beside an id).
     */
    public static function purging(Media $media): void
    {
        // support staff never delete a file for good (MediaObserver refuses it too, after this runs)
        app(SupportSession::class)->forbid();
        Media::withTrashed()->whereKey($media->id)->lockForUpdate()->value('id');
        $users = Mediable::query()
            ->select('mediable_id')
            ->where('media_id', $media->id)
            ->where('mediable_type', 'entry')
            ->where('collection', self::COLLECTION);
        Entry::withTrashed()->toBase()
            ->where('cover_media_id', $media->id)
            ->whereIn('id', $users)
            // a value left beside the id was never shown: dropped too, so no reader starts showing it
            ->update(['cover_media_id' => null, 'meta' => DB::raw("meta - 'image_url'")]);
    }
}
