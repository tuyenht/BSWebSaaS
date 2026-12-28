<?php

declare(strict_types=1);

namespace App\Modules\Shared\Support\BotCheck;

/** How one check ended. The values are the names of the counters (BotCheckCounts). */
enum BotCheckOutcome: string
{
    case Verified = 'verified';
    /** No answer was sent: nothing at all, or the page's word that it was still solving or could not. */
    case Missing = 'missing';
    /** A challenge of ours, unchanged, whose end has passed. */
    case Expired = 'expired';
    /** Not a challenge this server sets, or changed since; anything that cannot be read counts here. */
    case BadSignature = 'bad_signature';
    case BadSolution = 'bad_solution';
    /** Ours and intact, but made for another use, website or form. */
    case WrongScope = 'wrong_scope';
    case Replayed = 'replayed';
    /** Right, but the store that remembers used challenges did not answer. */
    case StoreError = 'store_error';
}
