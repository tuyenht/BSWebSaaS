<?php

declare(strict_types=1);

namespace App\Modules\Admin\Listeners;

use App\Modules\Billing\Events\PromotionDecided;
use App\Modules\Billing\Events\PromotionSubmitted;
use App\Modules\Notifications\Support\PlatformNotify;
use App\Modules\Rbac\Support\PlatformAccess;

/**
 * Rings the console's bell for a promotion: every super admin who may decide on one that waits, then whoever
 * created and whoever submitted it once it is decided. PlatformNotify reports a notice it cannot write and
 * throws nothing: the submission or the decision is saved by now.
 */
final readonly class RingStaffForPromotion
{
    public function __construct(private PlatformNotify $notify) {}

    public function submitted(PromotionSubmitted $event): void
    {
        $this->notify->holdersOf(PlatformAccess::SUPER_ADMIN, 'promotion.submitted', self::facts($event), except: $event->mayNotDecide);
    }

    public function decided(PromotionDecided $event): void
    {
        $facts = [...self::facts($event), ...($event->reason === null ? [] : ['note' => $event->reason])];
        foreach (array_unique([$event->creator, $event->submitter]) as $person) {
            $this->notify->user($person, $event->approved ? 'promotion.approved' : 'promotion.rejected', $facts);
        }
    }

    /** @return array<string, string|null> */
    private static function facts(PromotionSubmitted|PromotionDecided $event): array
    {
        return ['promotion' => $event->promotion, 'name' => $event->name, 'actor' => $event->actor, 'starts_at' => $event->startsAt];
    }
}
