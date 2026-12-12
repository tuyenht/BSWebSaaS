<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Search\Platform;

use App\Modules\Admin\Support\Search\AdminSearch;
use App\Modules\Admin\Support\Search\SearchGroup;
use App\Modules\Admin\Support\Search\SearchHit;
use App\Modules\Admin\Support\Search\SearchQuery;
use App\Modules\Admin\Support\Staff\StaffDirectory;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Support\Cast;
use Illuminate\Support\Facades\Route;

/**
 * The platform's own staff («Nhân sự vận hành»), through StaffDirectory, for an operator holding
 * `platform.users.manage` (or super_admin), the right of the staff screen (board c-nhan-su-van-hanh).
 * Their emails are shown only to them, never put in an address: a row opens the staff screen searching
 * for the member's name.
 *
 * The staff screen has no route yet (SCREEN): until it ships, as the console menu does for a screen
 * with no route (PlatformNav), this group is never computed, and a row never links to nowhere.
 */
final readonly class StaffSource implements PlatformSource
{
    public const string KEY = 'staff';

    /** The staff screen's route, which takes the text searched for as `q`. */
    public const string SCREEN = 'platform.staff.index';

    public function __construct(
        private StaffDirectory $directory,
        private PlatformAccess $platform,
    ) {}

    public function groups(SearchQuery $q, User $user, int $rows, bool $count): array
    {
        if (! $this->allowed($user)) {
            return [];
        }
        $group = $this->read($q, '', $rows, $count);

        return $group->hits === [] ? [] : [$group];
    }

    public function more(SearchQuery $q, User $user, string $key, ?string $after, int $rows): ?SearchGroup
    {
        if ($key !== self::KEY || ! $this->allowed($user)) {
            return null;
        }

        return $this->read($q, $after ?? '', $rows, true);
    }

    private function allowed(User $user): bool
    {
        return Route::has(self::SCREEN)
            && ($this->platform->isSuperAdmin($user) || $this->platform->can($user, 'platform.users.manage'));
    }

    /**
     * @param  positive-int  $rows
     */
    private function read(SearchQuery $q, string $after, int $rows, bool $count): SearchGroup
    {
        $label = Cast::string(__('admin.search_staff'));
        $page = $this->directory->matches($q->text, $rows, $after);
        $hits = [];
        foreach ($page['rows'] as $member) {
            $hits[] = new SearchHit($member->name, route(self::SCREEN, ['q' => mb_substr($member->name, 0, SearchQuery::MAX_LENGTH)]), $label.' · '.$member->email);
        }
        $n = $count ? $this->directory->matchCountUpTo($q->text, AdminSearch::CAP) : 0;

        return new SearchGroup(self::KEY, $label, $hits, $count ? min($n, AdminSearch::CAP) : null, $count && $n > AdminSearch::CAP, false, $page['older']);
    }
}
