<?php

declare(strict_types=1);

namespace App\Modules\Cms\Exceptions;

use App\Modules\Cms\Support\ScheduledSubPages;
use DomainException;

/**
 * A revision restore refused for a reason the person restoring can act on, shown in their own
 * language. Its own type so no broad `catch (RuntimeException)` swallows it and no unexpected
 * failure's text reaches the screen. The message IS the reason key, one of REASONS:
 *
 *  - slug_taken: the old address now belongs to other content.
 *  - subpage_path_taken: the old address is free, but a sub-page of the page would move to $path,
 *    which other content holds.
 *  - locale_disabled: the revision's language is switched off on the site.
 *  - snapshot_incompatible: the old content no longer passes today's checks (e.g. a block type
 *    that is no longer offered) — writing it would put a broken layout online.
 *  - entry_trashed: the entry is in the Trash; restore the entry first.
 *  - approved_later: the post is approved to go live later as it was approved; «Hủy hẹn giờ» first.
 *  - scheduled_later: the entry is scheduled and the person may not publish it; someone who may
 *    presses «Hủy hẹn giờ» first.
 *  - subpage_scheduled: the version changes the page's link, and a scheduled page under it ($title), which
 *    the person may not publish, would go live at another address.
 *  - change_pending: the live entry's pending change, which the restore would go into, was sent
 *    for review; it is the reviewer's to return first.
 */
final class RevisionRestoreRejectedException extends DomainException
{
    public const array REASONS = ['slug_taken', 'subpage_path_taken', 'locale_disabled', 'snapshot_incompatible', 'entry_trashed', 'approved_later', 'scheduled_later', 'subpage_scheduled', 'change_pending'];

    public function __construct(public readonly string $reason, public readonly string $path = '', public readonly string $title = '')
    {
        parent::__construct($reason);
    }

    /** The sentence to show, in the current locale. */
    public function userMessage(): string
    {
        return $this->reason === 'subpage_scheduled'
            ? ScheduledSubPages::sentence($this->title)
            : __('entries.revision_err_'.$this->reason, ['path' => $this->path]);
    }
}
