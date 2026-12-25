<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * A running plan's renewal orders (purpose `renew`, opened by OpenRenewal): each records in its
 * composition the next period it pays for (`renewal.from`, the subscription's current_period_end when it
 * was opened), the item, cycle and set it was priced from. Paying one records the payment only
 * (ConfirmPayment, while it still fits()); the period roll (RollPeriod) applies it once the period ends.
 * This is what the writers that change the next period, the payment and the roll read.
 */
final class RenewalCheckouts
{
    /**
     * The SQL condition that renewal checkout `c` pays for the next period subscription `s` waits for now:
     * from its current_period_end, on the item and cycle it moves to (or stays on), priced from the set that
     * period takes over from (the next set when it moves, else the set in force; none for a ready plan).
     */
    private const string FITS = <<<'SQL'
        c.purpose = 'renew' and c.subscription_id = s.id
        and (c.composition->'renewal'->>'from')::timestamptz = s.current_period_end
        and (c.composition->'renewal'->>'item')::bigint = coalesce(s.next_item_id, s.item_id)
        and c.composition->'renewal'->>'cycle' = coalesce(s.next_cycle, s.cycle)
        and (c.composition->'renewal'->>'set')::bigint is not distinct from (
            select st.id from subscription_item_sets st
            where st.subscription_id = s.id and st.state = case when s.next_item_id is null then 'current' else 'next' end)
        SQL;

    /** The SQL condition that renewal checkout `c` may be paid now for subscription `s` (stillFits() says it in words). */
    private const string PAYABLE = "s.kind = 'plan' and s.status in ('active', 'past_due') and not s.cancel_at_period_end and ".self::FITS.<<<'SQL'

        and not exists (
            select 1 from billing_checkouts o
            where o.subscription_id = s.id and o.purpose = 'renew' and o.status = 'paid' and o.id <> c.id
                and (o.composition->'renewal'->>'from')::timestamptz = s.current_period_end)
        SQL;

    /** Whether subscription $subscriptionId's next period (from its current_period_end) is paid already. */
    public static function nextPaid(int $subscriptionId): bool
    {
        return self::paidForNext([$subscriptionId])->exists();
    }

    /**
     * Those of $subscriptionIds whose next period is paid already (nextPaid()), in one query.
     *
     * @param  list<int>  $subscriptionIds
     * @return list<int>
     */
    public static function nextPaidAmong(array $subscriptionIds): array
    {
        return $subscriptionIds === [] ? []
            : array_values(array_map(Cast::int(...), self::paidForNext($subscriptionIds)->distinct()->pluck('c.subscription_id')->all()));
    }

    /** @param  list<int>  $subscriptionIds */
    private static function paidForNext(array $subscriptionIds): Builder
    {
        return DB::table('billing_checkouts as c')->join('subscriptions as s', 's.id', '=', 'c.subscription_id')
            ->whereIn('c.subscription_id', $subscriptionIds)->where('c.purpose', 'renew')->where('c.status', 'paid')
            ->whereRaw("(c.composition->'renewal'->>'from')::timestamptz = s.current_period_end");
    }

    /**
     * Under the subscription's and the checkout's locks: whether renewal checkout $checkoutId may be paid
     * now. Its subscription still runs (active, or past due: a period paid late), does not stop at its
     * period end, waits for the very next period it was priced for, and that period is not paid by another
     * renewal. Otherwise the money waits for staff (a transfer item), never applied to a period it was not
     * priced for.
     */
    public static function stillFits(int $checkoutId, int $subscriptionId): bool
    {
        return DB::selectOne(sprintf(<<<'SQL'
            select 1 as fits
            from subscriptions s join billing_checkouts c on c.id = ?
            where s.id = ? and %s
            SQL, self::PAYABLE), [$checkoutId, $subscriptionId]) instanceof stdClass;
    }

    /**
     * Those of the renewal checkouts $checkoutIds that stillFits(), in one query and without locks: what a page
     * tells of many orders.
     *
     * @param  list<int>  $checkoutIds
     * @return list<int>
     */
    public static function stillFitting(array $checkoutIds): array
    {
        if ($checkoutIds === []) {
            return [];
        }

        return array_map(Cast::int(...), array_column(DB::select(sprintf(
            'select c.id from subscriptions s join billing_checkouts c on c.subscription_id = s.id where c.id in (%s) and %s',
            implode(',', array_fill(0, count($checkoutIds), '?')), self::PAYABLE,
        ), $checkoutIds), 'id'));
    }

    /**
     * Under the subscription's lock: the paid renewal of subscription $subscriptionId for the period from its
     * current_period_end (id, ulid, code), when there is one and it fits what the subscription waits for.
     * $paid tells whether any paid renewal names that period, fitting or not.
     *
     * @param-out bool $paid
     */
    public static function paidFitting(int $subscriptionId, bool &$paid): ?stdClass
    {
        $paid = self::nextPaid($subscriptionId);
        if (! $paid) {
            return null;
        }
        $row = DB::selectOne(sprintf(<<<'SQL'
            select c.id, c.ulid, c.code
            from subscriptions s join billing_checkouts c on c.subscription_id = s.id
            where s.id = ? and c.status = 'paid' and %s
            order by c.id
            limit 1
            SQL, self::FITS), [$subscriptionId]);

        return $row instanceof stdClass ? $row : null;
    }

    /**
     * The renewal order of subscription $subscriptionId (id, code, amount_vnd) still waiting for its payment
     * (open, or expired and payable late) that fits the very next period it waits for: what its customer
     * pays now. The newest one, though one waits at a time.
     */
    public static function waitingFitting(int $subscriptionId): ?stdClass
    {
        $row = DB::selectOne(sprintf(<<<'SQL'
            select c.id, c.code, c.amount_vnd
            from subscriptions s join billing_checkouts c on c.subscription_id = s.id
            where s.id = ? and c.status in ('open', 'expired') and %s
            order by c.id desc
            limit 1
            SQL, self::FITS), [$subscriptionId]);

        return $row instanceof stdClass ? $row : null;
    }

    /**
     * Inside a BillingLocks transaction that holds subscription $subscriptionId FOR UPDATE and has named it
     * for its counters (BillingLocks::counted()): its renewal orders still waiting (open, or expired and
     * payable late) are cancelled, as the next period they priced is changing; nothing else is locked after
     * the checkouts. Refused when the next period is paid already.
     *
     * @return list<string> the references of the checkouts cancelled, for the gateway after the commit
     *
     * @throws CheckoutRefused renewal_paid
     */
    public static function drop(BillingLocks $locks, ?User $actor, int $subscriptionId, string $auditAction): array
    {
        if (self::nextPaid($subscriptionId)) {
            throw new CheckoutRefused(CheckoutRefused::RENEWAL_PAID);
        }
        $dropped = [];
        foreach ($locks->waitingCheckoutsOf($subscriptionId) as $checkout) {
            if ($checkout->purpose === 'renew') {
                CheckoutCancellation::cancel($locks, $actor, $checkout, null, $auditAction);
                $dropped[] = Cast::string($checkout->ulid);
            }
        }

        return $dropped;
    }
}
