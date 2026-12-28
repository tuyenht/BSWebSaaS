<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Billing\Exceptions\QuoteRefused;
use App\Modules\Billing\Gateways\VietQrPayload;
use App\Modules\Billing\Support\BillingAccess;
use App\Modules\Billing\Support\BillingAccounts;
use App\Modules\Billing\Support\BillingLocks;
use App\Modules\Billing\Support\BillingRefusal;
use App\Modules\Billing\Support\Catalog;
use App\Modules\Billing\Support\CheckoutCancellation;
use App\Modules\Billing\Support\CheckoutSwitch;
use App\Modules\Billing\Support\CustomerBilling;
use App\Modules\Billing\Support\CustomPlan;
use App\Modules\Billing\Support\FirstPayment;
use App\Modules\Billing\Support\OpenedCheckout;
use App\Modules\Billing\Support\PromotionBill;
use App\Modules\Billing\Support\PromotionCodes;
use App\Modules\Billing\Support\PromotionPrice;
use App\Modules\Billing\Support\PromotionUses;
use App\Modules\Billing\Support\Quote;
use App\Modules\Billing\Support\QuoteCatalog;
use App\Modules\Billing\Support\QuoteLine;
use App\Modules\Billing\Support\TransferAccount;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Billing\CheckoutRequest;
use App\Modules\Shared\Billing\GatewayUnavailable;
use App\Modules\Shared\Contracts\BillingGateway;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Context\Tenancy;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use LogicException;
use Random\Randomizer;
use stdClass;
use Throwable;

/**
 * Opens a checkout: what a website's customer is asked to pay, by bank transfer with its order code
 * (billing-pricing-spec §6, §13.1). Who may: staff holding `platform.billing.manage`, or a member given
 * `billing.manage` on the website (CustomerBillingPolicy::pay, asked inside the website's tenancy) while the
 * platform switch `billing.checkout_enabled` is on. Never in a support session: staff signed in as the
 * owner do not pay or order in the customer's name.
 *
 * What is bought: a ready plan for the website (purpose `new`: the plan subscription is created `pending`,
 * or the pending one is pointed at this plan; free plans are never sold, so never get a subscription), a
 * custom plan put together from features (purpose `new` too: the pending subscription is on the custom
 * plan, with no price of its own, and holds a set in force whose lines are the checkout's lines; a
 * composition that is exactly a ready plan open for sale is that plan's checkout), or an order of services
 * (purpose `service`: no subscription). All are priced here from the catalog, at the prices in force.
 * Pointing a pending subscription at something else retires the set it held. The counters of what the
 * subscription holds (ItemCounters: each feature of its set and the custom plan item) move in the same
 * transaction, once the set is written. Renewals are priced and opened by the renewal run, not here.
 *
 * The prices scheduled for the items bought (one later row per item, not cancelled) are read under the
 * item locks in one query, returned with the checkout, recorded in its snapshot when it has one and in the
 * Audit line of every opening: a buyer between a price's save and its start is told the new price and its
 * date at checkout (billing-pricing-spec §5).
 *
 * A first plan and an order of services take one promotion's code (billing-pricing-spec §13.12); renewals and
 * plan changes take none. The code is looked up, its attempts limited, before the transaction (PromotionCodes);
 * inside it the promotion comes off the quote priced under the locks (PromotionBill), its use is recorded with
 * the checkout, and it is counted last (BillingLocks::promotions()), where an ended or spent one refuses the
 * whole order. A custom plan's set holds the lines as they were before the promotion: what renews is never
 * the promotion's price. Without a code nothing here reads or writes a promotion.
 *
 * One transaction (BillingLocks, READ COMMITTED): the items are locked first (FOR KEY SHARE, ascending id,
 * so no price of theirs is scheduled or cancelled meanwhile), then priced under that lock (the quote:
 * every price in force at that instant, the catalog version recorded as pricing_version), then the
 * subscription FOR UPDATE with its checkouts still waiting for payment, then the checkout and ALL its
 * lines (ascending item id) are inserted, then a custom plan's set and its lines. Before the insert it
 * refuses, leaving nothing behind: a gateway
 * this app does not open checkouts at (whmcs), a 0 ₫ total, no bank account to receive the money, an
 * amount VietQR cannot carry (over 13 digits), a customer with no invoice details at the gateway, a website
 * that pays for a plan already, and an open checkout of the subscription (one at a time: staff cancel it
 * first). An expired checkout of the subscription is still payable by a late transfer, so it is cancelled
 * in the same transaction (its prices released; the gateway told after the commit), never left payable
 * beside the new one. The totals, and a custom plan's sets, are checked before the transaction ends (SET
 * CONSTRAINTS ALL IMMEDIATE), so a wrong line fails here.
 *
 * The gateway is asked after the commit, never inside the transaction. When it does not answer
 * (GatewayUnavailable) the checkout stays open with its lines and the result has no session. When it
 * refuses (CheckoutRefused) or fails in any other way, the checkout just opened is withdrawn (cancelled,
 * with the pending plan it alone was buying), so nothing blocks the next attempt, and the refusal or error
 * is thrown as it came; a withdrawal that fails too is logged with the order code, and the gateway's
 * answer is still what the caller gets.
 *
 * Called outside any database transaction: a website request runs inside its tenancy's transaction, so the
 * customer's screen calls this after leaving it (the authorization enters the website's tenancy itself).
 */
final readonly class OpenCheckout
{
    /** The order code: 8 characters of an alphabet without 0/O and 1/I, which are read one for the other. */
    public const string CODE_ALPHABET = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';

    public const int CODE_LENGTH = 8;

    /** How long a checkout can be paid, in days. */
    public const int OPEN_DAYS = 7;

    /** How many order codes are drawn before a run of taken codes is an error. */
    private const int CODE_ATTEMPTS = 5;

    /** The advisory lock a customer's new pending plan is checked under (holdPending), with the customer's id after it. */
    public const string PENDING_LOCK = 'billing_pending_site:';

    public function __construct(
        private BillingAccess $access,
        private BillingAccounts $accounts,
        private BillingGateway $gateway,
        private SupportSession $support,
        private Tenancy $tenancy,
        private QuoteSiteComposition $plans,
        private QuoteOrder $orders,
        private Randomizer $random,
    ) {}

    /**
     * A ready plan for the website $siteUlid, paid monthly or for a year ahead. $shownVnd: the amount due the
     * buyer was shown, after the promotion of the code typed; priced at any other under the item locks, nothing
     * is written (total_changed).
     *
     * @throws AuthorizationException
     * @throws CheckoutRefused
     * @throws QuoteRefused
     */
    public function plan(User $actor, string $siteUlid, string $planCode, string $cycle, string $returnUrl, string $locale = 'vi', ?int $shownVnd = null, ?string $promotionCode = null): OpenedCheckout
    {
        $site = $this->authorizedSite($actor, $siteUlid);
        $offer = PromotionCodes::find($actor, $site['tenant'], $promotionCode);

        return $this->open($actor, $site, [$planCode], fn (): Quote => self::shown($this->plans->plan($planCode, $cycle, $locale), $offer === null ? $shownVnd : null),
            static function (BillingLocks $locks, Quote $quote) use ($actor, $site, $cycle): array {
                $line = $quote->lines[0] ?? throw new LogicException('A plan quote has its plan line.');

                return [...self::holdPending($locks, $actor, $site, $line->itemId, $line->priceId, $cycle, null), 'set' => null];
            }, $returnUrl, $locale, $offer === null ? null : static function (Quote $quote) use ($offer, $cycle, $shownVnd): PromotionPrice {
                $price = PromotionBill::of($offer, $quote, $cycle);
                self::shown($price->quote, $shownVnd);

                return $price;
            });
    }

    /**
     * A custom plan for the website $siteUlid ($features: feature item code → quantity), monthly, with the
     * commitment its discount steps offer (QuoteSiteComposition checks it; the subscription and the checkout
     * record it as the quote does). A composition that is exactly a ready plan open for sale opens that plan
     * (at $cycle, with no commitment: the plan's price takes no commitment step); a custom plan is paid
     * monthly only, so yearly is refused for any other.
     *
     * It is priced once before the transaction, which tells the items to lock (the features, the custom
     * plan, and the ready plan it is exactly or is priced through), then again under those locks; a catalog
     * change between the two that makes it another ready plan, or prices it through a ready plan not
     * locked, is refused as the catalog changing, to be tried again. Refused as custom_plan_missing while
     * the catalog holds no custom plan and the composition is no ready plan. $shownVnd: as for plan().
     *
     * @param  array<array-key, mixed>  $features
     *
     * @throws AuthorizationException
     * @throws CheckoutRefused custom_plan_missing, and those of every checkout
     * @throws QuoteRefused
     */
    public function composition(User $actor, string $siteUlid, array $features, ?int $commitmentMonths, string $cycle, string $returnUrl, string $locale = 'vi', ?string $promotionCode = null, ?int $shownVnd = null): OpenedCheckout
    {
        $site = $this->authorizedSite($actor, $siteUlid);
        $offer = PromotionCodes::find($actor, $site['tenant'], $promotionCode);
        $first = $this->plans->composition($features, $commitmentMonths, $cycle, $locale);
        $exact = self::exactPlan($first);
        $custom = CustomPlan::item();
        if ($exact === null && $custom === null) {
            throw new CheckoutRefused(CheckoutRefused::CUSTOM_PLAN_MISSING);
        }
        // an item code always has a dot, so it is never an integer key (services())
        $codes = array_values(array_filter(array_keys($features), is_string(...)));
        if ($custom !== null) {
            $codes[] = Cast::string($custom->code);
        }
        // the ready plan it is exactly, or the one it is priced through (that plan's price is read too)
        $pricedAs = $first->composition['priced_as'] ?? null;
        if (is_string($pricedAs)) {
            $codes[] = $pricedAs;
        }

        return $this->open($actor, $site, $codes,
            fn (array $locked): Quote => self::shown(self::pricedUnder($this->plans->composition($features, $commitmentMonths, $cycle, $locale), $locked), $offer === null ? $shownVnd : null),
            static function (BillingLocks $locks, Quote $quote) use ($actor, $site, $cycle, $custom): array {
                if (self::exactPlan($quote) !== null) {
                    $line = $quote->lines[0];

                    return [...self::holdPending($locks, $actor, $site, $line->itemId, $line->priceId, $cycle, null), 'set' => null];
                }
                // priced as that plan before the lock, as features now: the catalog holds no custom plan to sell
                $customId = $custom !== null ? Cast::int($custom->id) : throw new CheckoutRefused(CheckoutRefused::CUSTOM_PLAN_MISSING);
                $snapshot = $quote->composition ?? throw new LogicException('A custom plan quote has its snapshot.');
                $commitment = $snapshot['commitment_months'] ?? null;
                $ai = is_array($snapshot['ai'] ?? null) ? $snapshot['ai'] : [];

                return [...self::holdPending($locks, $actor, $site, $customId, null, 'monthly', is_int($commitment) ? $commitment : null),
                    'set' => ['words' => Cast::int($ai['words'] ?? null), 'images' => Cast::int($ai['images'] ?? null)]];
            }, $returnUrl, $locale, $offer === null ? null : static function (Quote $quote) use ($offer, $cycle, $custom, $shownVnd): PromotionPrice {
                $price = PromotionBill::of($offer, $quote, $cycle, $custom === null ? null : ['id' => Cast::int($custom->id), 'code' => Cast::string($custom->code)]);
                self::shown($price->quote, $shownVnd);

                return $price;
            });
    }

    /**
     * An order of services for the website $siteUlid ($items: service item code → quantity), with the
     * commitment the order's discount group offers a step for (QuoteOrder checks it; the checkout records it).
     *
     * @param  array<array-key, mixed>  $items
     *
     * @throws AuthorizationException
     * @throws CheckoutRefused
     * @throws QuoteRefused
     */
    public function services(User $actor, string $siteUlid, array $items, ?int $commitmentMonths, string $returnUrl, string $locale = 'vi', ?string $promotionCode = null): OpenedCheckout
    {
        $site = $this->authorizedSite($actor, $siteUlid);
        $offer = PromotionCodes::find($actor, $site['tenant'], $promotionCode);
        // an item code always has a dot (`service.write`: SaveItem, the seeder and the plan listener make no
        // other), so it is never an integer key; an integer key names no item and the quote refuses it
        $codes = array_values(array_filter(array_keys($items), is_string(...)));

        return $this->open($actor, $site, $codes, fn (): Quote => $this->orders->handle($items, $commitmentMonths, $locale),
            static fn (): array => ['purpose' => 'service', 'subscription' => null, 'cycle' => null, 'replaced' => [], 'set' => null], $returnUrl, $locale,
            $offer === null ? null : static fn (Quote $quote): PromotionPrice => PromotionBill::of($offer, $quote, null));
    }

    /**
     * A change of what the website's running plan holds, paid now (ChangeSitePlan alone calls it): who may,
     * the gateway, the one transaction and what follows the commit as for every checkout. $plan is given the
     * website once the actor may pay for it, and answers the item codes to lock, how to price under those
     * locks, and the change: the subscription locked and checked, the bill (the holds' `bill`, priced
     * from the quote and what the subscription holds), the set the change waits as, and when the checkout
     * expires (the holds' `expires_at`: the moment its days were counted from, never later than OPEN_DAYS).
     *
     * @param  Closure(array{id: int, tenant: int}): array{0: list<string>, 1: Closure(list<int>): Quote, 2: Closure(BillingLocks, Quote): array{purpose: string, subscription: int|null, cycle: string|null, replaced: list<string>, set: array{words: int, images: int, staged?: list<QuoteLine>}|null, bill?: Quote, expires_at?: string}}  $plan
     *
     * @throws AuthorizationException
     * @throws CheckoutRefused
     * @throws QuoteRefused
     */
    public function change(User $actor, string $siteUlid, Closure $plan, string $returnUrl, string $locale = 'vi'): OpenedCheckout
    {
        $site = $this->authorizedSite($actor, $siteUlid);
        [$codes, $price, $change] = $plan($site);

        return $this->open($actor, $site, $codes, $price, $change, $returnUrl, $locale);
    }

    /**
     * A checkout the platform opens on its own, with nobody behind it (a scheduled run: OpenRenewal), along
     * the customers' path: the items $codes locked, priced under the locks ($price), what it holds written
     * under them ($subscribe), the checks before it is written, the gateway asked after the commit. Its
     * created_by is NULL and its Audit line names `system`; the caller decided it is due. Refused, as the
     * customers are, while checkout is switched off (CheckoutSwitch): the platform opens nothing for them to
     * pay either.
     *
     * @param  array{id: int, tenant: int}  $site
     * @param  list<string>  $codes
     * @param  Closure(list<int>): Quote  $price
     * @param  Closure(BillingLocks, Quote): array{purpose: string, subscription: int|null, cycle: string|null, replaced: list<string>, set: array{words: int, images: int, staged?: list<QuoteLine>}|null, bill?: Quote, expires_at?: string}  $subscribe
     *
     * @throws CheckoutRefused checkout_off · and those of the customers' path
     */
    public function forPlatform(array $site, array $codes, Closure $price, Closure $subscribe, string $locale = 'vi'): OpenedCheckout
    {
        if (! CheckoutSwitch::enabled()) {
            throw new CheckoutRefused(CheckoutRefused::CHECKOUT_OFF);
        }

        return $this->open(null, $site, $codes, $price, $subscribe, url('/admin'), $locale);
    }

    /**
     * $quote, a custom composition priced again under the item locks $locked, once every item it prices
     * (its lines, and the ready plan it is priced through, whose price row gave the price) is among them;
     * refused as the catalog changing (to be tried again) when it became another ready plan meanwhile.
     *
     * @param  list<int>  $locked
     *
     * @throws QuoteRefused catalog_changing
     */
    public static function pricedUnder(Quote $quote, array $locked): Quote
    {
        foreach ($quote->lines as $line) {
            if (! in_array($line->itemId, $locked, true)) {
                throw new QuoteRefused(QuoteRefused::CATALOG_CHANGING);
            }
        }
        $via = $quote->composition['priced_as'] ?? null;
        if (is_string($via) && ! in_array(Cast::int(DB::table('billing_items')->where('code', $via)->value('id')), $locked, true)) {
            throw new QuoteRefused(QuoteRefused::CATALOG_CHANGING);
        }

        return $quote;
    }

    /**
     * @param  array{id: int, tenant: int}  $site
     * @param  list<string>  $codes  the item codes to lock before pricing
     * @param  Closure(list<int>): Quote  $price  priced under the item locks (given the ids locked)
     * @param  Closure(BillingLocks, Quote): array{purpose: string, subscription: int|null, cycle: string|null, replaced: list<string>, set: array{words: int, images: int, staged?: list<QuoteLine>}|null, bill?: Quote, expires_at?: string}  $subscribe
     * @param  (Closure(Quote): PromotionPrice)|null  $promote  takes the promotion of the code typed off the bill
     */
    private function open(?User $actor, array $site, array $codes, Closure $price, Closure $subscribe, string $returnUrl, string $locale, ?Closure $promote = null): OpenedCheckout
    {
        if ($this->gateway->key() === 'whmcs') {
            throw new CheckoutRefused(CheckoutRefused::GATEWAY_NOT_SUPPORTED);
        }

        try {
            [$opened, $request, $replaced] = BillingLocks::run(function (BillingLocks $locks) use ($actor, $site, $codes, $price, $subscribe, $returnUrl, $locale, $promote): array {
                $locked = $locks->itemsByCode($codes);
                $quote = $price($locked);
                $lines = $quote->lines;
                usort($lines, static fn (QuoteLine $a, QuoteLine $b): int => $a->itemId <=> $b->itemId);
                foreach ($lines as $line) {
                    if (! in_array($line->itemId, $locked, true)) {
                        throw new LogicException("Item {$line->itemId} was priced without its lock.");
                    }
                }

                $clientRef = $this->checkBeforeInsert($site, $quote);
                $pending = self::pending($lines);
                $holds = $subscribe($locks, $quote);
                // a plan change bills what it costs for the rest of the period, not the quote of what it buys
                $bill = $holds['bill'] ?? null;
                if ($bill !== null) {
                    $this->checkBeforeInsert($site, $bill);
                    $quote = $bill;
                    $lines = $bill->lines;
                    usort($lines, static fn (QuoteLine $a, QuoteLine $b): int => $a->itemId <=> $b->itemId);
                }

                $promotion = $promote === null ? null : $promote($quote);

                return [...$this->insert($locks, $actor, $site, $quote, $lines, $pending, $holds, $clientRef, $returnUrl, $locale, $promotion), $holds['replaced']];
            });
        } catch (QueryException $e) {
            throw BillingRefusal::checkout($e, $site['id']) ?? $e;
        }

        foreach ($replaced as $ulid) {
            $this->tellCancelled($ulid);
        }

        try {
            $session = $this->gateway->openCheckout($request);
        } catch (GatewayUnavailable $e) {
            report($e);
            $session = null;
        } catch (Throwable $e) {
            // a refusal (CheckoutRefused, from SelfGateway) or any other failure: the checkout just opened
            // would block the next attempt, so it goes, and the caller hears the gateway's answer
            $this->withdraw($actor, $opened);

            throw $e;
        }

        return new OpenedCheckout($opened->ulid, $opened->code, $opened->amountVnd, $opened->expiresAt, $session, $opened->pendingPrices);
    }

    /** Cancels the checkout the gateway did not take; a failure here is logged, never thrown over the gateway's answer. */
    private function withdraw(?User $actor, OpenedCheckout $opened): void
    {
        try {
            CheckoutCancellation::run($actor, $opened->ulid, 'billing.checkout.withdrawn');
        } catch (Throwable $failure) {
            Log::error('billing: a checkout the gateway did not take could not be withdrawn; staff must cancel it', [
                'checkout' => $opened->ulid, 'code' => $opened->code, 'error' => $failure::class.': '.Str::before($failure->getMessage(), "\n"),
            ]);

            return;
        }
        $this->tellCancelled($opened->ulid);
    }

    /** Tells the gateway a checkout is cancelled; the cancellation in the database stands whatever it answers. */
    private function tellCancelled(string $checkoutUlid): void
    {
        try {
            $this->gateway->cancelCheckout($checkoutUlid);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * $quote, when it comes to the amount the buyer was shown ($shownVnd null: not compared).
     *
     * @throws CheckoutRefused total_changed
     */
    public static function shown(Quote $quote, ?int $shownVnd): Quote
    {
        if ($shownVnd !== null && $quote->totals['amount'] !== $shownVnd) {
            throw new CheckoutRefused(CheckoutRefused::TOTAL_CHANGED);
        }

        return $quote;
    }

    /**
     * Refuses an amount no order can be opened for now, whoever the customer: for a caller that makes
     * something before it orders. Reads only.
     *
     * @throws CheckoutRefused gateway_not_supported · zero_total · transfer_account_missing · amount_too_large
     */
    public function assertPayable(Quote $quote): void
    {
        if ($this->gateway->key() === 'whmcs') {
            throw new CheckoutRefused(CheckoutRefused::GATEWAY_NOT_SUPPORTED);
        }
        $amount = $quote->totals['amount'];
        if ($amount === 0) {
            throw new CheckoutRefused(CheckoutRefused::ZERO_TOTAL);
        }
        if ($this->gateway->key() === 'self') {
            if (TransferAccount::current() === null) {
                throw new CheckoutRefused(CheckoutRefused::TRANSFER_ACCOUNT_MISSING);
            }
            if (strlen((string) $amount) > VietQrPayload::AMOUNT_MAX) {
                throw new CheckoutRefused(CheckoutRefused::AMOUNT_TOO_LARGE);
            }
        }
    }

    /**
     * The refusals that need no lock, read before anything is written. Gives the customer's client
     * reference at the gateway.
     *
     * @param  array{id: int, tenant: int}  $site
     */
    private function checkBeforeInsert(array $site, Quote $quote): string
    {
        $this->assertPayable($quote);

        return $this->accounts->clientRef($site['tenant']) ?? throw new CheckoutRefused(CheckoutRefused::ACCOUNT_MISSING);
    }

    /**
     * The checkout and all its lines, a custom plan's set in force and its lines (the same lines, held), the
     * totals and the sets checked at once, one Audit line; the request the gateway is then asked with. With a
     * promotion the bill is $promotion's, and its use is recorded; the set in force still holds $lines, the
     * prices the plan renews at.
     *
     * @param  array{id: int, tenant: int}  $site
     * @param  list<QuoteLine>  $lines  ascending item id
     * @param  list<array{code: string, price_vnd: int, yearly_months: int|null, apply_to: string, effective_from: string}>  $pending
     * @param  array{purpose: string, subscription: int|null, cycle: string|null, replaced: list<string>, set: array{words: int, images: int, staged?: list<QuoteLine>}|null, bill?: Quote, expires_at?: string}  $holds
     * @return array{0: OpenedCheckout, 1: CheckoutRequest}
     */
    private function insert(BillingLocks $locks, ?User $actor, array $site, Quote $quote, array $lines, array $pending, array $holds, string $clientRef, string $returnUrl, string $locale, ?PromotionPrice $promotion): array
    {
        $held = $lines;
        if ($promotion !== null) {
            $quote = $promotion->quote;
            $lines = $quote->lines;
            usort($lines, static fn (QuoteLine $a, QuoteLine $b): int => $a->itemId <=> $b->itemId);
        }
        $ulid = (string) Str::ulid();
        // the snapshot records the prices waiting to start too: the buyer was told them here
        $snapshot = $quote->composition === null ? null : QuoteCatalog::bounded([...$quote->composition, 'pending' => $pending]);
        $composition = $snapshot === null ? null : json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        for ($attempt = 1; ; $attempt++) {
            $code = $this->random->getBytesFromString(self::CODE_ALPHABET, self::CODE_LENGTH);
            try {
                // a savepoint: a code drawn twice (23505 on its UNIQUE) is drawn again, the rest kept
                $row = DB::transaction(fn (): mixed => DB::selectOne(<<<'SQL'
                    insert into billing_checkouts (ulid, code, tenant_id, site_id, subscription_id, purpose, cycle, net_vnd, vat_vnd,
                        amount_vnd, pricing_version, composition, status, gateway, expires_at, created_by)
                    values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb, 'open', ?, coalesce(?::timestamptz, now() + make_interval(days => ?)), ?)
                    returning id, expires_at
                    SQL, [$ulid, $code, $site['tenant'], $site['id'], $holds['subscription'], $holds['purpose'], $holds['cycle'],
                    $quote->totals['net'], $quote->totals['vat'], $quote->totals['amount'], $quote->pricingVersion, $composition,
                    $this->gateway->key(), $holds['expires_at'] ?? null, self::OPEN_DAYS, $actor === null ? null : Cast::int($actor->getKey())]));
                break;
            } catch (QueryException $e) {
                if ($attempt >= self::CODE_ATTEMPTS || BillingRefusal::constraint($e) !== 'billing_checkouts_code_unique') {
                    throw $e;
                }
            }
        }
        $checkoutId = Cast::int(is_object($row) ? ($row->id ?? null) : null);
        $expiresAt = CarbonImmutable::parse(Cast::string(is_object($row) ? ($row->expires_at ?? null) : null))->utc();

        DB::table('billing_checkout_lines')->insert(array_map(static fn (QuoteLine $l): array => [
            'checkout_id' => $checkoutId, 'item_id' => $l->itemId, 'price_id' => $l->priceId, 'label' => $l->line->label,
            'quantity' => $l->line->quantity, 'unit_price_vnd' => $l->line->unitPriceVnd, 'discount_vnd' => $l->line->discountVnd,
            'tier_saving_vnd' => $l->tierSavingVnd, 'promotion_discount_vnd' => $l->promotionDiscountVnd, 'net_vnd' => $l->line->netVnd,
            'tax_code' => $l->line->taxCode->value, 'vat_rate_bp' => $l->line->vatRateBp,
        ], $lines));
        if ($promotion !== null) {
            PromotionUses::record($locks, $promotion, $site['tenant'], $checkoutId);
        }
        if ($holds['set'] !== null && $holds['subscription'] !== null) {
            $staged = $holds['set']['staged'] ?? null;
            $this->holdSet($locks, $holds['subscription'], $checkoutId, $holds['set'], $staged ?? $held, $staged !== null);
        }
        // the totals and the promotion's use against the lines, and a custom plan's sets, now, not at the commit: a wrong line fails
        // inside this Action
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

        $checkoutLines = array_map(static fn (QuoteLine $l) => $l->line, $lines);
        $request = new CheckoutRequest($ulid, $code, $clientRef, $checkoutLines, $quote->vat, $quote->totals['net'],
            $quote->totals['vat'], $quote->totals['amount'], $expiresAt, $returnUrl, $locale);

        // the scheduled prices the buyer was told, kept for every checkout (a ready plan's has no snapshot)
        Catalog::audit($actor, 'billing.checkout.opened', [
            'checkout' => $ulid, 'code' => $code, 'purpose' => $holds['purpose'], 'amount_vnd' => $quote->totals['amount'],
            'pricing_version' => $quote->pricingVersion, 'pending' => $pending,
            ...($promotion === null ? [] : ['promotion_code' => $promotion->offer->code, 'promotion_discount_vnd' => $promotion->discountVnd]),
        ]);

        return [new OpenedCheckout($ulid, $code, $quote->totals['amount'], $expiresAt, null, $pending), $request];
    }

    /**
     * The custom plan's set paid by checkout $checkoutId: in force for a new sale, or staged for an upgrade
     * or add-on ($staged: it takes effect once the checkout is paid, ApplyPaidCheckout), with the AI it
     * includes and one line per feature at its price row, unit price, discount (its tiers' part among it)
     * and tax (the database checks each against its price row).
     *
     * @param  array{words: int, images: int}  $ai
     * @param  list<QuoteLine>  $lines  ascending item id
     */
    private function holdSet(BillingLocks $locks, int $subscriptionId, int $checkoutId, array $ai, array $lines, bool $staged = false): void
    {
        $locks->sets();
        $row = DB::selectOne(<<<'SQL'
            insert into subscription_item_sets (subscription_id, state, reason, checkout_id, ai_words, ai_images, current_from)
            values (?, ?::varchar, ?, ?, ?, ?, case when ?::varchar = 'current' then now() end)
            returning id
            SQL, [$subscriptionId, $state = $staged ? 'staged' : 'current', $staged ? 'upgrade' : 'new', $checkoutId, $ai['words'], $ai['images'], $state]);
        $setId = Cast::int(is_object($row) ? ($row->id ?? null) : null);

        DB::table('subscription_items')->insert(array_map(static fn (QuoteLine $l): array => [
            'subscription_id' => $subscriptionId, 'set_id' => $setId, 'feature_item_id' => $l->itemId, 'qty' => $l->line->quantity,
            'price_id' => $l->priceId, 'unit_price_vnd' => $l->line->unitPriceVnd, 'discount_vnd' => $l->line->discountVnd,
            'tier_saving_vnd' => $l->tierSavingVnd, 'net_vnd' => $l->line->netVnd, 'tax_code' => $l->line->taxCode->value,
            'vat_rate_bp' => $l->line->vatRateBp,
        ], $lines));
    }

    /**
     * The website's pending plan subscription, made to hold what this checkout sells ($itemId at $priceId,
     * null for the custom plan; $cycle; $commitment months): created `pending` when the website has none;
     * pointed at it when it has a pending one (nothing paid yet), its expired, unpaid checkouts cancelled
     * first (a late transfer could still pay them) and the custom plan's set it held retired. Refused while
     * the website pays for a plan already, or a checkout of it is open, or its pending plan leaves too little time
     * to pay a new order (FirstPayment::orderAgainAfter). A checkout still within its time to pay is told first:
     * paying it is what is left to do.
     *
     * A customer has at most one website waiting for its first plan to be paid: a website waiting for
     * payment does not count toward the customer's website limit (Tenancy\Entitlement\SiteLimit), so
     * without this cap every new free website could be moved out of the limit by an order never paid,
     * and fall back onto the free trial when it expires (ExpireBilling then pauses it instead, and expires it
     * after ExpireBilling::PENDING_MAX_DAYS days however often it is ordered again). The
     * check runs under a lock of the customer's own (a transaction-scoped advisory lock), so two
     * websites of one customer opened at the same moment cannot both pass it; a website in the trash
     * still waiting for payment counts too (restored, it would be a second one). Once that other website can
     * neither pay its order nor get a new one, the customer is told that its money is being checked.
     *
     * @param  array{id: int, tenant: int}  $site
     * @return array{purpose: string, subscription: int, cycle: string, replaced: list<string>}
     *
     * @throws CheckoutRefused already_subscribed · open_exists · pending_site_exists · pending_site_ending · first_plan_ending
     */
    private static function holdPending(BillingLocks $locks, User $actor, array $site, int $itemId, ?int $priceId, string $cycle, ?int $commitment): array
    {
        $subscription = $locks->sitePlanSubscription($site['id']);
        if ($subscription === null) {
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', [self::PENDING_LOCK.$site['tenant']]);
            $another = DB::table('subscriptions')->where('tenant_id', $site['tenant'])->where('kind', 'plan')
                ->where('status', 'pending')->where('site_id', '<>', $site['id'])->first(['id', 'created_at']);
            if ($another !== null) {
                $after = FirstPayment::orderAgainAfter($another->created_at);
                // at most one is open; null: none is
                $open = $after === null ? null : DB::table('billing_checkouts')->where('subscription_id', $another->id)->where('status', 'open')->value('expires_at');
                if ($after === null || ($open !== null && FirstPayment::stillToPay('open', $open, $another->created_at))) {
                    throw new CheckoutRefused(CheckoutRefused::PENDING_SITE_EXISTS);
                }
                throw self::notBefore(CheckoutRefused::PENDING_SITE_ENDING, $after);
            }
            $id = DB::selectOne(<<<'SQL'
                insert into subscriptions (ulid, tenant_id, site_id, item_id, kind, quantity, cycle, price_id, status, commitment_months)
                values (?, ?, ?, ?, 'plan', 1, ?, ?, 'pending', ?)
                returning id
                SQL, [(string) Str::ulid(), $site['tenant'], $site['id'], $itemId, $cycle, $priceId, $commitment]);
            $created = Cast::int(is_object($id) ? ($id->id ?? null) : null);
            // held nothing before: its ready plan, or the set written next, is counted when the work returns
            $locks->counted($created, created: true);

            return ['purpose' => 'new', 'subscription' => $created, 'cycle' => $cycle, 'replaced' => []];
        }

        if ($subscription->status !== 'pending') {
            throw new CheckoutRefused(CheckoutRefused::ALREADY_SUBSCRIBED);
        }
        $subscriptionId = Cast::int($subscription->id);
        // what it holds now, before its expired checkouts and its set go
        $locks->counted($subscriptionId);
        $after = FirstPayment::orderAgainAfter($subscription->created_at);
        $waiting = $locks->waitingCheckoutsOf($subscriptionId);
        foreach ($waiting as $checkout) {
            // once no new order is taken, one past its time to pay, still open, is not one to pay any more
            if ($checkout->status === 'open' && ($after === null || FirstPayment::stillToPay('open', $checkout->expires_at, $subscription->created_at))) {
                throw new CheckoutRefused(CheckoutRefused::OPEN_EXISTS);
            }
        }
        if ($after !== null) {
            throw self::notBefore(CheckoutRefused::FIRST_PLAN_ENDING, $after);
        }
        // expired, never paid, and still payable by a late transfer: cancelled before this one opens
        $replaced = [];
        foreach ($waiting as $checkout) {
            CheckoutCancellation::cancel($locks, $actor, $checkout, null, 'billing.checkout.replaced');
            $replaced[] = Cast::string($checkout->ulid);
        }
        // nothing paid yet: the pending subscription follows what this checkout sells, and the custom plan
        // it was to buy no longer holds anything
        $locks->sets();
        DB::update(
            "update subscription_item_sets set state = 'retired', updated_at = now() where subscription_id = ? and state <> 'retired'",
            [$subscriptionId],
        );
        DB::update(
            'update subscriptions set item_id = ?, price_id = ?, cycle = ?, commitment_months = ?, updated_at = now() where id = ?',
            [$itemId, $priceId, $cycle, $commitment, $subscriptionId],
        );

        return ['purpose' => 'new', 'subscription' => $subscriptionId, 'cycle' => $cycle, 'replaced' => $replaced];
    }

    /** The refusal $reason of an order that can be placed after the day of $after (FirstPayment::orderAgainAfter), told in Vietnam's days. */
    private static function notBefore(string $reason, CarbonImmutable $after): CheckoutRefused
    {
        return new CheckoutRefused($reason, null, ['date' => $after->setTimezone(SiteTime::DEFAULT_ZONE)->format('d/m/Y')]);
    }

    /**
     * The prices scheduled for the items of $lines, as the buyer is told them: item code, the monthly price,
     * the months a year ahead costs, whom it reaches (renewal or new_only) and when it starts (UTC, ISO
     * 8601 with microseconds). Read in one query, under the item locks.
     *
     * @param  list<QuoteLine>  $lines
     * @return list<array{code: string, price_vnd: int, yearly_months: int|null, apply_to: string, effective_from: string}>
     */
    private static function pending(array $lines): array
    {
        $codes = [];
        foreach ($lines as $line) {
            $codes[$line->itemId] = $line->line->itemCode;
        }
        $pending = [];
        foreach (Catalog::pendingPrices(array_keys($codes)) as $itemId => $row) {
            $pending[] = [
                'code' => $codes[$itemId], 'price_vnd' => Cast::int($row->price_vnd),
                'yearly_months' => $row->yearly_months === null ? null : Cast::int($row->yearly_months),
                'apply_to' => Cast::string($row->apply_to),
                'effective_from' => CarbonImmutable::parse(Cast::string($row->effective_from))->utc()->format('Y-m-d\TH:i:s.uP'),
            ];
        }

        return $pending;
    }

    /** The ready plan's item id when the quote is exactly that plan (one line, the plan it was priced as), else null. */
    public static function exactPlan(Quote $quote): ?int
    {
        $pricedAs = $quote->composition['priced_as'] ?? null;
        $line = $quote->lines[0] ?? null;

        return count($quote->lines) === 1 && $line !== null && $line->line->itemCode === $pricedAs ? $line->itemId : null;
    }

    /**
     * The website $siteUlid and its customer, once $actor may open a checkout for it. Never in a support
     * session. Staff with `platform.billing.manage` pass, and are told when no such website is in use (gone,
     * in the trash, or its customer in the trash). Anyone else must hold `billing.manage` on the website,
     * asked inside its tenancy (the permission team is then the website), and the platform switch must be
     * on; to them a website that is not in use is refused like one they may not pay for, so a reference
     * tells them nothing.
     *
     * @return array{id: int, tenant: int}
     *
     * @throws AuthorizationException
     * @throws CheckoutRefused site_not_found (staff) · checkout_off
     */
    public function authorizedSite(User $actor, string $siteUlid): array
    {
        $this->support->forbid();
        $staff = $this->access->allows($actor);

        $row = DB::table('sites as s')
            ->join('tenants as t', 't.id', '=', 's.tenant_id')
            ->where('s.ulid', $siteUlid)
            ->whereNull('s.deleted_at')
            ->whereNull('t.deleted_at')
            ->first(['s.id', 's.tenant_id']);
        if (! $row instanceof stdClass) {
            throw $staff ? new CheckoutRefused(CheckoutRefused::SITE_NOT_FOUND) : new AuthorizationException;
        }
        $site = ['id' => Cast::int($row->id), 'tenant' => Cast::int($row->tenant_id)];
        if ($staff) {
            return $site;
        }

        if (! $this->tenancy->enter($site['id'], static fn (): bool => Gate::forUser($actor)->allows('pay', CustomerBilling::class))) {
            throw new AuthorizationException;
        }
        if (! CheckoutSwitch::enabled()) {
            throw new CheckoutRefused(CheckoutRefused::CHECKOUT_OFF);
        }

        return $site;
    }
}
