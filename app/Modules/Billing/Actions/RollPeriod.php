<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Support\BillingLocks;
use App\Modules\Billing\Support\Catalog;
use App\Modules\Billing\Support\CheckoutCancellation;
use App\Modules\Billing\Support\RenewalCheckouts;
use App\Modules\Billing\Support\SiteComposition;
use App\Modules\Billing\Support\TrialSiteGuard;
use App\Modules\Shared\Contracts\BillingGateway;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Actions\SetSitePlan;
use App\Modules\Tenancy\Context\Tenancy;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\DB;
use LogicException;
use stdClass;
use Throwable;

/**
 * The end of a website's plan period (billing:roll): what a running plan subscription (active, or past due)
 * whose current_period_end has come becomes, in one transaction opened after that moment (so the database
 * clock agrees the period is over) and as the website's tenancy, along the billing lock order: the items it
 * is on, moves to and its renewal orders name (ascending), the subscription, its checkouts, its sets, the
 * counters, then the website.
 *
 *  - Set to stop at its period end (cancel_at_period_end): it is cancelled. Its checkouts still waiting are
 *    cancelled (the gateway told after the commit), its custom plan's sets retired, and the website goes
 *    back to its customer's plan (SetSitePlan::backToCustomer: what every website of a customer that pays
 *    for none of its own carries, the trial for a customer on it), its data kept: what the plan gave it is
 *    taken away (SiteComposition). Back on the trial, the website is held to its limits (TrialRules): no
 *    new page, post or product past the caps, no upload past its room, hidden from search engines;
 *    what it already holds beyond them is kept, not hidden. It is a trial again only as
 *    TrialSiteGuard::fallBack() allows (the customer's other open trial websites under `sites.max`, the
 *    owner's trial claim free or the customer's), paused otherwise, in the same transaction; what was
 *    judged goes in the audit line (trial, claim).
 *  - Its next period paid (a renewal order paid for the period from this current_period_end, on the item,
 *    cycle and set the subscription still waits for): the period moves on by its cycle, kept on the day of
 *    the month it started on (nextEnd()); a change waiting for the next period (next_item_id, next_cycle,
 *    the next set) takes effect and is cleared; the price is the paid line's row (the held one, or a newer
 *    row for renewals in force when the period ended), a custom plan's set in force is replaced by a
 *    renewal set holding the paid lines; a past due plan is active again. The website is put on the
 *    plan (SetSitePlan) and given what it gives (SiteComposition): a feature the next period drops stops,
 *    and what the website made with it is kept, hidden. A commitment is kept as it is.
 *  - Not paid: an active plan becomes past due and keeps everything it gives (the website stays on its
 *    plan); the renewal order for the period it owes stays payable (billing:renew opens it when none
 *    waits), and once paid late the next pass rolls it from the old end, the day of the month kept: a
 *    plan paid more than a period late is over again at once, so the next pass moves it past due for the
 *    next period it owes, one period at a time. How long it may stay past due is not decided (no grace
 *    period): staff may set it to stop (CancelSubscription), and the next pass ends it. A renewal that
 *    OpenRenewal holds back for staff (a committed custom plan whose discount must be priced by hand, …)
 *    is named in the result, as is a paid renewal that no longer fits.
 *
 * Re-run safe: everything is read again under the locks, and a row that changed meanwhile, or no longer
 * names the items locked, is left for the next pass.
 */
final readonly class RollPeriod
{
    public const string RENEWED = 'renewed';

    public const string PAST_DUE = 'past_due';

    public const string ENDED = 'ended';

    /** Nothing written: past due already, and a paid renewal for it does not fit (staff settle it). */
    public const string STUCK = 'stuck';

    /** Why the website's plan changed when its period renews, in the customer's history. */
    public const string RENEW_REASON = 'Gói website sang kỳ mới';

    /** Why the website's plan changed when its plan stops at its period end, in the customer's history. */
    public const string END_REASON = 'Gói website dừng ở cuối kỳ';

    public function __construct(
        private SetSitePlan $plans,
        private SiteComposition $composition,
        private Tenancy $tenancy,
        private BillingGateway $gateway,
        private TrialSiteGuard $guard,
    ) {}

    /**
     * @return array{outcome: string, hold: string|null, unfit: bool}|null null when nothing was due on this pass;
     *                                                                     hold: why OpenRenewal holds the renewal back for staff
     */
    public function handle(int $subscriptionId): ?array
    {
        $seen = DB::selectOne(<<<'SQL'
            select s.site_id, s.item_id, s.next_item_id, s.status, s.cancel_at_period_end
            from subscriptions s
            where s.id = ? and s.kind = 'plan' and s.status in ('active', 'past_due') and s.site_id is not null
                and s.current_period_end <= now()
            SQL, [$subscriptionId]);
        if (! $seen instanceof stdClass || ($seen->status === 'past_due' && ! Cast::bool($seen->cancel_at_period_end)
            && ! RenewalCheckouts::nextPaid($subscriptionId))) {
            return null;
        }
        $siteId = Cast::int($seen->site_id);
        // what a renewal for this period could pay with, whatever its state: a payment between this read and the
        // locks brings no item that is not locked
        $named = array_map(static fn (mixed $id): int => Cast::int($id), DB::table('billing_checkout_lines as l')
            ->join('billing_checkouts as c', 'c.id', '=', 'l.checkout_id')->join('subscriptions as s', 's.id', '=', 'c.subscription_id')
            ->where('c.subscription_id', $subscriptionId)->where('c.purpose', 'renew')->whereIn('c.status', ['open', 'expired', 'paid'])
            ->whereRaw("(c.composition->'renewal'->>'from')::timestamptz = s.current_period_end")
            ->pluck('l.item_id')->all());
        $items = array_values(array_unique([Cast::int($seen->item_id), ...($seen->next_item_id === null ? [] : [Cast::int($seen->next_item_id)]), ...$named]));
        sort($items);
        // why staff must price the next period by hand, for a plan about to fall past due
        $hold = $seen->status === 'active' && ! Cast::bool($seen->cancel_at_period_end) && ! RenewalCheckouts::nextPaid($subscriptionId)
            ? OpenRenewal::heldBack($subscriptionId) : null;

        /** @var array{result: array{outcome: string, hold: string|null, unfit: bool}|null, dropped: list<string>} $done */
        $done = BillingLocks::run(
            fn (BillingLocks $locks): array => $this->roll($locks, $subscriptionId, $items, $hold),
            open: function (Closure $body) use ($siteId): mixed {
                /** @var Closure(): mixed $body */
                return $this->tenancy->enter($siteId, $body);
            },
        );
        foreach ($done['dropped'] as $ulid) {
            try {
                $this->gateway->cancelCheckout($ulid);
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $done['result'];
    }

    /**
     * The end of a period $months long that ran from $start to $end: $months later than $end, on the day of
     * the month the period is anchored to (the later of the days $start and $end fall on, so a period clamped
     * to a short month's last day comes back to its own day: 31 Jan → 28/29 Feb → 31 Mar), or the month's last
     * day when it is shorter; the time of day kept. In UTC, as the first period was counted
     * (ApplyPaidCheckout: now() + 1 month, by a database session in UTC).
     */
    public static function nextEnd(CarbonImmutable $start, CarbonImmutable $end, int $months): CarbonImmutable
    {
        $start = $start->utc();
        $end = $end->utc();
        $anchor = max($start->day, $end->day);
        $month = $end->setDate($end->year, $end->month, 1)->addMonths($months);

        return $month->setDate($month->year, $month->month, min($anchor, $month->daysInMonth));
    }

    /**
     * Inside the transaction.
     *
     * @param  list<int>  $items  ascending
     * @return array{result: array{outcome: string, hold: string|null, unfit: bool}|null, dropped: list<string>}
     */
    private function roll(BillingLocks $locks, int $subscriptionId, array $items, ?string $hold): array
    {
        $none = ['result' => null, 'dropped' => []];
        $locks->items($items);
        $subscription = $locks->subscription($subscriptionId);
        // now() is this transaction's start: the period is over by the clock the database guards read
        $row = DB::selectOne(<<<'SQL'
            select item_id, next_item_id, next_cycle, cycle, status, cancel_at_period_end, current_period_start, current_period_end,
                (current_period_end <= now()) as over
            from subscriptions where id = ? and kind = 'plan' and site_id is not null
            SQL, [$subscriptionId]);
        if ($subscription === null || ! $row instanceof stdClass || ! Cast::bool($row->over) || ! in_array($row->status, ['active', 'past_due'], true)
            || ! in_array(Cast::int($row->item_id), $items, true)
            || ($row->next_item_id !== null && ! in_array(Cast::int($row->next_item_id), $items, true))) {
            return $none;
        }

        if (Cast::bool($row->cancel_at_period_end)) {
            return ['result' => ['outcome' => self::ENDED, 'hold' => null, 'unfit' => false], 'dropped' => $this->end($locks, $subscription)];
        }

        $paid = false;
        $renewal = RenewalCheckouts::paidFitting($subscriptionId, $paid);
        if ($renewal !== null) {
            $lines = array_values(array_filter(DB::select(<<<'SQL'
                select item_id, price_id, quantity, unit_price_vnd, discount_vnd, tier_saving_vnd, net_vnd, tax_code, vat_rate_bp
                from billing_checkout_lines where checkout_id = ? order by item_id
                SQL, [Cast::int($renewal->id)]), static fn (mixed $l): bool => $l instanceof stdClass));
            foreach ($lines as $line) {
                if (! in_array(Cast::int($line->item_id), $items, true)) {
                    return $none;
                }
            }
            $this->renew($locks, $subscription, $row, $renewal, $lines);

            return ['result' => ['outcome' => self::RENEWED, 'hold' => null, 'unfit' => false], 'dropped' => []];
        }

        if ($row->status === 'past_due') {
            return ['result' => $paid ? ['outcome' => self::STUCK, 'hold' => null, 'unfit' => true] : null, 'dropped' => []];
        }
        $moved = DB::update("update subscriptions set status = 'past_due', updated_at = now() where id = ? and status = 'active'", [$subscriptionId]);
        if ($moved !== 1) {
            throw new LogicException('An active plan held for update moves to past due by this update.');
        }
        Catalog::audit(null, 'billing.subscription.past_due', [
            'subscription' => Cast::string($subscription->ulid), 'site' => Cast::int($subscription->site_id),
            'period_end' => Cast::string($row->current_period_end), 'renewal_held_back' => $hold, 'paid_renewal_unfit' => $paid,
        ]);

        return ['result' => ['outcome' => self::PAST_DUE, 'hold' => $hold, 'unfit' => $paid], 'dropped' => []];
    }

    /**
     * The next period paid: the subscription moves on, what waited for it takes effect, the website follows.
     *
     * @param  list<stdClass>  $lines  the paid renewal's lines (item_id, price_id, quantity, unit_price_vnd,
     *                                 discount_vnd, tier_saving_vnd, net_vnd, tax_code, vat_rate_bp), ascending item
     */
    private function renew(BillingLocks $locks, stdClass $subscription, stdClass $row, stdClass $renewal, array $lines): void
    {
        $subscriptionId = Cast::int($subscription->id);
        $siteId = Cast::int($subscription->site_id);
        $checkout = $locks->checkout(Cast::int($renewal->id)) ?? throw new LogicException('The paid renewal exists.');
        $locks->counted($subscriptionId);

        $itemId = Cast::int($row->next_item_id ?? $row->item_id);
        $cycle = Cast::string($row->next_cycle ?? $row->cycle);
        $item = DB::selectOne('select is_composition, plan_id from billing_items where id = ?', [$itemId]);
        if (! $item instanceof stdClass || ! is_numeric($item->plan_id)) {
            throw new LogicException('A plan subscription\'s item names the plan it puts the website on.');
        }
        $custom = Cast::bool($item->is_composition);
        if (! $custom && (count($lines) !== 1 || Cast::int($lines[0]->item_id) !== $itemId)) {
            throw new LogicException('A ready plan renews on one line, the plan itself.');
        }
        $priceId = $custom ? null : Cast::int($lines[0]->price_id);
        $start = CarbonImmutable::parse(Cast::string($row->current_period_start));
        $end = CarbonImmutable::parse(Cast::string($row->current_period_end));
        $nextEnd = self::nextEnd($start, $end, $cycle === 'yearly' ? 12 : 1);

        $moved = DB::update(<<<'SQL'
            update subscriptions
            set item_id = ?, price_id = ?, cycle = ?, next_item_id = null, next_cycle = null, status = 'active',
                current_period_start = current_period_end, current_period_end = ?::timestamptz, updated_at = now()
            where id = ? and current_period_end = ?::timestamptz and status in ('active', 'past_due')
            SQL, [$itemId, $priceId, $cycle, $nextEnd->format('Y-m-d H:i:s.uP'), $subscriptionId, Cast::string($row->current_period_end)]);
        if ($moved !== 1) {
            throw new LogicException('A running plan held for update moves to its next period by this update.');
        }

        // the set that held this period and the one waiting for the next give way; on the custom plan a
        // renewal set takes over from the one due (the next set when there was one), holding what was paid
        $locks->sets();
        $retired = DB::select("select id, state from subscription_item_sets where subscription_id = ? and state in ('next', 'current') order by id", [$subscriptionId]);
        DB::update("update subscription_item_sets set state = 'retired', updated_at = now() where subscription_id = ? and state in ('next', 'current')", [$subscriptionId]);
        $due = null;
        foreach ($retired as $set) {
            if ($set instanceof stdClass && ($due === null || $set->state === 'next')) {
                $due = $set;
            }
        }
        $setId = null;
        if ($custom) {
            if ($due === null) {
                throw new LogicException('A custom plan renews over the set that held it.');
            }
            $ai = json_decode(Cast::string(DB::scalar("select coalesce(composition->'ai', '{}')::text from billing_checkouts where id = ?", [Cast::int($checkout->id)])), true);
            $ai = is_array($ai) ? $ai : [];
            $set = DB::selectOne(<<<'SQL'
                insert into subscription_item_sets (subscription_id, state, reason, replaces_set_id, ai_words, ai_images, current_from)
                values (?, 'current', 'renewal', ?, ?, ?, now())
                returning id
                SQL, [$subscriptionId, Cast::int($due->id), Cast::int($ai['words'] ?? 0), Cast::int($ai['images'] ?? 0)]);
            $setId = Cast::int(is_object($set) ? ($set->id ?? null) : null);
            DB::table('subscription_items')->insert(array_map(static fn (stdClass $l): array => [
                'subscription_id' => $subscriptionId, 'set_id' => $setId, 'feature_item_id' => Cast::int($l->item_id), 'qty' => Cast::int($l->quantity),
                'price_id' => Cast::int($l->price_id), 'unit_price_vnd' => Cast::int($l->unit_price_vnd), 'discount_vnd' => Cast::int($l->discount_vnd),
                'tier_saving_vnd' => Cast::int($l->tier_saving_vnd), 'net_vnd' => Cast::int($l->net_vnd), 'tax_code' => Cast::string($l->tax_code),
                'vat_rate_bp' => Cast::int($l->vat_rate_bp),
            ], $lines));
        }
        // the sets checked now, not at the commit
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

        $locks->site($siteId);
        $this->plans->handle($siteId, (int) $item->plan_id, self::RENEW_REASON);
        $running = clone $subscription;
        $running->item_id = $itemId;
        $running->price_id = $priceId;
        $running->status = 'active';
        $kept = $this->composition->applyInTenancy($locks, $running)['kept'];

        Catalog::audit(null, 'billing.subscription.renewed', [
            'subscription' => Cast::string($subscription->ulid), 'checkout' => Cast::string($checkout->ulid), 'code' => Cast::string($checkout->code),
            'was' => Cast::string($row->status), 'from' => Cast::string($row->current_period_end), 'to' => $nextEnd->toIso8601ZuluString('microsecond'),
            'from_item' => Cast::int($row->item_id), 'to_item' => $itemId, 'to_price' => $priceId, 'cycle' => $cycle,
            'sets_retired' => array_map(static fn (mixed $s): int => Cast::int(is_object($s) ? ($s->id ?? null) : null), $retired), 'set' => $setId,
            'values_kept' => $kept,
        ]);
    }

    /**
     * Stopped at its period end: the subscription cancelled with what still waits on it, the website back
     * on its customer's plan. The references of the checkouts cancelled, for the gateway after the commit.
     *
     * @return list<string>
     */
    private function end(BillingLocks $locks, stdClass $subscription): array
    {
        $subscriptionId = Cast::int($subscription->id);
        $siteId = Cast::int($subscription->site_id);
        $locks->counted($subscriptionId);
        $dropped = [];
        foreach ($locks->waitingCheckoutsOf($subscriptionId) as $checkout) {
            CheckoutCancellation::cancel($locks, null, $checkout, null, 'billing.checkout.cancelled');
            $dropped[] = Cast::string($checkout->ulid);
        }
        $ended = DB::update("update subscriptions set status = 'cancelled', updated_at = now() where id = ? and status in ('active', 'past_due')", [$subscriptionId]);
        if ($ended !== 1) {
            throw new LogicException('A running plan held for update is cancelled by this update.');
        }
        $locks->sets();
        $retired = DB::update("update subscription_item_sets set state = 'retired', updated_at = now() where subscription_id = ? and state <> 'retired'", [$subscriptionId]);
        // the sets checked now, not at the commit
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

        $stopped = clone $subscription;
        $stopped->status = 'cancelled';
        // back on the customer's plan without what the plan gave; on the free trial only as TrialSiteGuard
        // allows, paused otherwise: one paid period never buys a second trial
        $trial = $this->guard->fallBack($locks, $siteId, ['subscription' => Cast::string($subscription->ulid)], function () use ($locks, $siteId, $stopped): void {
            $this->plans->backToCustomer($siteId, self::END_REASON);
            $this->composition->applyInTenancy($locks, $stopped);
        });

        Catalog::audit(null, 'billing.subscription.ended', [
            'subscription' => Cast::string($subscription->ulid), 'site' => $siteId, 'checkouts_cancelled' => $dropped, 'sets_retired' => $retired,
            'trial' => $trial['trial'] ?? null, 'claim' => $trial['claim'] ?? null,
        ]);

        return $dropped;
    }
}
