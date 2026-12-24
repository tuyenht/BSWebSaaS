<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Support;

use App\Modules\Shared\Support\SiteTallyBuffer;
use App\Modules\Storefront\Models\ContactClickDaily;
use App\Modules\Theme\Chrome\FloatingContact;

/**
 * Buffers taps on the storefront contact buttons in Valkey, so a tap never writes to Postgres: a
 * SiteTallyBuffer under `contact_clicks:` (it explains the keys and their life cycle) whose fields
 * are "{quarter}|{channel}|{placement}". `contact:flush-clicks` later turns each website's buffer
 * into contact_click_daily rows.
 *
 * `quarter` is the tap's time in quarter hours since the epoch (unix time ÷ 900): the website's
 * calendar day is worked out from it when the buffer is flushed, in the website's own timezone,
 * so the tap itself reads no setting (every UTC offset in use is a whole number of quarter hours).
 *
 * Recording is fail-open (a tap that cannot be counted never surfaces on the visitor's side). A
 * website's own channels (`c1`, `c2`, …) add new fields only while its live hash holds fewer than
 * FIELD_CAP: a script sending made-up custom channels cannot grow it without bound (the flush then
 * drops the channels the website never saved), and cannot stop the built-in channels or "Mua hàng"
 * from counting (they are bounded by themselves).
 */
final class ContactClickCounter
{
    private const string KEY_PREFIX = 'contact_clicks:';

    /**
     * Most fields one website's live hash takes before a tap on one of the website's own channels
     * may no longer add one (it is not counted; a tap on a field already there still is). Built-in
     * channels are never capped: 12 keys × 4 placements (+ "Mua hàng" in the bar) per quarter hour bound them already. A field is one (quarter hour, channel, placement): at most
     * 20 channels (FloatingContact::MAX_CHANNELS) × the 2 placements one page draws (round buttons
     * or speed dial on a computer, phone bar or bottom sheet on a phone) = 40 per quarter hour, and
     * a five-minute flush leaves one or two quarter hours in the hash. 256 keeps a fully loaded
     * website counting through more than an hour of flushes that did not run (6 quarter hours),
     * while bounding what a script can add to ~256 small fields per website between two flushes.
     */
    public const int FIELD_CAP = 256;

    /** Seconds in one time slot of the buffer (a quarter hour). */
    public const int SLOT_SECONDS = 900;

    /**
     * The "Mua hàng" button at the end of the phone bar: counted like a built-in channel, but it is
     * no contact channel (no setting has it) and is drawn in the phone bar only.
     */
    public const string BUY = 'buy';

    /** Where the "Mua hàng" button is drawn: the phone bar only. */
    private const string BUY_PLACEMENT = 'bar';

    /** The Valkey side; `contact:flush-clicks` drains it. */
    public readonly SiteTallyBuffer $buffer;

    public function __construct()
    {
        $this->buffer = new SiteTallyBuffer(self::KEY_PREFIX, self::FIELD_CAP);
    }

    /**
     * A tap the counter accepts: a built-in channel or one of a website's own (`c1`, `c2`, …) in
     * one of the four placements, or the "Mua hàng" button in the phone bar.
     */
    public static function accepts(string $channel, string $placement): bool
    {
        if ($channel === self::BUY) {
            return $placement === self::BUY_PLACEMENT;
        }

        return FloatingContact::typeOf($channel) !== null && in_array($placement, ContactClickDaily::PLACEMENTS, true);
    }

    /** A channel counted on every website, whatever its setting holds: a built-in one or "Mua hàng". */
    public static function isBuiltIn(string $channel): bool
    {
        return $channel === self::BUY || isset(FloatingContact::CHANNELS[$channel]);
    }

    /** Count one tap on `channel` drawn at `placement` on the website `siteId`, at unix time `at`. */
    public function record(int $siteId, string $channel, string $placement, int $at): void
    {
        $this->buffer->record(
            $siteId,
            intdiv($at, self::SLOT_SECONDS).'|'.$channel.'|'.$placement,
            FloatingContact::typeOf($channel) === 'custom',
        );
    }

    /**
     * A buffered field read back: the tap's slot start (unix time), channel and placement; null for
     * a field this counter never writes.
     *
     * @return array{at: int, channel: string, placement: string}|null
     */
    public static function parse(string $field): ?array
    {
        $parts = explode('|', $field);
        if (count($parts) !== 3 || preg_match('/\A[1-9]\d{0,11}\z/', $parts[0]) !== 1
            || ! self::accepts($parts[1], $parts[2])) {
            return null;
        }

        return ['at' => (int) $parts[0] * self::SLOT_SECONDS, 'channel' => $parts[1], 'placement' => $parts[2]];
    }
}
