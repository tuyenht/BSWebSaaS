<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Editing;

/** Why a request was refused before any call. */
enum EditRequestFault: string
{
    case Language = 'language';

    /** No passage with a word in it, too many of them, or two of one number. */
    case Passages = 'passages';

    /** A passage that is not there was asked for, or none the instruction takes. */
    case Asked = 'asked';

    /** The words wanted are missing or more than one call may write. */
    case Words = 'words';

    case Keyword = 'keyword';
    case Questions = 'questions';
    case Sources = 'sources';

    /** Everything together is longer than one call may read. */
    case TooLong = 'too_long';
}
