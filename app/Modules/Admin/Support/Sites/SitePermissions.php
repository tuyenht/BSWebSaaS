<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Sites;

use App\Modules\Admin\Support\Customers\CustomerPermissions;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Support\Cast;

/**
 * What a platform member may do on the website screens (design 04), read from their platform
 * permissions — never from a role's name: seeing websites (`platform.sites.view`), changing them
 * (`platform.sites.manage`), opening a website's customer (`platform.tenants.view`). A super admin
 * may do all three.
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

    public function canOpenCustomers(User $user): bool
    {
        return $this->platform->isSuperAdmin($user) || $this->platform->can($user, 'platform.tenants.view');
    }

    /** The note under the header for a member who may see websites but not change them, or null. */
    public function roleStrip(User $user): ?string
    {
        return $this->canView($user) && ! $this->canManage($user)
            ? Cast::string(__('admin.psites.role_strip_view', ['role' => $this->customers->groupName($user)]))
            : null;
    }
}
