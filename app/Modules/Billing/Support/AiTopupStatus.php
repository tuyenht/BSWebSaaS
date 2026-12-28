<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

/** Where a request for more AI words or images stands (`ai_topup_requests.status`). Done is for good. */
enum AiTopupStatus: string
{
    case New = 'new';
    case InProgress = 'in_progress';
    case Done = 'done';
}
