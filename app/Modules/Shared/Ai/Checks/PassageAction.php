<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Checks;

/** What a change does at its place. */
enum PassageAction: string
{
    case Replace = 'replace';
    case InsertAfter = 'insert_after';
    case Append = 'append';
}
