<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Shared\Support\Cast;
use Illuminate\Support\Facades\DB;

/**
 * The two platform settings the catalog's writers read or keep (platform_settings, group `billing`):
 *
 *  - `price_increase_notice_days` {"days": N}: how many days ahead a price rise for customers already
 *    on an item must be announced (billing-pricing-spec §5, §12.7: 15 by default, owner 08/12/2026);
 *  - `catalog_version` {"version": N}: raised after every write of a price or discount rule (§13.4.4), so
 *    a checkout can record which price list it was quoted from.
 */
final class CatalogSettings
{
    public const string GROUP = 'billing';

    /** «Báo trước 15 ngày» (§12.7 a). */
    public const int DEFAULT_NOTICE_DAYS = 15;

    public static function noticeDays(): int
    {
        $value = DB::table('platform_settings')->where('group_name', self::GROUP)->where('key', 'price_increase_notice_days')->value('value');
        $days = Cast::arr(is_string($value) ? json_decode($value, true) : $value)['days'] ?? null;

        return is_int($days) && $days >= 0 && $days <= 365 ? $days : self::DEFAULT_NOTICE_DAYS;
    }

    /** The catalog version now (0 before the first write of a price or discount rule). */
    public static function version(): int
    {
        return Cast::int(DB::scalar(
            "select coalesce((value ->> 'version')::bigint, 0) from platform_settings where group_name = ? and key = 'catalog_version'",
            [self::GROUP],
        ));
    }

    /**
     * Raise the catalog version by one inside the caller's transaction; returns the new version. Its row
     * stays locked until the transaction ends and every catalog writer takes it, so it is the LAST row a
     * writer locks: called after the writer's own rows, and a save of several items locks all of them
     * first (the price board's «Lưu»), so no writer waits on another while holding it.
     */
    public static function bumpVersion(): int
    {
        $row = DB::selectOne(
            "insert into platform_settings (group_name, key, value, created_at, updated_at)
            values (?, 'catalog_version', jsonb_build_object('version', 1), now(), now())
            on conflict (group_name, key) do update
            set value = jsonb_build_object('version', coalesce((platform_settings.value ->> 'version')::bigint, 0) + 1), updated_at = now()
            returning (value ->> 'version')::bigint as version",
            [self::GROUP],
        );

        return Cast::int(is_object($row) ? ($row->version ?? 0) : 0);
    }
}
