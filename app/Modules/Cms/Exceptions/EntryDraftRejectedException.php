<?php

declare(strict_types=1);

namespace App\Modules\Cms\Exceptions;

use App\Modules\Cms\Support\ScheduledSubPages;
use DomainException;

/**
 * A pending change to live content (EntryDraft) refused for a reason the person can act on, shown
 * in their own language. Its own type so no broad `catch (RuntimeException)` swallows it and no
 * unexpected failure's text reaches the screen. The message IS the reason key, one of REASONS:
 *
 *  - change_locked: the change was sent for review; it can be edited again once it is returned.
 *  - change_pending: the change is waiting for review, so it cannot be thrown away now.
 *  - change_stale: the change was edited, moved or handled since this screen loaded it.
 *  - not_live: the entry is not on the website (or is in the Trash), so edits go straight onto it.
 *  - content_invalid: the change does not pass the editor's checks (title, address, layout,
 *    category).
 *  - category_governed: the chosen category would take the post out of its approval workflow.
 *  - locale_disabled: the change's language is switched off on the site.
 *  - slug_taken: the change's address belongs to other content now.
 *  - subpage_path_taken: a language the change puts live ($locale) moves a live sub-page of the page
 *    to $path (unprefixed, as a route stores it), and that address belongs to other content (the
 *    page's own address is free).
 *  - subpage_scheduled: the change gives the page another link, and a scheduled page under it ($title),
 *    which the person may not publish, would go live at another address.
 *  - workflow_governed: an approval workflow governs the entry; the change must be approved.
 *  - change_open: a live entry with a pending change cannot be scheduled (it would leave the website
 *    and go back on at the time with content nobody who may publish has put there); the change is
 *    applied or thrown away first.
 */
final class EntryDraftRejectedException extends DomainException
{
    public const array REASONS = [
        'change_locked', 'change_pending', 'change_stale', 'not_live', 'content_invalid',
        'category_governed', 'locale_disabled', 'slug_taken', 'subpage_path_taken', 'subpage_scheduled', 'workflow_governed', 'change_open',
    ];

    public function __construct(public readonly string $reason, public readonly string $path = '', public readonly string $locale = '', public readonly string $title = '')
    {
        parent::__construct($reason);
    }

    /**
     * A taken address met while the change goes live: the page's own address is slug_taken (the link
     * field says it); a sub-page's that moves along with it is subpage_path_taken, with that address
     * and its language, so the screen names the address the page's own link field cannot show.
     */
    public static function fromRouteConflict(RouteConflictException $conflict, int $entryId): self
    {
        return $conflict->subPageOf($entryId)
            ? new self('subpage_path_taken', $conflict->path, $conflict->locale ?? '')
            : new self('slug_taken');
    }

    /** The sentence to show, in the current locale. */
    public function userMessage(): string
    {
        return $this->reason === 'subpage_scheduled'
            ? ScheduledSubPages::sentence($this->title)
            : __('entries.change_err_'.$this->reason, ['path' => $this->path]);
    }
}
