<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\SiteExport;

use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Support\PlatformAccess;
use Illuminate\Support\Facades\Gate;

/**
 * Who takes the website's content out: whoever manages its settings and may see every entry and every
 * product, since the file holds them all, drafts of colleagues included. A role a website put together
 * itself may hold `settings.manage` without the other two, so all three are asked.
 */
final readonly class SiteExportAccess
{
    /** @var list<string> */
    public const array PERMISSIONS = ['settings.manage', 'entries.view', 'catalog.view'];

    public function __construct(private PlatformAccess $platform) {}

    /**
     * Asked in the website's context, of the database as it is now: a worker lives on, so the roles it or
     * $user remembers from earlier are left aside.
     */
    public function allows(User $user): bool
    {
        $this->platform->forgetMemo();

        return Gate::forUser($user->withoutRelations())->check(self::PERMISSIONS);
    }
}
