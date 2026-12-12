<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Search;

use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteLocale;

/**
 * The admin top-bar search of the current site: what the member typed, found in the screens and
 * settings they may open, the posts and pages, the products and the members, each group only when the
 * member holds its right and the site its module (each SearchSource says which).
 *
 * - quick(): the drop-down («Kết quả nhanh»): up to QUICK_SCREENS screens, then up to QUICK_PER_GROUP
 *   rows of each other group and QUICK_ROWS in all; no counts.
 * - overview(): the results page («Kết quả tìm kiếm»): each group's first PAGE_ROWS rows, its count
 *   (up to CAP: «100+» past it) and the cursor of «Xem thêm».
 * - more(): one group's next MORE_ROWS rows after a cursor (a keyset, never an OFFSET).
 *
 * Reads Postgres only, inside the request's tenant transaction: the per-site word tables under RLS
 * (ADR-23), every statement naming the site as well. Fail closed: with no site there is nothing.
 */
final readonly class AdminSearch
{
    /** Counts stop past this many rows; the page reads «100+». */
    public const int CAP = 100;

    public const int QUICK_SCREENS = 6;

    public const int QUICK_PER_GROUP = 2;

    public const int QUICK_ROWS = 6;

    public const int PAGE_ROWS = 5;

    public const int MORE_ROWS = 20;

    public function __construct(
        private CurrentSite $site,
        private SiteLocale $siteLocale,
        private ScreenSource $screens,
        private EntrySource $entries,
        private ProductSource $products,
        private MemberSource $members,
        private SettingsSource $settings,
    ) {}

    /**
     * @return list<SearchGroup>
     */
    public function quick(SearchQuery $q, User $user): array
    {
        $ctx = $this->context($q, $user);
        if ($ctx === null) {
            return [];
        }
        $out = $this->screens->groups($ctx, self::QUICK_SCREENS, false);
        $left = self::QUICK_ROWS;
        foreach ([$this->entries, $this->products, $this->members, $this->settings] as $source) {
            if ($left <= 0) {
                return $out;   // the drop-down is full: the sources after it are not read at all
            }
            foreach ($source->groups($ctx, self::QUICK_PER_GROUP, false) as $group) {
                if ($left <= 0) {
                    return $out;
                }
                $group = $group->first(min(self::QUICK_PER_GROUP, $left));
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
        $ctx = $this->context($q, $user);
        if ($ctx === null) {
            return [];
        }
        $out = [];
        foreach ($this->sources() as $source) {
            foreach ($source->groups($ctx, self::PAGE_ROWS, true) as $group) {
                $out[] = $group;
            }
        }

        return $out;
    }

    /**
     * One group's next rows after $after (its «Xem thêm» cursor); null when the member may not see
     * that group or it does not exist.
     */
    public function more(SearchQuery $q, User $user, string $group, ?string $after): ?SearchGroup
    {
        $ctx = $this->context($q, $user);
        if ($ctx === null) {
            return null;
        }
        foreach ($this->sources() as $source) {
            $found = $source->more($ctx, $group, $after, self::MORE_ROWS);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * @return list<SearchSource>
     */
    private function sources(): array
    {
        return [$this->screens, $this->entries, $this->products, $this->members, $this->settings];
    }

    /** The search's context, or null when there is nothing to search (no words, no site). */
    private function context(SearchQuery $q, User $user): ?SearchContext
    {
        if (! $q->searchable() || ! $this->site->hasId()) {
            return null;
        }
        $enabled = $this->siteLocale->enabled();
        // a language filter the site does not have finds no content and no product
        $locales = $q->locale === null ? $enabled : array_values(array_intersect([$q->locale], $enabled));

        return new SearchContext($q, $user, $this->site->id(), $locales, $q->locale ?? $this->siteLocale->default());
    }
}
