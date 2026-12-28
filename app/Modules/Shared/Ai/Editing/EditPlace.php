<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Editing;

/** Where an edited text goes: in the place of the passage whose number it carries, or beside it. */
enum EditPlace: string
{
    case Instead = 'instead';
    case Before = 'before';
    case After = 'after';
}
