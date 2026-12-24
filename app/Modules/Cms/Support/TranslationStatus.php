<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

use App\Modules\Cms\Enums\EntryStatus;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;

/**
 * The status of one language's text while its entry is off the website.
 *
 * Taking an entry off the website leaves its languages as they are: `published` on an offline entry
 * means "this text is the one that was on the website", so the language comes back with the entry. A
 * text written while the entry is offline is not that text any more: it takes the entry's status and
 * goes on the website only by being published or approved itself, or with the whole page when its time
 * comes (PublishScheduledEntry publishes every language). An unchanged text keeps its status, and so does
 * one whose focus keyword alone changed: the editor's own note, which visitors never see.
 */
final class TranslationStatus
{
    /** entry_translations_status_check: a language is never `scheduled` or `private`. */
    private const array STATES = ['draft', 'pending', 'published', 'archived'];

    /** The status of a language written for the first time: the entry's, where a language can hold it. */
    public static function of(Entry $entry): string
    {
        return in_array($entry->status, self::STATES, true) ? $entry->status : EntryStatus::Draft->value;
    }

    /** Set the status of a filled, not yet saved translation; call it right before its save. */
    public static function beforeSave(Entry $entry, EntryTranslation $translation): void
    {
        if (! $translation->exists) {
            $translation->status = self::of($entry);
        } elseif ($entry->status !== EntryStatus::Published->value
            && $translation->status === EntryStatus::Published->value
            && array_diff_key($translation->getDirty(), ['focus_keyword' => true]) !== []) {
            $translation->status = self::of($entry);
        }
    }

    /**
     * A save from the editor of one language, filled and not yet saved: the language takes the entry's
     * status where it can hold it, changed or not. A scheduled or private entry's keeps its own, as
     * TransitionEntryStatus leaves it, unless its text was rewritten.
     */
    public static function ofEditorSave(Entry $entry, EntryTranslation $translation): void
    {
        if (in_array($entry->status, self::STATES, true)) {
            $translation->status = $entry->status;

            return;
        }
        self::beforeSave($entry, $translation);
    }
}
