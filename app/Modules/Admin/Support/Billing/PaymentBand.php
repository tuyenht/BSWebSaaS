<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Billing;

use App\Modules\Billing\Support\CheckoutSwitch;
use App\Modules\Billing\Support\FirstPayment;
use App\Modules\Billing\Support\FirstPaymentState;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\HtmlString;

/**
 * The words of the payment band under the top bar (FirstPayment::forPage()): how the payment of the website's
 * plan stands, in days of Vietnam's clock as on the order's own page, for a member who may pay; for any other, and in a
 * support session, only that the website waits to be paid. Null when no sentence is true of the state:
 *
 *  - once money sent late no longer counts (lateUntil()), though the hourly pass has not ended the order yet;
 *  - a paused website (nobody opens its admin);
 *  - money received, or an order over, for a member who may not see orders.
 *
 * What is said of the free plan is left out for a website that is on another one.
 *
 * @phpstan-type Order array{ulid: string, code: string, amount_vnd: int, expires_at: CarbonImmutable, late_until: CarbonImmutable, period_end: CarbonImmutable|null, received_vnd: int|null, overpaid_vnd: int|null, plan: string|null, content: string|null, invoiced: bool, on_trial: bool, again_after: CarbonImmutable|null}
 * @phpstan-type Band array{kind: string, tone: string, icon: string, text: HtmlString, code: string|null, pay: bool, mark: string|null}
 */
final class PaymentBand
{
    /** Where a member's preferences keep the mark of the last order they put away, by website. */
    private const string SEEN = 'payment_seen';

    /** @return non-empty-list<string> */
    public static function seenPath(int $siteId): array
    {
        return [self::SEEN, 's'.$siteId];
    }

    /** The mark of the order $user put away on website $siteId. */
    public static function seen(User $user, int $siteId): ?string
    {
        $mark = data_get($user->preferences, implode('.', self::seenPath($siteId)));

        return is_string($mark) ? $mark : null;
    }

    /**
     * @param  array{state: FirstPaymentState, mark: string|null, order: Order|null}  $told
     * @return Band|null `code`: the order it speaks of; `pay`: it leads to how to pay it; `mark`: what puts it away
     */
    public static function of(array $told): ?array
    {
        $order = $told['order'];
        if ($order === null) {
            return in_array($told['state'], [FirstPaymentState::Waiting, FirstPaymentState::Late], true)
                ? self::band('state', 'info', 'ri-time', [[self::t('state'), true], [' '.self::t('state_text'), false]])
                : null;
        }

        return match ($told['state']) {
            FirstPaymentState::Waiting, FirstPaymentState::DueTomorrow, FirstPaymentState::DueToday => self::waiting($told['state'], $order),
            FirstPaymentState::Late => self::late($order),
            FirstPaymentState::Received => self::received($order, $told['mark']),
            FirstPaymentState::BackOnTrial => self::band('over', 'warning', 'ri-information', [
                [self::t('over'), true], [' '.self::t('over_text', ['code' => $order['code']]), false],
                // a new order is spoken of only while customers may place one
                [CheckoutSwitch::enabled() ? ' '.self::t('over_again') : '', false],
            ], $order['code'], false, $told['mark']),
            default => null,
        };
    }

    /**
     * @param  Order  $order
     * @return Band
     */
    private static function waiting(FirstPaymentState $state, array $order): array
    {
        $date = self::day($order['expires_at']);
        $parts = [[self::t('wait', ['amount' => OrderText::vnd($order['amount_vnd'])]), true], [' '.self::t('vat'), false]];
        if ($order['content'] !== null) {
            $parts[] = [self::t('content').' ', false];
            $parts[] = [$order['content'], true];
        }
        $parts[] = [self::t('stop'), false];

        // money that comes in late on the last day may not count: no «nothing more to do»
        $last = OrderText::endsAtHour($order['expires_at'], $order['late_until']);
        if ($state === FirstPaymentState::DueToday) {
            $time = ['time' => self::hour($order['expires_at'])];

            return self::band('today', 'warning', 'ri-alarm-warning', [
                ...$parts,
                [' ', false], [self::t('today', ['date' => $date]), true],
                [' '.($last ? Cast::string(__('admin.bl.today_text', $time)) : self::t('today_text', $time)), false],
            ], $order['code'], true);
        }

        $parts[] = [' '.self::t('start'), false];
        if ($order['on_trial']) {
            $parts[] = [' '.self::t('trial'), false];
        }
        if ($state === FirstPaymentState::DueTomorrow) {
            $parts = [...$parts, [' ', false], [self::t('tomorrow', ['date' => $date]), true]];
        }
        $parts[] = [' '.($state === FirstPaymentState::DueTomorrow ? self::t('tomorrow_text') : self::t('wait_text', ['date' => $date])), false];
        $parts[] = [' '.($last ? self::t('before', ['time' => self::hour($order['expires_at']), 'date' => $date]) : self::t('sent')), false];

        return $state === FirstPaymentState::DueTomorrow
            ? self::band('tomorrow', 'warning', 'ri-alarm-warning', $parts, $order['code'], true)
            : self::band('waiting', 'info', 'ri-time', $parts, $order['code'], true);
    }

    /**
     * Past its time to pay: until when money sent late still counts, by the hour when its last day does not
     * count whole (the last days of its plan, kept for staff to confirm, begin during it).
     *
     * @param  Order  $order
     * @return Band|null
     */
    private static function late(array $order): ?array
    {
        $until = $order['late_until']->setTimezone(SiteTime::DEFAULT_ZONE);
        if (! $until->isFuture()) {
            return null;
        }
        $day = self::day($until);
        // a new order is spoken of only while customers may place one
        $ordering = CheckoutSwitch::enabled();
        $again = $ordering ? $order['again_after'] : null;
        $counts = Cast::string(__(OrderText::lateKey($until, $ordering && $again === null), ['time' => self::hour($until), 'date' => $day]))
            .($again === null ? '' : ' '.Cast::string(__('admin.bl.checking_again', ['date' => self::day($again)])));

        return self::band('late', 'warning', 'ri-time', [
            [self::t('late', ['code' => $order['code'], 'date' => self::day($order['expires_at'])]), true],
            [' '.$counts, false],
        ], $order['code']);
    }

    /**
     * @param  Order  $order
     * @return Band
     */
    private static function received(array $order, ?string $mark): array
    {
        if (($order['overpaid_vnd'] ?? 0) > 0) {
            return self::band('overpaid', 'success', 'ri-coins', [
                [self::t('paid'), true], [' '.self::t('over_paid', ['amount' => OrderText::vnd($order['overpaid_vnd'])]), false],
            ], $order['code'], false, $mark);
        }
        $end = $order['period_end'] === null ? '' : self::day($order['period_end']);

        return self::band('paid', 'success', 'ri-checkbox-circle-line', [
            [self::t('paid'), true],
            [' '.self::t('paid_text', ['amount' => OrderText::vnd($order['received_vnd'] ?? $order['amount_vnd']), 'code' => $order['code']]), false],
            [' '.($order['plan'] === null ? self::t('paid_custom', ['date' => $end]) : self::t('paid_plan', ['plan' => $order['plan'], 'date' => $end])), false],
            [$order['invoiced'] ? ' '.self::t('paid_invoice') : '', false],
        ], $order['code'], false, $mark);
    }

    /**
     * @param  list<array{string, bool}>  $parts  the text in order, each with whether it is bold
     * @return Band
     */
    private static function band(string $kind, string $tone, string $icon, array $parts, ?string $code = null, bool $pay = false, ?string $mark = null): array
    {
        $html = implode('', array_map(static fn (array $part): string => $part[1] ? '<b>'.e($part[0]).'</b>' : e($part[0]), $parts));

        return ['kind' => $kind, 'tone' => $tone, 'icon' => $icon, 'text' => new HtmlString($html), 'code' => $code, 'pay' => $pay, 'mark' => $mark];
    }

    private static function day(CarbonImmutable $at): string
    {
        return SiteTime::formatDay($at->setTimezone(SiteTime::DEFAULT_ZONE), 'dmy', app()->getLocale());
    }

    private static function hour(CarbonImmutable $at): string
    {
        return $at->setTimezone(SiteTime::DEFAULT_ZONE)->format('H:i');
    }

    /** @param  array<string, string|int>  $with */
    private static function t(string $key, array $with = []): string
    {
        return Cast::string(__('admin.pb.'.$key, $with));
    }
}
