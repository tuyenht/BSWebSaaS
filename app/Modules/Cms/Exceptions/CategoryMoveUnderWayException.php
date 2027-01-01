<?php

declare(strict_types=1);

namespace App\Modules\Cms\Exceptions;

use Illuminate\Database\DeadlockException;
use Throwable;

/**
 * A write waited as long as it may for a change of the categories (a move, a new slug, a lift), which was not done yet
 * (LegalDocumentPublication::holdSections()). Nothing is wrong with the post: the same write goes through once the
 * change is done. So it counts as a lock conflict (ConcurrencyError), and a colleague's ordinary work, not a fault
 * for the log.
 */
final class CategoryMoveUnderWayException extends DeadlockException
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct('A change of the categories was still under way: try again.', previous: $previous);
    }
}
