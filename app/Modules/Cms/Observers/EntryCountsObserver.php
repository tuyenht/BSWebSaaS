<?php

declare(strict_types=1);

namespace App\Modules\Cms\Observers;

use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Support\EntryCounts;
use App\Modules\Shared\Support\Cast;

/**
 * Keeps the website's page and post totals (EntryCounts) in step with every Eloquent write of an
 * entry, in that write's transaction, whichever action makes it: a new entry, a change of status or
 * type, a move to or from the Trash, a delete for good.
 *
 * - created: what the new entry adds;
 * - updated: the difference between the stored row before the write (getOriginal(), still the old
 *   values at `updated`) and after it, when its status, type or Trash time changed; a restore saves
 *   the cleared Trash time, so it is counted here too;
 * - deleting: what the entry added before it goes to the Trash or is deleted for good (a purge of an
 *   entry already in the Trash adds nothing). Registered after EntryObserver, whose guard of the Home
 *   page refuses its move to the Trash first; no listener after this one can stop the delete.
 */
final class EntryCountsObserver
{
    public function __construct(private readonly EntryCounts $counts) {}

    public function created(Entry $entry): void
    {
        $this->counts->change(Cast::int($entry->getAttribute('site_id')), ['type' => (string) $entry->type, ...EntryCounts::none()], EntryCounts::after($entry));
    }

    public function updated(Entry $entry): void
    {
        if ($entry->wasChanged(['status', 'type', 'deleted_at'])) {
            $this->counts->change(Cast::int($entry->getAttribute('site_id')), EntryCounts::before($entry), EntryCounts::after($entry));
        }
    }

    public function deleting(Entry $entry): void
    {
        $before = EntryCounts::before($entry);
        $this->counts->change(Cast::int($entry->getAttribute('site_id')), $before, ['type' => $before['type'], ...EntryCounts::none()]);
    }
}
