<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Billing\Exceptions\NoYearlyFigure;
use App\Modules\Billing\Exceptions\QuoteRefused;
use App\Modules\Billing\Support\BillingAccess;
use App\Modules\Billing\Support\BillingLocks;
use App\Modules\Billing\Support\Catalog;
use App\Modules\Billing\Support\CustomPlan;
use App\Modules\Billing\Support\CustomPlanOffer;
use App\Modules\Billing\Support\HeldPeriod;
use App\Modules\Billing\Support\PriceTiers;
use App\Modules\Billing\Support\Quote;
use App\Modules\Billing\Support\QuoteLine;
use App\Modules\Billing\Support\RenewalCheckouts;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Contracts\BillingGateway;
use App\Modules\Shared\Support\Cast;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use stdClass;
use Throwable;

/**
 * What a website's running plan becomes from its next period (billing-pricing-spec §8.9, §12.10): a smaller
 * ready plan, fewer features of the custom plan, or the other cycle (monthly ↔ yearly), with no money now.
 * The renewal run applies it when the period ends (HeldPeriod::forNextPeriod is what it reads, and what
 * every call returns). The website keeps its content; what the next period no longer gives is hidden when
 * it starts, not now.
 *
 * Written on the subscription: next_item_id (the plan moved to; the custom plan for a composition) and
 * next_cycle (the cycle moved to); a composition is a `next` set (reason `downgrade`, `manual` by staff)
 * whose features the custom plan holds now keep the price rows their lines hold (unit, tiers, tax), even
 * after a rise for new buyers, while the task-count step, the plans it may go through and the floor are
 * worked out again for what is left (QuoteSiteComposition::held; the commitment counts only while it still
 * runs when the next period starts). Never a price row: the renewal reads the price in force when the
 * period ends. A later change replaces a waiting one (its next set retired); choosing what runs now, or
 * cancel(), drops it. An upgrade or add-on paid later drops it too (ApplyPaidCheckout), and one may wait
 * for payment meanwhile.
 *
 * Who: as OpenCheckout (staff, or a member who may pay while checkout is switched on; never in a support
 * session). byHand(): staff only, with a reason, and none of the customer's limits (a bigger plan, a
 * commitment still running, a plan sold by quote only, features that do not work together). Locks (BillingLocks): the running item, the one waiting, the target's items
 * (and the custom plan, and the plan a composition is priced through), ascending; then the subscription,
 * read again: anything moved since the first read → plan_changed. Audit `billing.subscription.next_set`.
 *
 * A downgrade is judged, under the locks, by what the renewal will charge: the next period as written
 * (HeldPeriod::forNextPeriod, at the cycle moved to) must cost strictly less before tax per month than the
 * next period of what runs now, at its own cycle, with nothing waiting (a yearly period is 12 months; one
 * whose price row then has no yearly figure is judged monthly). A change of cycle alone is no downgrade
 * and is not judged. Every call returns the next period as written; null when it is the running plan as
 * it is and cannot be priced yet (a yearly plan whose row has no yearly figure: the renewal run decides).
 *
 * Refused (CheckoutRefused): plan_not_running (not active in a paid period), plan_changed, not_a_downgrade
 * (a next period costing no less a month than the one held, or, custom plan to custom plan, a composition that is
 * not the held one with fewer features), committed (a commitment running past this period, unless only
 * the cycle changes; a paid move up keeps it), reason_required (byHand); QuoteRefused for what the catalog
 * does not sell (a yearly custom plan, a ready plan whose price row in force when the period ends has no
 * yearly figure, one not on sale) and, but by hand, for features added that do not work together or are taken more
 * often than adds anything (CustomPlanOffer::assertFits()).
 *
 * The next period's renewal order, when one waits (open, or expired and payable late: OpenRenewal), prices
 * what this changes: it is cancelled in the same transaction, after the subscription, the gateway told after
 * the commit, and the next renewal pass opens it again at what is now asked. Once that period is paid,
 * nothing changes: renewal_paid.
 */
final readonly class SchedulePlanChange
{
    public function __construct(
        private OpenCheckout $checkouts,
        private QuoteSiteComposition $plans,
        private SupportSession $support,
        private BillingAccess $access,
        private BillingGateway $gateway,
    ) {}

    /**
     * The ready plan $planCode from the next period, at $cycle (the running one when null). The running
     * plan at its own cycle is the same as cancel().
     *
     * @throws AuthorizationException
     * @throws CheckoutRefused
     * @throws QuoteRefused
     */
    public function plan(User $actor, string $siteUlid, string $planCode, ?string $cycle = null, string $locale = 'vi'): ?HeldPeriod
    {
        return $this->schedule($actor, $this->checkouts->authorizedSite($actor, $siteUlid), ['plan' => $planCode, 'cycle' => $cycle], null, $locale);
    }

    /**
     * The custom plan of $features (item code → quantity) from the next period, monthly.
     *
     * @param  array<array-key, mixed>  $features
     *
     * @throws AuthorizationException
     * @throws CheckoutRefused
     * @throws QuoteRefused
     */
    public function composition(User $actor, string $siteUlid, array $features, string $locale = 'vi'): ?HeldPeriod
    {
        return $this->schedule($actor, $this->checkouts->authorizedSite($actor, $siteUlid), ['features' => $features], null, $locale);
    }

    /**
     * The next period as the running one: a change waiting for it is dropped (none waiting: nothing changes,
     * nothing is refused).
     *
     * @throws AuthorizationException
     * @throws CheckoutRefused
     */
    public function cancel(User $actor, string $siteUlid, string $locale = 'vi'): ?HeldPeriod
    {
        return $this->schedule($actor, $this->checkouts->authorizedSite($actor, $siteUlid), [], null, $locale);
    }

    /**
     * Staff (`platform.billing.manage`, never in a support session) setting the next period by hand for
     * $reason: $to is ['plan' => code, 'cycle' => ?cycle], ['features' => [code => qty]] or [] (as running).
     *
     * @param  array{plan?: string, cycle?: string|null, features?: array<array-key, mixed>}  $to
     *
     * @throws AuthorizationException
     * @throws CheckoutRefused
     * @throws QuoteRefused
     */
    public function byHand(User $actor, string $siteUlid, array $to, string $reason, string $locale = 'vi'): ?HeldPeriod
    {
        $this->support->forbid();
        $this->access->authorize($actor);
        try {
            $reason = ConfirmPayment::note($reason);
        } catch (InvalidArgumentException) {
            $reason = null;
        }

        return $this->schedule($actor, $this->checkouts->authorizedSite($actor, $siteUlid), $to,
            $reason ?? throw new CheckoutRefused(CheckoutRefused::REASON_REQUIRED), $locale);
    }

    /**
     * @param  array{id: int, tenant: int}  $site
     * @param  array{plan?: string, cycle?: string|null, features?: array<array-key, mixed>}  $to
     * @param  string|null  $reason  staff's, by hand; null for the customer
     */
    private function schedule(User $actor, array $site, array $to, ?string $reason, string $locale): ?HeldPeriod
    {
        $running = self::running($site['id']);
        $custom = CustomPlan::item();
        $codes = [$running['code']];
        if ($running['next_code'] !== null) {
            $codes[] = $running['next_code'];
        }
        $quote = null;
        if (isset($to['features'])) {
            $features = $to['features'];
            // what the custom plan holds keeps its price rows; its commitment counts while it runs then
            $held = $running['custom'] && $running['set'] !== null ? self::heldRows($running['set']) : [];
            $commitment = $running['custom'] && $running['committed'] ? $running['commitment'] : null;
            $holds = $running['custom'] && $running['set'] !== null ? self::setFeatures($running['set']) : [];
            $quote = function () use ($features, $held, $holds, $commitment, $reason, $locale): Quote {
                $quote = $this->plans->held($features, $held, $commitment, $locale);
                if ($reason === null) {
                    CustomPlanOffer::read($locale)->assertFits($features, $holds);
                }

                return $quote;
            };
        } elseif (isset($to['plan']) && mb_strtolower($to['plan']) !== mb_strtolower($running['code'])) {
            $planCode = $to['plan'];
            $quote = fn (): Quote => $this->plans->plan($planCode, 'monthly', $locale, byStaff: $reason !== null);
        }
        if ($quote !== null) {
            $first = $quote();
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
        }

        /** @var array{0: HeldPeriod|null, 1: list<string>} $done */
        $done = BillingLocks::run(function (BillingLocks $locks) use ($actor, $site, $to, $reason, $locale, $running, $custom, $codes, $quote): array {
            $locked = $locks->itemsByCode($codes);
            $sub = $locks->sitePlanSubscription($site['id']);
            if ($sub === null || $sub->status !== 'active') {
                throw new CheckoutRefused(CheckoutRefused::PLAN_NOT_RUNNING);
            }
            $now = self::state(Cast::int($sub->id));
            // the plan, its cycle, its set in force and what waits are still those read first and locked
            if ($now === null || $now['state'] !== $running['state']) {
                throw new CheckoutRefused(CheckoutRefused::PLAN_CHANGED);
            }
            if (! $now['in_period']) {
                throw new CheckoutRefused(CheckoutRefused::PLAN_NOT_RUNNING);
            }
            $target = $this->target($running, $to, $quote === null ? null : OpenCheckout::pricedUnder($quote(), $locked), $custom, $reason === null);
            $subscriptionId = Cast::int($sub->id);
            // the running plan, at a cycle: a change of cycle alone is no downgrade
            $same = $target['item'] === $running['item'] && $target['lines'] === null;
            $asRunning = $same && $target['cycle'] === $running['cycle'];
            if ($asRunning && $running['next_item'] === null && $running['next_cycle'] === null) {
                return [self::asRunning($subscriptionId, $locale), []];
            }

            $locks->counted($subscriptionId);
            // the renewal orders waiting price the next period this changes: cancelled (the gateway told after
            // the commit), the next renewal pass opens it again at what is now asked
            $renewals = RenewalCheckouts::drop($locks, $actor, $subscriptionId, 'billing.checkout.replaced');
            $locks->sets();
            $retired = DB::selectOne(<<<'SQL'
                update subscription_item_sets set state = 'retired', updated_at = now()
                where subscription_id = ? and state = 'next'
                returning id
                SQL, [$subscriptionId]);
            // what the renewal would charge with nothing waiting, to judge a downgrade by (staff by hand: none)
            $held = null;
            if ($reason === null && ! $same) {
                DB::update('update subscriptions set next_item_id = null, next_cycle = null, updated_at = now() where id = ?', [$subscriptionId]);
                $held = self::held($subscriptionId, $locale);
            }
            DB::update('update subscriptions set next_item_id = ?, next_cycle = ?, updated_at = now() where id = ?', [
                $same ? null : $target['item'],
                $target['cycle'] === $running['cycle'] ? null : $target['cycle'],
                $subscriptionId,
            ]);
            $set = $target['lines'] === null ? null : self::holdNext($subscriptionId, $reason === null ? 'downgrade' : 'manual', $target['ai'], $target['lines']);
            DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
            $next = $asRunning ? self::asRunning($subscriptionId, $locale) : self::next($subscriptionId, $locale);
            // per month across cycles (a year is 12 months), in integers: strictly less
            if ($held !== null && $next->totals['net'] * self::months($held->cycle) >= $held->totals['net'] * self::months($next->cycle)) {
                throw new CheckoutRefused(CheckoutRefused::NOT_A_DOWNGRADE);
            }

            Catalog::audit($actor, 'billing.subscription.next_set', [
                'subscription' => Cast::string($sub->ulid), 'site' => $site['id'],
                'from' => ['item' => $running['item'], 'cycle' => $running['cycle']],
                'next' => ['item' => $target['item'], 'cycle' => $target['cycle'], 'set' => $set],
                'replaced' => $running['next_item'] === null && $running['next_cycle'] === null ? null
                    : ['item' => $running['next_item'], 'cycle' => $running['next_cycle'], 'set' => is_object($retired) ? Cast::int($retired->id ?? null) : null],
                'reason' => $reason, 'renewals_cancelled' => $renewals,
            ]);

            return [$next, $renewals];
        });
        foreach ($done[1] as $ulid) {
            try {
                $this->gateway->cancelCheckout($ulid);
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $done[0];
    }

    /** The months a period of $cycle lasts: a year is 12 (its price, yearly_months × the monthly one, is paid for 12). */
    private static function months(string $cycle): int
    {
        return $cycle === 'yearly' ? 12 : 1;
    }

    /**
     * The next period of what runs now, with nothing waiting, to judge a downgrade by: at its own cycle, or,
     * a yearly plan whose price row in force when the period ends has no yearly figure, monthly (judged per
     * month), never refused. Under the locks, with next_item_id and next_cycle cleared; its next_cycle is
     * written again after.
     */
    private static function held(int $subscriptionId, string $locale): HeldPeriod
    {
        try {
            return HeldPeriod::forNextPeriod($subscriptionId, $locale);
        } catch (NoYearlyFigure) {
            DB::update("update subscriptions set next_cycle = 'monthly', updated_at = now() where id = ?", [$subscriptionId]);

            return HeldPeriod::forNextPeriod($subscriptionId, $locale);
        }
    }

    /**
     * The next period as the running one, nothing waiting: null when it cannot be priced yet (a yearly plan
     * whose price row in force when the period ends has no yearly figure; the renewal run decides), never
     * refused.
     */
    private static function asRunning(int $subscriptionId, string $locale): ?HeldPeriod
    {
        try {
            return HeldPeriod::forNextPeriod($subscriptionId, $locale);
        } catch (NoYearlyFigure) {
            return null;
        }
    }

    /**
     * The next period of subscription $subscriptionId as the renewal run reads it; a yearly figure missing
     * from the price row in force when the period ends is the yearly cycle not offered, never an error.
     *
     * @throws QuoteRefused yearly_not_offered
     */
    private static function next(int $subscriptionId, string $locale): HeldPeriod
    {
        try {
            return HeldPeriod::forNextPeriod($subscriptionId, $locale);
        } catch (NoYearlyFigure $e) {
            $code = DB::table('billing_item_prices as p')->join('billing_items as i', 'i.id', '=', 'p.item_id')->where('p.id', $e->priceId)->value('i.code');

            throw new QuoteRefused(QuoteRefused::YEARLY_NOT_OFFERED, ['items' => [Cast::string($code)]]);
        }
    }

    /**
     * What the next period is on, under the locks: its item and cycle, and for the custom plan its lines and
     * AI allowance. The customer's limits ($limits) hold unless staff set it by hand.
     *
     * @param  array{id: int, item: int, code: string, cycle: string, custom: bool, price: int|null, end: string, set: int|null, committed: bool}  $running
     * @param  array{plan?: string, cycle?: string|null, features?: array<array-key, mixed>}  $to
     * @return array{item: int, cycle: string, lines: list<QuoteLine>|null, ai: array{words: int, images: int}}
     */
    private function target(array $running, array $to, ?Quote $quote, ?stdClass $custom, bool $limits): array
    {
        $cycle = isset($to['features']) ? 'monthly' : ($to['cycle'] ?? $running['cycle']);
        if ($cycle !== 'monthly' && $cycle !== 'yearly') {
            throw new QuoteRefused(QuoteRefused::INVALID, ['field' => 'cycle']);
        }
        $none = ['words' => 0, 'images' => 0];
        if ($quote === null) {
            // the running plan, at a cycle: a yearly one needs the yearly figure of the row it renews at (the
            // custom plan has no row: monthly only)
            if ($cycle === 'yearly' && $cycle !== $running['cycle']) {
                self::sellsYearly($running['custom'] ? null : $running['item'], $running['price'], $running['end'], $running['code']);
            }

            return ['item' => $running['item'], 'cycle' => $cycle, 'lines' => null, 'ai' => $none];
        }

        $exact = OpenCheckout::exactPlan($quote);
        $composed = $quote->composition !== null && $exact === null;
        $item = $composed ? Cast::int(($custom ?? throw new CheckoutRefused(CheckoutRefused::CUSTOM_PLAN_MISSING))->id) : $quote->lines[0]->itemId;
        if ($item === $running['item'] && ! $composed) {
            // the ready plan running, asked as a composition: as running
            return $this->target($running, [], null, $custom, $limits);
        }
        if ($cycle === 'yearly') {
            // the yearly figure of its row in force when the period ends (a composition is monthly only)
            self::sellsYearly($composed ? null : $item, null, $running['end'], $quote->lines[0]->line->itemCode);
        }
        if ($limits) {
            if ($running['committed']) {
                throw new CheckoutRefused(CheckoutRefused::COMMITTED);
            }
            // custom plan to custom plan: fewer features too (what it costs is judged once written)
            if ($composed && $running['custom'] && ! self::fewer(self::setFeatures(Cast::int($running['set'])), $quote)) {
                throw new CheckoutRefused(CheckoutRefused::NOT_A_DOWNGRADE);
            }
        }
        if (! $composed) {
            return ['item' => $item, 'cycle' => $cycle, 'lines' => null, 'ai' => $none];
        }
        $ai = is_array($quote->composition['ai'] ?? null) ? $quote->composition['ai'] : [];
        $lines = $quote->lines;
        usort($lines, static fn (QuoteLine $a, QuoteLine $b): int => $a->itemId <=> $b->itemId);

        return ['item' => $item, 'cycle' => 'monthly', 'lines' => $lines, 'ai' => ['words' => Cast::int($ai['words'] ?? null), 'images' => Cast::int($ai['images'] ?? null)]];
    }

    /**
     * Whether the composition $quote holds fewer features than $held (code → quantity): none added, none
     * raised, at least one dropped or lowered.
     *
     * @param  array<string, int>  $held
     */
    private static function fewer(array $held, Quote $quote): bool
    {
        $asked = [];
        foreach ($quote->lines as $line) {
            $asked[mb_strtolower($line->line->itemCode)] = $line->line->quantity;
        }
        foreach ($asked as $code => $qty) {
            if ($qty > ($held[$code] ?? 0)) {
                return false;
            }
        }

        // each asked no more than held: fewer in all is fewer of one
        return array_sum($asked) < array_sum($held);
    }

    /**
     * The website's running plan, read before the transaction to tell what to lock; its state is read again
     * under the lock.
     *
     * @return array{id: int, item: int, code: string, cycle: string, custom: bool, price: int|null, end: string, set: int|null, committed: bool, commitment: int|null, next_item: int|null, next_code: string|null, next_cycle: string|null, state: string}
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
        if ($state === null || ! $state['in_period']) {
            throw new CheckoutRefused(CheckoutRefused::PLAN_NOT_RUNNING);
        }

        return $state + ['next_code' => $row->next_code === null ? null : Cast::string($row->next_code)];
    }

    /**
     * Subscription $id as a change from the next period reads it; `state` is what must not move between
     * the first read and the lock.
     *
     * @return array{id: int, item: int, code: string, cycle: string, custom: bool, price: int|null, end: string, set: int|null, committed: bool, commitment: int|null, next_item: int|null, next_cycle: string|null, state: string, in_period: bool}|null
     */
    private static function state(int $id): ?array
    {
        $row = DB::selectOne(<<<'SQL'
            select s.id, s.item_id, i.code, i.is_composition, s.cycle, s.price_id, s.next_item_id, s.next_cycle,
                s.current_period_end::text as period_end, (s.current_period_end > now()) as in_period,
                coalesce(s.commitment_ends_at > s.current_period_end, false) as committed, s.commitment_months,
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
            $row->committed, $row->commitment_months, $row->period_end]);

        return ['id' => Cast::int($row->id), 'item' => Cast::int($row->item_id), 'code' => Cast::string($row->code), 'cycle' => Cast::string($row->cycle),
            'custom' => Cast::bool($row->is_composition), 'price' => $row->price_id === null ? null : Cast::int($row->price_id), 'end' => Cast::string($row->period_end),
            'set' => $row->set_id === null ? null : Cast::int($row->set_id), 'committed' => Cast::bool($row->committed),
            'commitment' => $row->commitment_months === null ? null : Cast::int($row->commitment_months),
            'next_item' => $row->next_item_id === null ? null : Cast::int($row->next_item_id), 'next_cycle' => $row->next_cycle === null ? null : Cast::string($row->next_cycle),
            'state' => $state, 'in_period' => Cast::bool($row->in_period)];
    }

    /**
     * Refused unless the ready plan $item is sold yearly at the row its next period is priced at, as
     * HeldPeriod reads it: staying on it, the held row $heldPriceId or a newer row for renewals in force at
     * $end; moving to it, its row in force at $end. A null $item (the custom plan) is monthly only.
     *
     * @throws QuoteRefused yearly_not_offered
     */
    private static function sellsYearly(?int $item, ?int $heldPriceId, string $end, string $code): void
    {
        if ($item === null || HeldPeriod::readyPrice($item, $heldPriceId, CarbonImmutable::parse($end)->utc())->yearly_months === null) {
            throw new QuoteRefused(QuoteRefused::YEARLY_NOT_OFFERED, ['items' => [$code]]);
        }
    }

    /**
     * The price rows set $setId's lines hold, as the catalog gives a feature's price: lower-case feature
     * code → its row (the line's unit and tax, the row's tiers). A staff change applied now
     * (ChangeSitePlanNow) keeps them the same way.
     *
     * @return array<string, array{id: int, vnd: int, yearly_months: int|null, tax_code: string, vat_rate_bp: int, tiers: list<array{from: int, vnd: int|null}>}>
     */
    public static function heldRows(int $setId): array
    {
        $lines = DB::select(<<<'SQL'
            select i.code, l.price_id, l.unit_price_vnd, l.tax_code, l.vat_rate_bp
            from subscription_items l join billing_items i on i.id = l.feature_item_id
            where l.set_id = ?
            SQL, [$setId]);
        $tiers = PriceTiers::of(array_values(array_map(static fn (mixed $l): int => Cast::int(((array) $l)['price_id']), $lines)));
        $rows = [];
        foreach ($lines as $line) {
            $r = (array) $line;
            $priceId = Cast::int($r['price_id']);
            $rows[mb_strtolower(Cast::string($r['code']))] = ['id' => $priceId, 'vnd' => Cast::int($r['unit_price_vnd']), 'yearly_months' => null,
                'tax_code' => Cast::string($r['tax_code']), 'vat_rate_bp' => Cast::int($r['vat_rate_bp']), 'tiers' => $tiers[$priceId] ?? []];
        }

        return $rows;
    }

    /**
     * What set $setId holds: feature item code (lower case) → quantity.
     *
     * @return array<string, int>
     */
    public static function setFeatures(int $setId): array
    {
        $features = [];
        foreach (DB::select('select i.code, l.qty from subscription_items l join billing_items i on i.id = l.feature_item_id where l.set_id = ?', [$setId]) as $row) {
            $r = (array) $row;
            $features[mb_strtolower(Cast::string($r['code']))] = Cast::int($r['qty']);
        }

        return $features;
    }

    /**
     * The next set of subscription $subscriptionId, written now with $lines (QuoteSiteComposition::held); its id.
     *
     * @param  array{words: int, images: int}  $ai
     * @param  list<QuoteLine>  $lines
     */
    private static function holdNext(int $subscriptionId, string $reason, array $ai, array $lines): int
    {
        $row = DB::selectOne(<<<'SQL'
            insert into subscription_item_sets (subscription_id, state, reason, ai_words, ai_images)
            values (?, 'next', ?, ?, ?)
            returning id
            SQL, [$subscriptionId, $reason, $ai['words'], $ai['images']]);
        $setId = Cast::int(is_object($row) ? ($row->id ?? null) : null);

        DB::table('subscription_items')->insert(array_map(static fn (QuoteLine $l): array => [
            'subscription_id' => $subscriptionId, 'set_id' => $setId, 'feature_item_id' => $l->itemId, 'qty' => $l->line->quantity,
            'price_id' => $l->priceId, 'unit_price_vnd' => $l->line->unitPriceVnd, 'discount_vnd' => $l->line->discountVnd,
            'tier_saving_vnd' => $l->tierSavingVnd, 'net_vnd' => $l->line->netVnd, 'tax_code' => $l->line->taxCode->value,
            'vat_rate_bp' => $l->line->vatRateBp,
        ], $lines));

        return $setId;
    }
}
