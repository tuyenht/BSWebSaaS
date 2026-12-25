<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

/** Where a run over a text stands (`ai_text_runs.status`). */
enum AiTextStatus: string
{
    /** Its next part waits for a turn; stopped now, that part costs nothing. */
    case Queued = 'queued';

    /** The AI is being asked right now; stopped now, that part still comes in and is charged. */
    case Running = 'running';

    /** Every part was tried, and at least one of them did not fail. */
    case Done = 'done';

    /** The person stopped it, or the words ran out; what came in stands. */
    case Stopped = 'stopped';

    /** Something stopped it (`error_code`), or no part succeeded; what came in stands. */
    case Failed = 'failed';

    /** Whether a part waits or runs. */
    public function isActive(): bool
    {
        return $this === self::Queued || $this === self::Running;
    }
}
