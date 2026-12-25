<?php

declare(strict_types=1);

namespace App\Modules\Billing\Policies;

use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\Context\CurrentSite;
use Illuminate\Database\Eloquent\Builder;
use Spatie\Permission\PermissionRegistrar;

/**
 * Who may read a website's orders, payments and e-invoices («Thanh toán», CustomerBilling), and later pay
 * for it: a member given `billing.manage` on the current website. Only the owner holds it by default; the
 * owner can give it in «Nhóm quyền». The website's admin does not take it. super_admin passes through
 * Gate::before.
 *
 * billing_checkouts and einvoices have no row-level security, so this is the only wall, and it is asked
 * with fresh queries at the current website, never through spatie's `roles`/`permissions` relations: those
 * are filtered by team only when first loaded, so one User instance carried from website A to website B (a
 * job, a command) would still answer with what it holds on A. The permission team must BE the current
 * website (a forced team — the platform's, or another site's — answers no), and a permission not yet in the
 * catalog (before rbac:sync) is simply not held.
 */
final class CustomerBillingPolicy
{
    public const string PERMISSION = 'billing.manage';

    public function view(User $user): bool
    {
        $current = app(CurrentSite::class);
        if (! $current->hasId() || app(PermissionRegistrar::class)->getPermissionsTeamId() !== $current->id()) {
            return false;
        }

        // roles() and permissions() build a new query filtered by the team as it is now
        $named = static fn (Builder $query): Builder => $query->where('name', self::PERMISSION);

        // through a role or given directly, asked in one statement: an admin page may ask it on every load
        return $user->roles()->whereHas('permissions', $named)->toBase()->selectRaw('1')
            ->unionAll($user->permissions()->where('name', self::PERMISSION)->toBase()->selectRaw('1'))
            ->exists();
    }

    /**
     * Opening a checkout for the current website: the same permission as reading what it pays. OpenCheckout
     * asks it inside the website's tenancy, and refuses a support session and a closed platform switch itself.
     */
    public function pay(User $user): bool
    {
        return $this->view($user);
    }
}
