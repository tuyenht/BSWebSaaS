<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\SiteExport;

use App\Modules\Cms\Support\CategoryScopes;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Support\PlatformAccess;
use Illuminate\Support\Facades\Gate;

/**
 * Who takes the website's content out: whoever manages its settings and may see every entry and every
 * product, since the file holds them all, drafts of colleagues included. A role a website put together
 * itself may hold `settings.manage` without the others, so all are asked; `entries.edit.any` because seeing the list
 * of entries is not reading a colleague's unsent draft (EntryPolicy::preview). A member limited to some
 * categories (CategoryScopes) sees only their products in the admin, so the whole file is not for them.
 */
final readonly class SiteExportAccess
{
    /** @var list<string> */
    public const array PERMISSIONS = ['settings.manage', 'entries.view', 'entries.edit.any', 'catalog.view'];

    public function __construct(private PlatformAccess $platform, private CategoryScopes $scopes) {}

    /**
     * Asked in the website's context, of the database as it is now: a worker lives on, so the roles it or
     * $user remembers from earlier are left aside.
     */
    public function allows(User $user): bool
    {
        $this->platform->forgetMemo();

        return Gate::forUser($user->withoutRelations())->check(self::PERMISSIONS) && ! $this->limited($user);
    }

    /** Whether the member may work in some categories only, of posts or of products. */
    public function limited(User $user): bool
    {
        return $this->scopes->isLimitedOnAnyAxis($user);
    }
}
