<?php

declare(strict_types=1);

namespace App\Modules\Shared\Support\BotCheck;

/** How one check ended. The values are the names of the counters (BotCheckCounts). */
enum BotCheckOutcome: string
{
    case Verified = 'verified';
    /** Nothing was sent, or the browser was still solving. */
    case Missing = 'missing';
    /** Too late; also a challenge with no end, or one further away than this server ever sets. */
    case Expired = 'expired';
    /** Not a challenge of ours, or changed since; anything that cannot be read counts here. */
    case BadSignature = 'bad_signature';
    case BadSolution = 'bad_solution';
    /** Ours and intact, but made for another use, website or form. */
    case WrongScope = 'wrong_scope';
    case Replayed = 'replayed';
    /** Right, but the store that remembers used challenges did not answer. */
    case StoreError = 'store_error';
}
