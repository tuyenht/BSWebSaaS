<?php

declare(strict_types=1);

namespace App\Modules\Shared\Support;

/** What the edge cache answered to a purge by host name (EdgeCache::purgeHosts). */
enum EdgePurgeAnswer
{
    /** Every name was purged. */
    case Done;

    /** The edge could not take the call now (unreachable, over its rate, a token it rejects, a fault of its own): the same call may go through later. */
    case NotNow;

    /** The edge refused this very call: something in it is wrong, often one name, and the same call would be refused again. */
    case Refused;
}
