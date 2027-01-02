<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\SiteExport;

use App\Modules\Admin\Models\SiteExport;
use App\Modules\Cms\Support\CategoryScopes;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Support\PlatformAccess;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

/**
 * Who takes the website's data out, by what the export holds. The content: whoever manages its settings and may see every entry and every
 * product, since the file holds them all, drafts of colleagues included. A role a website put together
 * itself may hold `settings.manage` without the others, so all are asked; `entries.edit.any` because seeing the list
 * of entries is not reading a colleague's unsent draft (EntryPolicy::preview). A member limited to some
 * categories (CategoryScopes) sees only their products in the admin, so the whole file is not for them.
 * The library: whoever manages the settings and sees the library, which shows each of them every file not in
 * the Trash. Both together: whoever may take out each.
 */
final readonly class SiteExportAccess
{
    /** @var list<string> what the content asks for */
    public const array PERMISSIONS = ['settings.manage', 'entries.view', 'entries.edit.any', 'catalog.view'];

    /** @var list<string> what the library asks for */
    public const array LIBRARY_PERMISSIONS = ['settings.manage', 'media.view'];

    public function __construct(private PlatformAccess $platform, private CategoryScopes $categories) {}

    /**
     * Asked in the website's context, of the database as it is now: a worker lives on, so the roles it or
     * $user remembers from earlier are left aside.
     */
    public function allows(User $user, string $scope = SiteExport::CONTENT): bool
    {
        $this->platform->forgetMemo();
        $rights = match ($scope) {
            SiteExport::CONTENT => self::PERMISSIONS,
            SiteExport::MEDIA => self::LIBRARY_PERMISSIONS,
            SiteExport::SITE => [...self::PERMISSIONS, ...self::LIBRARY_PERMISSIONS],
            default => throw new InvalidArgumentException('An export holds the content, the library or both.'),
        };

        return Gate::forUser($user->withoutRelations())->check($rights) && ($scope === SiteExport::MEDIA || ! $this->limited($user));
    }

    /**
     * What the member may take out, the widest first. Both together is what allows() asks of each, so it is not
     * asked a third time: the screen reads this again every few seconds.
     *
     * @return list<string>
     */
    public function scopes(User $user): array
    {
        $content = $this->allows($user, SiteExport::CONTENT);
        $library = $this->allows($user, SiteExport::MEDIA);

        return array_keys(array_filter([SiteExport::SITE => $content && $library, SiteExport::CONTENT => $content, SiteExport::MEDIA => $library]));
    }

    /** Whether the member may work in some categories only, of posts or of products. */
    public function limited(User $user): bool
    {
        return $this->categories->isLimitedOnAnyAxis($user);
    }
}
