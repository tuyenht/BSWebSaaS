<?php

declare(strict_types=1);

namespace App\Modules\Import\Enums;

/** What one import call did with one item. */
enum ImportOutcome: string
{
    case Created = 'created';

    /** Nothing written, and nothing to put right: imported before, or a redirect this website does not need. */
    case Skipped = 'skipped';

    case Failed = 'failed';

    /** The import stopped before this item's turn. */
    case NotReached = 'not_reached';
}
