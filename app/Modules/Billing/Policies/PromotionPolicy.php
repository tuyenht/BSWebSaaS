<?php

declare(strict_types=1);

namespace App\Modules\Billing\Policies;

use App\Modules\Billing\Models\Promotion;
use App\Modules\Billing\Support\BillingAccess;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Support\Cast;

/**
 * Who may work on the platform's promotions: staff who manage billing prepare, submit and stop them; only
 * a super admin who neither created nor submitted one, nor last set its terms, approves or rejects it.
 *
 * Gate::before lets a super admin through every ability, so `$user->can('approve', $promotion)` answers yes
 * for the very person who created it. DecidePromotion therefore asks approve() on this class itself, the
 * database holds the same rule (billing_promotion_guard), and a screen that shows the decision buttons asks
 * this class too, never the gate.
 */
final readonly class PromotionPolicy
{
    public function __construct(private BillingAccess $access, private PlatformAccess $platform) {}

    public function manage(User $user): bool
    {
        return $this->access->allows($user);
    }

    public function approve(User $user, Promotion $promotion): bool
    {
        return $this->platform->isSuperAdmin($user)
            && ! in_array(Cast::int($user->getKey()), [$promotion->created_by, $promotion->terms_by, $promotion->submitted_by], true);
    }
}
