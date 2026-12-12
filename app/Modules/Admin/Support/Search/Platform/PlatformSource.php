<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Search\Platform;

use App\Modules\Admin\Support\Search\SearchGroup;
use App\Modules\Admin\Support\Search\SearchQuery;
use App\Modules\Identity\Models\User;

/**
 * One kind of thing the console's search finds (screens, customers, websites, staff), read from the
 * platform-wide tables (D6) only, never a website's content. Internal to the admin, as SearchSource.
 *
 * A source answers only for an operator who may open its screen, judged by that screen's own check: a
 * group they may not open is never computed, and its rows never read.
 */
interface PlatformSource
{
    /**
     * Each group of this source that has rows: its first $rows rows, and with $count how many match
     * (up to AdminSearch::CAP) with the cursor of «Xem thêm».
     *
     * @param  positive-int  $rows
     * @return list<SearchGroup>
     */
    public function groups(SearchQuery $q, User $user, int $rows, bool $count): array;

    /**
     * The next $rows rows of group $key after the cursor $after (from the start when null); null when
     * $key is not a group of this source the operator may see.
     *
     * @param  positive-int  $rows
     */
    public function more(SearchQuery $q, User $user, string $key, ?string $after, int $rows): ?SearchGroup;
}
