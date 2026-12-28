<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

/** The three lists of the staff's requests screen. */
enum AiTopupFilter: string
{
    /** New ones and those being handled. */
    case Open = 'open';
    case Done = 'done';
    case All = 'all';
}
