<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Billing\Exceptions\QuoteRefused;
use App\Modules\Billing\Support\BillingLocks;
use App\Modules\Billing\Support\CheckoutCancellation;
use App\Modules\Billing\Support\CustomPlan;
use App\Modules\Billing\Support\CustomPlanOffer;
use App\Modules\Billing\Support\OpenedCheckout;
use App\Modules\Billing\Support\PriceTiers;
use App\Modules\Billing\Support\Proration;
use App\Modules\Billing\Support\Quote;
use App\Modules\Billing\Support\QuoteCatalog;
use App\Modules\Billing\Support\QuoteLine;
use App\Modules\Billing\Support\RenewalCheckouts;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Billing\CheckoutLine;
use App\Modules\Shared\Billing\TaxCode;
use App\Modules\Shared\Support\Cast;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use LogicException;
use stdClass;

/**
 * A plan change paid now, in the middle of the period (billing-pricing-spec §8.9, §12.8, §12.11): the
 * website's running plan moves up to a dearer ready plan or to a custom plan (purpose `upgrade`), or its
 * custom plan takes more features or more of one (purpose `addon`). Opened as a checkout through
 * OpenCheckout (who may, the gateway, one transaction, after the commit as for every checkout); nothing of
 * the plan changes until the checkout is paid (ApplyPaidCheckout moves the subscription and the website).
 *
 * The bill is one line, before tax: the new plan for the days left of the period, less what is left of the
 * plan it replaces (the credit, in the line's discount), so the line's net is the difference of the two
 * plans' amounts for one period times the days left over the period's days, rounded half up (Proration).
 * The days left are counted from the checkout's expiry, PAY_DAYS after it opens (or one day before the
 * period's end when that is sooner, so at least one day is billed), to the period's end, whole days rounded
 * down: a payment made in time never pays for a day the old plan ran, and one made later is not applied
 * (ConfirmPayment records it for staff). The tax is the new plan's, on that net. Both plans must be taxed
 * at one rate (two_tax_rates otherwise: a change across rates is for staff). The running cycle stays: a yearly ready plan moves to another ready
 * plan's yearly figure; a custom plan is paid monthly only (yearly_not_offered from the quote).
 *
 * What the running plan is worth a period: a ready plan's held price row (× its yearly months when yearly),
 * a custom plan's set in force (the sum of its lines' net). What the new one is worth: today's quote at the
 * running cycle (for a composition, with the custom plan's commitment while it runs; a ready plan's counts for
 * nothing). Moving to the custom plan, the composition waits as a set `staged` on this checkout (its lines are the quote's, one per feature at its
 * price row) and comes into force when the checkout is paid; cancelling the checkout retires it.
 *
 * An add-on (the custom plan given more) never reprices what the set in force holds: its features keep
 * their price rows and amounts, and only what is added is priced today, as today's quote of the new
 * composition less today's quote of the one held (so a price rise on a held feature is not billed before
 * the period it may apply to), never more than the added units' tiered amounts. What is held is sold
 * already: its quote today is neither raised to the price floor nor refused under it or the margin (a
 * cost risen since neither keeps the website from taking more nor makes what it adds cheaper), while the
 * new composition's quote keeps the raise and both checks. The staged set is the set in force with that added: a held feature keeps its line (a larger quantity adds its share to the line's
 * net, at the line's price row), a new one is at today's price row.
 *
 * Refused: a website whose plan is not active in a paid period (plan_not_running), its last day under way
 * (period_ending: the time to pay would be over before the order opens), a change that costs no more, or
 * an add-on that drops or lowers a feature (not_an_upgrade: a smaller plan waits for the next period), an add-on that adds
 * nothing, or a dearer move from a ready plan to a custom one that holds no more of anything than that plan's
 * composition (nothing_added: the same features, of a plan no longer sold, or fewer can come dearer than the
 * plan; its AI is not compared, and a plan with no composition stored holds nothing here), features added
 * that do not work together or are taken more often than adds anything (QuoteRefused, CustomPlanOffer::assertFits()), an open checkout of the subscription (open_exists; one expired, by its status or
 * its expiry time, is cancelled as replaced, and so is a renewal order, open or not: the next renewal pass
 * opens it again), the next period paid already (renewal_paid), and the running plan or its set in force
 * changing between the first read and its lock (plan_changed).
 *
 * The items are locked before the subscription, ascending (the plan asked for, its features, the custom
 * plan, the plan it is priced through, and the running plan's item), as the subscription's guard locks the
 * item it moves to when the payment is applied.
 */
final readonly class ChangeSitePlan
{
    /** How long a plan change can be paid, in days: its days left are counted from the end of that time. */
    public const int PAY_DAYS = 3;

    public function __construct(
        private OpenCheckout $checkouts,
        private QuoteSiteComposition $plans,
    ) {}

    /**
     * The website $siteUlid moved to the ready plan $planCode, at the running cycle.
     *
     * @throws AuthorizationException
     * @throws CheckoutRefused
     * @throws QuoteRefused
     */
    public function plan(User $actor, string $siteUlid, string $planCode, string $returnUrl, string $locale = 'vi'): OpenedCheckout
    {
        return $this->checkouts->change($actor, $siteUlid, function (array $site) use ($actor, $planCode, $locale): array {
            $running = self::running($site['id']);
            $quote = fn (): Quote => $this->plans->plan($planCode, $running['cycle'], $locale);

            return [[$planCode, $running['code']], $quote, self::change($actor, $site, $running, $locale, null)];
        }, $returnUrl, $locale);
    }

    /**
     * The website $siteUlid moved to the custom plan of $features (feature item code → quantity), or its
     * custom plan given more; a composition that is exactly a ready plan open for sale is that plan.
     *
     * @param  array<array-key, mixed>  $features
     *
     * @throws AuthorizationException
     * @throws CheckoutRefused
     * @throws QuoteRefused
     */
    public function composition(User $actor, string $siteUlid, array $features, string $returnUrl, string $locale = 'vi'): OpenedCheckout
    {
        return $this->checkouts->change($actor, $siteUlid, function (array $site) use ($actor, $features, $locale): array {
            $running = self::running($site['id']);
            $holds = $running['set'] === null ? [] : self::setFeatures($running['set']);
            // asked again under the locks, with the price
            $quote = function () use ($features, $holds, $running, $locale): Quote {
                $quote = $this->plans->composition($features, $running['commitment'], $running['cycle'], $locale);
                CustomPlanOffer::read($locale)->assertFits($features, $holds);

                return $quote;
            };
            $first = $quote();
            $custom = CustomPlan::item();
            if (OpenCheckout::exactPlan($first) === null && $custom === null) {
                throw new CheckoutRefused(CheckoutRefused::CUSTOM_PLAN_MISSING);
            }
            // an item code always has a dot, so it is never an integer key
            $codes = array_values(array_filter(array_keys($features), is_string(...)));
            $codes[] = $running['code'];
            if ($custom !== null) {
                $codes[] = Cast::string($custom->code);
            }
            $pricedAs = $first->composition['priced_as'] ?? null;
            if (is_string($pricedAs)) {
                $codes[] = $pricedAs;
            }
            // an add-on prices today what the set in force holds too: its features and the plan it is priced
            // through are locked with the rest. That part is sold already: quoted without the floor raise and the
            // floor and margin checks, which guard the new composition ($quote) only
            /** @var list<int> $locked the item ids locked, once they are */
            $locked = [];
            $heldToday = null;
            if ($running['set'] !== null && OpenCheckout::exactPlan($first) === null) {
                $quoteHeld = fn (): Quote => $this->plans->sold($holds, $running['commitment'], $running['cycle'], $locale);
                array_push($codes, ...array_keys($holds));
                $heldAs = $quoteHeld()->composition['priced_as'] ?? null;
                if (is_string($heldAs)) {
                    $codes[] = $heldAs;
                }
                $heldToday = static function () use (&$locked, $quoteHeld): Quote {
                    return OpenCheckout::pricedUnder($quoteHeld(), $locked);
                };
            }
            $price = static function (array $ids) use (&$locked, $quote): Quote {
                /** @var list<int> $ids */
                $locked = $ids;

                return OpenCheckout::pricedUnder($quote(), $ids);
            };

            return [$codes, $price, self::change($actor, $site, $running, $locale, $heldToday)];
        }, $returnUrl, $locale);
    }

    /**
     * The website's running plan, read before the transaction to tell what to lock and price; read again
     * under the lock (change()).
     *
     * @return array{id: int, item: int, code: string, cycle: string, commitment: int|null, set: int|null}
     *
     * @throws CheckoutRefused plan_not_running
     */
    private static function running(int $siteId): array
    {
        $row = DB::selectOne(<<<'SQL'
            select s.id, s.item_id, i.code, s.cycle, s.status,
                -- a ready plan's price takes no commitment: one kept from a custom plan moved up from gives
                -- what is quoted from it no discount (it still holds a move down back, SchedulePlanChange);
                -- nor does one that has ended
                case when i.is_composition and s.commitment_ends_at > now() then s.commitment_months end as commitment_months,
                (select st.id from subscription_item_sets st where st.subscription_id = s.id and st.state = 'current') as set_id
            from subscriptions s join billing_items i on i.id = s.item_id
            where s.site_id = ? and s.kind = 'plan' and s.status in ('pending', 'active', 'past_due')
            SQL, [$siteId]);
        if (! $row instanceof stdClass || $row->status !== 'active') {
            throw new CheckoutRefused(CheckoutRefused::PLAN_NOT_RUNNING);
        }

        return ['id' => Cast::int($row->id), 'item' => Cast::int($row->item_id), 'code' => Cast::string($row->code), 'cycle' => Cast::string($row->cycle),
            'commitment' => $row->commitment_months === null ? null : Cast::int($row->commitment_months),
            'set' => $row->set_id === null ? null : Cast::int($row->set_id)];
    }

    /**
     * What set $setId holds: feature item code → quantity.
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
     * The change, under the item locks and the subscription's: the subscription read again, its waiting
     * checkouts, what it holds, the bill, the set the change waits as and when its checkout expires.
     * $heldToday prices today, under the same locks, what the set in force holds (an add-on only).
     *
     * @param  array{id: int, tenant: int}  $site
     * @param  array{id: int, item: int, code: string, cycle: string, commitment: int|null, set: int|null}  $running
     * @param  (Closure(): Quote)|null  $heldToday
     * @return Closure(BillingLocks, Quote): array{purpose: string, subscription: int, cycle: string, replaced: list<string>, set: array{words: int, images: int, staged: list<QuoteLine>}|null, bill: Quote, expires_at: string}
     */
    private static function change(User $actor, array $site, array $running, string $locale, ?Closure $heldToday): Closure
    {
        return static function (BillingLocks $locks, Quote $quote) use ($actor, $site, $running, $locale, $heldToday): array {
            $sub = $locks->sitePlanSubscription($site['id']);
            if ($sub === null || $sub->status !== 'active') {
                throw new CheckoutRefused(CheckoutRefused::PLAN_NOT_RUNNING);
            }
            // the item locked was read before the transaction: it is still the one running, at that cycle
            if (Cast::int($sub->id) !== $running['id'] || Cast::int($sub->item_id) !== $running['item'] || $sub->cycle !== $running['cycle']) {
                throw new CheckoutRefused(CheckoutRefused::PLAN_CHANGED);
            }
            $subscriptionId = $running['id'];
            // the checkout can be paid until expires_at (PAY_DAYS, never past the usual time to pay nor one day
            // before the period's end, so at least one whole day is billed); the days are those from then to the
            // period's end
            $period = DB::selectOne(<<<'SQL'
                select p.period_start::text as period_start, p.period_end::text as period_end, p.expires_at::text as expires_at,
                    floor(extract(epoch from p.period_end - p.expires_at))::bigint as seconds_left,
                    round(extract(epoch from p.period_end - p.period_start))::bigint as seconds,
                    (p.period_end > now())::int as running, (p.expires_at > now())::int as payable
                from (
                    select current_period_start as period_start, current_period_end as period_end,
                        least(now() + make_interval(days => ?), now() + make_interval(days => ?), current_period_end - interval '1 day') as expires_at
                    from subscriptions where id = ?
                ) p
                SQL, [OpenCheckout::OPEN_DAYS, self::PAY_DAYS, $subscriptionId]);
            if (! $period instanceof stdClass || Cast::int($period->running) !== 1) {
                // its period is over: the renewal comes first
                throw new CheckoutRefused(CheckoutRefused::PLAN_NOT_RUNNING);
            }
            // in its last day the order would be over before it opens
            $days = Cast::int($period->payable) === 1 ? Proration::days(Cast::int($period->seconds_left), Cast::int($period->seconds)) : null;
            if ($days === null) {
                throw new CheckoutRefused(CheckoutRefused::PERIOD_ENDING);
            }

            $held = self::held($sub);
            // the set in force read before the transaction is still the one in force
            if ($held['set'] !== $running['set']) {
                throw new CheckoutRefused(CheckoutRefused::PLAN_CHANGED);
            }
            // a composition that is no ready plan; a ready plan's quote has no snapshot
            $custom = $quote->composition !== null && OpenCheckout::exactPlan($quote) === null;
            $target = $custom ? (CustomPlan::item() ?? throw new CheckoutRefused(CheckoutRefused::CUSTOM_PLAN_MISSING)) : null;
            $targetId = $target !== null ? Cast::int($target->id) : $quote->lines[0]->itemId;
            $targetCode = $target !== null ? Cast::string($target->code) : $quote->lines[0]->line->itemCode;
            $purpose = $custom && $held['set'] !== null ? 'addon' : 'upgrade';
            $newNet = $quote->totals['net'];
            $staged = $quote->lines;
            $added = null;
            if ($purpose === 'addon') {
                // priced first as a ready plan, now as a composition: the catalog moved meanwhile
                $heldQuote = ($heldToday ?? throw new QuoteRefused(QuoteRefused::CATALOG_CHANGING))();
                $added = self::addOn($held, $quote, $heldQuote);
                $newNet = $held['net'] + $added['vnd'];
                $staged = $added['lines'];
            }
            if ($newNet <= $held['net'] || ($targetId === $running['item'] && ! $custom)) {
                throw new CheckoutRefused(CheckoutRefused::NOT_AN_UPGRADE);
            }
            if ($custom && $purpose === 'upgrade' && ! self::holdsMore($quote, $running['item'])) {
                throw new CheckoutRefused(CheckoutRefused::NOTHING_ADDED);
            }
            $taxes = $held['taxes'];
            foreach ($custom ? $staged : $quote->lines as $line) {
                $taxes[$line->line->taxCode->value.':'.$line->line->vatRateBp] = [$line->line->taxCode, $line->line->vatRateBp];
            }
            if (count($taxes) !== 1) {
                throw new CheckoutRefused(CheckoutRefused::TWO_TAX_RATES);
            }
            [$tax, $rate] = array_values($taxes)[0];

            // one open checkout per subscription; an expired one (by its status, or its time to pay over) is
            // replaced, in its days of grace too: the customer chose this change, and a transfer for the old one
            // confirmed later waits for staff; so is a renewal order, open or not: it priced a next period
            // this change moves (the next renewal pass opens it again), unless that period is paid already
            $locks->counted($subscriptionId);
            if (RenewalCheckouts::nextPaid($subscriptionId)) {
                throw new CheckoutRefused(CheckoutRefused::RENEWAL_PAID);
            }
            $replaced = [];
            $waiting = $locks->waitingCheckoutsOf($subscriptionId);
            $live = $waiting === [] ? [] : array_map(static fn (mixed $id): int => Cast::int($id), DB::table('billing_checkouts')
                ->whereIn('id', array_map(static fn (stdClass $c): int => Cast::int($c->id), $waiting))
                ->where('status', 'open')->whereRaw('expires_at > now()')->pluck('id')->all());
            foreach ($waiting as $checkout) {
                if ($checkout->purpose !== 'renew' && in_array(Cast::int($checkout->id), $live, true)) {
                    throw new CheckoutRefused(CheckoutRefused::OPEN_EXISTS);
                }
                CheckoutCancellation::cancel($locks, $actor, $checkout, null, 'billing.checkout.replaced');
                $replaced[] = Cast::string($checkout->ulid);
            }

            $money = Proration::of($newNet, $held['net'], $days['left'], $days['total']);
            $label = __('billing.change.line', [
                'plan' => QuoteCatalog::labels([$targetId => $targetCode], $locale)[$targetId], 'left' => $days['left'], 'total' => $days['total'],
            ], $locale);
            $line = new QuoteLine(
                new CheckoutLine($targetCode, mb_substr(QuoteCatalog::tidy($label), 0, 200), 1, $money['unit'], $money['credit'], $money['net'], $tax, $rate),
                $targetId,
                $custom ? null : $quote->lines[0]->priceId,
            );
            $bill = new Quote([$line], $quote->pricingVersion, $quote->at, [
                'kind' => 'change',
                'from' => ['item' => $running['item'], 'code' => $running['code'], 'price' => $sub->price_id === null ? null : Cast::int($sub->price_id),
                    'set' => $held['set'], 'net_vnd' => $held['net']],
                'to' => ['item' => $targetId, 'code' => $targetCode, 'price' => $line->priceId, 'net_vnd' => $newNet],
                'added' => $added === null ? null : ['vnd' => $added['vnd'], 'quoted_vnd' => $added['quoted'], 'held_quoted_vnd' => $added['held_quoted']],
                'cycle' => $running['cycle'],
                'period' => ['start' => Cast::string($period->period_start), 'end' => Cast::string($period->period_end)],
                'expires_at' => Cast::string($period->expires_at),
                'days' => $days,
                'credit_vnd' => $money['credit'],
                'quote' => $quote->composition,
            ]);

            $set = null;
            if ($custom) {
                $ai = is_array($quote->composition['ai'] ?? null) ? $quote->composition['ai'] : [];
                usort($staged, static fn (QuoteLine $a, QuoteLine $b): int => $a->itemId <=> $b->itemId);
                $set = ['words' => Cast::int($ai['words'] ?? null), 'images' => Cast::int($ai['images'] ?? null), 'staged' => $staged];
            }

            return ['purpose' => $purpose, 'subscription' => $subscriptionId, 'cycle' => $running['cycle'], 'replaced' => $replaced, 'set' => $set,
                'bill' => $bill, 'expires_at' => Cast::string($period->expires_at)];
        };
    }

    /** Whether the custom plan $quote holds a feature, or more of one, that the composition of the ready plan $planItemId does not. */
    private static function holdsMore(Quote $quote, int $planItemId): bool
    {
        $plan = DB::table('billing_plan_items')->where('plan_item_id', $planItemId)->pluck('qty', 'feature_item_id');
        foreach ($quote->lines as $line) {
            if ($line->line->quantity > Cast::int($plan[$line->itemId] ?? 0)) {
                return true;
            }
        }

        return false;
    }

    /**
     * An add-on to the set in force $held, asked as the composition $quote (today's quote of it) and priced
     * against $heldQuote (today's quote of what $held holds): the added amount, a period's worth before tax,
     * and the staged set's lines. Every held feature keeps its line, its price row and its amount; what is
     * added (a new feature, or more of a held one) costs today's quote of the new composition less today's
     * of the one held, never more than the added units' tiered amounts (a new feature's at today's price
     * row, more of a held one's at the line's own row), shared over them in proportion to those amounts
     * (whole VND, the rest one each to the largest remainders, the earlier item on a tie).
     *
     * @param  array{net: int, set: int|null, lines: array<int, stdClass>}  $held
     * @return array{vnd: int, quoted: int, held_quoted: int, lines: list<QuoteLine>}
     *
     * @throws CheckoutRefused not_an_upgrade (a feature dropped or lowered, or nothing more to pay) · nothing_added
     */
    private static function addOn(array $held, Quote $quote, Quote $heldQuote): array
    {
        /** @var array<int, QuoteLine> $today */
        $today = [];
        foreach ($quote->lines as $line) {
            $today[$line->itemId] = $line;
        }
        ksort($today);
        foreach ($held['lines'] as $itemId => $row) {
            if (($today[$itemId]->line->quantity ?? 0) < Cast::int($row->qty)) {
                throw new CheckoutRefused(CheckoutRefused::NOT_AN_UPGRADE);
            }
        }

        $tiers = PriceTiers::of(array_values(array_map(static fn (stdClass $row): int => Cast::int($row->price_id), $held['lines'])));
        $tiered = static fn (stdClass $row, int $qty): int => PriceTiers::amount(Cast::int($row->unit_price_vnd), $tiers[Cast::int($row->price_id)] ?? [], $qty)
            ?? throw new LogicException('A feature\'s price is never quoted by hand.');
        // what each addition is worth at its price row's tiers: the room its line has for it
        $room = [];
        foreach ($today as $itemId => $line) {
            $row = $held['lines'][$itemId] ?? null;
            $qty = $line->line->quantity;
            if ($row === null) {
                $room[$itemId] = $line->line->unitPriceVnd * $qty - $line->tierSavingVnd;
            } elseif ($qty > Cast::int($row->qty)) {
                $room[$itemId] = $tiered($row, $qty) - $tiered($row, Cast::int($row->qty));
            }
        }
        if ($room === []) {
            throw new CheckoutRefused(CheckoutRefused::NOTHING_ADDED);
        }
        $roomTotal = array_sum($room);
        $added = min($quote->totals['net'] - $heldQuote->totals['net'], $roomTotal);
        if ($added <= 0) {
            throw new CheckoutRefused(CheckoutRefused::NOT_AN_UPGRADE);
        }

        $shares = [];
        $remainders = [];
        foreach ($room as $itemId => $amount) {
            $shares[$itemId] = intdiv($added * $amount, $roomTotal);
            $remainders[$itemId] = ($added * $amount) % $roomTotal;
        }
        $order = array_keys($remainders);
        usort($order, static fn (int $a, int $b): int => [$remainders[$b], $a] <=> [$remainders[$a], $b]);
        foreach (array_slice($order, 0, $added - array_sum($shares)) as $itemId) {
            $shares[$itemId]++;
        }

        $lines = [];
        foreach ($today as $itemId => $line) {
            $row = $held['lines'][$itemId] ?? null;
            $qty = $line->line->quantity;
            if ($row === null) {
                $unit = $line->line->unitPriceVnd;
                $net = $shares[$itemId];
                $lines[] = new QuoteLine(
                    new CheckoutLine($line->line->itemCode, $line->line->label, $qty, $unit, $unit * $qty - $net, $net, $line->line->taxCode, $line->line->vatRateBp),
                    $itemId,
                    $line->priceId ?? throw new LogicException('A feature line holds its price row.'),
                    $line->tierSavingVnd,
                );

                continue;
            }
            $unit = Cast::int($row->unit_price_vnd);
            $more = $qty > Cast::int($row->qty);
            $net = Cast::int($row->net_vnd) + ($shares[$itemId] ?? 0);
            $lines[] = new QuoteLine(
                new CheckoutLine($line->line->itemCode, $line->line->label, $qty, $unit, $unit * $qty - $net, $net,
                    TaxCode::from(Cast::string($row->tax_code)), Cast::int($row->vat_rate_bp)),
                $itemId,
                Cast::int($row->price_id),
                $more ? $unit * $qty - $tiered($row, $qty) : Cast::int($row->tier_saving_vnd),
            );
        }

        return ['vnd' => $added, 'quoted' => $quote->totals['net'], 'held_quoted' => $heldQuote->totals['net'], 'lines' => $lines];
    }

    /**
     * What the running subscription $sub holds, for one period: its amount before tax, the taxes of its
     * lines, and on the custom plan the set in force and its lines (feature item id → line).
     *
     * @return array{net: int, taxes: array<string, array{0: TaxCode, 1: int}>, set: int|null, lines: array<int, stdClass>}
     */
    private static function held(stdClass $sub): array
    {
        if ($sub->price_id !== null) {
            $price = DB::table('billing_item_prices')->where('id', Cast::int($sub->price_id))->first(['price_vnd', 'yearly_months', 'tax_code', 'vat_rate_bp']);
            if (! $price instanceof stdClass) {
                throw new LogicException('A running ready plan holds its price row.');
            }
            $net = Cast::int($price->price_vnd);
            if ($sub->cycle === 'yearly') {
                $net *= Cast::int($price->yearly_months ?? throw new LogicException('A yearly plan\'s price has its yearly figure.'));
            }
            $tax = TaxCode::from(Cast::string($price->tax_code));

            return ['net' => $net, 'taxes' => [$tax->value.':'.Cast::int($price->vat_rate_bp) => [$tax, Cast::int($price->vat_rate_bp)]], 'set' => null, 'lines' => []];
        }

        $set = DB::table('subscription_item_sets')->where('subscription_id', Cast::int($sub->id))->where('state', 'current')->value('id');
        if (! is_numeric($set)) {
            throw new LogicException('A running custom plan holds its set in force.');
        }
        $net = 0;
        $taxes = [];
        $lines = [];
        foreach (DB::table('subscription_items')->where('set_id', (int) $set)
            ->get(['feature_item_id', 'qty', 'price_id', 'unit_price_vnd', 'discount_vnd', 'tier_saving_vnd', 'net_vnd', 'tax_code', 'vat_rate_bp']) as $row) {
            $net += Cast::int($row->net_vnd);
            $tax = TaxCode::from(Cast::string($row->tax_code));
            $taxes[$tax->value.':'.Cast::int($row->vat_rate_bp)] = [$tax, Cast::int($row->vat_rate_bp)];
            $lines[Cast::int($row->feature_item_id)] = $row;
        }

        return ['net' => $net, 'taxes' => $taxes, 'set' => (int) $set, 'lines' => $lines];
    }
}
