<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Support;

use App\Modules\Shared\Support\SiteTallyBuffer;

/**
 * Buffers a website's page views in Valkey, so a view never writes a tally row: a SiteTallyBuffer
 * under `page_views:` (it explains the keys and their life cycle) whose fields are the quarter hour
 * of the view in UTC (unix time ÷ 900). `page-views:flush` later turns each website's buffer into
 * page_view_daily rows and works out the website's calendar day then, in the website's own timezone,
 * so the view itself reads no setting (every UTC offset in use is a whole number of quarter hours).
 *
 * Recording is fail-open: a view that cannot be counted never surfaces on the visitor's side.
 */
final class PageViewCounter
{
    private const string KEY_PREFIX = 'page_views:';

    /** Seconds in one time slot of the buffer (a quarter hour). */
    public const int SLOT_SECONDS = 900;

    /**
     * Most quarter hours one website's live hash holds: 31 days of them (96 a day). The slot comes
     * from the server's clock, never from the visitor, so a website adds 96 fields a day at most, and
     * a five-minute flush leaves one or two: no view is dropped by the cap until the flush has not
     * run for a month. It is there only so that a flush that never runs again cannot grow the
     * buffer without end.
     */
    public const int FIELD_CAP = 31 * 96;

    /** The Valkey side; `page-views:flush` drains it. */
    public readonly SiteTallyBuffer $buffer;

    public function __construct()
    {
        $this->buffer = new SiteTallyBuffer(self::KEY_PREFIX, self::FIELD_CAP);
    }

    /** Count one page view on the website `siteId`, at unix time `at`. */
    public function record(int $siteId, int $at): void
    {
        $this->buffer->record($siteId, (string) intdiv($at, self::SLOT_SECONDS), true);
    }

    /** The unix time a buffered field's quarter hour starts at; null for a field this counter never writes. */
    public static function slotStart(string $field): ?int
    {
        return preg_match('/\A[1-9]\d{0,11}\z/', $field) === 1 ? (int) $field * self::SLOT_SECONDS : null;
    }
}
