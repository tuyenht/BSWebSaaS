<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire;

use App\Modules\Admin\Http\Controllers\QuickSearchController;
use App\Modules\Admin\Livewire\Concerns\ShowsSearchResults;
use App\Modules\Admin\Navigation\AdminNav;
use App\Modules\Admin\Support\Search\AdminSearch;
use App\Modules\Admin\Support\Search\MemberSource;
use App\Modules\Admin\Support\Search\ProductSource;
use App\Modules\Admin\Support\Search\ScreenSource;
use App\Modules\Admin\Support\Search\SearchGroup;
use App\Modules\Admin\Support\Search\SearchQuery;
use App\Modules\Admin\Support\Search\SettingsSource;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Models\ContentSection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Lang;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * «Kết quả tìm kiếm» — the website admin's full search results (design board c-ket-qua-tim-kiem), the
 * page the top bar's «Kết quả nhanh» opens with Enter or «Nhấn Enter để xem tất cả kết quả». The page is
 * ShowsSearchResults, shared with the console's; here is what is the website's: AdminSearch's groups (each
 * only when the member holds its right and the site its module), the site's languages (chips on a site with
 * two or more; content and products only), a content row's status.
 */
#[Layout('admin::layouts.app')]
final class SearchResults extends Component
{
    use ShowsSearchResults;

    /** Searches a member may run a minute, over every website: typing, «Xem thêm», a language (as the drop-down's). */
    public const int PER_MINUTE = QuickSearchController::PER_MINUTE;

    /**
     * A group key as AdminSearch names them: the screens, a content section (its key is free text, so any
     * printable characters), the products, members, settings. Only ever compared with the groups found and
     * written escaped (@js, e()); the id of its section in the page is a hash.
     */
    private const string GROUP_KEY = '/^(screens|products|members|settings|type:[^\p{C}]{1,100})$/u';

    /** The signed-in member of this website (or a platform super_admin), as every admin screen asks. */
    private function member(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User && ($user->roles->isNotEmpty() || app(PlatformAccess::class)->isSuperAdmin($user)), 403);

        return $user;
    }

    private function found(SearchQuery $query, User $user): array
    {
        return app(AdminSearch::class)->overview($query, $user);
    }

    private function foundMore(SearchQuery $query, User $user, string $key, ?string $after): ?SearchGroup
    {
        return app(AdminSearch::class)->more($query, $user, $key, $after);
    }

    private function isGroupKey(string $key): bool
    {
        return preg_match(self::GROUP_KEY, $key) === 1;
    }

    /**
     * The site's languages a «Ngôn ngữ» chip may choose: none on a site with one language (no chips there).
     *
     * @return list<string>
     */
    private function languages(): array
    {
        $enabled = app(SiteLocale::class)->enabled();

        return count($enabled) >= 2 ? $enabled : [];
    }

    /** A content group's glyph is its section's, as the menu draws it, read in one statement. */
    private function groupIcons(array $groups): array
    {
        $icons = [
            ScreenSource::KEY => ['ri-layout-4', 'ri-layout-4'],
            ProductSource::KEY => ['ri-shopping-bag-3', 'ri-shopping-bag-3'],
            MemberSource::KEY => ['ri-team', 'ri-user'],
            SettingsSource::KEY => ['ri-settings-3', 'ri-settings-3'],
        ];
        $keys = [];
        foreach ($groups as $group) {
            if (str_starts_with($group->key, 'type:')) {
                $keys[] = substr($group->key, 5);
            }
        }
        if ($keys === []) {
            return $icons;
        }
        foreach (ContentSection::query()->whereIn('key', $keys)->get(['id', 'key', 'icon']) as $section) {
            $icon = AdminNav::sectionIcon($section);
            $icons['type:'.$section->key] = [$icon, $icon];
        }

        return $icons;
    }

    /** Content rows show their status; other rows none. */
    private function statusText(string $key, string $status): ?string
    {
        return str_starts_with($key, 'type:') && Lang::has('entries.status_'.$status) ? Cast::string(__('entries.status_'.$status)) : null;
    }

    private function words(): array
    {
        return [
            'desc' => Cast::string(__('admin.search_page.desc')),
            'placeholder' => Cast::string(__('admin.search_page.placeholder')),
            'startText' => Cast::string(__('admin.search_page.start_text')),
        ];
    }
}
