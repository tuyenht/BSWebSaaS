<?php

declare(strict_types=1);

namespace App\Modules\Import\Exceptions;

use DomainException;

/**
 * An import refused because the member's rights would be read for another website than the one it writes
 * to: the permission team in use is not that website, as when a caller forced another team. A fault of
 * the caller, never of the member, so its message is for the developer.
 */
final class ImportTeamMismatch extends DomainException
{
    public function __construct(public readonly int $siteId, public readonly int|string|null $teamId)
    {
        parent::__construct(sprintf(
            'The member\'s rights are read for team %s, but the import writes to website %d. Call it without forcing another team.',
            $teamId === null ? 'none' : (string) $teamId,
            $siteId,
        ));
    }
}
