<?php

namespace App\Modules\Cms\Support;

use App\Modules\Shared\Support\Cast;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * Buffers storefront page views in Valkey so a GET never writes to Postgres (§3.1: prod GET is
 * READ ONLY). One Valkey hash per site — `entry_views:{site}` → {entry_id: count} — is bumped
 * with HINCRBY per view (O(1)); `entries:flush-views` later drains each hash into
 * entries.view_count. Every call is fail-OPEN: a Valkey hiccup must never surface on a public
 * page render, so it is swallowed and the view is simply not counted.
 */
final class EntryViewCounter
{
    private const string KEY_PREFIX = 'entry_views:';

    public function record(int $siteId, int $entryId): void
    {
        try {
            Redis::hincrby(self::KEY_PREFIX.$siteId, (string) $entryId, 1);
        } catch (Throwable) {
            // best-effort analytics — never let it break a storefront GET
        }
    }

    /**
     * Take a site's buffered views out as [entryId => count], ids in order. Read and clear are one
     * step, so two runs side by side never take the same views; the order lets both write the same
     * posts without waiting for each other in a circle.
     *
     * @return array<int, int>
     */
    public function drain(int $siteId): array
    {
        $key = self::KEY_PREFIX.$siteId;

        try {
            $taken = Redis::transaction(function (\Redis $valkey) use ($key): void {
                $valkey->hGetAll($key);
                $valkey->del($key);
            });
        } catch (Throwable) {
            return [];
        }

        $drained = [];
        foreach (Cast::arr(is_array($taken) ? $taken[0] ?? [] : []) as $entryId => $count) {
            $drained[(int) $entryId] = Cast::int($count);
        }
        ksort($drained);

        return $drained;
    }

    /**
     * Put views taken by drain() back, for a write that was rolled back: the next flush counts them.
     *
     * @param  array<int, int>  $counts
     */
    public function putBack(int $siteId, array $counts): void
    {
        try {
            foreach ($counts as $entryId => $count) {
                Redis::hincrby(self::KEY_PREFIX.$siteId, (string) $entryId, $count);
            }
        } catch (Throwable) {
            // best-effort analytics, as in record()
        }
    }
}
