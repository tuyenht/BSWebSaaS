<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Enums;

/** Why a person cannot allow an application now: a screen that explains and closes. Its words are mcp.stop.<value>.*. */
enum StopScreen: string
{
    /**
     * The person may not manage websites, the website's owner lets no support staff in, or its admin is closed
     * to this network address; the screen does not say which.
     */
    case NotAllowed = 'not_member';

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
        return $this === self::NotAllowed ? 'info' : 'error';
    }

    public function icon(): string
    {
        return match ($this) {
            self::NotAllowed => 'information',
            self::OtherWebsite => 'error-warning',
            self::Expired => 'time',
        };
    }
}
