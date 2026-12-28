<?php

declare(strict_types=1);

namespace App\Modules\Shared\Contracts;

/**
 * The outside applications a person let work in websites in their name. The account screen says how many would
 * stop, and ends them with the sign-in means the person removes. In Shared\Contracts because the module that
 * holds the connections (Mcp) sits on top of all others and none of them may use it; it implements this.
 */
interface OutsideConnections
{
    /** How many of their applications, on every website, could still work or renew their access now. */
    public function countOf(int $userId): int;

    /**
     * Ends every connection of theirs on every website, for good, in the caller's transaction, which already
     * holds the person's row. Throws when that fails, so the caller's own change is undone too.
     *
     * @return int how many of them could still work, as countOf() counts
     */
    public function endAllOf(int $userId): int;
}
