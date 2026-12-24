<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The moment this installation began to count page views: written once, by the first run of
 * `page-views:flush`, and never changed after. page_view_daily holds a row only for a day with a view,
 * so without it a day before counting and a day nobody came look the same. Platform-wide
 * (`platform_settings`, group `page_views`), stored as {"at": "2026-12-24T05:00:00Z"}.
 */
final class PageViewStart
{
    public const string GROUP = 'page_views';

    public const string KEY = 'counting_since';

    /** Writes the moment down unless it already is: one statement, which leaves an existing row as it is. */
    public static function mark(): void
    {
        $now = now('UTC');
        DB::table('platform_settings')->insertOrIgnore([
            'group_name' => self::GROUP,
            'key' => self::KEY,
            'value' => json_encode(['at' => $now->toIso8601ZuluString()], JSON_THROW_ON_ERROR),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * The moment as SQL, for a screen that reads it inside a statement it runs anyway; from() reads
     * what it yielded.
     *
     * @return array{0: string, 1: list<string>} the SQL and its bindings
     */
    public static function expression(): array
    {
        return ["select value ->> 'at' from platform_settings where group_name = ? and key = ?", [self::GROUP, self::KEY]];
    }

    /** The moment from what expression() yielded; null while no run has written it. */
    public static function from(mixed $stored): ?CarbonImmutable
    {
        $at = is_string($stored) ? strtotime($stored) : false;

        return $at === false ? null : CarbonImmutable::createFromTimestampUTC($at);
    }
}
