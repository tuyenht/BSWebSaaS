<?php

declare(strict_types=1);

namespace App\Modules\Cms\Observers;

use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Models\LegalDocumentDetail;
use App\Modules\Cms\Support\EntryBytes;
use App\Modules\Tenancy\Services\RowBytes;
use Illuminate\Container\Container;

/**
 * Keeps what the website's pages and posts take (EntryBytes) in step with every Eloquent write of an
 * entry, of one of its languages and of its legal document details. The change is recorded now and
 * written when the outermost transaction commits (SiteCounterBatch).
 *
 * - created: what the new row holds;
 * - updating: the difference its changed columns make, before the write, so a column the model was
 *   read without can still be read as it was. A status change, the Trash and a restore change none;
 * - deleting: a language or the details removed; an entry only when it is deleted for good, with the
 *   languages and details the database deletes along.
 *
 * Registered after the other observers, so one that refuses the write comes first. Keeps nothing of
 * its own: under Octane the event dispatcher builds it from the booted application, not the request's,
 * so the request's RowBytes is taken from the current container when the event fires.
 */
final class EntryBytesObserver
{
    public function created(Entry|EntryTranslation|LegalDocumentDetail $row): void
    {
        self::rows()->created(EntryBytes::METRIC, $row, EntryBytes::PARTS[$row->getTable()][1]);
    }

    public function updating(Entry|EntryTranslation|LegalDocumentDetail $row): void
    {
        self::rows()->updating(EntryBytes::METRIC, $row, EntryBytes::PARTS[$row->getTable()][1]);
    }

    public function deleting(Entry|EntryTranslation|LegalDocumentDetail $row): void
    {
        if (! $row instanceof Entry) {
            self::rows()->deleting(EntryBytes::METRIC, $row, EntryBytes::PARTS[$row->getTable()][1]);
        } elseif ($row->isForceDeleting()) {
            self::rows()->deletingOwner(EntryBytes::METRIC, $row, EntryBytes::PARTS);
        }
    }

    /** The current request's or job's RowBytes (never one built with the observer). */
    private static function rows(): RowBytes
    {
        return Container::getInstance()->make(RowBytes::class);
    }
}
