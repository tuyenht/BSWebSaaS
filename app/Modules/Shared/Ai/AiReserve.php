<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai;

/** What AiGateway::reserve() answered. Only Held holds anything; the others are refusals, each with its own reason. */
enum AiReserve
{
    /** The units are held for the part. */
    case Held;

    /** They do not fit beside what the subscription used and what its running parts hold. */
    case Full;

    /**
     * They would fit if the bought units that run out before the part could end counted: the book holds
     * only against the ones that outlive the hold.
     */
    case Expiring;

    /** The book cannot say now. */
    case Busy;
}
