<?php

declare(strict_types=1);

namespace App\Modules\Admin\Listeners;

use App\Modules\Billing\Events\AiTopupRequested;
use App\Modules\Billing\Support\AiTopupAccess;
use App\Modules\Billing\Support\AiTopupKind;
use App\Modules\Notifications\Support\PlatformNotify;

/**
 * Rings the console's bell of every member of staff who handles requests for more AI words or images.
 * PlatformNotify reports a notice it cannot write and throws nothing: the request is saved by now.
 */
final readonly class RingStaffForAiTopup
{
    /** The notice's kind (PlatformNotificationKinds). */
    public const string KIND = 'ai.topup_requested';

    public function __construct(private PlatformNotify $notify) {}

    public function handle(AiTopupRequested $event): void
    {
        $this->notify->holdersOf(AiTopupAccess::PERMISSION, self::KIND, [
            'request' => $event->request, 'code' => $event->code, 'customer' => $event->customer,
            ...($event->kind === AiTopupKind::Images ? ['sentence' => 'images'] : []),
        ]);
    }
}
