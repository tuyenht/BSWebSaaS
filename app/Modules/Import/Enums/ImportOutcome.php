<?php

declare(strict_types=1);

namespace App\Modules\Import\Enums;

/** What one import call did with one item. */
enum ImportOutcome: string
{
    case Created = 'created';

    /** Imported before: nothing was written over what is here. */
    case Skipped = 'skipped';

    case Failed = 'failed';

    /** The import stopped before this item's turn. */
    case NotReached = 'not_reached';
}
