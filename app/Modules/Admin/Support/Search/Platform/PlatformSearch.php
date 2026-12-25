<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Search\Platform;

use App\Modules\Admin\Support\Search\AdminSearch;
use App\Modules\Admin\Support\Search\SearchGroup;
use App\Modules\Admin\Support\Search\SearchQuery;
use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\Context\CurrentSite;

/**
 * The console's top-bar search: what the operator typed, found in the console screens they may open,
 * the customers, the websites and the platform's own staff, each group only when the operator may open
 * its screen, judged by that screen's own check (each PlatformSource says which). The console's search never reads a
 * website's content (posts, pages, products, members): the website admin's search (AdminSearch) does
 * that, on the website's own address.
 *
 * - quick(): the drop-down («Kết quả nhanh»): up to AdminSearch::QUICK_SCREENS screens, then up to
 *   AdminSearch::QUICK_PER_GROUP rows of each other group and AdminSearch::QUICK_ROWS in all; no counts.
 * - overview(): the results page («Kết quả tìm kiếm»): each group's first AdminSearch::PAGE_ROWS rows,
 *   its count (up to AdminSearch::CAP: «100+» past it) and the cursor of «Xem thêm».
 * - more(): one group's next AdminSearch::MORE_ROWS rows after a cursor (a keyset, never an OFFSET).
 *
 * Reads the platform-wide tables only (D6: tenants, sites, domains, users, roles), with no tenant
 * context. Fail closed: inside a website's context (a tenant request) there is nothing.
 */
final readonly class PlatformSearch
{
    public function __construct(
        private CurrentSite $site,
        private PlatformScreenSource $screens,
        private CustomerSource $customers,
        private WebsiteSource $websites,
        private StaffSource $staff,
    ) {}

    /**
     * @return list<SearchGroup>
     */
    public function quick(SearchQuery $q, User $user): array
    {
        if (! $this->runs($q)) {
            return [];
        }
        $out = $this->screens->groups($q, $user, AdminSearch::QUICK_SCREENS, false);
        $left = AdminSearch::QUICK_ROWS;
        foreach ([$this->customers, $this->websites, $this->staff] as $source) {
            if ($left <= 0) {
                return $out;   // the drop-down is full: the sources after it are not read at all
            }
            foreach ($source->groups($q, $user, AdminSearch::QUICK_PER_GROUP, false) as $group) {
                $group = $group->first(min(AdminSearch::QUICK_PER_GROUP, $left));
                $left -= count($group->hits);
                $out[] = $group;
            }
        }

        return $out;
    }

    /**
     * @return list<SearchGroup>
     */
    public function overview(SearchQuery $q, User $user): array
    {
        if (! $this->runs($q)) {
            return [];
        }
        $out = [];
        foreach ($this->sources() as $source) {
            foreach ($source->groups($q, $user, AdminSearch::PAGE_ROWS, true) as $group) {
                $out[] = $group;
            }
        }

        return $out;
    }

    /**
     * One group's next rows after $after (its «Xem thêm» cursor); null when the operator may not see
     * that group or it does not exist.
     */
    public function more(SearchQuery $q, User $user, string $group, ?string $after): ?SearchGroup
    {
        if (! $this->runs($q)) {
            return null;
        }
        foreach ($this->sources() as $source) {
            $found = $source->more($q, $user, $group, $after, AdminSearch::MORE_ROWS);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * @return list<PlatformSource>
     */
    private function sources(): array
    {
        return [$this->screens, $this->customers, $this->websites, $this->staff];
    }

    /** Whether there is something to search for, outside any website's context. */
    private function runs(SearchQuery $q): bool
    {
        return $q->searchable() && ! $this->site->hasId();
    }
}
