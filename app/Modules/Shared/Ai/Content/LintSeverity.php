<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Content;

/** How much a lint finding matters: Block must be fixed, Warn is a hint, Info is a note. */
enum LintSeverity: string
{
    case Block = 'block';
    case Warn = 'warn';
    case Info = 'info';
}
