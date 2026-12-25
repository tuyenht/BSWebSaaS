<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Editing;

/** Why a TextEditor gave nothing back. */
enum TextEditorFailure: string
{
    /** The job is switched off or its provider has no key; no call was made. */
    case Off = 'off';

    /** The request was refused (TextEditorException::$fault); no call was made. */
    case Refused = 'refused';

    /** The provider's call broke: down, too slow, or it refused the request. */
    case Provider = 'provider';

    /** The provider answered, its one repair included, and nothing of it could be used. */
    case Unusable = 'unusable';

    /** Whether a call was made: only then does the failure count toward the website's pause. */
    public function reachedAi(): bool
    {
        return $this === self::Provider || $this === self::Unusable;
    }
}
