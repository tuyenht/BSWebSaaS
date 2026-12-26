<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Exceptions\BillingRolledBack;
use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Billing\Exceptions\QuoteRefused;
use App\Modules\Billing\Support\BillingAccess;
use App\Modules\Billing\Support\BillingLocks;
use App\Modules\Billing\Support\Catalog;
use App\Modules\Billing\Support\CheckoutCancellation;
use App\Modules\Billing\Support\CustomPlan;
use App\Modules\Billing\Support\HeldPeriod;
use App\Modules\Billing\Support\Quote;
use App\Modules\Billing\Support\QuoteLine;
use App\Modules\Billing\Support\RenewalCheckouts;
use App\Modules\Billing\Support\SiteComposition;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Contracts\BillingGateway;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Actions\SetSitePlan;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Exceptions\FeatureChangeRejectedException;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use stdClass;
use Throwable;

/**
 * Staff change a website's running plan now, with no checkout and no money (billing-pricing-spec §8.9
 * «Nhân viên đổi gói tay»: a gift, or a mistake put right): another ready plan, or the custom plan of some
 * features, from this moment, in the period already running. Staff only (platform.billing.manage), never in
 * a support session, with a reason (at most 500 characters) that the customer's history row and the Audit
 * line keep with the person. The period running is neither charged again nor refunded; the next renewal
 * prices what is held then, as for any plan (HeldPeriod).
 *
 * What it writes, in one transaction opened as the website's tenancy, along the billing lock order (the
 * items: the running plan, the one waiting for the next period, the target's lines, the plan a composition
 * is priced through and the custom plan, ascending; the subscription; its waiting checkouts; the sets; the
 * counters; the website):
 *  - the subscription on the target item: a ready plan at its price row in force now (the running cycle
 *    kept: a yearly plan needs the row's yearly figure); the custom plan with no price, monthly only (a
 *    yearly plan moving to it is refused: yearly_not_offered). Its period, status and commitment
 *    (commitment_months and commitment_ends_at, both left as they are, so their CHECK holds) do not move;
 *  - the custom plan's set in force retired, and on the custom plan a new set in force (reason `manual`)
 *    whose lines are the quote's: a feature the set held keeps its price row (QuoteSiteComposition::held),
 *    with the commitment's step while it still runs; moving from a ready plan, today's quote;
 *  - what waits for the next period stays, unless it no longer fits the plan now running: a move to that
 *    very ready plan is cleared (nothing would change); a yearly next cycle is cleared when the next period
 *    would be on the custom plan (monthly only) or on a ready plan whose row it renews at has no yearly
 *    figure. A move waiting to the custom plan keeps its next set;
 *  - its checkouts waiting for payment (open, or expired and payable late): a plan change (upgrade, add-on)
 *    is cancelled, priced from the plan this replaces; a renewal order is cancelled when it no longer pays
 *    for the next period as it now stands (RenewalCheckouts::stillFits), or when what waited for the next
 *    period was cleared (a move waiting to the very plan now running was priced at that plan's row in force
 *    at the period end, whatever it is meant for, where staying on it renews at the row held now unless a
 *    newer renewal row: the item, cycle and set it names may still match while its amount no longer does);
 *    the next renewal pass opens it again; the gateway is told after the commit;
 *  - the website on the target's plan (SetSitePlan, the customer's history row with the reason and the
 *    person) and given what it gives (SiteComposition, in the website's tenancy): a feature it no longer
 *    gives stops now, what the website made with it is kept and hidden, as at a period's end;
 *  - one Audit line, `billing.subscription.changed_now`.
 *
 * Refused (CheckoutRefused): reason_required; site_not_found; plan_not_running (no plan subscription, or one
 * pending its first payment, past due, or its period over: a past due plan goes on once its renewal is
 * paid); renewal_paid (the next period is paid already: the roll applies it as paid); no_change (the plan
 * running, or the custom plan's features as held); plan_changed (the plan, its set or what waits moved
 * between the first read and the lock); custom_plan_missing; bought_foreign (the website holds a value of a
 * key that holds only what the customer pays for, written by hand: nothing is written until staff move it,
 * billing:move-gift-languages); not_applied (the transaction was rolled back, nothing written: try again);
 * QuoteRefused for what the catalog does not sell; a plan sold by quote only is given here.
 */
final readonly class ChangeSitePlanNow
{
    public function __construct(
        private OpenCheckout $checkouts,
        private QuoteSiteComposition $plans,
        private SupportSession $support,
        private BillingAccess $access,
        private SetSitePlan $sitePlans,
        private SiteComposition $composition,
        private Tenancy $tenancy,
        private BillingGateway $gateway,
    ) {}

    /**
     * The website $siteUlid's running plan, from now: $to is ['plan' => ready plan code] or ['features' =>
     * [feature code => quantity]] (one that is exactly a ready plan open for sale is that plan).
     *
     * @param  array{plan?: string, features?: array<array-key, mixed>}  $to
     * @return array{item: int, price: int|null, set: int|null, checkouts_cancelled: list<string>, kept: list<string>}
     *
     * @throws AuthorizationException
     * @throws CheckoutRefused
     * @throws QuoteRefused
     */
    public function handle(User $actor, string $siteUlid, array $to, string $reason, string $locale = 'vi'): array
    {
        $this->support->forbid();
        $this->access->authorize($actor);
        try {
            $reason = ConfirmPayment::note($reason);
        } catch (InvalidArgumentException) {
            $reason = null;
        }
        $reason ??= throw new CheckoutRefused(CheckoutRefused::REASON_REQUIRED);
        $site = $this->checkouts->authorizedSite($actor, $siteUlid);

        $running = self::running($site['id']);
        $quote = $this->quote($running, $to, $locale);
        $first = $quote();
        $custom = CustomPlan::item();
        $codes = [$running['code'], ...($running['next_code'] === null ? [] : [$running['next_code']])];
        foreach ($first->lines as $line) {
            $codes[] = $line->line->itemCode;
        }
        $pricedAs = $first->composition['priced_as'] ?? null;
        if (is_string($pricedAs)) {
            $codes[] = $pricedAs;
        }
        if ($custom !== null) {
            $codes[] = Cast::string($custom->code);
        }

        try {
            /** @var array{result: array{item: int, price: int|null, set: int|null, checkouts_cancelled: list<string>, kept: list<string>}, dropped: list<string>} $done */
            $done = BillingLocks::run(
                fn (BillingLocks $locks): array => $this->change($locks, $actor, $site, $running, $codes, $quote, $custom, $reason),
                open: function (Closure $body) use ($site): mixed {
                    /** @var Closure(): mixed $body */
                    return $this->tenancy->enter($site['id'], $body);
                },
            );
        } catch (BillingRolledBack $e) {
            report($e);

            throw new CheckoutRefused(CheckoutRefused::NOT_APPLIED, $e);
        } catch (FeatureChangeRejectedException $e) {
            if ($e->reason !== 'bought_foreign') {
                throw $e;
            }

            throw new CheckoutRefused(CheckoutRefused::BOUGHT_FOREIGN, $e);
        }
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
     * Inside the transaction, as the website's tenancy.
     *
     * @param  array{id: int, tenant: int}  $site
     * @param  array{id: int, item: int, code: string, custom: bool, cycle: string, price: int|null, set: int|null, commitment: int|null, next_item: int|null, next_code: string|null, next_cycle: string|null, end: string, state: string}  $running
     * @param  list<string>  $codes
     * @param  Closure(): Quote  $quote
     * @return array{result: array{item: int, price: int|null, set: int|null, checkouts_cancelled: list<string>, kept: list<string>}, dropped: list<string>}
     */
    private function change(BillingLocks $locks, User $actor, array $site, array $running, array $codes, Closure $quote, ?stdClass $custom, string $reason): array
    {
        $locked = $locks->itemsByCode($codes);
        $sub = $locks->sitePlanSubscription($site['id']);
        if ($sub === null || $sub->status !== 'active') {
            throw new CheckoutRefused(CheckoutRefused::PLAN_NOT_RUNNING);
        }
        $subscriptionId = Cast::int($sub->id);
        $now = self::state($subscriptionId);
        // the plan, its price, set in force and what waits are still those read first and locked
        if ($subscriptionId !== $running['id'] || $now === null || $now['state'] !== $running['state']) {
            throw new CheckoutRefused(CheckoutRefused::PLAN_CHANGED);
        }
        if (! $now['in_period']) {
            throw new CheckoutRefused(CheckoutRefused::PLAN_NOT_RUNNING);
        }
        // the next period paid already: the roll applies it as paid, on what it was priced from
        if (RenewalCheckouts::nextPaid($subscriptionId)) {
            throw new CheckoutRefused(CheckoutRefused::RENEWAL_PAID);
        }

        $target = self::target(OpenCheckout::pricedUnder($quote(), $locked), $custom);
        $held = $running['set'] === null ? null : SchedulePlanChange::setFeatures($running['set']);
        if ($held !== null) {
            ksort($held);
        }
        if ($target['item'] === $running['item'] && ($target['lines'] === null || self::features($target['lines']) === $held)) {
            throw new CheckoutRefused(CheckoutRefused::NO_CHANGE);
        }

        $locks->counted($subscriptionId);
        $waiting = $locks->waitingCheckoutsOf($subscriptionId);

        // what waits for the next period, kept unless it no longer fits the plan now running
        $nextItem = $running['next_item'];
        $nextCycle = $running['next_cycle'];
        if ($nextItem !== null && $nextItem === $target['item'] && $target['lines'] === null) {
            $nextItem = null;
        }
        if ($nextItem === null && $nextCycle === 'yearly' && ($target['lines'] !== null
            || HeldPeriod::readyPrice($target['item'], $target['price'], CarbonImmutable::parse($running['end'])->utc())->yearly_months === null)) {
            $nextCycle = null;
        }
        $moved = DB::update(<<<'SQL'
            update subscriptions set item_id = ?, price_id = ?, next_item_id = ?, next_cycle = ?, updated_at = now()
            where id = ? and status = 'active'
            SQL, [$target['item'], $target['price'], $nextItem, $nextCycle, $subscriptionId]);
        if ($moved !== 1) {
            throw new LogicException('An active plan held for update is moved by this update.');
        }

        // the set in force gives way; on the custom plan a set written by staff takes over now
        $locks->sets();
        $retired = DB::selectOne(<<<'SQL'
            update subscription_item_sets set state = 'retired', updated_at = now()
            where subscription_id = ? and state = 'current'
            returning id
            SQL, [$subscriptionId]);
        $setId = $target['lines'] === null ? null : self::holdNow($subscriptionId, $target['ai'], $target['lines']);

        // a plan change waiting for payment was priced from the plan this replaces; a renewal order that no
        // longer pays for the next period as it now stands, or that was priced for what waited and is now
        // cleared (stillFits() compares no price row), is opened again by the next renewal pass
        $nextCleared = $nextItem !== $running['next_item'] || $nextCycle !== $running['next_cycle']
            ? ['item' => $nextItem !== $running['next_item'] ? $running['next_item'] : null, 'cycle' => $nextCycle !== $running['next_cycle'] ? $running['next_cycle'] : null]
            : null;
        $dropped = [];
        foreach ($waiting as $checkout) {
            if (in_array($checkout->purpose, ['upgrade', 'addon'], true)
                || ($checkout->purpose === 'renew' && ($nextCleared !== null || ! RenewalCheckouts::stillFits(Cast::int($checkout->id), $subscriptionId)))) {
                CheckoutCancellation::cancel($locks, $actor, $checkout, null, 'billing.checkout.replaced');
                $dropped[] = Cast::string($checkout->ulid);
            }
        }
        // the sets checked now, not at the commit
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

        $planId = DB::table('billing_items')->where('id', $target['item'])->value('plan_id');
        if (! is_numeric($planId)) {
            throw new LogicException('A plan subscription\'s item names the plan it puts the website on.');
        }
        $locks->site($site['id']);
        $this->sitePlans->handle($site['id'], (int) $planId, $reason, Cast::int($actor->getKey()));
        $moving = clone $sub;
        $moving->kind = 'plan';
        $moving->item_id = $target['item'];
        $moving->price_id = $target['price'];
        $kept = $this->composition->applyInTenancy($locks, $moving)['kept'];

        Catalog::audit($actor, 'billing.subscription.changed_now', [
            'subscription' => Cast::string($sub->ulid), 'site' => $site['id'], 'reason' => $reason,
            'from' => ['item' => $running['item'], 'price' => $running['price'], 'set' => $running['set']],
            'to' => ['item' => $target['item'], 'price' => $target['price'], 'set' => $setId],
            'cycle' => $running['cycle'], 'set_retired' => is_object($retired) ? Cast::int($retired->id ?? null) : null,
            'next_cleared' => $nextCleared, 'checkouts_cancelled' => $dropped, 'values_kept' => $kept,
        ]);

        return ['result' => ['item' => $target['item'], 'price' => $target['price'], 'set' => $setId, 'checkouts_cancelled' => $dropped, 'kept' => $kept],
            'dropped' => $dropped];
    }

    /**
     * How the target is priced, again under the item locks: a ready plan at the running cycle; features as
     * the custom plan holds them (a held feature keeping its price row, the commitment's step while it runs)
     * or, from a ready plan, as quoted today at the running cycle (a yearly one: a ready plan only).
     *
     * @param  array{id: int, item: int, code: string, custom: bool, cycle: string, price: int|null, set: int|null, commitment: int|null, next_item: int|null, next_code: string|null, next_cycle: string|null, end: string, state: string}  $running
     * @param  array{plan?: string, features?: array<array-key, mixed>}  $to
     * @return Closure(): Quote
     */
    private function quote(array $running, array $to, string $locale): Closure
    {
        if (isset($to['features'])) {
            $features = $to['features'];
            if ($running['custom'] && $running['set'] !== null) {
                $held = SchedulePlanChange::heldRows($running['set']);

                return fn (): Quote => $this->plans->held($features, $held, $running['commitment'], $locale);
            }

            return fn (): Quote => $this->plans->composition($features, null, $running['cycle'], $locale);
        }
        if (isset($to['plan'])) {
            $planCode = $to['plan'];

            return fn (): Quote => $this->plans->plan($planCode, $running['cycle'], $locale, byStaff: true);
        }

        throw new QuoteRefused(QuoteRefused::INVALID, ['field' => 'to']);
    }

    /**
     * What the plan becomes: a ready plan's item and price row, or the custom plan with its lines (in
     * ascending item id) and AI allowance.
     *
     * @return array{item: int, price: int|null, lines: list<QuoteLine>|null, ai: array{words: int, images: int}}
     */
    private static function target(Quote $quote, ?stdClass $custom): array
    {
        $exact = OpenCheckout::exactPlan($quote);
        if ($quote->composition === null || $exact !== null) {
            return ['item' => $quote->lines[0]->itemId, 'price' => $quote->lines[0]->priceId ?? throw new LogicException('A ready plan is quoted at its price row.'),
                'lines' => null, 'ai' => ['words' => 0, 'images' => 0]];
        }
        $item = Cast::int(($custom ?? throw new CheckoutRefused(CheckoutRefused::CUSTOM_PLAN_MISSING))->id);
        $ai = is_array($quote->composition['ai'] ?? null) ? $quote->composition['ai'] : [];
        $lines = $quote->lines;
        usort($lines, static fn (QuoteLine $a, QuoteLine $b): int => $a->itemId <=> $b->itemId);

        return ['item' => $item, 'price' => null, 'lines' => $lines, 'ai' => ['words' => Cast::int($ai['words'] ?? null), 'images' => Cast::int($ai['images'] ?? null)]];
    }

    /**
     * Lower-case feature code → quantity, sorted, as SchedulePlanChange::setFeatures() reads a set.
     *
     * @param  list<QuoteLine>  $lines
     * @return array<string, int>
     */
    private static function features(array $lines): array
    {
        $features = [];
        foreach ($lines as $line) {
            $features[mb_strtolower($line->line->itemCode)] = $line->line->quantity;
        }
        ksort($features);

        return $features;
    }

    /**
     * The set in force of subscription $subscriptionId, written now by staff with $lines; its id.
     *
     * @param  array{words: int, images: int}  $ai
     * @param  list<QuoteLine>  $lines
     */
    private static function holdNow(int $subscriptionId, array $ai, array $lines): int
    {
        $row = DB::selectOne(<<<'SQL'
            insert into subscription_item_sets (subscription_id, state, reason, ai_words, ai_images, current_from)
            values (?, 'current', 'manual', ?, ?, now())
            returning id
            SQL, [$subscriptionId, $ai['words'], $ai['images']]);
        $setId = Cast::int(is_object($row) ? ($row->id ?? null) : null);

        DB::table('subscription_items')->insert(array_map(static fn (QuoteLine $l): array => [
            'subscription_id' => $subscriptionId, 'set_id' => $setId, 'feature_item_id' => $l->itemId, 'qty' => $l->line->quantity,
            'price_id' => $l->priceId, 'unit_price_vnd' => $l->line->unitPriceVnd, 'discount_vnd' => $l->line->discountVnd,
            'tier_saving_vnd' => $l->tierSavingVnd, 'net_vnd' => $l->line->netVnd, 'tax_code' => $l->line->taxCode->value,
            'vat_rate_bp' => $l->line->vatRateBp,
        ], $lines));

        return $setId;
    }

    /**
     * The website's running plan, read before the transaction to tell what to lock and price; its state is
     * read again under the lock (its period too: one over by then is refused there).
     *
     * @return array{id: int, item: int, code: string, custom: bool, cycle: string, price: int|null, set: int|null, commitment: int|null, next_item: int|null, next_code: string|null, next_cycle: string|null, end: string, state: string}
     *
     * @throws CheckoutRefused plan_not_running
     */
    private static function running(int $siteId): array
    {
        $row = DB::selectOne(<<<'SQL'
            select s.id, s.status, n.code as next_code
            from subscriptions s left join billing_items n on n.id = s.next_item_id
            where s.site_id = ? and s.kind = 'plan' and s.status in ('pending', 'active', 'past_due')
            SQL, [$siteId]);
        $state = $row instanceof stdClass && $row->status === 'active' ? self::state(Cast::int($row->id)) : null;
        if ($state === null) {
            throw new CheckoutRefused(CheckoutRefused::PLAN_NOT_RUNNING);
        }
        unset($state['in_period']);

        return $state + ['next_code' => $row->next_code === null ? null : Cast::string($row->next_code)];
    }

    /**
     * Subscription $id as this change reads it; `state` is what must not move between the first read and
     * the lock. The commitment counts on the custom plan while it runs (a ready plan's price takes none).
     *
     * @return array{id: int, item: int, code: string, custom: bool, cycle: string, price: int|null, set: int|null, commitment: int|null, next_item: int|null, next_cycle: string|null, end: string, state: string, in_period: bool}|null
     */
    private static function state(int $id): ?array
    {
        $row = DB::selectOne(<<<'SQL'
            select s.id, s.item_id, i.code, i.is_composition, s.cycle, s.price_id, s.next_item_id, s.next_cycle,
                s.current_period_end::text as period_end, (s.current_period_end > now()) as in_period,
                case when i.is_composition and s.commitment_ends_at > now() then s.commitment_months end as commitment,
                st.id as set_id, nx.id as next_set_id
            from subscriptions s
            join billing_items i on i.id = s.item_id
            left join subscription_item_sets st on st.subscription_id = s.id and st.state = 'current'
            left join subscription_item_sets nx on nx.subscription_id = s.id and nx.state = 'next'
            where s.id = ?
            SQL, [$id]);
        if (! $row instanceof stdClass) {
            return null;
        }
        $state = (string) json_encode([$row->item_id, $row->cycle, $row->price_id, $row->set_id, $row->next_item_id, $row->next_cycle, $row->next_set_id,
            $row->commitment, $row->period_end]);

        return ['id' => Cast::int($row->id), 'item' => Cast::int($row->item_id), 'code' => Cast::string($row->code), 'custom' => Cast::bool($row->is_composition),
            'cycle' => Cast::string($row->cycle), 'price' => $row->price_id === null ? null : Cast::int($row->price_id),
            'set' => $row->set_id === null ? null : Cast::int($row->set_id), 'commitment' => $row->commitment === null ? null : Cast::int($row->commitment),
            'next_item' => $row->next_item_id === null ? null : Cast::int($row->next_item_id), 'next_cycle' => $row->next_cycle === null ? null : Cast::string($row->next_cycle),
            'end' => Cast::string($row->period_end), 'state' => $state, 'in_period' => Cast::bool($row->in_period)];
    }
}
