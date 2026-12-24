<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Enums;

/** Why a person cannot allow an application now: a screen that explains and closes. Its words are mcp.stop.<value>.*. */
enum StopScreen: string
{
    /** The person may not manage websites, or the website's owner lets no support staff in; the screen does not say which. */
    case NotAllowed = 'not_member';

    /** They may, but at a network address the website's admin is closed to; the open addresses are not named. */
    case OutsideNetwork = 'outside_network';

    /** The application already belongs to another website, which is not named. */
    case OtherWebsite = 'other_website';

    /** The website is suspended, archived or does not exist: one screen for all, which names no website. */
    case Closed = 'closed';

    /** The request or the application cannot be used (late, used, broken, stopped); the screen does not say which. */
    case Expired = 'expired';

    public function status(): int
    {
        return in_array($this, [self::Expired, self::Closed], true) ? 400 : 403;
    }

    public function tone(): string
    {
        return in_array($this, [self::OtherWebsite, self::Expired], true) ? 'error' : 'info';
    }

    public function icon(): string
    {
        return match ($this) {
            self::NotAllowed, self::Closed => 'information',
            self::OutsideNetwork => 'global',
            self::OtherWebsite => 'error-warning',
            self::Expired => 'time',
        };
    }
}
