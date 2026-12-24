<?php

declare(strict_types=1);

namespace App\Modules\Shared\Support\BotCheck;

use App\Modules\Shared\Support\Cast;

/**
 * What a challenge may be used for: a website's contact form, or the sign-in page and the
 * password-reset request. Each has its own keys, so a challenge solved for one is worth nothing at the other.
 */
enum BotCheckScope: string
{
    case Contact = 'contact';
    case Login = 'login';

    /** Seconds a challenge of this scope may be used for. */
    public function life(): int
    {
        return max(1, Cast::int(config('botcheck.life.'.$this->value), 120));
    }
}
