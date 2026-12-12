<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * When a member last opened a website's admin (`sites.last_admin_seen_at`), what keeps a free trial
 * from being paused as idle (billing:pause-idle-trials). Written at most once a day per website: a
 * cache key taken with an atomic add (one round trip to the shared cache, no database query) lets only
 * the first visit of the day through to the one UPDATE; every other visit that day writes nothing.
 *
 * The key outlives a request that rolls back (its UPDATE with it): that day's visit then goes
 * unrecorded, and the next day's records it. A cache that loses the key costs one more UPDATE.
 */
final readonly class AdminVisits
{
    /** How long one recorded visit stands for the website's later visits. */
    public const int EVERY_SECONDS = 86_400;

    /** Note a member's visit to website $siteId's admin; writes at most once a day per website. */
    public function record(int $siteId): void
    {
        if (! Cache::add(self::key($siteId), true, self::EVERY_SECONDS)) {
            return;
        }

        DB::update('update sites set last_admin_seen_at = now() where id = ?', [$siteId]);
    }

    public static function key(int $siteId): string
    {
        return 'tenancy:admin-seen:'.$siteId;
    }
}
