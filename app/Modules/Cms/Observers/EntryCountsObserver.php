<?php

declare(strict_types=1);

namespace App\Modules\Cms\Observers;

use App\Modules\Cms\Enums\EntryStatus;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Support\EntryCounts;
use App\Modules\Shared\Support\Cast;

/**
 * Keeps the website's page and post totals (EntryCounts) in step with every Eloquent write of an
 * entry, whichever action makes it: a new entry, a change of status or type, a move to or from the
 * Trash, a delete for good. The change is recorded now and written when the outermost transaction
 * commits (SiteCounterBatch), so this observer writes nothing in the middle of the work.
 *
 * - created: what the new entry adds (not on the website yet: it has no language until one is
 *   added, which EntryTranslationCountsObserver counts);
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
        $after = EntryCounts::after($entry);
        $this->counts->change(Cast::int($entry->getAttribute('site_id')), (int) $entry->id, ['type' => $after['type'], ...EntryCounts::none()], [...$after, 'public' => false]);
    }

    public function updated(Entry $entry): void
    {
        if ($entry->wasChanged(['status', 'type', 'deleted_at'])) {
            $this->counts->change(Cast::int($entry->getAttribute('site_id')), (int) $entry->id, EntryCounts::before($entry), EntryCounts::after($entry), self::loadedLiveLanguage($entry));
        }
    }

    public function deleting(Entry $entry): void
    {
        $before = EntryCounts::before($entry);
        $this->counts->change(Cast::int($entry->getAttribute('site_id')), (int) $entry->id, $before, ['type' => $before['type'], ...EntryCounts::none()], self::loadedLiveLanguage($entry));
    }

    /**
     * Whether the languages the caller already loaded show a published one (a bulk run loads them),
     * so the count needs no statement of its own. Only a yes is trusted: a load may be narrowed to
     * one language, so a no is checked in the database.
     */
    private static function loadedLiveLanguage(Entry $entry): bool
    {
        return $entry->relationLoaded('translations') && $entry->translations->contains(
            static fn (EntryTranslation $translation): bool => $translation->getAttribute('status') === EntryStatus::Published->value,
        );
    }
}
