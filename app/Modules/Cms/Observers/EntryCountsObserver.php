<?php

declare(strict_types=1);

namespace App\Modules\Cms\Observers;

use App\Modules\Cms\Enums\EntryStatus;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Support\EntryCounts;
use App\Modules\Shared\Support\Cast;
use Illuminate\Container\Container;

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
 *
 * Keeps nothing of its own: the event dispatcher builds it from the application it was booted with,
 * which under Octane is not the request's (the request runs in a clone made current), so the
 * EntryCounts of the request, its website and its SiteCounterBatch, is taken from the current
 * container when the event fires, the same batch the commit writes.
 */
final class EntryCountsObserver
{
    public function created(Entry $entry): void
    {
        $after = EntryCounts::after($entry);
        self::counts()->change(Cast::int($entry->getAttribute('site_id')), (int) $entry->id, ['type' => $after['type'], ...EntryCounts::none()], [...$after, 'public' => false]);
    }

    public function updated(Entry $entry): void
    {
        if ($entry->wasChanged(['status', 'type', 'deleted_at'])) {
            self::counts()->change(Cast::int($entry->getAttribute('site_id')), (int) $entry->id, EntryCounts::before($entry), EntryCounts::after($entry), self::loadedLiveLanguage($entry));
        }
    }

    public function deleting(Entry $entry): void
    {
        $before = EntryCounts::before($entry);
        self::counts()->change(Cast::int($entry->getAttribute('site_id')), (int) $entry->id, $before, ['type' => $before['type'], ...EntryCounts::none()], self::loadedLiveLanguage($entry));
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

    /** The current request's or job's EntryCounts (never one built with the observer). */
    private static function counts(): EntryCounts
    {
        return Container::getInstance()->make(EntryCounts::class);
    }
}
