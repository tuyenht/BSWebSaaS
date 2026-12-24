<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Enums;

/** Why a connection was stopped, as its line in the website's log says it. */
enum StopReason: string
{
    case MemberLeft = 'member_left';
    case Command = 'command';
}
