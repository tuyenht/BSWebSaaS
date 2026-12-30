<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai\Console;

/** What became of a change of an AI provider (AiProviderEditor). Every refusal has written nothing. */
enum AiProviderResult
{
    /** Saved; the provider stays as it was, running or paused. */
    case Saved;

    /** Paused: on request, or saved while paused without both data commitments. */
    case Paused;

    /** It was paused already: nothing was done, so there is nothing to take back. */
    case AlreadyPaused;

    /** Now running. */
    case Running;

    /** Refused: AI calls use this provider now, so the person is asked before it is paused. */
    case AsksFirst;

    /** Refused: a data commitment is missing. */
    case NoCommitment;

    /** Refused: no key a call could use. */
    case NoKey;

    /** Refused: another provider has this name. */
    case NameTaken;

    /** Refused: somebody else changed the provider or its keys meanwhile. */
    case Stale;
}
