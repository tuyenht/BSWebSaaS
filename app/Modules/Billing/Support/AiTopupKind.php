<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

/** What a customer asks to buy more of (`ai_topup_requests.kind`): the names of the AI usage books. */
enum AiTopupKind: string
{
    case Words = 'words';
    case Images = 'images';
}
