<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Search;

/**
 * One kind of thing the admin search finds (screens, settings, posts and pages, products, members).
 * Internal to the admin: the search reads Postgres only (ADR-23), so there is no engine to swap.
 *
 * A source answers only for what the member may open: a group whose right or module the member or
 * the site lacks is never computed, and its rows never read.
 */
interface SearchSource
{
    /**
     * Each group of this source that has rows: its first $rows rows, and with $count how many match
     * (up to AdminSearch::CAP) with the cursor of «Xem thêm».
     *
     * @param  positive-int  $rows
     * @return list<SearchGroup>
     */
    public function groups(SearchContext $ctx, int $rows, bool $count): array;

    /**
     * The next $rows rows of group $key after the cursor $after (from the start when null); null when
     * $key is not a group of this source the member may see.
     *
     * @param  positive-int  $rows
     */
    public function more(SearchContext $ctx, string $key, ?string $after, int $rows): ?SearchGroup;
}
