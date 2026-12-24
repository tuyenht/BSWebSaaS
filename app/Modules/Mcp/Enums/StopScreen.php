<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Enums;

/** Why a person cannot allow an application now: a screen that explains and closes. Its words are mcp.stop.<value>.*. */
enum StopScreen: string
{
    /** Not a member of the website (or no longer platform staff), or its admin is closed to this network address. */
    case NotMember = 'not_member';

    /** The application already belongs to another website, which is not named. */
    case OtherWebsite = 'other_website';

    /** The request, the application or the website cannot be used; the screen does not say which. */
    case Expired = 'expired';

    public function status(): int
    {
        return $this === self::Expired ? 400 : 403;
    }

    public function tone(): string
    {
        return $this === self::NotMember ? 'info' : 'error';
    }

    public function icon(): string
    {
        return match ($this) {
            self::NotMember => 'information',
            self::OtherWebsite => 'error-warning',
            self::Expired => 'time',
        };
    }
}
