<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

use App\Modules\Cms\Models\Entry;
use App\Modules\Shared\Support\ContentBytes;
use App\Modules\Shared\Support\StoredBytes;
use App\Modules\Tenancy\Services\RowBytes;
use Illuminate\Container\Container;

/**
 * What the website's pages and posts take of the plan's storage (site_counters, `entries.bytes`): the
 * bytes of what people type into them, PARTS below, in every language. The Trash counts, like the
 * media library's: an entry leaves the total when it is deleted for good.
 *
 * Not counted, because the system makes them: the saved versions (entry_revisions), the pending
 * changes (entry_drafts), the search words, the addresses (slug, routes), statuses, dates and ids.
 *
 * EntryBytesObserver counts every Eloquent write, whichever action makes it (the editors, a duplicate,
 * a restored version, an approval, a content pack); a delete for good counts what the foreign keys
 * take along, and the cover's words cleared in the other languages by one bulk write are recorded where
 * they are cleared (EntryCoverWords). Left to the nightly `counters:reconcile` (EntryBytesReconciler), because they write past
 * the model events: the maintenance rewrites of stored bodies (ResanitizePageBodies, BlockCategoryKeys,
 * PageBodyWriter, SliderSlideButtons, MediaRefsBackfill), and the cover address dropped from `meta` when
 * its file is deleted for good (EntryCoverUsage::purging: no writer leaves one beside the file's id).
 */
final class EntryBytes
{
    public const string METRIC = ContentBytes::ENTRIES;

    /** @var array<string, array{0: string, 1: array<string, string>}> table => [the entry's id in it, counted columns] */
    public const array PARTS = [
        'entries' => ['id', ['meta' => StoredBytes::JSONB]],
        'entry_translations' => ['entry_id', [
            'title' => StoredBytes::TEXT,
            'body' => StoredBytes::JSONB,
            'excerpt' => StoredBytes::TEXT,
            'seo_title' => StoredBytes::TEXT,
            'seo_description' => StoredBytes::TEXT,
            'author_name' => StoredBytes::TEXT,
            'cover_alt' => StoredBytes::TEXT,
            'focus_keyword' => StoredBytes::TEXT,
        ]],
        'legal_document_details' => ['entry_id', ['doc_number' => StoredBytes::TEXT, 'issuer' => StoredBytes::TEXT]],
    ];

    /**
     * These entries are about to be deleted for good, one after the other: their bytes read in one
     * statement instead of one each.
     *
     * @param  iterable<Entry>  $entries
     */
    public static function purging(iterable $entries): void
    {
        Container::getInstance()->make(RowBytes::class)->measure($entries, self::PARTS);
    }
}
