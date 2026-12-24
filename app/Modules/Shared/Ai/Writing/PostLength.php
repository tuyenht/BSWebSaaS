<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Writing;

/** The three lengths of the writing panel; how many words each means depends on the kind (PostKind::words). */
enum PostLength: string
{
    case Short = 'short';
    case Medium = 'med';
    case Long = 'long';
}
