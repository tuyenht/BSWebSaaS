<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Settings;

use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\CurrentSite;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

/**
 * Who may see and save «Đầu trang & chân trang»: the platform's super admins alone, until the screen is
 * redesigned for customers. The one place of that rule: the menu (and the search, which follows it), the
 * screen and the write all ask here.
 *
 * On a website's own address platform staff never sign in as themselves: they enter through a support
 * session, signed in as one of its members. So the signed-in account holds settings.manage and either is a
 * super admin, or stands for one in a support session running on this very website. The staff member's role
 * is read again on every request: staff who lose it keep their session, but not this screen.
 */
final readonly class SiteChromeAccess
{
    public function __construct(
        private PlatformAccess $platform,
        private SupportSession $support,
        private CurrentSite $current,
    ) {}

    public function allowed(): bool
    {
        $user = Auth::user();
        if (! $user instanceof User || ! Gate::allows('settings.manage')) {
            return false;
        }

        return $this->platform->isSuperAdmin($user) || $this->superAdminBehind();
    }

    /** A super admin is working here, but the member they stand for may not change settings. */
    public function memberLacksRight(): bool
    {
        return ! Gate::allows('settings.manage') && $this->superAdminBehind();
    }

    /** @throws AuthorizationException */
    public function authorize(): void
    {
        if (! $this->allowed()) {
            throw new AuthorizationException;
        }
    }

    /** Whether a super admin is the one working here, signed in as a member for support. */
    private function superAdminBehind(): bool
    {
        if (! $this->current->hasId() || ! $this->support->liveOn($this->current->id())) {
            return false;
        }
        $staff = User::query()->find($this->support->current()['staff_id'] ?? null);

        return $staff instanceof User && $this->platform->isSuperAdmin($staff);
    }
}
