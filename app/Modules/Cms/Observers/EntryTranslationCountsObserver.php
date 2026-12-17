<?php

declare(strict_types=1);

namespace App\Modules\Cms\Observers;

use App\Modules\Cms\Enums\EntryStatus;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Support\EntryCounts;
use App\Modules\Shared\Support\Cast;
use Illuminate\Container\Container;

/**
 * The other half of the website's public page and post totals (EntryCounts): an entry is on the
 * website while at least one of its languages is published, so a language going live or off can move
 * it on or off. Only a write that changes whether this language is live asks (one statement); the
 * change is written when the outermost transaction commits, like every counter change.
 *
 * - created: a language added already published;
 * - updated: its status went to or from `published`;
 * - deleted: a published language removed (a delete of the entry for good removes its languages in
 *   the database, without events: EntryCountsObserver counts that one).
 *
 * Keeps nothing of its own: the event dispatcher builds it from the application it was booted with,
 * which under Octane is not the request's (the request runs in a clone made current), so the
 * EntryCounts of the request, its website and its SiteCounterBatch, is taken from the current
 * container when the event fires, the same batch the commit writes.
 */
final class EntryTranslationCountsObserver
{
    public function created(EntryTranslation $translation): void
    {
        if (self::live($translation->status)) {
            $this->changed($translation, true);
        }
    }

    public function updated(EntryTranslation $translation): void
    {
        $was = self::live($translation->getOriginal('status'));
        $is = self::live($translation->status);
        if ($translation->wasChanged('status') && $was !== $is) {
            $this->changed($translation, $is);
        }
    }

    public function deleted(EntryTranslation $translation): void
    {
        if (self::live($translation->getOriginal('status'))) {
            $this->changed($translation, false);
        }
    }

    private function changed(EntryTranslation $translation, bool $live): void
    {
        self::counts()->languageChanged(
            Cast::int($translation->getAttribute('site_id')),
            Cast::int($translation->getAttribute('entry_id')),
            Cast::int($translation->getKey()),
            $live,
        );
    }

    private static function live(mixed $status): bool
    {
        return $status === EntryStatus::Published->value;
    }

    /** The current request's or job's EntryCounts (never one built with the observer). */
    private static function counts(): EntryCounts
    {
        return Container::getInstance()->make(EntryCounts::class);
    }
}
