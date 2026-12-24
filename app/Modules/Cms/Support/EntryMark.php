<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

use App\Modules\Cms\Models\Entry;
use App\Modules\Shared\Support\Cast;
use Illuminate\Database\Eloquent\Builder;

/**
 * A short mark of a page's or a post's stored state: it changes when the entry, any language's text or
 * the categories it is filed under are written, and when the file of its cover or of a share picture is
 * deleted for good (the database then empties the column and leaves the times as they were). An open editor
 * compares the mark it was loaded with to the one each beat answers (EditPresenceController), and asks who
 * saved only when they differ.
 *
 * It says that something was written, never what: a status change moves it too, so a different mark is a
 * reason to compare the stored values (Entries\Editor::savedByAnother), never an answer. Two kinds of write
 * leave it as it was, and only the save's own question catches them: a second write within the same second (the
 * times behind it are whole seconds), and a command that rewrites stored texts with their times kept (cleaning
 * the bodies, renaming the category keys in the blocks, moving a slider's buttons).
 *
 * A keyed hash, so the browser reads no id and no time from it.
 */
final class EntryMark
{
    private const string COLUMN = 'stored_state';

    private const string STATE = "concat_ws('|', extract(epoch from entries.updated_at), concat(entries.cover_media_id),"
        ." (select string_agg(concat(mark_text.locale, '@', extract(epoch from mark_text.updated_at), '@', mark_text.og_image_id), ',' order by mark_text.locale)"
        .' from entry_translations as mark_text where mark_text.site_id = entries.site_id and mark_text.entry_id = entries.id),'
        ." (select string_agg(concat(mark_filed.taxonomy_id, '@', mark_filed.position), ',' order by mark_filed.position, mark_filed.taxonomy_id)"
        .' from entry_taxonomies as mark_filed where mark_filed.site_id = entries.site_id and mark_filed.entry_id = entries.id))';

    /**
     * Read the state in the same statement as the entry itself; take() turns it into the mark. The query
     * names its own columns first.
     *
     * @param  Builder<Entry>  $query
     * @return Builder<Entry>
     */
    public static function with(Builder $query): Builder
    {
        return $query->selectRaw(self::STATE.' as '.self::COLUMN);
    }

    /** The mark of an entry read through with(); the state leaves the model, so it is never written back. */
    public static function take(Entry $entry): string
    {
        $state = Cast::string($entry->getAttribute(self::COLUMN));
        $entry->offsetUnset(self::COLUMN);

        return substr(hash_hmac('sha256', 'entry-mark|'.$entry->ulid.'|'.$state, Cast::string(config('app.key'))), 0, 20);
    }

    /** The mark as stored now, in one query. */
    public static function now(Entry $entry): string
    {
        return self::take(self::with(Entry::withTrashed()->whereKey($entry->id)->select(['entries.id', 'entries.ulid']))->firstOrFail());
    }
}
