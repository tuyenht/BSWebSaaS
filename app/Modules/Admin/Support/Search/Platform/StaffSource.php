<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Search\Platform;

use App\Modules\Admin\Support\Search\AdminSearch;
use App\Modules\Admin\Support\Search\SearchGroup;
use App\Modules\Admin\Support\Search\SearchHit;
use App\Modules\Admin\Support\Search\SearchQuery;
use App\Modules\Admin\Support\Staff\PlatformStaffDirectory;
use App\Modules\Admin\Support\Staff\PlatformStaffWords;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Rbac\Support\PlatformStaffRoster;
use App\Modules\Shared\Support\Cast;

/**
 * The platform's own staff («Nhân sự vận hành»), through PlatformStaffDirectory (the staff screen's own
 * reader: the person's name without accents, or their address), people only, never an open invitation,
 * for an operator the staff screen lets in (`platform.users.manage`, or super_admin; the request's
 * remembered answer). A row shows the role and the address under the name and opens the staff screen
 * searching for that name, or on the whole list when the name itself is an address: one never goes into a URL.
 */
final readonly class StaffSource implements PlatformSource
{
    public const string KEY = 'staff';

    public function __construct(
        private PlatformStaffDirectory $directory,
        private PlatformAccess $platform,
    ) {}

    public function groups(SearchQuery $q, User $user, int $rows, bool $count): array
    {
        if (! $this->canView($user)) {
            return [];
        }
        $group = $this->read($q, '', $rows, $count);

        return $group->hits === [] ? [] : [$group];
    }

    public function more(SearchQuery $q, User $user, string $key, ?string $after, int $rows): ?SearchGroup
    {
        if ($key !== self::KEY || ! $this->canView($user)) {
            return null;
        }

        return $this->read($q, $after ?? '', $rows, true);
    }

    private function canView(User $user): bool
    {
        return $this->platform->isSuperAdmin($user) || $this->platform->can($user, PlatformStaffRoster::PERMISSION);
    }

    /**
     * @param  positive-int  $rows
     */
    private function read(SearchQuery $q, string $after, int $rows, bool $count): SearchGroup
    {
        $page = $this->directory->matchingPeople($q->text, $rows, $after);
        $hits = [];
        foreach ($page['rows'] as $person) {
            $hits[] = new SearchHit(
                $person['name'],
                route('platform.staff.index', str_contains($person['name'], '@') ? [] : ['q' => mb_substr($person['name'], 0, PlatformStaffDirectory::SEARCH_MAX)]),
                PlatformStaffWords::group($person['role']).' · '.$person['email'],
            );
        }
        // no row, nothing to count: an empty group is not shown
        $n = $count && $hits !== [] ? $this->directory->matchingPeopleCountUpTo($q->text, AdminSearch::CAP) : 0;

        return new SearchGroup(self::KEY, Cast::string(__('staff.title')), $hits, $count ? min($n, AdminSearch::CAP) : null, $count && $n > AdminSearch::CAP, false, $page['next']);
    }
}
