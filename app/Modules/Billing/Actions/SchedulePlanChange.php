<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Billing\Exceptions\QuoteRefused;
use App\Modules\Billing\Support\BillingAccess;
use App\Modules\Billing\Support\BillingLocks;
use App\Modules\Billing\Support\Catalog;
use App\Modules\Billing\Support\CustomPlan;
use App\Modules\Billing\Support\HeldPeriod;
use App\Modules\Billing\Support\Quote;
use App\Modules\Billing\Support\QuoteLine;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Support\Cast;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use stdClass;

/**
 * What a website's running plan becomes from its next period (billing-pricing-spec §8.9, §12.10): a smaller
 * ready plan, fewer features of the custom plan, or the other cycle (monthly ↔ yearly), with no money now.
 * The renewal run applies it when the period ends (HeldPeriod::forNextPeriod is what it reads, and what
 * every call returns). The website keeps its content; what the next period no longer gives is hidden when
 * it starts, not now.
 *
 * Written on the subscription: next_item_id (the plan moved to; the custom plan for a composition) and
 * next_cycle (the cycle moved to); a composition is a `next` set of today's quote of it (reason `downgrade`,
 * `manual` by staff). Never a price row: the renewal reads the price in force when the period ends. A later
 * change replaces a waiting one (its next set retired); choosing what runs now, or cancel(), drops it. An
 * upgrade or add-on paid later drops it too (ApplyPaidCheckout), and one may wait for payment meanwhile.
 *
 * Who: as OpenCheckout (staff, or a member who may pay while checkout is switched on; never in a support
 * session). byHand(): staff only, with a reason, and none of the customer's limits (a bigger plan, a
 * commitment still running). Locks (BillingLocks): the running item, the one waiting, the target's items
 * (and the custom plan, and the plan a composition is priced through), ascending; then the subscription,
 * read again: anything moved since the first read → plan_changed. Audit `billing.subscription.next_set`.
 *
 * Refused (CheckoutRefused): plan_not_running (not active in a paid period), plan_changed, not_a_downgrade
 * (another plan costing no less a month than the one held, or a composition that is not the held one with
 * fewer features), committed (a commitment running past this period, unless only the cycle changes),
 * reason_required (byHand); QuoteRefused for what the catalog does not sell (a yearly custom plan, a plan
 * with no yearly figure, one not on sale).
 */
final readonly class SchedulePlanChange
{
    public function __construct(
        private OpenCheckout $checkouts,
        private QuoteSiteComposition $plans,
        private SupportSession $support,
        private BillingAccess $access,
    ) {}

    /**
     * The ready plan $planCode from the next period, at $cycle (the running one when null). The running
     * plan at its own cycle is the same as cancel().
     *
     * @throws AuthorizationException
     * @throws CheckoutRefused
     * @throws QuoteRefused
     */
    public function plan(User $actor, string $siteUlid, string $planCode, ?string $cycle = null, string $locale = 'vi'): HeldPeriod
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
    public function composition(User $actor, string $siteUlid, array $features, string $locale = 'vi'): HeldPeriod
    {
        return $this->schedule($actor, $this->checkouts->authorizedSite($actor, $siteUlid), ['features' => $features], null, $locale);
    }

    /**
     * The next period as the running one: a change waiting for it is dropped (none waiting: nothing changes).
     *
     * @throws AuthorizationException
     * @throws CheckoutRefused
     */
    public function cancel(User $actor, string $siteUlid, string $locale = 'vi'): HeldPeriod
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
    public function byHand(User $actor, string $siteUlid, array $to, string $reason, string $locale = 'vi'): HeldPeriod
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
    private function schedule(User $actor, array $site, array $to, ?string $reason, string $locale): HeldPeriod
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
            $quote = fn (): Quote => $this->plans->composition($features, null, 'monthly', $locale);
        } elseif (isset($to['plan']) && mb_strtolower($to['plan']) !== mb_strtolower($running['code'])) {
            $planCode = $to['plan'];
            $quote = fn (): Quote => $this->plans->plan($planCode, 'monthly', $locale);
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

        return BillingLocks::run(function (BillingLocks $locks) use ($actor, $site, $to, $reason, $locale, $running, $custom, $codes, $quote): HeldPeriod {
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
            $stays = $target['item'] === $running['item'] && $target['lines'] === null && $target['cycle'] === $running['cycle'];
            if ($stays && $running['next_item'] === null && $running['next_cycle'] === null) {
                return HeldPeriod::forNextPeriod($subscriptionId, $locale);
            }

            $locks->counted($subscriptionId);
            $locks->sets();
            $retired = DB::selectOne(<<<'SQL'
                update subscription_item_sets set state = 'retired', updated_at = now()
                where subscription_id = ? and state = 'next'
                returning id
                SQL, [$subscriptionId]);
            DB::update('update subscriptions set next_item_id = ?, next_cycle = ?, updated_at = now() where id = ?', [
                $target['item'] === $running['item'] && $target['lines'] === null ? null : $target['item'],
                $target['cycle'] === $running['cycle'] ? null : $target['cycle'],
                $subscriptionId,
            ]);
            $set = $target['lines'] === null ? null : self::holdNext($subscriptionId, $reason === null ? 'downgrade' : 'manual', $target['ai'], $target['lines']);
            DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

            Catalog::audit($actor, 'billing.subscription.next_set', [
                'subscription' => Cast::string($sub->ulid), 'site' => $site['id'],
                'from' => ['item' => $running['item'], 'cycle' => $running['cycle']],
                'next' => ['item' => $target['item'], 'cycle' => $target['cycle'], 'set' => $set],
                'replaced' => $running['next_item'] === null && $running['next_cycle'] === null ? null
                    : ['item' => $running['next_item'], 'cycle' => $running['next_cycle'], 'set' => is_object($retired) ? Cast::int($retired->id ?? null) : null],
                'reason' => $reason,
            ]);

            return HeldPeriod::forNextPeriod($subscriptionId, $locale);
        });
    }

    /**
     * What the next period is on, under the locks: its item and cycle, and for the custom plan its lines and
     * AI allowance. The customer's limits ($limits) hold unless staff set it by hand.
     *
     * @param  array{id: int, item: int, code: string, cycle: string, custom: bool, held_monthly: int, set: int|null, committed: bool}  $running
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
            // the running plan, at a cycle: a yearly one needs its price row's yearly figure (the custom plan
            // has no row: monthly only)
            if ($cycle === 'yearly' && $cycle !== $running['cycle'] && ! self::yearly($running['id'])) {
                throw new QuoteRefused(QuoteRefused::YEARLY_NOT_OFFERED, ['items' => [$running['code']]]);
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
            // its yearly figure, as the catalog offers it now
            $this->plans->plan($quote->lines[0]->line->itemCode, 'yearly');
        }
        if ($limits) {
            if ($running['committed']) {
                throw new CheckoutRefused(CheckoutRefused::COMMITTED);
            }
            $smaller = $composed && $running['custom']
                ? self::fewer(self::setFeatures(Cast::int($running['set'])), $quote)
                : $quote->totals['net'] < $running['held_monthly'];
            if (! $smaller) {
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
     * @return array{id: int, item: int, code: string, cycle: string, custom: bool, held_monthly: int, set: int|null, committed: bool, next_item: int|null, next_code: string|null, next_cycle: string|null, state: string}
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
     * @return array{id: int, item: int, code: string, cycle: string, custom: bool, held_monthly: int, set: int|null, committed: bool, next_item: int|null, next_cycle: string|null, state: string, in_period: bool}|null
     */
    private static function state(int $id): ?array
    {
        $row = DB::selectOne(<<<'SQL'
            select s.id, s.item_id, i.code, i.is_composition, s.cycle, s.price_id, s.next_item_id, s.next_cycle,
                (s.current_period_end > now()) as in_period,
                coalesce(s.commitment_ends_at > s.current_period_end, false) as committed,
                st.id as set_id, nx.id as next_set_id,
                coalesce(p.price_vnd, (select sum(l.net_vnd) from subscription_items l where l.set_id = st.id))::bigint as held_monthly
            from subscriptions s
            join billing_items i on i.id = s.item_id
            left join billing_item_prices p on p.id = s.price_id
            left join subscription_item_sets st on st.subscription_id = s.id and st.state = 'current'
            left join subscription_item_sets nx on nx.subscription_id = s.id and nx.state = 'next'
            where s.id = ?
            SQL, [$id]);
        if (! $row instanceof stdClass) {
            return null;
        }
        $state = (string) json_encode([$row->item_id, $row->cycle, $row->price_id, $row->set_id, $row->next_item_id, $row->next_cycle, $row->next_set_id, $row->committed]);

        return ['id' => Cast::int($row->id), 'item' => Cast::int($row->item_id), 'code' => Cast::string($row->code), 'cycle' => Cast::string($row->cycle),
            'custom' => Cast::bool($row->is_composition), 'held_monthly' => Cast::int($row->held_monthly ?? 0),
            'set' => $row->set_id === null ? null : Cast::int($row->set_id), 'committed' => Cast::bool($row->committed),
            'next_item' => $row->next_item_id === null ? null : Cast::int($row->next_item_id), 'next_cycle' => $row->next_cycle === null ? null : Cast::string($row->next_cycle),
            'state' => $state, 'in_period' => Cast::bool($row->in_period)];
    }

    /** Whether the ready plan subscription $id's price row has a yearly figure. */
    private static function yearly(int $id): bool
    {
        return DB::table('subscriptions as s')->join('billing_item_prices as p', 'p.id', '=', 's.price_id')
            ->where('s.id', $id)->whereNotNull('p.yearly_months')->exists();
    }

    /**
     * What set $setId holds: feature item code (lower case) → quantity.
     *
     * @return array<string, int>
     */
    private static function setFeatures(int $setId): array
    {
        $features = [];
        foreach (DB::select('select i.code, l.qty from subscription_items l join billing_items i on i.id = l.feature_item_id where l.set_id = ?', [$setId]) as $row) {
            $r = (array) $row;
            $features[mb_strtolower(Cast::string($r['code']))] = Cast::int($r['qty']);
        }

        return $features;
    }

    /**
     * The next set of subscription $subscriptionId, written now with $lines (today's quote of it); its id.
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
