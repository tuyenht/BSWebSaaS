<?php

declare(strict_types=1);

namespace App\Modules\Billing\Policies;

use App\Modules\Identity\Models\User;

/**
 * Who may read a website's orders, payments and e-invoices («Thanh toán», CustomerBilling), and later pay
 * for it: a member given `billing.manage` on the current website (team-scoped by the spatie guard = the
 * current site). Only the owner holds it by default; the owner can give it in «Nhóm quyền». The website's
 * admin does not take it. super_admin passes through Gate::before.
 */
final class CustomerBillingPolicy
{
    public function view(User $user): bool
    {
        return $user->can('billing.manage');
    }
}
