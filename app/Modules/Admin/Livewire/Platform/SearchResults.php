<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Platform;

use App\Modules\Admin\Livewire\Concerns\ConsoleOnly;
use App\Modules\Admin\Livewire\Concerns\ShowsSearchResults;
use App\Modules\Admin\Support\Search\Platform\CustomerSource;
use App\Modules\Admin\Support\Search\Platform\PlatformScreenSource;
use App\Modules\Admin\Support\Search\Platform\PlatformSearch;
use App\Modules\Admin\Support\Search\Platform\StaffSource;
use App\Modules\Admin\Support\Search\Platform\WebsiteSource;
use App\Modules\Admin\Support\Search\SearchGroup;
use App\Modules\Admin\Support\Search\SearchQuery;
use App\Modules\Admin\Support\Sites\SiteDirectory;
use App\Modules\Admin\Support\Sites\SitePermissions;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Support\Cast;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * «Kết quả tìm kiếm» on the console (design board c-ket-qua-tim-kiem, the platform plane): the page is
 * ShowsSearchResults, shared with the website admin's. Here is what is the console's: PlatformSearch's
 * groups (the console screens, the customers, the websites, the platform's staff, each only when the
 * operator may open its screen), no language filter, a website's status in the board's words.
 */
#[Layout('admin::layouts.platform')]
final class SearchResults extends Component
{
    use ConsoleOnly;
    use ShowsSearchResults;

    /** The groups PlatformSearch has, each with its glyph. */
    private const array ICONS = [
        PlatformScreenSource::KEY => ['ri-layout-4', 'ri-layout-4'],
        CustomerSource::KEY => ['ri-building-2', 'ri-building-2'],
        WebsiteSource::KEY => ['ri-window', 'ri-window'],
        StaffSource::KEY => ['ri-user-star', 'ri-user-star'],
    ];

    /** Every later request (the shared Livewire endpoint skips the console's middleware), a plain refresh included. */
    public function hydrate(): void
    {
        $this->member();
    }

    /** A platform operator, as the console's own middleware asks. */
    private function member(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User && app(PlatformAccess::class)->isOperator($user), 403);

        return $user;
    }

    private function found(SearchQuery $query, User $user): array
    {
        return app(PlatformSearch::class)->overview($query, $user);
    }

    private function foundMore(SearchQuery $query, User $user, string $key, ?string $after): ?SearchGroup
    {
        return app(PlatformSearch::class)->more($query, $user, $key, $after);
    }

    private function isGroupKey(string $key): bool
    {
        return isset(self::ICONS[$key]);
    }

    /** The console has no content of its own to filter by language. */
    private function languages(): array
    {
        return [];
    }

    private function groupIcons(array $groups): array
    {
        return self::ICONS;
    }

    /** A website shows its status; a customer, a screen or a person none, as on the board. */
    private function statusText(string $key, string $status): ?string
    {
        return $key === WebsiteSource::KEY && isset(WebsiteSource::STATUS_WORDS[$status]) ? Cast::string(__(WebsiteSource::STATUS_WORDS[$status])) : null;
    }

    private function words(): array
    {
        return [
            'desc' => Cast::string(__('admin.search_page.platform_desc')),
            'placeholder' => Cast::string(__('admin.search_page.platform_placeholder')),
            'startText' => Cast::string(__('admin.search_page.platform_start_text')),
        ];
    }

    /** Websites are found by three letters or digits in a row (SiteDirectory::looksUp): an operator who may see them is told so. */
    private function hint(): ?string
    {
        return ! SiteDirectory::looksUp(SearchQuery::from($this->q)->text) && app(SitePermissions::class)->canView($this->member())
            ? Cast::string(__('admin.search_page.sites_short'))
            : null;
    }
}
