<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Support\PlatformAccess;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Who may write the sales catalog (billing-pricing-spec §2.2, §2.3): platform staff holding
 * `platform.billing.manage`, or a super admin. The catalog is platform-wide (no site_id, no RLS), so
 * nothing in the database stops a write from the wrong hands: every catalog Action calls this first.
 */
final readonly class BillingAccess
{
    public function __construct(private PlatformAccess $platform) {}

    /** @throws AuthorizationException */
    public function authorize(User $actor): void
    {
        if (! $this->platform->isSuperAdmin($actor) && ! $this->platform->can($actor, 'platform.billing.manage')) {
            throw new AuthorizationException;
        }
    }
}
