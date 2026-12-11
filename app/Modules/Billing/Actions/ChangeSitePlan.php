<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Billing\Exceptions\QuoteRefused;
use App\Modules\Billing\Support\BillingLocks;
use App\Modules\Billing\Support\CheckoutCancellation;
use App\Modules\Billing\Support\CustomPlan;
use App\Modules\Billing\Support\OpenedCheckout;
use App\Modules\Billing\Support\Proration;
use App\Modules\Billing\Support\Quote;
use App\Modules\Billing\Support\QuoteCatalog;
use App\Modules\Billing\Support\QuoteLine;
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
 * plans' amounts for one period times the days left over the period's days, rounded down (Proration). The
 * tax is the new plan's, on that net. Both plans must be taxed at one rate (two_tax_rates otherwise: a
 * change across rates is for staff). The running cycle stays: a yearly ready plan moves to another ready
 * plan's yearly figure; a custom plan is paid monthly only (yearly_not_offered from the quote).
 *
 * What the running plan is worth a period: a ready plan's held price row (× its yearly months when yearly),
 * a custom plan's set in force (the sum of its lines' net). What the new one is worth: today's quote at the
 * running cycle (for a composition, with the subscription's commitment). Moving to the custom plan, the
 * composition waits as a set `staged` on this checkout (its lines are the quote's, one per feature at its
 * price row) and comes into force when the checkout is paid; cancelling the checkout retires it.
 *
 * Refused: a website whose plan is not active in a paid period (plan_not_running), a change that costs no
 * more, or an add-on that drops or lowers a feature (not_an_upgrade: a smaller plan waits for the next
 * period), an open checkout of the subscription (open_exists; an expired one is cancelled as replaced),
 * and the running plan changing between the first read and its lock (plan_changed).
 *
 * The items are locked before the subscription, ascending (the plan asked for, its features, the custom
 * plan, the plan it is priced through, and the running plan's item), as the subscription's guard locks the
 * item it moves to when the payment is applied.
 */
final readonly class ChangeSitePlan
{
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

            return [[$planCode, $running['code']], $quote, self::change($actor, $site, $running, $locale)];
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
            $quote = fn (): Quote => $this->plans->composition($features, $running['commitment'], $running['cycle'], $locale);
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

            return [$codes, fn (array $locked): Quote => OpenCheckout::pricedUnder($quote(), $locked), self::change($actor, $site, $running, $locale)];
        }, $returnUrl, $locale);
    }

    /**
     * The website's running plan, read before the transaction to tell what to lock and price; read again
     * under the lock (change()).
     *
     * @return array{id: int, item: int, code: string, cycle: string, commitment: int|null}
     *
     * @throws CheckoutRefused plan_not_running
     */
    private static function running(int $siteId): array
    {
        $row = DB::selectOne(<<<'SQL'
            select s.id, s.item_id, i.code, s.cycle, s.commitment_months, s.status
            from subscriptions s join billing_items i on i.id = s.item_id
            where s.site_id = ? and s.kind = 'plan' and s.status in ('pending', 'active', 'past_due')
            SQL, [$siteId]);
        if (! $row instanceof stdClass || $row->status !== 'active') {
            throw new CheckoutRefused(CheckoutRefused::PLAN_NOT_RUNNING);
        }

        return ['id' => Cast::int($row->id), 'item' => Cast::int($row->item_id), 'code' => Cast::string($row->code), 'cycle' => Cast::string($row->cycle),
            'commitment' => $row->commitment_months === null ? null : Cast::int($row->commitment_months)];
    }

    /**
     * The change, under the item locks and the subscription's: the subscription read again, its waiting
     * checkouts, what it holds, the bill and the set the change waits as.
     *
     * @param  array{id: int, tenant: int}  $site
     * @param  array{id: int, item: int, code: string, cycle: string, commitment: int|null}  $running
     * @return Closure(BillingLocks, Quote): array{purpose: string, subscription: int, cycle: string, replaced: list<string>, set: array{words: int, images: int, staged: list<QuoteLine>}|null, bill: Quote}
     */
    private static function change(User $actor, array $site, array $running, string $locale): Closure
    {
        return static function (BillingLocks $locks, Quote $quote) use ($actor, $site, $running, $locale): array {
            $sub = $locks->sitePlanSubscription($site['id']);
            if ($sub === null || $sub->status !== 'active') {
                throw new CheckoutRefused(CheckoutRefused::PLAN_NOT_RUNNING);
            }
            // the item locked was read before the transaction: it is still the one running, at that cycle
            if (Cast::int($sub->id) !== $running['id'] || Cast::int($sub->item_id) !== $running['item'] || $sub->cycle !== $running['cycle']) {
                throw new CheckoutRefused(CheckoutRefused::PLAN_CHANGED);
            }
            $subscriptionId = $running['id'];
            $period = DB::selectOne(<<<'SQL'
                select current_period_start::text as period_start, current_period_end::text as period_end,
                    floor(extract(epoch from current_period_end - now()))::bigint as seconds_left,
                    round(extract(epoch from current_period_end - current_period_start))::bigint as seconds
                from subscriptions where id = ?
                SQL, [$subscriptionId]);
            $days = $period instanceof stdClass ? Proration::days(Cast::int($period->seconds_left), Cast::int($period->seconds)) : null;
            if (! $period instanceof stdClass || $days === null) {
                // its period is over: the renewal comes first
                throw new CheckoutRefused(CheckoutRefused::PLAN_NOT_RUNNING);
            }

            $held = self::held($sub);
            // a composition that is no ready plan; a ready plan's quote has no snapshot
            $custom = $quote->composition !== null && OpenCheckout::exactPlan($quote) === null;
            $target = $custom ? (CustomPlan::item() ?? throw new CheckoutRefused(CheckoutRefused::CUSTOM_PLAN_MISSING)) : null;
            $targetId = $target !== null ? Cast::int($target->id) : $quote->lines[0]->itemId;
            $targetCode = $target !== null ? Cast::string($target->code) : $quote->lines[0]->line->itemCode;
            $purpose = $custom && $held['set'] !== null ? 'addon' : 'upgrade';
            if ($purpose === 'addon') {
                foreach ($held['features'] as $itemId => $qty) {
                    $wanted = 0;
                    foreach ($quote->lines as $line) {
                        $wanted += $line->itemId === $itemId ? $line->line->quantity : 0;
                    }
                    if ($wanted < $qty) {
                        throw new CheckoutRefused(CheckoutRefused::NOT_AN_UPGRADE);
                    }
                }
            }
            $newNet = $quote->totals['net'];
            if ($newNet <= $held['net'] || ($targetId === $running['item'] && ! $custom)) {
                throw new CheckoutRefused(CheckoutRefused::NOT_AN_UPGRADE);
            }
            $taxes = $held['taxes'];
            foreach ($quote->lines as $line) {
                $taxes[$line->line->taxCode->value.':'.$line->line->vatRateBp] = [$line->line->taxCode, $line->line->vatRateBp];
            }
            if (count($taxes) !== 1) {
                throw new CheckoutRefused(CheckoutRefused::TWO_TAX_RATES);
            }
            [$tax, $rate] = array_values($taxes)[0];

            // one open checkout per subscription; an expired one could still be paid late, so it goes first
            $locks->counted($subscriptionId);
            $replaced = [];
            foreach ($locks->waitingCheckoutsOf($subscriptionId) as $checkout) {
                if ($checkout->status === 'open') {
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
                'cycle' => $running['cycle'],
                'period' => ['start' => Cast::string($period->period_start), 'end' => Cast::string($period->period_end)],
                'days' => $days,
                'credit_vnd' => $money['credit'],
                'quote' => $quote->composition,
            ]);

            $set = null;
            if ($custom) {
                $ai = is_array($quote->composition['ai'] ?? null) ? $quote->composition['ai'] : [];
                $staged = $quote->lines;
                usort($staged, static fn (QuoteLine $a, QuoteLine $b): int => $a->itemId <=> $b->itemId);
                $set = ['words' => Cast::int($ai['words'] ?? null), 'images' => Cast::int($ai['images'] ?? null), 'staged' => $staged];
            }

            return ['purpose' => $purpose, 'subscription' => $subscriptionId, 'cycle' => $running['cycle'], 'replaced' => $replaced, 'set' => $set, 'bill' => $bill];
        };
    }

    /**
     * What the running subscription $sub holds, for one period: its amount before tax, the taxes of its
     * lines, and on the custom plan the set in force and its features (item id → quantity).
     *
     * @return array{net: int, taxes: array<string, array{0: TaxCode, 1: int}>, set: int|null, features: array<int, int>}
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

            return ['net' => $net, 'taxes' => [$tax->value.':'.Cast::int($price->vat_rate_bp) => [$tax, Cast::int($price->vat_rate_bp)]], 'set' => null, 'features' => []];
        }

        $set = DB::table('subscription_item_sets')->where('subscription_id', Cast::int($sub->id))->where('state', 'current')->value('id');
        if (! is_numeric($set)) {
            throw new LogicException('A running custom plan holds its set in force.');
        }
        $net = 0;
        $taxes = [];
        $features = [];
        foreach (DB::table('subscription_items')->where('set_id', (int) $set)->get(['feature_item_id', 'qty', 'net_vnd', 'tax_code', 'vat_rate_bp']) as $row) {
            $net += Cast::int($row->net_vnd);
            $tax = TaxCode::from(Cast::string($row->tax_code));
            $taxes[$tax->value.':'.Cast::int($row->vat_rate_bp)] = [$tax, Cast::int($row->vat_rate_bp)];
            $features[Cast::int($row->feature_item_id)] = Cast::int($row->qty);
        }

        return ['net' => $net, 'taxes' => $taxes, 'set' => (int) $set, 'features' => $features];
    }
}
