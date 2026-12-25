<?php

declare(strict_types=1);

namespace App\Modules\Cms\Exceptions;

use DomainException;
use Throwable;

/**
 * Moving a post to another content section refused for a BUSINESS reason the screen explains in plain
 * words (MoveEntryToSection). Its own type so no broad `catch (RuntimeException)` swallows it. The
 * message IS the reason key, one of: section_unavailable (not a post section of this website, hidden,
 * or the one the post is in already) · category_invalid (not a post category of this website, or not
 * one of that section) · not_post (a page) · trashed (in the Trash: restore it first) · approved_later
 * (approved to go live at its time: «Hủy hẹn giờ» first) · scheduled_later (scheduled, and this member may
 * not publish it: «Hủy hẹn giờ» first) · change_open (a pending change holds its
 * categories) · source_governed (an approval workflow governs the section it is in) ·
 * target_forbidden (the target's approval workflow has no send-for-review move this member may make) ·
 * path_taken ($path: an address the move would give is another item's).
 */
final class EntryMoveRejectedException extends DomainException
{
    public function __construct(
        public readonly string $reason,
        public readonly string $path = '',
        ?Throwable $previous = null,
    ) {
        parent::__construct($reason, 0, $previous);
    }
}
