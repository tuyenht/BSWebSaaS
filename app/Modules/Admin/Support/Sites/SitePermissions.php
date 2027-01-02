<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Sites;

use App\Modules\Admin\Support\Customers\CustomerPermissions;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Registry\FeatureRegistry;

/**
 * What a platform member may do on the website screens (design 04), read from their platform
 * permissions — never from a role's name: seeing websites (`platform.sites.view`), changing them
 * (`platform.sites.manage`), opening a website's customer (`platform.tenants.view`), signing in as one
 * of a website's members (`platform.sites.impersonate`). A super admin may do all of them.
 */
final readonly class SitePermissions
{
    public function __construct(private PlatformAccess $platform, private CustomerPermissions $customers) {}

    public function canView(mixed $user): bool
    {
        return $user instanceof User && ($this->platform->isSuperAdmin($user) || $this->platform->can($user, 'platform.sites.view'));
    }

    public function canManage(User $user): bool
    {
        return $this->platform->isSuperAdmin($user) || $this->platform->can($user, 'platform.sites.manage');
    }

    /**
     * What a member who may not change websites is told, naming their group (read once): `strip`, the note under the
     * header, and `lock`, why the controls that change a website are locked (the board's manageWhy). Both null when they may.
     *
     * @return array{strip: string|null, lock: string|null}
     */
    public function viewOnlyNotes(User $user): array
    {
        if ($this->canManage($user)) {
            return ['strip' => null, 'lock' => null];
        }
        $role = ['role' => $this->customers->groupName($user)];

        return [
            'strip' => $this->canView($user) ? Cast::string(__($this->canImpersonate($user) ? 'admin.psites.role_strip_view_imp' : 'admin.psites.role_strip_view', $role)) : null,
            'lock' => Cast::string(__('admin.psites.wz_locked_why', $role)),
        ];
    }

    public function canOpenCustomers(User $user): bool
    {
        return $this->platform->isSuperAdmin($user) || $this->platform->can($user, 'platform.tenants.view');
    }

    /**
     * Signing in as one of a website's members («Đăng nhập hỗ trợ»): the same check as
     * the link itself (SupportSignIn::assertStaff).
     */
    public function canImpersonate(mixed $user): bool
    {
        return $user instanceof User && $this->platform->can($user, 'platform.sites.impersonate');
    }

    /**
     * Giving a website its own value for a feature («Tính năng»), the check SiteFeatures makes:
     * `platform.entitlements.manage` — managing websites is not enough. A switch no plan carries
     * (FeatureRegistry::siteOnly) is a super admin's alone; pass its key to ask about it.
     */
    public function canOverrideFeatures(User $user, ?string $key = null): bool
    {
        if ($this->platform->isSuperAdmin($user)) {
            return true;
        }

        return $this->platform->can($user, 'platform.entitlements.manage') && ($key === null || ! FeatureRegistry::siteOnly($key));
    }
}
