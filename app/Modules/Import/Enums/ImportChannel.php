<?php

declare(strict_types=1);

namespace App\Modules\Import\Enums;

/** Where an import was started from (`import_runs.channel`). */
enum ImportChannel: string
{
    case Mcp = 'mcp';

    case Cli = 'cli';
}
