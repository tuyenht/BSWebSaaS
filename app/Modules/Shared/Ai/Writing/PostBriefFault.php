<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Writing;

/** Why a brief, or a text sent with it, is refused. */
enum PostBriefFault: string
{
    case Missing = 'missing';
    case TooLong = 'too_long';
    case TooMany = 'too_many';
    case Invalid = 'invalid';
}
