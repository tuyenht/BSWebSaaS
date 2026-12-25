<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Support;

/** What one call did outside, for its line in the log: made for the call and gone with it. */
final class CallNotes
{
    /** The old website it read, once its name was found right; null for a call that reads none. */
    public ?string $oldHost = null;

    /** How many requests it sent there. */
    public int $requests = 0;
}
