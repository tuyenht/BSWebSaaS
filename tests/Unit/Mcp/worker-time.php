<?php

namespace App\Modules\Mcp\Server\Tools;

use ArrayObject;

/*
 * The tools set the worker's time limit by this name; here it is written down on the way. Nothing else shows that a
 * limit was started afresh with the value it already had. Test files require this before any tool has run.
 */

/** @return ArrayObject<int, int> the seconds given, in their order */
function mcpWorkerTimes(): ArrayObject
{
    static $times = new ArrayObject;

    return $times;
}

function set_time_limit(int $seconds): bool
{
    mcpWorkerTimes()->append($seconds);

    return \set_time_limit($seconds);
}
