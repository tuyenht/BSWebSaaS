<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Enums;

/** Why a connection was stopped, as its line in the website's log says it. */
enum StopReason: string
{
    /** the operator's command on the server */
    case Command = 'command';

    /** the platform's page of the website */
    case Console = 'console';
}
