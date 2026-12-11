<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Support\PlatformAccess;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Who may write the sales catalog and customers' billing (billing-pricing-spec §2.2, §2.3, §8 item 11):
 * platform staff holding `platform.billing.manage`, or a super admin. Who may only read customers'
 * orders, payments, billing accounts and e-invoices: staff holding `platform.billing.view` (the billing
 * and support roles), or a super admin. These tables are platform-wide or carry a site_id with no RLS,
 * so nothing in the database stops a read or a write from the wrong hands: every staff Action and
 * reader calls one of these first.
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

    /** Whether $actor may change billing (platform.billing.manage), without throwing. */
    public function allows(User $actor): bool
    {
        return $this->platform->isSuperAdmin($actor) || $this->platform->can($actor, 'platform.billing.manage');
    }

    /** @throws AuthorizationException */
    public function authorizeView(User $actor): void
    {
        if (! $this->platform->isSuperAdmin($actor) && ! $this->platform->can($actor, 'platform.billing.view')) {
            throw new AuthorizationException;
        }
    }
}
