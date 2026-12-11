<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Billing\Exceptions\QuoteRefused;
use App\Modules\Billing\Gateways\VietQrPayload;
use App\Modules\Billing\Support\BillingAccess;
use App\Modules\Billing\Support\BillingLocks;
use App\Modules\Billing\Support\BillingRefusal;
use App\Modules\Billing\Support\Catalog;
use App\Modules\Billing\Support\CheckoutCancellation;
use App\Modules\Billing\Support\CheckoutSwitch;
use App\Modules\Billing\Support\CustomerBilling;
use App\Modules\Billing\Support\OpenedCheckout;
use App\Modules\Billing\Support\Quote;
use App\Modules\Billing\Support\QuoteLine;
use App\Modules\Billing\Support\TransferAccount;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Billing\CheckoutRequest;
use App\Modules\Shared\Billing\GatewayUnavailable;
use App\Modules\Shared\Contracts\BillingGateway;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\Tenancy;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use LogicException;
use Random\Randomizer;
use stdClass;

/**
 * Opens a checkout: what a website's customer is asked to pay, by bank transfer with its order code
 * (billing-pricing-spec §6, §13.1). Who may: staff holding `platform.billing.manage`, or a member given
 * `billing.manage` on the website (CustomerBillingPolicy::pay, asked inside the website's tenancy) while the
 * platform switch `billing.checkout_enabled` is on. Never in a support session: staff signed in as the
 * owner do not pay or order in the customer's name.
 *
 * What is bought: a ready plan for the website (purpose `new`: the plan subscription is created `pending`,
 * or the pending one is pointed at this plan; free plans are never sold, so never get a subscription), an
 * order of services (purpose `service`: no subscription), or, for staff and the renewal run, a renewal of
 * a running subscription priced elsewhere (purpose `renew`: the only checkout whose lines may name a price
 * scheduled but not yet in force: a renewal paid early).
 *
 * One transaction (BillingLocks, READ COMMITTED): the items are locked first (FOR KEY SHARE, ascending id,
 * so no price of theirs is scheduled or cancelled meanwhile), then priced under that lock (the quote:
 * every price in force at that instant, the catalog version recorded as pricing_version), then the
 * subscription FOR UPDATE, then the checkout and ALL its lines (ascending item id) are inserted. Before the
 * insert it refuses, leaving nothing behind: a gateway this app does not open checkouts at (whmcs), a 0 ₫
 * total, no bank account to receive the money, an amount VietQR cannot carry (over 13 digits), a customer
 * with no invoice details at the gateway, a website that pays for a plan already, and a checkout already
 * waiting for the subscription (one at a time: staff cancel it first). The totals are checked against the
 * lines before the transaction ends (SET CONSTRAINTS … IMMEDIATE), so a wrong line fails here.
 *
 * The gateway is asked after the commit, never inside the transaction. When it does not answer
 * (GatewayUnavailable) the checkout stays open with its lines and the result has no session; when it
 * refuses (CheckoutRefused) the checkout just opened is cancelled again, so no refusal leaves an open
 * checkout blocking the next attempt, and the refusal is thrown in plain words.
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

    public function __construct(
        private BillingAccess $access,
        private BillingGateway $gateway,
        private SupportSession $support,
        private Tenancy $tenancy,
        private QuoteSiteComposition $plans,
        private QuoteOrder $orders,
        private Randomizer $random,
    ) {}

    /**
     * A ready plan for the website $siteUlid, paid monthly or for a year ahead.
     *
     * @throws AuthorizationException
     * @throws CheckoutRefused
     * @throws QuoteRefused
     */
    public function plan(User $actor, string $siteUlid, string $planCode, string $cycle, string $returnUrl, string $locale = 'vi'): OpenedCheckout
    {
        $site = $this->site($siteUlid);
        $this->authorize($actor, $site['id']);

        return $this->open($actor, $site, [$planCode], fn (): Quote => $this->plans->plan($planCode, $cycle, $locale),
            function (BillingLocks $locks, Quote $quote) use ($site, $cycle): array {
                $line = $quote->lines[0] ?? throw new LogicException('A plan quote has its plan line.');
                $subscription = $locks->sitePlanSubscription($site['id']);
                if ($subscription === null) {
                    $id = DB::selectOne(<<<'SQL'
                        insert into subscriptions (ulid, tenant_id, site_id, item_id, kind, quantity, cycle, price_id, status)
                        values (?, ?, ?, ?, 'plan', 1, ?, ?, 'pending')
                        returning id
                        SQL, [(string) Str::ulid(), $site['tenant'], $site['id'], $line->itemId, $cycle, $line->priceId]);

                    return ['purpose' => 'new', 'subscription' => Cast::int(is_object($id) ? ($id->id ?? null) : null), 'cycle' => $cycle];
                }

                if ($subscription->status !== 'pending') {
                    throw new CheckoutRefused(CheckoutRefused::ALREADY_SUBSCRIBED);
                }
                $subscriptionId = Cast::int($subscription->id);
                if ($locks->openCheckoutOf($subscriptionId) !== null) {
                    throw new CheckoutRefused(CheckoutRefused::OPEN_EXISTS);
                }
                // nothing paid yet: the pending subscription follows what this checkout sells
                DB::update(
                    'update subscriptions set item_id = ?, price_id = ?, cycle = ?, commitment_months = null, updated_at = now() where id = ?',
                    [$line->itemId, $line->priceId, $cycle, $subscriptionId],
                );

                return ['purpose' => 'new', 'subscription' => $subscriptionId, 'cycle' => $cycle];
            }, $returnUrl, $locale);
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
    public function services(User $actor, string $siteUlid, array $items, ?int $commitmentMonths, string $returnUrl, string $locale = 'vi'): OpenedCheckout
    {
        $site = $this->site($siteUlid);
        $this->authorize($actor, $site['id']);
        $codes = array_values(array_filter(array_keys($items), is_string(...)));

        return $this->open($actor, $site, $codes, fn (): Quote => $this->orders->handle($items, $commitmentMonths, $locale),
            static fn (): array => ['purpose' => 'service', 'subscription' => null, 'cycle' => null], $returnUrl, $locale);
    }

    /**
     * A renewal of the running subscription $subscriptionUlid, priced from what it holds by the renewal
     * run ($quote): staff only. Its lines may name a price scheduled but not yet in force (paid early). The
     * cycle and the commitment are the subscription's, never the caller's.
     *
     * @throws AuthorizationException
     * @throws CheckoutRefused
     */
    public function renewal(User $actor, string $subscriptionUlid, Quote $quote, string $returnUrl, string $locale = 'vi'): OpenedCheckout
    {
        $this->support->forbid();
        $this->access->authorize($actor);
        $siteId = DB::table('subscriptions')->where('ulid', $subscriptionUlid)->value('site_id');
        $site = is_numeric($siteId) ? $this->siteById((int) $siteId) : throw new CheckoutRefused(CheckoutRefused::SUBSCRIPTION_NOT_RUNNING);

        return $this->open($actor, $site, null, static fn (): Quote => $quote,
            static function (BillingLocks $locks) use ($subscriptionUlid, $site): array {
                $subscription = $locks->subscription($subscriptionUlid);
                if ($subscription === null || Cast::int($subscription->site_id) !== $site['id']
                    || ! in_array($subscription->status, ['active', 'past_due'], true)) {
                    throw new CheckoutRefused(CheckoutRefused::SUBSCRIPTION_NOT_RUNNING);
                }
                $subscriptionId = Cast::int($subscription->id);
                if ($locks->openCheckoutOf($subscriptionId) !== null) {
                    throw new CheckoutRefused(CheckoutRefused::OPEN_EXISTS);
                }

                return ['purpose' => 'renew', 'subscription' => $subscriptionId, 'cycle' => Cast::string($subscription->cycle)];
            }, $returnUrl, $locale);
    }

    /**
     * @param  array{id: int, tenant: int}  $site
     * @param  list<string>|null  $codes  the item codes to lock before pricing; null: the quote's own items
     * @param  Closure(): Quote  $price  priced under the item locks
     * @param  Closure(BillingLocks, Quote): array{purpose: string, subscription: int|null, cycle: string|null}  $subscribe
     */
    private function open(User $actor, array $site, ?array $codes, Closure $price, Closure $subscribe, string $returnUrl, string $locale): OpenedCheckout
    {
        if ($this->gateway->key() === 'whmcs') {
            throw new CheckoutRefused(CheckoutRefused::GATEWAY_NOT_SUPPORTED);
        }

        try {
            [$opened, $request] = BillingLocks::run(function (BillingLocks $locks) use ($actor, $site, $codes, $price, $subscribe, $returnUrl, $locale): array {
                if ($codes !== null) {
                    $locked = $locks->itemsByCode($codes);
                    $quote = $price();
                } else {
                    $quote = $price();
                    $locked = array_values(array_unique(array_map(static fn (QuoteLine $l): int => $l->itemId, $quote->lines)));
                    $locks->items($locked);
                }
                $lines = $quote->lines;
                usort($lines, static fn (QuoteLine $a, QuoteLine $b): int => $a->itemId <=> $b->itemId);
                foreach ($lines as $line) {
                    if (! in_array($line->itemId, $locked, true)) {
                        throw new LogicException("Item {$line->itemId} was priced without its lock.");
                    }
                }

                $clientRef = $this->checkBeforeInsert($site, $quote);
                $holds = $subscribe($locks, $quote);

                return $this->insert($actor, $site, $quote, $lines, $holds, $clientRef, $returnUrl, $locale);
            });
        } catch (QueryException $e) {
            throw BillingRefusal::checkout($e) ?? $e;
        }

        try {
            $session = $this->gateway->openCheckout($request);
        } catch (CheckoutRefused $e) { // @phpstan-ignore catch.neverThrown (SelfGateway refuses with it; the Shared contract cannot name a Billing exception)
            // the gateway's own refusal: the checkout just opened would block the next attempt, so it goes
            CheckoutCancellation::run($actor, $opened->ulid, 'billing.checkout.withdrawn');

            throw $e;
        } catch (GatewayUnavailable $e) {
            report($e);
            $session = null;
        }

        return new OpenedCheckout($opened->ulid, $opened->code, $opened->amountVnd, $opened->expiresAt, $session);
    }

    /**
     * The refusals that need no lock, read before anything is written. Gives the customer's client
     * reference at the gateway.
     *
     * @param  array{id: int, tenant: int}  $site
     */
    private function checkBeforeInsert(array $site, Quote $quote): string
    {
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

        // read only: SaveBillingAccount is the one writer of billing_accounts
        $clientRef = DB::scalar(
            'select gateway_client_ref from billing_accounts where tenant_id = ? and gateway = ?',
            [$site['tenant'], $this->gateway->key()],
        );

        return is_string($clientRef) ? $clientRef : throw new CheckoutRefused(CheckoutRefused::ACCOUNT_MISSING);
    }

    /**
     * The checkout and all its lines, the totals checked at once, one Audit line; the request the gateway
     * is then asked with.
     *
     * @param  array{id: int, tenant: int}  $site
     * @param  list<QuoteLine>  $lines  ascending item id
     * @param  array{purpose: string, subscription: int|null, cycle: string|null}  $holds
     * @return array{0: OpenedCheckout, 1: CheckoutRequest}
     */
    private function insert(User $actor, array $site, Quote $quote, array $lines, array $holds, string $clientRef, string $returnUrl, string $locale): array
    {
        $ulid = (string) Str::ulid();
        $composition = $quote->composition === null ? null : json_encode($quote->composition, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        for ($attempt = 1; ; $attempt++) {
            $code = $this->random->getBytesFromString(self::CODE_ALPHABET, self::CODE_LENGTH);
            try {
                // a savepoint: a code drawn twice (23505 on its UNIQUE) is drawn again, the rest kept
                $row = DB::transaction(fn (): mixed => DB::selectOne(<<<'SQL'
                    insert into billing_checkouts (ulid, code, tenant_id, site_id, subscription_id, purpose, cycle, net_vnd, vat_vnd,
                        amount_vnd, pricing_version, composition, status, gateway, expires_at, created_by)
                    values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb, 'open', ?, now() + make_interval(days => ?), ?)
                    returning id, expires_at
                    SQL, [$ulid, $code, $site['tenant'], $site['id'], $holds['subscription'], $holds['purpose'], $holds['cycle'],
                    $quote->totals['net'], $quote->totals['vat'], $quote->totals['amount'], $quote->pricingVersion, $composition,
                    $this->gateway->key(), self::OPEN_DAYS, Cast::int($actor->getKey())]));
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
            'net_vnd' => $l->line->netVnd, 'tax_code' => $l->line->taxCode->value, 'vat_rate_bp' => $l->line->vatRateBp,
        ], $lines));
        // the totals against the lines now, not at the commit: a wrong line fails inside this Action
        DB::statement('SET CONSTRAINTS billing_checkouts_totals_guard, billing_checkout_lines_totals_guard IMMEDIATE');

        $checkoutLines = array_map(static fn (QuoteLine $l) => $l->line, $lines);
        $request = new CheckoutRequest($ulid, $code, $clientRef, $checkoutLines, $quote->vat, $quote->totals['net'],
            $quote->totals['vat'], $quote->totals['amount'], $expiresAt, $returnUrl, $locale);

        Catalog::audit($actor, 'billing.checkout.opened', [
            'checkout' => $ulid, 'code' => $code, 'purpose' => $holds['purpose'], 'amount_vnd' => $quote->totals['amount'],
            'pricing_version' => $quote->pricingVersion,
        ]);

        return [new OpenedCheckout($ulid, $code, $quote->totals['amount'], $expiresAt, null), $request];
    }

    /**
     * Staff with `platform.billing.manage` pass; anyone else must hold `billing.manage` on the website, asked
     * inside its tenancy (the permission team is then the website), and the platform switch must be on.
     */
    private function authorize(User $actor, int $siteId): void
    {
        $this->support->forbid();
        if ($this->access->allows($actor)) {
            return;
        }
        if (! $this->tenancy->enter($siteId, static fn (): bool => Gate::forUser($actor)->allows('pay', CustomerBilling::class))) {
            throw new AuthorizationException;
        }
        if (! CheckoutSwitch::enabled()) {
            throw new CheckoutRefused(CheckoutRefused::CHECKOUT_OFF);
        }
    }

    /** @return array{id: int, tenant: int} the website and its customer */
    private function site(string $siteUlid): array
    {
        $row = DB::table('sites')->where('ulid', $siteUlid)->whereNull('deleted_at')->first(['id', 'tenant_id']);

        return $row instanceof stdClass ? ['id' => Cast::int($row->id), 'tenant' => Cast::int($row->tenant_id)]
            : throw new CheckoutRefused(CheckoutRefused::SITE_NOT_FOUND);
    }

    /** @return array{id: int, tenant: int} */
    private function siteById(int $siteId): array
    {
        return ['id' => $siteId, 'tenant' => Cast::int(DB::table('sites')->where('id', $siteId)->value('tenant_id'))];
    }
}
