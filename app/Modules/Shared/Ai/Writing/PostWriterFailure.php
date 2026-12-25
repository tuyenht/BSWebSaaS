<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Writing;

/** Why a PostWriter wrote nothing. */
enum PostWriterFailure: string
{
    /** No writer is installed or the job is switched off; no call was made. */
    case Off = 'off';

    /** The brief, the outline or a text sent with it was refused (PostWriterException::$problem); no call was made. */
    case Refused = 'refused';

    /** The provider's call broke: down, too slow, or it refused the request. */
    case Provider = 'provider';

    /** The provider answered, its one repair included, and no answer could be used. */
    case Unusable = 'unusable';
}
