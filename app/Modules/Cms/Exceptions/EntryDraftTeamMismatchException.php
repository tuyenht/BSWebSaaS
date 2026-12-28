<?php

declare(strict_types=1);

namespace App\Modules\Cms\Exceptions;

use DomainException;

/**
 * A new draft refused because the member's rights would be read for another website than the one the
 * draft is written in: the permission team in use (spatie's, through TeamContext) is not the current
 * website, as when a caller forced the team to another website. A fault of the caller, never of the
 * member, so its message is for the developer. Its own class so no broad catch takes it for another
 * failure.
 */
final class EntryDraftTeamMismatchException extends DomainException
{
    public function __construct(public readonly int $siteId, public readonly int|string|null $teamId)
    {
        parent::__construct(sprintf(
            'The member\'s rights are read for team %s, but the draft is written in website %d. Run it inside Tenancy::enter for that website without forcing another team.',
            $teamId === null ? 'none' : (string) $teamId,
            $siteId,
        ));
    }
}
