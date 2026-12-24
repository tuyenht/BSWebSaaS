<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Support;

use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Contracts\SupportStaffRule;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;

/**
 * Who may let an application work in the website whose context is open, and may go on doing so: one of the
 * platform's staff who may manage websites, while the website's owner lets support staff in. A role on the
 * website itself counts for nothing. Asked at the consent, at every call and at every renewal.
 */
final readonly class StaffAccess
{
    private const string RIGHT = 'platform.sites.manage';

    public function __construct(private PlatformAccess $platform, private SupportStaffRule $support) {}

    public function allows(User $user): bool
    {
        return $this->mayManageWebsites($user) && $this->support->allowed();
    }

    /**
     * Read from the database now: not PlatformAccess::isSuperAdmin(), which remembers its answer for the request,
     * nor the roles the person's object may have loaded, as a consent that waited for their row would go by both.
     */
    private function mayManageWebsites(User $user): bool
    {
        if ($this->platform->hasAnyPlatformRole($user, ['super_admin'])) {
            return true;
        }

        try {
            return $this->platform->can($user->withoutRelations(), self::RIGHT);
        } catch (PermissionDoesNotExist) {
            return false;   // nobody holds a right that was never written down
        }
    }
}
