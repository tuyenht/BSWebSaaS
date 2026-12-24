<?php

declare(strict_types=1);

namespace App\Modules\Cms\Exceptions;

use App\Modules\Cms\Support\ScheduledSubPages;
use DomainException;

/**
 * One more language refused on a page or post (AddEntryLanguageDraft) for where the entry stands now.
 * Its own type so no broad catch takes it for another failure. The message IS the reason key, one of
 * REASONS:
 *
 *  - gone: no such entry on this website (never there, another website's, or deleted for good).
 *  - trashed: the entry is in the Trash.
 *  - live: the entry is on the website.
 *  - has_address: a draft with a publish date or an address already (it was on the website, or was made ready for it).
 *  - not_draft: waiting for review, scheduled or taken off the website.
 *  - language_exists: the entry already has a text in this language; it is never written over.
 *  - subpage_scheduled: the page's first link in this language would give a scheduled page under it, which
 *    the person may not publish, another address ($sentence: ScheduledSubPages::heldBy()).
 */
final class EntryLanguageRejectedException extends DomainException
{
    public const array REASONS = ['gone', 'trashed', 'live', 'has_address', 'not_draft', 'language_exists', 'subpage_scheduled'];

    public function __construct(public readonly string $reason, public readonly string $sentence = '')
    {
        parent::__construct($reason);
    }

    /** The sentence to show, in the current locale. */
    public function userMessage(): string
    {
        return match (true) {
            $this->sentence !== '' => $this->sentence,
            $this->reason === 'subpage_scheduled' => ScheduledSubPages::sentence(''),
            default => __('entries.lang_err_'.$this->reason),
        };
    }
}
