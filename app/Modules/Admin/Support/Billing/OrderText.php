<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Billing;

use App\Modules\Billing\Support\OrderStanding;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteTime;
use Carbon\CarbonImmutable;

/**
 * A customer's order and e-invoice (CustomerBilling's rows) in the words of «Thanh toán & hóa đơn»: what it
 * buys, where it stands and its dates. Days are Vietnam's, the clock its time to pay is counted on.
 */
final class OrderText
{
    /** An amount of đồng as Vietnamese write it: 1.100.000 ₫. */
    public static function vnd(int $amount): string
    {
        return number_format($amount, 0, ',', '.').' ₫';
    }

    /** vnd() inside a sentence: the amount and its unit stay on one line. */
    public static function inline(int $amount): string
    {
        return str_replace(' ', "\u{00A0}", self::vnd($amount));
    }

    public static function day(CarbonImmutable $at): string
    {
        return $at->setTimezone(SiteTime::DEFAULT_ZONE)->format('d/m/Y');
    }

    public static function time(CarbonImmutable $at): string
    {
        return $at->setTimezone(SiteTime::DEFAULT_ZONE)->format('H:i');
    }

    /** Whether $at ends its day, so the day is told without an hour (the late days, unless the last days of a first plan, kept for staff to confirm, begin during the last one). */
    public static function wholeDay(CarbonImmutable $at): bool
    {
        $at = $at->setTimezone(SiteTime::DEFAULT_ZONE);

        return $at->equalTo($at->endOfDay());
    }

    /**
     * Whether money sent late on the day an order is due may not count: the late days are over before that day is, as
     * where the last days of a first plan, kept for staff to confirm, begin during it, or an order for a plan change has
     * none. Its due date is then told with the hour wherever it is told.
     */
    public static function endsAtHour(CarbonImmutable $expiresAt, ?CarbonImmutable $lateUntil): bool
    {
        return $lateUntil !== null && $lateUntil->lessThan($expiresAt->setTimezone(SiteTime::DEFAULT_ZONE)->endOfDay());
    }

    /**
     * When an order still to be paid is due, with the hour when its late days end before that day does.
     *
     * @param  array{expires_at: CarbonImmutable, late_until: CarbonImmutable|null, ...}  $order
     */
    public static function due(array $order): string
    {
        return self::dueIn('admin.bl.due', $order['expires_at'], $order['late_until']);
    }

    private static function dueIn(string $key, CarbonImmutable $expiresAt, ?CarbonImmutable $lateUntil): string
    {
        return Cast::string(__($key.(self::endsAtHour($expiresAt, $lateUntil) ? '_hour' : ''), ['time' => self::time($expiresAt), 'date' => self::day($expiresAt)]));
    }

    /**
     * That an order takes only money sent already, until $lateUntil: whoever sent none is led to a new order while one is
     * taken ($orders), and else told not to pay this one and, with $againAfter, after which day a new one is taken.
     */
    public static function late(CarbonImmutable $lateUntil, bool $orders, ?CarbonImmutable $againAfter): string
    {
        return Cast::string(__(self::lateKey($lateUntil, $orders), ['time' => self::time($lateUntil), 'date' => self::day($lateUntil)])).self::again($againAfter);
    }

    /** The text of late() without that day (:date, :time). */
    public static function lateKey(CarbonImmutable $lateUntil, bool $orders): string
    {
        return ($orders ? 'admin.bl.late_text' : 'admin.nw.late_sent').(self::wholeDay($lateUntil) ? '' : '_hour');
    }

    /**
     * That money sent until $lateUntil is being checked: before the day after it, or by the hour when that day does not
     * count whole. With $againAfter, no new order is taken now: after which day one is.
     */
    public static function checking(CarbonImmutable $lateUntil, ?CarbonImmutable $againAfter = null): string
    {
        return Cast::string(self::wholeDay($lateUntil)
            ? __('admin.bl.checking_text', ['date' => self::day($lateUntil->addDay())])
            : __('admin.bl.checking_text_hour', ['time' => self::time($lateUntil), 'date' => self::day($lateUntil)]))
            .self::again($againAfter);
    }

    private static function again(?CarbonImmutable $after): string
    {
        return $after === null ? '' : ' '.Cast::string(__('admin.bl.checking_again', ['date' => self::day($after)]));
    }

    /** A VAT rate from its basis points: 1000 is «10», 850 is «8,5». */
    public static function rate(int $bp): string
    {
        $rate = number_format($bp / 100, 2, ',', '');

        return rtrim(rtrim($rate, '0'), ',');
    }

    /**
     * «Mua gói Cơ bản · trả theo năm»: what the order buys and how its plan is paid.
     *
     * @param  array{title: string, term: string|null}  $order
     */
    public static function subject(array $order): string
    {
        return $order['term'] === null ? $order['title'] : $order['title'].' · '.Cast::string(__('admin.bl.cycle.'.$order['term']));
    }

    /**
     * The chip of an order, in the list and on its own page: open while the customer is asked for a transfer.
     *
     * @return 'open'|'paid'|'expired'|'cancelled'
     */
    public static function state(OrderStanding $standing): string
    {
        return match (true) {
            $standing->asksTransfer() => 'open',
            $standing === OrderStanding::Paid, $standing === OrderStanding::Overpaid => 'paid',
            $standing === OrderStanding::Cancelled => 'cancelled',
            default => 'expired',
        };
    }

    /**
     * The date that goes with that state; null for a cancelled order whose day is not kept, and for one that ended
     * before its time to pay did.
     *
     * @param  array{standing: OrderStanding, expires_at: CarbonImmutable, paid_at: CarbonImmutable|null, cancelled_at: CarbonImmutable|null, late_until: CarbonImmutable|null, ...}  $order
     */
    public static function date(array $order): ?string
    {
        $state = self::state($order['standing']);
        if ($state === 'open') {
            return self::dueIn('admin.bl.date.open', $order['expires_at'], $order['late_until']);
        }
        $at = match ($state) {
            'paid' => $order['paid_at'],
            'cancelled' => $order['cancelled_at'],
            default => $order['expires_at']->isPast() ? $order['expires_at'] : null,
        };

        return $at === null ? null : Cast::string(__('admin.bl.date.'.$state, ['date' => self::day($at)]));
    }

    /** «00001234»: an e-invoice number as the invoice prints it. */
    public static function invoiceNumber(int $number): string
    {
        return str_pad((string) $number, 8, '0', STR_PAD_LEFT);
    }

    /** «Hóa đơn thay thế cho 00001234». */
    public static function invoiceKind(string $kind, ?int $replaces): string
    {
        return $kind === 'original' || $replaces === null
            ? Cast::string(__('admin.bl.kind.'.$kind))
            : Cast::string(__('admin.bl.kind.'.$kind.'_of', ['number' => self::invoiceNumber($replaces)]));
    }
}
