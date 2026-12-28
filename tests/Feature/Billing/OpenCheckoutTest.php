<?php

use App\Modules\Billing\Actions\CancelCheckout;
use App\Modules\Billing\Actions\CancelScheduledPrice;
use App\Modules\Billing\Actions\ExpireBilling;
use App\Modules\Billing\Actions\OpenCheckout;
use App\Modules\Billing\Actions\SchedulePrice;
use App\Modules\Billing\Exceptions\CatalogChangeRejected;
use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Billing\Exceptions\QuoteRefused;
use App\Modules\Billing\Support\BillingLocks;
use App\Modules\Billing\Support\BillingRefusal;
use App\Modules\Billing\Support\CatalogSettings;
use App\Modules\Billing\Support\CheckoutCancellation;
use App\Modules\Billing\Support\CheckoutSwitch;
use App\Modules\Billing\Support\OpenedCheckout;
use App\Modules\Billing\Support\TransferAccount;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Billing\BillingCustomer;
use App\Modules\Shared\Billing\CheckoutRequest;
use App\Modules\Shared\Billing\CheckoutSession;
use App\Modules\Shared\Billing\GatewayUnavailable;
use App\Modules\Shared\Contracts\BillingGateway;
use App\Modules\Tenancy\Models\Plan;
use Carbon\CarbonImmutable;
use Database\Seeders\BillingCatalogSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Random\Engine\Mt19937;
use Random\Randomizer;

/*
 * Opening a checkout (OpenCheckout) and cancelling one (CancelCheckout): a ready plan for a website
 * (a pending subscription with it), a custom plan put together from features (a pending subscription on
 * the custom plan holding a set of them in force) and an order of services. One
 * transaction that locks the items, prices them under that lock, locks or creates the subscription and
 * writes the checkout with all its lines; the gateway after the commit. Every refusal is a plain reason
 * and leaves nothing behind. Run on the starting catalog the seeder copies from the canvas, with the plans
 * lpk, biz and ind open, a bank account to receive the money and the customer's invoice details.
 */

const OC_RETURN = 'https://a.test/admin/thanh-toan';

beforeEach(function (): void {
    ocReset();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    (new BillingCatalogSeeder)->run();
    DB::connection('pgsql_admin')->table('plans')->whereIn('key', ['lpk', 'biz', 'ind'])->update(['is_active' => true]);
    CatalogSettings::bumpVersion();
    TransferAccount::tidy('970436', '0123456789', 'Công ty TNHH Bảo Sơn')->save();
    ocAccount();
});

afterEach(function (): void {
    ocReset();
});

function ocReset(): void
{
    truncateRbac();
    seedTenancy();
    deleteAllPlans();
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_discount_groups, audit_logs restart identity cascade');
    $admin->table('platform_settings')->where('group_name', 'billing')->delete();
}

/** The customer's invoice details at the self gateway. */
function ocAccount(int $tenant = 1): void
{
    DB::table('billing_accounts')->insert([
        'tenant_id' => $tenant, 'gateway' => 'self', 'gateway_client_ref' => 'TENANT000000000000000000'.$tenant, 'buyer_kind' => 'person',
        'buyer_name' => 'Nguyễn Văn An', 'invoice_email' => 'an@anvinh.test',
    ]);
}

function ocStaff(): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole('billing'));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh() ?? $user;
}

/** The reason $run is refused with (a checkout or quote refusal), or null when it goes through. */
function ocRefusal(Closure $run): ?string
{
    try {
        $run();
    } catch (CheckoutRefused|QuoteRefused $e) {
        return $e->reason;
    }

    return null;
}

function ocItem(string $code): int
{
    return (int) DB::table('billing_items')->where('code', $code)->value('id');
}

/** A price row of $code in force from a minute ago, or scheduled $days ahead; its id. */
function ocPrice(string $code, int $vnd, int $days = 0): int
{
    $from = $days === 0 ? "clock_timestamp() - interval '1 minute'" : "clock_timestamp() + interval '{$days} days'";

    return (int) DB::connection('pgsql_admin')->table('billing_item_prices')->insertGetId([
        'item_id' => ocItem($code), 'effective_from' => DB::raw($from), 'price_vnd' => $vnd,
        'yearly_months' => str_starts_with($code, 'plan.') ? 10 : null, 'apply_to' => 'renewal',
    ]);
}

/** A running plan subscription of website $site on $code at its price in force; its reference. */
function ocRunning(string $code = 'plan.biz', int $site = 1): string
{
    $ulid = (string) Str::ulid();
    DB::table('subscriptions')->insert([
        'ulid' => $ulid, 'tenant_id' => 1, 'site_id' => $site, 'item_id' => ocItem($code), 'kind' => 'plan', 'quantity' => 1, 'cycle' => 'monthly',
        'price_id' => (int) DB::table('billing_item_prices')->where('item_id', ocItem($code))->orderByDesc('effective_from')
            ->whereRaw('effective_from <= clock_timestamp()')->value('id'),
        'status' => 'active', 'current_period_start' => now()->subDays(27), 'current_period_end' => now()->addDays(3),
    ]);

    return $ulid;
}

/** The id of plan.biz's price in force. */
function ocPriceNow(string $code = 'plan.biz'): int
{
    return (int) DB::table('billing_item_prices')->where('item_id', ocItem($code))->whereRaw('effective_from <= clock_timestamp()')
        ->orderByDesc('effective_from')->value('id');
}

/**
 * A checkout of subscription $subscriptionId written by hand (purpose $purpose, one plan.biz line on price
 * $priceId at $vnd a month, VAT 10 %), open until $expires (an SQL expression); its reference.
 */
function ocCheckoutOf(int $subscriptionId, string $purpose, int $priceId, int $vnd, string $expires = "now() + interval '7 days'"): string
{
    $ulid = (string) Str::ulid();
    DB::transaction(function () use ($ulid, $subscriptionId, $purpose, $priceId, $vnd, $expires): void {
        $vat = intdiv($vnd * 1000 + 5_000, 10_000);
        $id = DB::table('billing_checkouts')->insertGetId([
            'ulid' => $ulid, 'code' => 'HAND'.Str::upper(Str::random(8)), 'tenant_id' => 1, 'site_id' => 1, 'subscription_id' => $subscriptionId,
            'purpose' => $purpose, 'cycle' => 'monthly', 'net_vnd' => $vnd, 'vat_vnd' => $vat, 'amount_vnd' => $vnd + $vat, 'pricing_version' => 1,
            'status' => 'open', 'gateway' => 'self', 'expires_at' => DB::raw($expires),
        ]);
        DB::table('billing_checkout_lines')->insert([
            'checkout_id' => $id, 'item_id' => ocItem('plan.biz'), 'price_id' => $priceId, 'label' => 'Website doanh nghiệp, tổ chức', 'quantity' => 1,
            'unit_price_vnd' => $vnd, 'net_vnd' => $vnd, 'tax_code' => 'vat', 'vat_rate_bp' => 1000,
        ]);
    });

    return $ulid;
}

/** Website 1's pending plan.biz subscription with one checkout of it that expired unpaid: [subscription id, checkout reference]. */
function ocExpiredFirstPlan(): array
{
    $subscription = (int) DB::table('subscriptions')->insertGetId([
        'ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'site_id' => 1, 'item_id' => ocItem('plan.biz'), 'kind' => 'plan', 'quantity' => 1,
        'cycle' => 'monthly', 'price_id' => ocPriceNow(), 'status' => 'pending',
    ]);
    // created_at is the opening transaction's start (2124): a deadline 1 ms on, then wait for it to pass
    $ulid = ocCheckoutOf($subscription, 'new', ocPriceNow(), 299_000, "now() + interval '1 millisecond'");
    for ($i = 0; $i < 100 && ! DB::scalar('select expires_at < clock_timestamp() from billing_checkouts where ulid = ?', [$ulid]); $i++) {
        usleep(2_000);
    }
    DB::table('billing_checkouts')->where('ulid', $ulid)->update(['status' => 'expired']);

    return [$subscription, $ulid];
}

/** Marks the checkout $ulid paid by a transfer of $vnd; the database's refusal, or null when it took it. */
function ocPay(string $ulid, int $vnd, string $ref = 'FT26345B', bool $applied = true): ?QueryException
{
    try {
        DB::table('billing_checkouts')->where('ulid', $ulid)->update([
            'status' => 'paid', 'gateway_ref' => $ref, 'received_vnd' => $vnd, 'paid_at' => now(), 'applied_at' => $applied ? now() : null,
        ]);
    } catch (QueryException $e) {
        return $e;
    }

    return null;
}

/** Signs $member in on a session in which support staff act as them. */
function ocSupportSession(User $member): void
{
    $session = app('session')->driver();
    request()->setLaravelSession($session);
    auth()->login($member);
    app(SupportSession::class)->start(User::factory()->create(), $member, 1, 'Hỗ trợ kiểm tra thanh toán', now()->addMinutes(30));
    app()->rebinding('request', function ($app, Request $request) use ($session): void {
        if (! $request->hasSession()) {
            $request->setLaravelSession($session);
        }
    });
}

/** @return array{checkouts: int, subscriptions: int, lines: int, open: int} */
function ocCounts(): array
{
    return [
        'checkouts' => DB::table('billing_checkouts')->count(), 'subscriptions' => DB::table('subscriptions')->count(),
        'lines' => DB::table('billing_checkout_lines')->count(), 'open' => DB::table('billing_checkouts')->where('status', 'open')->count(),
    ];
}

/**
 * A gateway that answers as $answer says (a session, or the exception thrown), keyed $key, after running
 * $then with the request when given; it keeps what it was asked.
 */
function ocGateway(string $key = 'self', ?Throwable $answer = null, ?Closure $then = null): BillingGateway
{
    $gateway = new class($key, $answer, $then) implements BillingGateway
    {
        /** @var list<CheckoutRequest> */
        public array $opened = [];

        /** @var list<string> */
        public array $cancelled = [];

        public function __construct(private string $gatewayKey, private ?Throwable $answer, private ?Closure $then) {}

        public function key(): string
        {
            return $this->gatewayKey;
        }

        public function ensureCustomer(BillingCustomer $customer): string
        {
            return $customer->customerUlid;
        }

        public function openCheckout(CheckoutRequest $request): CheckoutSession
        {
            $this->opened[] = $request;
            if ($this->then !== null) {
                ($this->then)($request);
            }
            if ($this->answer !== null) {
                throw $this->answer;
            }

            return new CheckoutSession(null, null, null, $request->expiresAt);
        }

        public function cancelCheckout(string $checkoutUlid): void
        {
            $this->cancelled[] = $checkoutUlid;
        }
    };
    app()->instance(BillingGateway::class, $gateway);

    return $gateway;
}

it('opens a ready plan for a website: a pending subscription, the checkout and its line, at the catalog version', function (): void {
    $staff = ocStaff();
    $opened = app(OpenCheckout::class)->plan($staff, 'SITEA000000000000000000001', 'plan.biz', 'monthly', OC_RETURN);

    $checkout = DB::table('billing_checkouts')->where('ulid', $opened->ulid)->first();
    $subscription = DB::table('subscriptions')->first();
    $line = DB::table('billing_checkout_lines')->first();

    expect($opened->code)->toMatch('/\A[23456789ABCDEFGHJKLMNPQRSTUVWXYZ]{8}\z/')
        ->and($opened->amountVnd)->toBe(328_900)
        ->and($opened->session?->transfer?->amountVnd)->toBe(328_900)
        ->and($opened->session?->transfer?->content)->toBe($opened->code)
        ->and([$checkout->code, $checkout->purpose, $checkout->cycle, $checkout->status, $checkout->gateway, (int) $checkout->tenant_id, (int) $checkout->site_id])
        ->toBe([$opened->code, 'new', 'monthly', 'open', 'self', 1, 1])
        ->and([(int) $checkout->net_vnd, (int) $checkout->vat_vnd, (int) $checkout->amount_vnd])->toBe([299_000, 29_900, 328_900])
        ->and((int) $checkout->pricing_version)->toBe(CatalogSettings::version())->toBeGreaterThan(0)
        ->and((int) $checkout->created_by)->toBe((int) $staff->getKey())
        ->and($checkout->composition)->toBeNull()
        ->and(CarbonImmutable::parse($checkout->expires_at)->equalTo(CarbonImmutable::parse($checkout->created_at)->addDays(7)))->toBeTrue()
        ->and([(int) $checkout->subscription_id, $subscription->status, (int) $subscription->item_id, $subscription->cycle, $subscription->commitment_months])
        ->toBe([(int) $subscription->id, 'pending', ocItem('plan.biz'), 'monthly', null])
        ->and((int) $subscription->price_id)->toBe((int) $line->price_id)
        ->and([(int) $line->item_id, (int) $line->quantity, (int) $line->unit_price_vnd, (int) $line->net_vnd, $line->tax_code, (int) $line->vat_rate_bp])
        ->toBe([ocItem('plan.biz'), 1, 299_000, 299_000, 'vat', 1000])
        ->and(DB::table('audit_logs')->where('action', 'billing.checkout.opened')->count())->toBe(1);
});

it('writes every line of an order of services in item id order, with the order and its commitment as the checkout records', function (): void {
    $opened = app(OpenCheckout::class)->services(ocStaff(), 'SITEA000000000000000000001',
        ['service.content.3' => 15, 'SERVICE.CONTENT.1' => 20, 'service.write' => 1], 12, OC_RETURN, 'en');

    $checkout = DB::table('billing_checkouts')->where('ulid', $opened->ulid)->first();
    $lines = DB::table('billing_checkout_lines')->orderBy('id')->get();
    $items = $lines->map(fn ($l): int => (int) $l->item_id)->all();
    $sorted = $items;
    sort($sorted);

    expect($items)->toBe($sorted)->toHaveCount(3)
        ->and([$checkout->purpose, $checkout->subscription_id, $checkout->cycle])->toBe(['service', null, null])
        ->and(json_decode($checkout->composition, true))->toMatchArray([
            'kind' => 'order', 'commitment_months' => 12,
            'items' => ['service.content.1' => 20, 'service.content.3' => 15, 'service.write' => 1],
        ])
        ->and((int) $checkout->net_vnd)->toBe((int) $lines->sum('net_vnd'))
        ->and(DB::table('subscriptions')->count())->toBe(0);
});

it('never sells a free plan, so a free plan gets no subscription', function (): void {
    expect(ocRefusal(fn () => app(OpenCheckout::class)->plan(ocStaff(), 'SITEA000000000000000000001', 'plan.free', 'monthly', OC_RETURN)))
        ->toBe(QuoteRefused::FREE_PLAN)
        ->and(ocCounts())->toBe(['checkouts' => 0, 'subscriptions' => 0, 'lines' => 0, 'open' => 0]);
});

it('refuses before writing anything when no bank account receives the money, so the next attempt is not blocked', function (): void {
    $staff = ocStaff();
    DB::connection('pgsql_admin')->table('platform_settings')->where('group_name', 'billing')->where('key', TransferAccount::KEY)->delete();
    $gateway = ocGateway();

    expect(ocRefusal(fn () => app(OpenCheckout::class)->plan($staff, 'SITEA000000000000000000001', 'plan.biz', 'monthly', OC_RETURN)))
        ->toBe(CheckoutRefused::TRANSFER_ACCOUNT_MISSING)
        ->and(ocCounts())->toBe(['checkouts' => 0, 'subscriptions' => 0, 'lines' => 0, 'open' => 0])
        ->and($gateway->opened)->toBe([]);

    TransferAccount::tidy('970436', '0123456789', 'Công ty TNHH Bảo Sơn')->save();
    app(OpenCheckout::class)->plan($staff, 'SITEA000000000000000000001', 'plan.biz', 'monthly', OC_RETURN);
    expect(ocCounts()['open'])->toBe(1);
});

it('refuses before writing anything an amount a VietQR transfer cannot carry, a 0 ₫ total, missing invoice details and an outside gateway', function (): void {
    $staff = ocStaff();
    ocPrice('service.write', 1_000_000_000);                                                  // × 10 000 = 11 000 000 000 000 ₫ with tax: 14 digits

    expect(ocRefusal(fn () => app(OpenCheckout::class)->services($staff, 'SITEA000000000000000000001', ['service.write' => 10_000], null, OC_RETURN)))
        ->toBe(CheckoutRefused::AMOUNT_TOO_LARGE)
        ->and(ocRefusal(fn () => app(OpenCheckout::class)->services($staff, 'SITEA000000000000000000001', ['service.write' => 9_000], null, OC_RETURN)))
        ->toBeNull();                                                                       // 9 900 000 000 000 ₫: 13 digits

    ocPrice('plan.biz', 0);
    expect(ocRefusal(fn () => app(OpenCheckout::class)->plan($staff, 'SITEA000000000000000000001', 'plan.biz', 'monthly', OC_RETURN)))
        ->toBe(CheckoutRefused::ZERO_TOTAL);

    DB::connection('pgsql_admin')->table('billing_accounts')->delete();
    expect(ocRefusal(fn () => app(OpenCheckout::class)->plan($staff, 'SITEA000000000000000000001', 'plan.ind', 'monthly', OC_RETURN)))
        ->toBe(CheckoutRefused::ACCOUNT_MISSING);

    ocAccount();
    ocGateway('whmcs');
    expect(ocRefusal(fn () => app(OpenCheckout::class)->plan($staff, 'SITEA000000000000000000001', 'plan.ind', 'monthly', OC_RETURN)))
        ->toBe(CheckoutRefused::GATEWAY_NOT_SUPPORTED)
        ->and(ocCounts())->toBe(['checkouts' => 1, 'subscriptions' => 0, 'lines' => 1, 'open' => 1]);   // the 9 000 order only
});

it('opens one checkout per subscription at a time; cancelling it cancels the pending plan it was buying, and the next one starts afresh', function (): void {
    $staff = ocStaff();
    $first = app(OpenCheckout::class)->plan($staff, 'SITEA000000000000000000001', 'plan.biz', 'monthly', OC_RETURN);
    $firstPlan = DB::table('subscriptions')->sole();

    expect(ocRefusal(fn () => app(OpenCheckout::class)->plan($staff, 'SITEA000000000000000000001', 'plan.ind', 'yearly', OC_RETURN)))
        ->toBe(CheckoutRefused::OPEN_EXISTS);

    expect(app(CancelCheckout::class)->handle($staff, $first->ulid))->toBeTrue()
        ->and(app(CancelCheckout::class)->handle($staff, $first->ulid))->toBeFalse()                // cancelled already: nothing written
        ->and(DB::table('subscriptions')->where('id', $firstPlan->id)->value('status'))->toBe('cancelled');

    $second = app(OpenCheckout::class)->plan($staff, 'SITEA000000000000000000001', 'plan.ind', 'yearly', OC_RETURN);
    $subscription = DB::table('subscriptions')->where('status', 'pending')->sole();

    expect(DB::table('billing_checkouts')->where('ulid', $second->ulid)->value('subscription_id'))->toBe($subscription->id)
        ->and($subscription->id)->not->toBe($firstPlan->id)
        ->and([$subscription->status, (int) $subscription->item_id, $subscription->cycle])->toBe(['pending', ocItem('plan.ind'), 'yearly'])
        ->and($second->amountVnd)->toBe((int) DB::table('billing_checkouts')->where('ulid', $second->ulid)->value('amount_vnd'))
        ->and(DB::table('billing_checkouts')->where('ulid', $first->ulid)->value('status'))->toBe('cancelled')
        ->and(DB::table('audit_logs')->where('action', 'billing.checkout.cancelled')->value('meta'))->toContain('"subscription_cancelled": true');
});

it('cancels an expired, unpaid checkout of the pending plan before opening the next one, so a late transfer can no longer pay it', function (): void {
    $staff = ocStaff();
    $gateway = ocGateway();
    [$subscription, $late] = ocExpiredFirstPlan();

    $opened = app(OpenCheckout::class)->plan($staff, 'SITEA000000000000000000001', 'plan.ind', 'yearly', OC_RETURN);
    $plan = DB::table('subscriptions')->sole();

    expect(DB::table('billing_checkouts')->where('ulid', $late)->value('status'))->toBe('cancelled')
        ->and([(int) $plan->id, $plan->status, (int) $plan->item_id, $plan->cycle])->toBe([$subscription, 'pending', ocItem('plan.ind'), 'yearly'])
        ->and((int) DB::table('billing_checkouts')->where('ulid', $opened->ulid)->value('subscription_id'))->toBe($subscription)
        ->and($gateway->cancelled)->toBe([$late])
        ->and(DB::table('audit_logs')->where('action', 'billing.checkout.replaced')->count())->toBe(1)
        ->and(ocCounts()['open'])->toBe(1);

    $refused = ocPay($late, 328_900);
    expect($refused?->errorInfo[0])->toBe('23514')
        ->and($refused?->getMessage())->toContain('cannot move from cancelled to paid')
        ->and(DB::table('billing_checkouts')->where('ulid', $late)->value('status'))->toBe('cancelled');
});

it('refuses in plain words when the subscription gets another open checkout at the moment its own is written', function (): void {
    $staff = ocStaff();
    [$subscription] = ocExpiredFirstPlan();
    $fired = false;
    DB::connection()->beforeExecuting(function (string $query) use (&$fired, $subscription): void {
        if ($fired || ! str_starts_with(ltrim($query), 'insert into billing_checkouts (ulid, code, tenant_id')) {
            return;
        }
        $fired = true;
        ocCheckoutOf($subscription, 'new', ocPriceNow(), 299_000);                                // in the same transaction: the key fails at once
    });

    expect(ocRefusal(fn () => app(OpenCheckout::class)->plan($staff, 'SITEA000000000000000000001', 'plan.biz', 'monthly', OC_RETURN)))
        ->toBe(CheckoutRefused::OPEN_EXISTS)
        ->and($fired)->toBeTrue()
        ->and(ocCounts()['open'])->toBe(0)
        ->and(DB::table('billing_checkouts')->where('status', 'expired')->count())->toBe(1);       // all rolled back
});

it('refuses a new plan for a website that pays for one already: that is a plan change', function (): void {
    ocRunning();

    expect(ocRefusal(fn () => app(OpenCheckout::class)->plan(ocStaff(), 'SITEA000000000000000000001', 'plan.ind', 'monthly', OC_RETURN)))
        ->toBe(CheckoutRefused::ALREADY_SUBSCRIBED)
        ->and(ocCounts()['checkouts'])->toBe(0);
});

it('refuses a first plan for a second website while another website of the customer waits for its first payment', function (): void {
    $staff = ocStaff();
    app(OpenCheckout::class)->plan($staff, 'SITEA000000000000000000001', 'plan.biz', 'monthly', OC_RETURN);

    expect(ocRefusal(fn () => app(OpenCheckout::class)->plan($staff, 'SITEB000000000000000000001', 'plan.ind', 'monthly', OC_RETURN)))
        ->toBe(CheckoutRefused::PENDING_SITE_EXISTS)
        ->and(ocRefusal(fn () => app(OpenCheckout::class)->composition($staff, 'SITEB000000000000000000001', OC_CUSTOM, null, 'monthly', OC_RETURN)))
        ->toBe(CheckoutRefused::PENDING_SITE_EXISTS)
        ->and(ocCounts())->toBe(['checkouts' => 1, 'subscriptions' => 1, 'lines' => 1, 'open' => 1]);
});

it('counts a website in the trash still waiting for its first payment as the customer\'s one', function (): void {
    $staff = ocStaff();
    app(OpenCheckout::class)->plan($staff, 'SITEA000000000000000000001', 'plan.biz', 'monthly', OC_RETURN);
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['deleted_at' => now()]);

    expect(ocRefusal(fn () => app(OpenCheckout::class)->plan($staff, 'SITEB000000000000000000001', 'plan.biz', 'monthly', OC_RETURN)))
        ->toBe(CheckoutRefused::PENDING_SITE_EXISTS);
});

it('opens a first plan for another website once the one waiting is paid, cancelled or expired, and lets the waiting one change its order', function (string $then): void {
    $staff = ocStaff();
    if ($then === 'expired') {
        [$subscription] = ocExpiredFirstPlan();
        DB::table('subscriptions')->where('id', $subscription)->update(['status' => 'expired']);
    } elseif ($then === 'paid') {
        ocRunning();
    } elseif ($then === 'cancelled') {
        $first = app(OpenCheckout::class)->plan($staff, 'SITEA000000000000000000001', 'plan.biz', 'monthly', OC_RETURN);
        app(CancelCheckout::class)->handle($staff, $first->ulid);
    } else {
        // the website waiting changes its own order (its expired checkout replaced): the same website, not a second one
        ocExpiredFirstPlan();
        expect(ocRefusal(fn () => app(OpenCheckout::class)->plan($staff, 'SITEA000000000000000000001', 'plan.ind', 'monthly', OC_RETURN)))->toBeNull();

        return;
    }

    expect(ocRefusal(fn () => app(OpenCheckout::class)->plan($staff, 'SITEB000000000000000000001', 'plan.biz', 'monthly', OC_RETURN)))->toBeNull()
        ->and(DB::table('subscriptions')->where('site_id', 2)->value('status'))->toBe('pending');
})->with(['paid', 'cancelled', 'expired', 'the same website']);

it('checks for another website waiting for payment under the customer\'s own lock, before it writes the new pending plan', function (): void {
    /** @var list<string> $queries */
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    app(OpenCheckout::class)->plan(ocStaff(), 'SITEA000000000000000000001', 'plan.biz', 'monthly', OC_RETURN);

    $at = fn (string $start): int|false => collect($queries)->search(fn (string $sql): bool => str_contains($sql, $start));
    expect($at('pg_advisory_xact_lock'))->toBeInt()
        ->and($at('"site_id" <> ?'))->toBeGreaterThan($at('pg_advisory_xact_lock'))
        ->and($at('insert into subscriptions'))->toBeGreaterThan($at('pg_advisory_xact_lock'));
});

/*
 * A website that leaves its first plan's order unpaid lands back on the free trial only under
 * TrialSiteGuard, whichever way that order ends: staff cancelling it, the gateway refusing it, or it
 * expiring — and it expires once the subscription is ExpireBilling::PENDING_MAX_DAYS old, however often
 * it was ordered again. Customer T1 on the free plan (one trial website), its owner set; website B open
 * as the trial unless it pays.
 */
function ocTrialCustomer(bool $bPays = false): void
{
    $plan = Plan::query()->create(['key' => 'oc-trial', 'name' => 'Dùng thử', 'is_active' => true, 'sort_order' => 1, 'is_free' => true]);
    $owner = User::factory()->create();
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['plan_id' => $plan->id, 'owner_user_id' => $owner->id]);
    if ($bPays) {
        ocRunning('plan.biz', 2);
    }
}

/** @return array<int, string> website id => status */
function ocSiteStatuses(): array
{
    return DB::connection('pgsql_admin')->table('sites')->orderBy('id')->pluck('status', 'id')->all();
}

it('pauses a website whose first plan staff cancel while the customer\'s trial website is open, and keeps it open when there is room', function (bool $room): void {
    $staff = ocStaff();
    ocTrialCustomer(bPays: $room);
    $opened = app(OpenCheckout::class)->plan($staff, 'SITEA000000000000000000001', 'plan.biz', 'monthly', OC_RETURN);

    expect(app(CancelCheckout::class)->handle($staff, $opened->ulid))->toBeTrue()
        ->and(DB::table('subscriptions')->where('site_id', 1)->value('status'))->toBe('cancelled')
        ->and(ocSiteStatuses())->toBe([1 => $room ? 'active' : 'paused', 2 => 'active'])
        ->and(json_decode((string) DB::table('audit_logs')->where('action', 'billing.checkout.cancelled')->value('meta'), true))
        ->toMatchArray(['subscription_cancelled' => true, 'trial' => $room ? 'open' : 'over_limit'])
        ->and(DB::table('audit_logs')->where('action', 'billing.site.paused_unpaid')->where('site_id', 1)->count())->toBe($room ? 0 : 1);
})->with(['no room' => false, 'room' => true]);

it('pauses a website whose first plan\'s order the gateway refused while the customer\'s trial website is open', function (): void {
    $staff = ocStaff();
    ocTrialCustomer();
    ocGateway('self', new CheckoutRefused(CheckoutRefused::TRANSFER_ACCOUNT_MISSING));

    expect(ocRefusal(fn () => app(OpenCheckout::class)->plan($staff, 'SITEA000000000000000000001', 'plan.biz', 'monthly', OC_RETURN)))
        ->toBe(CheckoutRefused::TRANSFER_ACCOUNT_MISSING)
        ->and(DB::table('subscriptions')->value('status'))->toBe('cancelled')
        ->and(ocSiteStatuses())->toBe([1 => 'paused', 2 => 'active']);
});

/** The subscription as if made $minutes ago, as time passing would leave it (its start is guarded: privileged role, guards off). */
function ocMadeAgo(int $subscription, int $minutes): void
{
    DB::connection('pgsql_admin')->transaction(function ($admin) use ($subscription, $minutes): void {
        $admin->statement('set local session_replication_role = replica');
        $admin->update('update subscriptions set created_at = now() - make_interval(mins => ?) where id = ?', [$minutes, $subscription]);
    });
}

it('opens no new order for a first plan that leaves less than the least time to pay one, and says after which day one can be placed', function (int $minutes, bool $opens, string $status = 'expired'): void {
    $staff = ocStaff();
    [$subscription, $first] = ocExpiredFirstPlan();
    ocMadeAgo($subscription, (ExpireBilling::PENDING_MAX_DAYS - ExpireBilling::CONFIRM_DAYS) * 24 * 60 + $minutes);
    $open = fn () => app(OpenCheckout::class)->plan($staff, 'SITEA000000000000000000001', 'plan.biz', 'monthly', OC_RETURN);

    if ($opens) {
        expect($open()->ulid)->not->toBe($first);

        return;
    }
    // the pass that marks it expired may still be to come (an expired order never opens again: guards off)
    DB::connection('pgsql_admin')->transaction(function ($admin) use ($first, $status): void {
        $admin->statement('set local session_replication_role = replica');
        $admin->table('billing_checkouts')->where('ulid', $first)->update(['status' => $status]);
    });
    $refused = null;
    try {
        $open();
    } catch (CheckoutRefused $e) {
        $refused = $e;
    }

    expect($refused?->reason)->toBe(CheckoutRefused::FIRST_PLAN_ENDING)
        ->and($refused?->text())->toContain(ocAgainAfter($subscription))
        // the order whose money may still be confirmed stays
        ->and(DB::table('billing_checkouts')->pluck('status', 'ulid')->all())->toBe([$first => $status]);
})->with([
    'ten minutes more than that time left' => [-ExpireBilling::ORDER_HOURS * 60 - 10, true],
    'ten minutes less' => [-ExpireBilling::ORDER_HOURS * 60 + 10, false],
    'ten minutes less, its last order past its time, still open' => [-ExpireBilling::ORDER_HOURS * 60 + 10, false, 'open'],
    'as the last days began' => [0, false],
    'its last order still open then' => [60, false, 'open'],
    'near their end' => [3 * 24 * 60 - 10, false],
    'the pass that gives it up late' => [3 * 24 * 60 + 300, false],
    'that pass late, its last order still open' => [3 * 24 * 60 + 300, false, 'open'],
]);

/** The day after which a customer is told that an order can be placed again: the hourly pass has given subscription $id up by then. */
function ocAgainAfter(int $id): string
{
    $after = CarbonImmutable::parse((string) DB::table('subscriptions')->where('id', $id)->value('created_at'))->addDays(ExpireBilling::PENDING_MAX_DAYS)->addHour();

    return ($after->isFuture() ? $after : CarbonImmutable::now()->addHour())->setTimezone('Asia/Ho_Chi_Minh')->format('d/m/Y');
}

/** The order $ulid as open, to be paid within five hours (guards off). */
function ocOpenYet(string $ulid): void
{
    DB::connection('pgsql_admin')->transaction(function ($admin) use ($ulid): void {
        $admin->statement('set local session_replication_role = replica');
        $admin->table('billing_checkouts')->where('ulid', $ulid)->update(['status' => 'open', 'expires_at' => now()->addHours(5)]);
    });
}

it('leads to the order still to be paid, not to a later day, while a first plan takes money but no new order', function (): void {
    $staff = ocStaff();
    [$subscription, $first] = ocExpiredFirstPlan();
    ocOpenYet($first);
    $days = (ExpireBilling::PENDING_MAX_DAYS - ExpireBilling::CONFIRM_DAYS) * 24 * 60;
    $refusal = fn (string $site): ?string => ocRefusal(fn () => app(OpenCheckout::class)->plan($staff, $site, 'plan.biz', 'monthly', OC_RETURN));

    ocMadeAgo($subscription, $days - 10);
    expect($refusal('SITEA000000000000000000001'))->toBe(CheckoutRefused::OPEN_EXISTS)
        ->and($refusal('SITEB000000000000000000001'))->toBe(CheckoutRefused::PENDING_SITE_EXISTS);

    // the plan takes no money any more, whatever the order's own time says
    ocMadeAgo($subscription, $days);
    expect($refusal('SITEA000000000000000000001'))->toBe(CheckoutRefused::FIRST_PLAN_ENDING)
        ->and($refusal('SITEB000000000000000000001'))->toBe(CheckoutRefused::PENDING_SITE_ENDING)
        ->and(DB::table('billing_checkouts')->pluck('status', 'ulid')->all())->toBe([$first => 'open']);
});

it('says that the money of another website of the customer is being checked, not to pay its order, once that takes none', function (int $minutes, bool $ending): void {
    $staff = ocStaff();
    [$subscription, $first] = ocExpiredFirstPlan();
    ocMadeAgo($subscription, (ExpireBilling::PENDING_MAX_DAYS - ExpireBilling::CONFIRM_DAYS) * 24 * 60 + $minutes);
    $refused = null;
    try {
        app(OpenCheckout::class)->plan($staff, 'SITEB000000000000000000001', 'plan.ind', 'monthly', OC_RETURN);
    } catch (CheckoutRefused $e) {
        $refused = $e;
    }

    expect($refused?->reason)->toBe($ending ? CheckoutRefused::PENDING_SITE_ENDING : CheckoutRefused::PENDING_SITE_EXISTS)
        ->and(str_contains((string) $refused?->text(), ocAgainAfter($subscription)))->toBe($ending)
        ->and(DB::table('billing_checkouts')->pluck('status', 'ulid')->all())->toBe([$first => 'expired'])
        ->and(DB::table('subscriptions')->count())->toBe(1);
})->with([
    'that website can still order again' => [-ExpireBilling::ORDER_HOURS * 60 - 10, false],
    'it cannot any more' => [-ExpireBilling::ORDER_HOURS * 60 + 10, true],
    'in its last days' => [60, true],
    'the pass that gives it up late' => [3 * 24 * 60 + 300, true],
]);

it('takes a new order after the day told, once the pass of that hour has run', function (): void {
    $staff = ocStaff();
    [$subscription, $first] = ocExpiredFirstPlan();
    $order = fn (): string => app(OpenCheckout::class)->plan($staff, 'SITEA000000000000000000001', 'plan.biz', 'monthly', OC_RETURN)->ulid;

    ocMadeAgo($subscription, ExpireBilling::PENDING_MAX_DAYS * 24 * 60 - 10);
    app(ExpireBilling::class)->pendingSubscriptions();
    expect(ocRefusal($order))->toBe(CheckoutRefused::FIRST_PLAN_ENDING);

    ocMadeAgo($subscription, ExpireBilling::PENDING_MAX_DAYS * 24 * 60 + 60);
    expect(app(ExpireBilling::class)->pendingSubscriptions())->toBe(1);
    $new = $order();
    expect(DB::table('billing_checkouts')->where('ulid', $new)->value('status'))->toBe('open')
        ->and(DB::table('subscriptions')->where('id', $subscription)->value('status'))->toBe('expired')
        ->and($new)->not->toBe($first);
});

it('expires a first plan ordered again and again once it is PENDING_MAX_DAYS old, so a website never stays out of the limit', function (bool $over): void {
    $days = ExpireBilling::PENDING_MAX_DAYS - ($over ? 0 : 1);
    $staff = ocStaff();
    $gateway = ocGateway();
    ocTrialCustomer();
    [$subscription] = ocExpiredFirstPlan();
    // ordered again: the same pending plan, its expired order replaced by a new one, open for days yet
    $again = app(OpenCheckout::class)->plan($staff, 'SITEA000000000000000000001', 'plan.biz', 'monthly', OC_RETURN);
    ocMadeAgo($subscription, $days * 24 * 60);

    expect(DB::table('billing_checkouts')->where('ulid', $again->ulid)->value('subscription_id'))->toBe($subscription)
        ->and(app(ExpireBilling::class)->pendingSubscriptions())->toBe($over ? 1 : 0)
        ->and(DB::table('subscriptions')->where('id', $subscription)->value('status'))->toBe($over ? 'expired' : 'pending')
        ->and(DB::table('billing_checkouts')->where('ulid', $again->ulid)->value('status'))->toBe($over ? 'cancelled' : 'open')
        ->and(ocSiteStatuses())->toBe([1 => $over ? 'paused' : 'active', 2 => 'active'])
        ->and(in_array($again->ulid, $gateway->cancelled, true))->toBe($over);
})->with(['a day short of the bound' => false, 'at the bound' => true]);

it('lets a member with billing.manage open a checkout for the website only while the platform switch is on', function (): void {
    $owner = blockLibraryUser(1, 'owner');
    $open = fn () => app(OpenCheckout::class)->plan($owner, 'SITEA000000000000000000001', 'plan.biz', 'monthly', OC_RETURN);

    expect(ocRefusal($open))->toBe(CheckoutRefused::CHECKOUT_OFF)
        ->and(ocCounts()['checkouts'])->toBe(0);

    DB::table('platform_settings')->insert(['group_name' => 'billing', 'key' => CheckoutSwitch::KEY, 'value' => 'true', 'created_at' => now(), 'updated_at' => now()]);
    $opened = $open();

    expect((int) DB::table('billing_checkouts')->where('ulid', $opened->ulid)->value('created_by'))->toBe((int) $owner->getKey());
});

it('refuses who may not pay: a member without billing.manage, a member of another website, anyone else, and a customer who cancels a checkout', function (): void {
    DB::table('platform_settings')->insert(['group_name' => 'billing', 'key' => CheckoutSwitch::KEY, 'value' => 'true', 'created_at' => now(), 'updated_at' => now()]);
    $editor = blockLibraryUser(1, 'editor');
    $otherOwner = blockLibraryUser(2, 'owner');
    $nobody = User::factory()->create();
    $owner = blockLibraryUser(1, 'owner');
    $plan = fn (User $who) => fn () => app(OpenCheckout::class)->plan($who, 'SITEA000000000000000000001', 'plan.biz', 'monthly', OC_RETURN);

    expect($plan($editor))->toThrow(AuthorizationException::class)
        ->and($plan($otherOwner))->toThrow(AuthorizationException::class)
        ->and($plan($nobody))->toThrow(AuthorizationException::class)
        ->and(fn () => app(OpenCheckout::class)->services($nobody, 'SITEA000000000000000000001', ['service.write' => 1], null, OC_RETURN))
        ->toThrow(AuthorizationException::class)
        ->and(ocCounts()['checkouts'])->toBe(0);

    $opened = app(OpenCheckout::class)->services($owner, 'SITEA000000000000000000001', ['service.write' => 1], null, OC_RETURN);
    expect(fn () => app(CancelCheckout::class)->handle($owner, $opened->ulid))->toThrow(AuthorizationException::class)
        ->and(DB::table('billing_checkouts')->where('ulid', $opened->ulid)->value('status'))->toBe('open');
});

it('tells only staff that a website is not in use, and opens nothing for a customer in the trash', function (): void {
    DB::table('platform_settings')->insert(['group_name' => 'billing', 'key' => CheckoutSwitch::KEY, 'value' => 'true', 'created_at' => now(), 'updated_at' => now()]);
    $staff = ocStaff();
    $owner = blockLibraryUser(1, 'owner');
    $unknown = (string) Str::ulid();

    expect(fn () => app(OpenCheckout::class)->plan($owner, $unknown, 'plan.biz', 'monthly', OC_RETURN))->toThrow(AuthorizationException::class)
        ->and(ocRefusal(fn () => app(OpenCheckout::class)->plan($staff, $unknown, 'plan.biz', 'monthly', OC_RETURN)))->toBe(CheckoutRefused::SITE_NOT_FOUND);

    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['deleted_at' => now()]);
    expect(ocRefusal(fn () => app(OpenCheckout::class)->plan($staff, 'SITEA000000000000000000001', 'plan.biz', 'monthly', OC_RETURN)))
        ->toBe(CheckoutRefused::SITE_NOT_FOUND)
        ->and(fn () => app(OpenCheckout::class)->services($owner, 'SITEA000000000000000000001', ['service.write' => 1], null, OC_RETURN))
        ->toThrow(AuthorizationException::class)
        ->and(ocCounts())->toBe(['checkouts' => 0, 'subscriptions' => 0, 'lines' => 0, 'open' => 0]);
});

it('never opens a checkout while support staff are signed in as the customer', function (): void {
    DB::table('platform_settings')->insert(['group_name' => 'billing', 'key' => CheckoutSwitch::KEY, 'value' => 'true', 'created_at' => now(), 'updated_at' => now()]);
    $owner = blockLibraryUser(1, 'owner');
    ocSupportSession($owner);

    expect(fn () => app(OpenCheckout::class)->plan($owner, 'SITEA000000000000000000001', 'plan.biz', 'monthly', OC_RETURN))
        ->toThrow(AuthorizationException::class, __('admin.support.locked'))
        ->and(ocCounts()['checkouts'])->toBe(0);
});

it('never cancels a checkout in a support session, even for a member who is staff too', function (): void {
    $staff = ocStaff();
    $opened = app(OpenCheckout::class)->services($staff, 'SITEA000000000000000000001', ['service.write' => 1], null, OC_RETURN);
    ocSupportSession($staff);

    expect(fn () => app(CancelCheckout::class)->handle($staff, $opened->ulid))->toThrow(AuthorizationException::class, __('admin.support.locked'))
        ->and(DB::table('billing_checkouts')->where('ulid', $opened->ulid)->value('status'))->toBe('open');
});

it('keeps the checkout open with its lines when the gateway does not answer after the commit', function (): void {
    ocGateway('self', new GatewayUnavailable('down'));
    $opened = app(OpenCheckout::class)->services(ocStaff(), 'SITEA000000000000000000001', ['service.write' => 1], null, OC_RETURN);

    expect($opened->session)->toBeNull()
        ->and(DB::table('billing_checkouts')->where('ulid', $opened->ulid)->value('status'))->toBe('open')
        ->and(DB::table('billing_checkout_lines')->count())->toBe(1);
});

it('cancels the checkout it just opened when the gateway refuses it, and says why', function (): void {
    $staff = ocStaff();
    $gateway = ocGateway('self', new CheckoutRefused(CheckoutRefused::TRANSFER_ACCOUNT_MISSING));

    expect(ocRefusal(fn () => app(OpenCheckout::class)->plan($staff, 'SITEA000000000000000000001', 'plan.biz', 'monthly', OC_RETURN)))
        ->toBe(CheckoutRefused::TRANSFER_ACCOUNT_MISSING)
        ->and($gateway->opened)->toHaveCount(1)
        ->and(ocCounts()['open'])->toBe(0)
        ->and(DB::table('billing_checkouts')->value('status'))->toBe('cancelled')
        ->and(DB::table('subscriptions')->value('status'))->toBe('cancelled');

    ocGateway();
    app(OpenCheckout::class)->plan($staff, 'SITEA000000000000000000001', 'plan.biz', 'monthly', OC_RETURN);
    expect(ocCounts()['open'])->toBe(1);
});

it('withdraws the checkout it just opened when the gateway fails in any other way, and throws that failure as it came', function (): void {
    $gateway = ocGateway('self', new RuntimeException('the gateway broke'));

    expect(fn () => app(OpenCheckout::class)->plan(ocStaff(), 'SITEA000000000000000000001', 'plan.biz', 'monthly', OC_RETURN))
        ->toThrow(RuntimeException::class, 'the gateway broke')
        ->and(ocCounts()['open'])->toBe(0)
        ->and(DB::table('billing_checkouts')->value('status'))->toBe('cancelled')
        ->and(DB::table('subscriptions')->value('status'))->toBe('cancelled')
        ->and($gateway->cancelled)->toBe([(string) DB::table('billing_checkouts')->value('ulid')])
        ->and(DB::table('audit_logs')->where('action', 'billing.checkout.withdrawn')->count())->toBe(1);
});

it('still says why the gateway refused when the checkout cannot be withdrawn, and logs its order code for staff', function (): void {
    Log::spy();
    $code = null;
    // a transfer paid the checkout before the gateway's refusal came back: a paid checkout is never cancelled
    ocGateway('self', new CheckoutRefused(CheckoutRefused::TRANSFER_ACCOUNT_MISSING), function (CheckoutRequest $request) use (&$code): void {
        $code = $request->code;
        expect(ocPay($request->checkoutUlid, $request->amountVnd))->toBeNull();
    });

    expect(ocRefusal(fn () => app(OpenCheckout::class)->services(ocStaff(), 'SITEA000000000000000000001', ['service.write' => 1], null, OC_RETURN)))
        ->toBe(CheckoutRefused::TRANSFER_ACCOUNT_MISSING)
        ->and(DB::table('billing_checkouts')->value('status'))->toBe('paid');
    Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context): bool => $context['code'] === $code
        && str_contains($context['error'], CheckoutRefused::NOT_CANCELLABLE));
});

it('checks the totals against the lines inside the Action, so a wrong line fails there and nothing is kept', function (): void {
    $fired = false;
    DB::connection()->beforeExecuting(function (string $query) use (&$fired): void {
        if ($fired || ! str_starts_with($query, 'SET CONSTRAINTS')) {
            return;
        }
        $fired = true;
        DB::table('billing_checkout_lines')->insert([
            'checkout_id' => (int) DB::scalar('select max(id) from billing_checkouts'), 'item_id' => ocItem('service.write'), 'label' => 'Dòng thêm',
            'quantity' => 1, 'unit_price_vnd' => 1_000, 'net_vnd' => 1_000, 'tax_code' => 'vat', 'vat_rate_bp' => 1000,
        ]);
    });

    $caught = null;
    try {
        app(OpenCheckout::class)->plan(ocStaff(), 'SITEA000000000000000000001', 'plan.biz', 'monthly', OC_RETURN);
    } catch (QueryException $e) {
        $caught = $e;
    }

    expect($caught?->getSql())->toStartWith('SET CONSTRAINTS')
        ->and($caught?->getMessage())->toContain('are not its lines')
        ->and(ocCounts())->toBe(['checkouts' => 0, 'subscriptions' => 0, 'lines' => 0, 'open' => 0]);
});

it('draws another order code when the one drawn is taken', function (): void {
    $draw = fn (): Randomizer => new Randomizer(new Mt19937(20261211));
    $probe = $draw();
    $taken = $probe->getBytesFromString(OpenCheckout::CODE_ALPHABET, OpenCheckout::CODE_LENGTH);
    $next = $probe->getBytesFromString(OpenCheckout::CODE_ALPHABET, OpenCheckout::CODE_LENGTH);
    app()->instance(Randomizer::class, $draw());
    $staff = ocStaff();
    DB::transaction(function () use ($taken): void {
        $id = DB::table('billing_checkouts')->insertGetId([
            'ulid' => (string) Str::ulid(), 'code' => $taken, 'tenant_id' => 1, 'site_id' => 2, 'purpose' => 'service', 'net_vnd' => 100_000,
            'vat_vnd' => 10_000, 'amount_vnd' => 110_000, 'pricing_version' => 1, 'status' => 'open', 'gateway' => 'self', 'expires_at' => now()->addDays(3),
        ]);
        DB::table('billing_checkout_lines')->insert([
            'checkout_id' => $id, 'item_id' => ocItem('service.write'), 'label' => 'Dịch vụ', 'quantity' => 1, 'unit_price_vnd' => 100_000,
            'net_vnd' => 100_000, 'tax_code' => 'vat', 'vat_rate_bp' => 1000,
        ]);
    });

    expect(app(OpenCheckout::class)->plan($staff, 'SITEA000000000000000000001', 'plan.biz', 'monthly', OC_RETURN)->code)->toBe($next)
        ->and($next)->not->toBe($taken);
});

it('says in plain words why a scheduled price a checkout or a subscription holds is not cancelled, and cancels it once released', function (): void {
    $staff = ocStaff();
    $scheduled = ocPrice('plan.biz', 349_000, 20);
    // a renewal paid early on the scheduled price, as the renewal run writes it
    $held = ocCheckoutOf((int) DB::table('subscriptions')->where('ulid', ocRunning())->value('id'), 'renew', $scheduled, 349_000);
    $cancelPrice = function () use ($staff): ?string {
        try {
            app(CancelScheduledPrice::class)->handle($staff, 'plan.biz');
        } catch (CatalogChangeRejected $e) {
            return $e->reason;
        }

        return null;
    };

    expect($cancelPrice())->toBe(BillingRefusal::HELD_BY_CHECKOUT)
        ->and(__('admin.pricing_err_held_checkout'))->not->toBe('admin.pricing_err_held_checkout');

    app(CancelCheckout::class)->handle($staff, $held);
    expect($cancelPrice())->toBeNull()
        ->and(DB::table('billing_item_prices')->where('id', $scheduled)->value('cancelled_at'))->not->toBeNull()
        ->and(DB::table('subscriptions')->value('status'))->toBe('active');                       // a renewal's cancel leaves its plan running

    // a pending subscription may wait on a scheduled price too
    $again = ocPrice('plan.biz', 359_000, 25);
    DB::table('subscriptions')->insert([
        'ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'site_id' => 2, 'item_id' => ocItem('plan.biz'), 'kind' => 'plan', 'quantity' => 1,
        'cycle' => 'monthly', 'price_id' => $again, 'status' => 'pending',
    ]);
    expect($cancelPrice())->toBe(BillingRefusal::HELD_BY_SUBSCRIPTION);
});

it('cancels only a checkout waiting for payment, and says so for a paid or unknown one', function (): void {
    $staff = ocStaff();
    $opened = app(OpenCheckout::class)->services($staff, 'SITEA000000000000000000001', ['service.write' => 1], null, OC_RETURN);
    DB::table('billing_checkouts')->where('ulid', $opened->ulid)->update([
        'status' => 'paid', 'gateway_ref' => 'FT26345A', 'received_vnd' => $opened->amountVnd, 'paid_at' => now(), 'applied_at' => now(),
    ]);

    expect(ocRefusal(fn () => app(CancelCheckout::class)->handle($staff, $opened->ulid)))->toBe(CheckoutRefused::NOT_CANCELLABLE)
        ->and(ocRefusal(fn () => app(CancelCheckout::class)->handle($staff, (string) Str::ulid())))->toBe(CheckoutRefused::CHECKOUT_NOT_FOUND);
});

it('turns a payment the database refuses into a plain reason: less than due, or a transfer that paid another checkout', function (): void {
    $staff = ocStaff();
    $one = app(OpenCheckout::class)->services($staff, 'SITEA000000000000000000001', ['service.write' => 1], null, OC_RETURN);
    $two = app(OpenCheckout::class)->services($staff, 'SITEB000000000000000000001', ['service.write' => 1], null, OC_RETURN);
    $pay = fn (string $ulid, int $vnd, bool $applied = true): ?string => ($e = ocPay($ulid, $vnd, applied: $applied)) === null ? null
        : BillingRefusal::payment($e, $vnd, (int) DB::table('billing_checkouts')->where('ulid', $ulid)->value('amount_vnd'))?->reason ?? 'raw';

    expect($pay($one->ulid, $one->amountVnd - 1))->toBe(CheckoutRefused::UNDERPAID)
        ->and($pay($one->ulid, $one->amountVnd, applied: false))->toBe('raw')                     // the same CHECK, another fault: never "underpaid"
        ->and($pay($one->ulid, $one->amountVnd))->toBeNull()
        ->and($pay($two->ulid, $two->amountVnd))->toBe(CheckoutRefused::REFERENCE_TAKEN)
        ->and((new CheckoutRefused(CheckoutRefused::UNDERPAID))->text())->not->toBe('billing.refusal.underpaid');
});

it('has every refusal in plain words', function (string $reason): void {
    expect((new CheckoutRefused($reason))->text())->not->toBe('billing.refusal.'.$reason);
})->with(array_values(array_filter((new ReflectionClass(CheckoutRefused::class))->getConstants(), is_string(...))));

/*
 * A custom plan: the website's features chosen one by one, priced by QuoteSiteComposition.
 */

const OC_CUSTOM = ['feature.intro' => 1, 'feature.news' => 1, 'feature.svc' => 1];       // 377 000, 2 tasks → 349 000

/** Opens OC_CUSTOM (or $features) for website A as $who. */
function ocCustom(?User $who = null, ?array $features = null, ?int $commitment = null): OpenedCheckout
{
    return app(OpenCheckout::class)->composition($who ?? ocStaff(), 'SITEA000000000000000000001', $features ?? OC_CUSTOM, $commitment, 'monthly', OC_RETURN);
}

/** @return list<array{0: int, 1: int, 2: int, 3: int, 4: int, 5: int, 6: string, 7: int}> item, quantity, price row, unit, discount, net, tax code, rate */
function ocSetLines(int $set): array
{
    return DB::table('subscription_items')->where('set_id', $set)->orderBy('feature_item_id')->get()
        ->map(fn ($l): array => [(int) $l->feature_item_id, (int) $l->qty, (int) $l->price_id, (int) $l->unit_price_vnd, (int) $l->discount_vnd,
            (int) $l->net_vnd, $l->tax_code, (int) $l->vat_rate_bp])->all();
}

/** @return list<array{0: int, 1: int, 2: int, 3: int, 4: int, 5: int, 6: string, 7: int}> the same, of checkout $ulid's lines */
function ocCheckoutLines(string $ulid): array
{
    return DB::table('billing_checkout_lines as l')->join('billing_checkouts as c', 'c.id', '=', 'l.checkout_id')->where('c.ulid', $ulid)
        ->orderBy('l.item_id')->get(['l.*'])
        ->map(fn ($l): array => [(int) $l->item_id, (int) $l->quantity, (int) $l->price_id, (int) $l->unit_price_vnd, (int) $l->discount_vnd,
            (int) $l->net_vnd, $l->tax_code, (int) $l->vat_rate_bp])->all();
}

/**
 * Website 1's pending custom plan holding feature.intro, with the one checkout of it expired unpaid, written
 * by hand: [subscription id, set id, checkout reference].
 *
 * @return array{0: int, 1: int, 2: string}
 */
function ocExpiredCustom(): array
{
    $ulid = (string) Str::ulid();
    [$subscription, $set] = DB::transaction(function () use ($ulid): array {
        $subscription = (int) DB::table('subscriptions')->insertGetId([
            'ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'site_id' => 1, 'item_id' => ocItem('plan.custom'), 'kind' => 'plan', 'quantity' => 1,
            'cycle' => 'monthly', 'price_id' => null, 'status' => 'pending',
        ]);
        $checkout = (int) DB::table('billing_checkouts')->insertGetId([
            'ulid' => $ulid, 'code' => 'HAND'.Str::upper(Str::random(8)), 'tenant_id' => 1, 'site_id' => 1, 'subscription_id' => $subscription,
            'purpose' => 'new', 'cycle' => 'monthly', 'net_vnd' => 229_000, 'vat_vnd' => 22_900, 'amount_vnd' => 251_900, 'pricing_version' => 1,
            'status' => 'open', 'gateway' => 'self', 'expires_at' => DB::raw("now() + interval '1 millisecond'"),
        ]);
        $line = ['item_id' => ocItem('feature.intro'), 'price_id' => ocPriceNow('feature.intro'), 'quantity' => 1, 'unit_price_vnd' => 229_000,
            'net_vnd' => 229_000, 'tax_code' => 'vat', 'vat_rate_bp' => 1000];
        DB::table('billing_checkout_lines')->insert(['checkout_id' => $checkout, 'label' => 'Giới thiệu', ...$line]);
        $set = (int) DB::table('subscription_item_sets')->insertGetId([
            'subscription_id' => $subscription, 'state' => 'current', 'reason' => 'new', 'checkout_id' => $checkout, 'ai_words' => 5_000,
            'ai_images' => 5, 'current_from' => now(),
        ]);
        DB::table('subscription_items')->insert([
            'subscription_id' => $subscription, 'set_id' => $set, 'feature_item_id' => $line['item_id'], 'price_id' => $line['price_id'], 'qty' => 1,
            'unit_price_vnd' => 229_000, 'discount_vnd' => 0, 'net_vnd' => 229_000, 'tax_code' => 'vat', 'vat_rate_bp' => 1000,
        ]);

        return [$subscription, $set];
    });
    for ($i = 0; $i < 100 && ! DB::scalar('select expires_at < clock_timestamp() from billing_checkouts where ulid = ?', [$ulid]); $i++) {
        usleep(2_000);
    }
    DB::table('billing_checkouts')->where('ulid', $ulid)->update(['status' => 'expired']);

    return [$subscription, $set, $ulid];
}

it('opens a custom plan: a pending subscription on the custom plan, holding in force the lines the checkout bills', function (): void {
    $staff = ocStaff();
    $opened = ocCustom($staff);

    $checkout = DB::table('billing_checkouts')->where('ulid', $opened->ulid)->first();
    $subscription = DB::table('subscriptions')->first();
    $set = DB::table('subscription_item_sets')->first();
    $snapshot = json_decode($checkout->composition, true);

    expect($opened->amountVnd)->toBe(383_900)
        ->and([$checkout->purpose, $checkout->cycle, $checkout->status, (int) $checkout->subscription_id])->toBe(['new', 'monthly', 'open', (int) $subscription->id])
        ->and([(int) $checkout->net_vnd, (int) $checkout->vat_vnd, (int) $checkout->amount_vnd])->toBe([349_000, 34_900, 383_900])
        ->and((int) $checkout->pricing_version)->toBe(CatalogSettings::version())
        ->and($snapshot)->toMatchArray(['kind' => 'custom', 'features' => OC_CUSTOM, 'commitment_months' => null, 'cycle' => 'monthly',
            'priced_as' => null, 'floor_raised' => false, 'ai' => ['words' => 7_000, 'images' => 7], 'pending' => []])
        // the custom plan names no price: what it pays is the set it holds
        ->and([$subscription->status, (int) $subscription->item_id, $subscription->price_id, $subscription->cycle, $subscription->commitment_months])
        ->toBe(['pending', ocItem('plan.custom'), null, 'monthly', null])
        ->and(DB::table('subscription_item_sets')->count())->toBe(1)
        ->and([$set->state, $set->reason, (int) $set->checkout_id, (int) $set->ai_words, (int) $set->ai_images, (int) $set->subscription_id])
        ->toBe(['current', 'new', (int) $checkout->id, 7_000, 7, (int) $subscription->id])
        ->and($set->current_from)->not->toBeNull()
        ->and(ocSetLines((int) $set->id))->toBe(ocCheckoutLines($opened->ulid))->toHaveCount(3)
        ->and(array_sum(array_column(ocSetLines((int) $set->id), 5)))->toBe(349_000)
        ->and(DB::table('audit_logs')->where('action', 'billing.checkout.opened')->count())->toBe(1);
});

it('keeps on the custom plan\'s subscription the commitment it was priced with', function (): void {
    DB::connection('pgsql_admin')->table('billing_discount_rules')->insert([
        'group_key' => 'custom_pack', 'basis' => 'commitment_months', 'min_value' => 12, 'discount_bp' => 300,
        'effective_from' => DB::raw("clock_timestamp() - interval '1 minute'"),
    ]);
    $opened = ocCustom(commitment: 12);

    expect((int) DB::table('subscriptions')->value('commitment_months'))->toBe(12)
        ->and(json_decode((string) DB::table('billing_checkouts')->where('ulid', $opened->ulid)->value('composition'), true)['commitment_months'])->toBe(12)
        ->and((int) DB::table('billing_checkouts')->where('ulid', $opened->ulid)->value('net_vnd'))->toBe(339_000);   // 5 + 3 %
});

it('opens the ready plan a composition is exactly, with no set and no commitment', function (): void {
    $opened = ocCustom(features: ['feature.lp' => 1]);
    $subscription = DB::table('subscriptions')->first();

    expect(ocCheckoutLines($opened->ulid))->toBe([[ocItem('plan.lpk'), 1, ocPriceNow('plan.lpk'), 129_000, 0, 129_000, 'vat', 1000]])
        ->and([(int) $subscription->item_id, (int) $subscription->price_id, $subscription->commitment_months])
        ->toBe([ocItem('plan.lpk'), ocPriceNow('plan.lpk'), null])
        ->and(DB::table('subscription_item_sets')->count())->toBe(0)
        ->and(json_decode((string) DB::table('billing_checkouts')->value('composition'), true)['priced_as'])->toBe('plan.lpk');
});

it('opens a custom plan priced through a ready plan it holds as the features it holds, with that plan\'s AI', function (): void {
    $features = ['feature.intro' => 1, 'feature.news' => 1, 'feature.svc' => 1, 'feature.proj' => 1, 'feature.jobs' => 1];
    $opened = ocCustom(features: $features);
    $set = DB::table('subscription_item_sets')->sole();

    // «biz» 299 000 + jobs 39 000 = 329 000, shared over the five features; never a line of the ready plan
    expect((int) DB::table('billing_checkouts')->value('net_vnd'))->toBe(329_000)
        ->and(ocSetLines((int) $set->id))->toBe(ocCheckoutLines($opened->ulid))->toHaveCount(5)
        ->and(array_column(ocSetLines((int) $set->id), 0))->not->toContain(ocItem('plan.biz'))
        ->and([(int) $set->ai_words, (int) $set->ai_images])->toBe([10_000, 10])
        ->and((int) DB::table('subscriptions')->value('item_id'))->toBe(ocItem('plan.custom'));
});

it('retires the set a pending custom plan held when the website buys a ready plan instead, and the other way round', function (): void {
    [$subscription, $old, $expired] = ocExpiredCustom();

    $plan = app(OpenCheckout::class)->plan(ocStaff(), 'SITEA000000000000000000001', 'plan.biz', 'monthly', OC_RETURN);

    expect(DB::table('subscription_item_sets')->where('id', $old)->first(['state', 'retired_at']))->toMatchArray(['state' => 'retired'])
        ->and(DB::table('subscription_item_sets')->where('id', $old)->value('retired_at'))->not->toBeNull()
        ->and(DB::table('billing_checkouts')->where('ulid', $expired)->value('status'))->toBe('cancelled')
        ->and([(int) DB::table('subscriptions')->where('id', $subscription)->value('item_id'), DB::table('subscriptions')->count()])
        ->toBe([ocItem('plan.biz'), 1]);

    // the ready plan's checkout expires unpaid; the customer puts a custom plan together instead
    app(CancelCheckout::class)->handle(ocStaff(), $plan->ulid);
    [$second] = ocExpiredFirstPlan();
    $custom = ocCustom();

    expect(DB::table('subscriptions')->where('id', $second)->first(['item_id', 'price_id', 'status']))
        ->toEqual((object) ['item_id' => ocItem('plan.custom'), 'price_id' => null, 'status' => 'pending'])
        ->and(DB::table('subscription_item_sets')->where('subscription_id', $second)->where('state', 'current')->count())->toBe(1)
        ->and(ocSetLines((int) DB::table('subscription_item_sets')->where('subscription_id', $second)->value('id')))->toBe(ocCheckoutLines($custom->ulid));
});

it('puts a pending custom plan on a new set when its checkout expired and the customer chooses again', function (): void {
    [$subscription, $old] = ocExpiredCustom();

    $opened = ocCustom();
    $new = DB::table('subscription_item_sets')->where('subscription_id', $subscription)->where('state', 'current')->value('id');

    expect(DB::table('subscription_item_sets')->where('id', $old)->value('state'))->toBe('retired')
        ->and((int) $new)->not->toBe($old)
        ->and(ocSetLines((int) $new))->toBe(ocCheckoutLines($opened->ulid))->toHaveCount(3);
});

it('tells the buyer the next scheduled price of each item bought, read in one query, and records it with the checkout', function (): void {
    $news = ocPrice('feature.news', 109_000, 20);
    ocPrice('feature.news', 119_000, 40);                                                    // a later one: only the next is told
    $cancelled = ocPrice('feature.svc', 59_000, 10);
    DB::connection('pgsql_admin')->table('billing_item_prices')->where('id', $cancelled)->update(['cancelled_at' => now()]);
    $reads = 0;
    DB::listen(function ($q) use (&$reads): void {
        $reads += str_contains($q->sql, 'effective_from > clock_timestamp()') ? 1 : 0;
    });

    $opened = ocCustom();
    $from = CarbonImmutable::parse((string) DB::table('billing_item_prices')->where('id', $news)->value('effective_from'))->utc();
    $told = [['code' => 'feature.news', 'price_vnd' => 109_000, 'yearly_months' => null, 'apply_to' => 'renewal',
        'effective_from' => $from->format('Y-m-d\TH:i:s.uP')]];

    expect($opened->pendingPrices)->toBe($told)
        ->and($reads)->toBe(1)
        ->and(json_decode((string) DB::table('billing_checkouts')->where('ulid', $opened->ulid)->value('composition'), true)['pending'])->toEqual($told);           // jsonb keeps its own key order

    // a ready plan's checkout tells it too; it keeps no snapshot
    app(CancelCheckout::class)->handle(ocStaff(), $opened->ulid);
    ocPrice('plan.biz', 319_000, 20);
    $plan = app(OpenCheckout::class)->plan(ocStaff(), 'SITEA000000000000000000001', 'plan.biz', 'monthly', OC_RETURN);

    expect(array_column($plan->pendingPrices, 'price_vnd', 'code'))->toBe(['plan.biz' => 319_000])
        ->and(DB::table('billing_checkouts')->where('ulid', $plan->ulid)->value('composition'))->toBeNull();

    // what each buyer was told is kept with the opening's Audit line, the ready plan's included
    $told = DB::table('audit_logs')->where('action', 'billing.checkout.opened')->orderBy('id')->pluck('meta')
        ->map(fn ($meta): array => array_column(json_decode((string) $meta, true)['pending'], 'price_vnd', 'code'))->all();
    expect($told)->toBe([['feature.news' => 109_000], ['plan.biz' => 319_000]]);
});

it('retires the custom plan\'s set with its subscription when its checkout is cancelled or withdrawn', function (): void {
    $staff = ocStaff();
    $opened = ocCustom($staff);
    app(CancelCheckout::class)->handle($staff, $opened->ulid);

    expect(DB::table('subscriptions')->value('status'))->toBe('cancelled')
        ->and(DB::table('subscription_item_sets')->pluck('state')->all())->toBe(['retired'])
        ->and(json_decode((string) DB::table('audit_logs')->where('action', 'billing.checkout.cancelled')->value('meta'), true))
        ->toMatchArray(['subscription_cancelled' => true, 'sets_retired' => 1]);

    ocGateway('self', new RuntimeException('the gateway broke'));
    expect(fn () => ocCustom($staff))->toThrow(RuntimeException::class, 'the gateway broke')
        ->and(DB::table('subscription_item_sets')->where('state', '<>', 'retired')->count())->toBe(0)
        ->and(DB::table('subscription_item_sets')->count())->toBe(2);
});

it('retires an upgrade waiting on its checkout when that checkout is cancelled, and keeps the set in force', function (): void {
    $intro = ['feature_item_id' => ocItem('feature.intro'), 'price_id' => ocPriceNow('feature.intro'), 'unit_price_vnd' => 229_000, 'net_vnd' => 229_000];
    $news = ['feature_item_id' => ocItem('feature.news'), 'price_id' => ocPriceNow('feature.news'), 'unit_price_vnd' => 99_000, 'net_vnd' => 99_000];
    $line = fn (int $sub, int $set, array $l): bool => DB::table('subscription_items')->insert([
        'subscription_id' => $sub, 'set_id' => $set, 'qty' => 1, 'discount_vnd' => 0, 'tax_code' => 'vat', 'vat_rate_bp' => 1000, ...$l,
    ]);
    [$sub, $current] = DB::transaction(function () use ($intro, $line): array {
        $sub = (int) DB::table('subscriptions')->insertGetId([
            'ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'site_id' => 1, 'item_id' => ocItem('plan.custom'), 'kind' => 'plan', 'quantity' => 1,
            'cycle' => 'monthly', 'price_id' => null, 'status' => 'active', 'current_period_start' => now()->subDays(5), 'current_period_end' => now()->addDays(25),
        ]);
        $set = (int) DB::table('subscription_item_sets')->insertGetId([
            'subscription_id' => $sub, 'state' => 'current', 'reason' => 'manual', 'ai_words' => 0, 'ai_images' => 0, 'current_from' => now(),
        ]);
        $line($sub, $set, $intro);

        return [$sub, $set];
    });
    $ulid = (string) Str::ulid();
    $staged = DB::transaction(function () use ($sub, $ulid, $intro, $news, $line): int {
        $checkout = (int) DB::table('billing_checkouts')->insertGetId([
            'ulid' => $ulid, 'code' => 'HAND'.Str::upper(Str::random(8)), 'tenant_id' => 1, 'site_id' => 1, 'subscription_id' => $sub,
            'purpose' => 'upgrade', 'cycle' => 'monthly', 'net_vnd' => 99_000, 'vat_vnd' => 9_900, 'amount_vnd' => 108_900, 'pricing_version' => 1,
            'status' => 'open', 'gateway' => 'self', 'expires_at' => DB::raw("now() + interval '7 days'"),
        ]);
        DB::table('billing_checkout_lines')->insert(['checkout_id' => $checkout, 'item_id' => $news['feature_item_id'], 'price_id' => $news['price_id'],
            'label' => 'Tin tức', 'quantity' => 1, 'unit_price_vnd' => 99_000, 'net_vnd' => 99_000, 'tax_code' => 'vat', 'vat_rate_bp' => 1000]);
        $set = (int) DB::table('subscription_item_sets')->insertGetId([
            'subscription_id' => $sub, 'state' => 'staged', 'reason' => 'upgrade', 'checkout_id' => $checkout, 'ai_words' => 0, 'ai_images' => 0,
        ]);
        $line($sub, $set, $intro);
        $line($sub, $set, $news);

        return $set;
    });

    app(CancelCheckout::class)->handle(ocStaff(), $ulid);

    expect(DB::table('subscription_item_sets')->where('id', $staged)->value('state'))->toBe('retired')
        ->and(DB::table('subscription_item_sets')->where('id', $current)->value('state'))->toBe('current')
        ->and(DB::table('subscriptions')->where('id', $sub)->value('status'))->toBe('active')
        ->and(DB::table('billing_checkouts')->where('ulid', $ulid)->value('status'))->toBe('cancelled');
});

it('asks notice for a rise of a feature a custom plan holds, counted when it opens, and none once that plan is cancelled', function (): void {
    $staff = ocStaff();
    $opened = ocCustom($staff);
    $rise = fn (): ?string => (function () use ($staff): ?string {
        try {
            app(SchedulePrice::class)->handle($staff, 'feature.intro', ['price_vnd' => 249_000]);
        } catch (CatalogChangeRejected $e) {
            return $e->reason;
        }

        return null;
    })();

    expect(DB::table('billing_item_counters')->where('item_id', ocItem('feature.intro'))->value('active_count'))->toBe(1)
        ->and($rise())->toBe('notice');

    app(CancelCheckout::class)->handle($staff, $opened->ulid);

    expect(DB::table('billing_item_counters')->where('item_id', ocItem('feature.intro'))->value('active_count'))->toBe(0)
        ->and($rise())->toBeNull();
});

it('refuses a custom plan to who may not pay, and in a support session, writing nothing', function (): void {
    DB::table('platform_settings')->insert(['group_name' => 'billing', 'key' => CheckoutSwitch::KEY, 'value' => 'true', 'created_at' => now(), 'updated_at' => now()]);
    $owner = blockLibraryUser(1, 'owner');

    expect(fn () => ocCustom(blockLibraryUser(1, 'editor')))->toThrow(AuthorizationException::class)
        ->and(fn () => ocCustom(blockLibraryUser(2, 'owner')))->toThrow(AuthorizationException::class);

    ocSupportSession($owner);

    expect(fn () => ocCustom($owner))->toThrow(AuthorizationException::class, __('admin.support.locked'))
        ->and(ocCounts()['checkouts'])->toBe(0)
        ->and(DB::table('subscription_item_sets')->count())->toBe(0);
});

it('records no commitment for a composition that is exactly a ready plan, as its subscription holds none', function (): void {
    DB::connection('pgsql_admin')->table('billing_discount_rules')->insert([
        'group_key' => 'custom_pack', 'basis' => 'commitment_months', 'min_value' => 12, 'discount_bp' => 300,
        'effective_from' => DB::raw("clock_timestamp() - interval '1 minute'"),
    ]);
    $opened = ocCustom(features: ['feature.lp' => 1], commitment: 12);
    $snapshot = json_decode((string) DB::table('billing_checkouts')->where('ulid', $opened->ulid)->value('composition'), true);

    // the ready plan's price, which takes no commitment step: nobody is bound for a discount never given
    expect([$snapshot['priced_as'], $snapshot['commitment_months'], $snapshot['discount_bp']])->toBe(['plan.lpk', null, 0])
        ->and(DB::table('subscriptions')->value('commitment_months'))->toBeNull()
        ->and((int) DB::table('billing_checkouts')->where('ulid', $opened->ulid)->value('net_vnd'))->toBe(129_000);
});

it('refuses as the catalog changing a custom plan priced, under the locks, through a ready plan it did not lock', function (): void {
    $admin = DB::connection('pgsql_admin');
    $admin->table('plans')->where('key', 'biz')->update(['is_active' => false]);
    CatalogSettings::bumpVersion();
    $features = ['feature.intro' => 1, 'feature.news' => 1, 'feature.svc' => 1, 'feature.proj' => 1, 'feature.jobs' => 1];
    // «biz» goes on sale once the features are locked: the second price runs through it (329 000, not 419 000)
    $done = false;
    DB::listen(function ($q) use (&$done, $admin): void {
        if (! $done && str_contains($q->sql, 'from billing_items where id in') && str_contains($q->sql, 'FOR KEY SHARE')) {
            $done = true;
            $admin->table('plans')->where('key', 'biz')->update(['is_active' => true]);
        }
    });

    expect(ocRefusal(fn () => ocCustom(features: $features)))->toBe(QuoteRefused::CATALOG_CHANGING)
        ->and($done)->toBeTrue()
        ->and(ocCounts()['checkouts'])->toBe(0)
        ->and(DB::table('subscription_item_sets')->count())->toBe(0);
});

it('refuses a custom plan in plain words while the catalog holds none, and still opens a composition that is a ready plan', function (): void {
    $admin = DB::connection('pgsql_admin');
    $admin->table('billing_items')->where('code', 'plan.custom')->delete();
    $admin->table('plans')->where('key', 'custom')->delete();

    expect(ocRefusal(fn () => ocCustom()))->toBe(CheckoutRefused::CUSTOM_PLAN_MISSING)
        ->and(ocCounts()['checkouts'])->toBe(0)
        ->and(ocRefusal(fn () => ocCustom(features: ['feature.lp' => 1])))->toBeNull();
});

it('checks the sets inside a cancellation, after its last write and before its commit', function (): void {
    $staff = ocStaff();
    $opened = ocCustom($staff);
    $sql = [];
    DB::listen(function ($q) use (&$sql): void {
        $sql[] = $q->sql;
    });

    app(CancelCheckout::class)->handle($staff, $opened->ulid);

    $immediate = array_search('SET CONSTRAINTS ALL IMMEDIATE', $sql, true);
    $lastSetWrite = max(array_keys(array_filter($sql, fn (string $q): bool => str_starts_with($q, 'update subscription_item_sets'))));
    expect($immediate)->toBeInt()->toBeGreaterThan($lastSetWrite)
        ->and(DB::table('subscription_item_sets')->pluck('state')->all())->toBe(['retired']);
});

it('enters the sets stage when it cancels a checkout, so nothing is locked after a cancellation', function (): void {
    $staff = ocStaff();
    $opened = ocCustom($staff);

    expect(fn () => BillingLocks::run(function (BillingLocks $locks) use ($staff, $opened): void {
        CheckoutCancellation::cancel($locks, $staff, $locks->checkout($opened->ulid) ?? throw new LogicException, null, 'billing.checkout.cancelled');
        $locks->checkout($opened->ulid);
    }))->toThrow(LogicException::class, 'checkout came too late')
        ->and(DB::table('billing_checkouts')->where('ulid', $opened->ulid)->value('status'))->toBe('open');
});

/*
 * «Khách đang dùng» of what a custom plan holds (billing_item_counters): each feature of its set and the
 * custom plan item, once per subscription still running, moved in the transaction that changes the set.
 */

/** @return array<string, int> code => its counter, for $codes */
function ocCounters(array $codes): array
{
    $counts = [];
    foreach ($codes as $code) {
        $counts[$code] = (int) DB::table('billing_item_counters')->where('item_id', ocItem($code))->value('active_count');
    }

    return $counts;
}

/** Every counter is what billing:reconcile-counters counts: nothing drifted. */
function ocCountersInStep(): void
{
    test()->artisan('billing:reconcile-counters', ['--dry-run' => true])
        ->expectsOutputToContain('0 item counter(s) drifted (dry run: nothing corrected).')->assertSuccessful();
}

const OC_COUNTED = ['feature.intro', 'feature.news', 'feature.svc', 'feature.lp', 'plan.custom'];

it('counts each feature of a custom plan and the custom plan once per subscription, as it opens', function (): void {
    $staff = ocStaff();
    ocCountersInStep();

    ocCustom($staff);
    expect(ocCounters(OC_COUNTED))->toBe(['feature.intro' => 1, 'feature.news' => 1, 'feature.svc' => 1, 'feature.lp' => 0, 'plan.custom' => 1]);
    ocCountersInStep();

    siteBToSecondCustomer();                                                        // one customer, one website waiting for payment
    app(OpenCheckout::class)->composition($staff, 'SITEB000000000000000000001', OC_CUSTOM, null, 'monthly', OC_RETURN);
    expect(ocCounters(OC_COUNTED))->toBe(['feature.intro' => 2, 'feature.news' => 2, 'feature.svc' => 2, 'feature.lp' => 0, 'plan.custom' => 2]);
    ocCountersInStep();
});

it('moves the counters when a pending custom plan is pointed at other features, then at a ready plan, and back when that is cancelled', function (): void {
    $staff = ocStaff();
    // website 1 waits on an expired custom plan holding feature.intro, written by hand: the nightly count takes it in
    ocExpiredCustom();
    $this->artisan('billing:reconcile-counters')->assertSuccessful();
    expect(ocCounters(OC_COUNTED))->toBe(['feature.intro' => 1, 'feature.news' => 0, 'feature.svc' => 0, 'feature.lp' => 0, 'plan.custom' => 1]);

    $opened = ocCustom($staff, ['feature.lp' => 1, 'feature.news' => 1]);
    expect(ocCounters(OC_COUNTED))->toBe(['feature.intro' => 0, 'feature.news' => 1, 'feature.svc' => 0, 'feature.lp' => 1, 'plan.custom' => 1]);
    ocCountersInStep();

    // that checkout is cancelled too (the pending plan with it), and the next is a ready plan
    app(CancelCheckout::class)->handle($staff, $opened->ulid);
    expect(ocCounters(OC_COUNTED))->toBe(array_fill_keys(OC_COUNTED, 0));
    ocExpiredCustom();
    $this->artisan('billing:reconcile-counters')->assertSuccessful();
    $ready = app(OpenCheckout::class)->plan($staff, 'SITEA000000000000000000001', 'plan.biz', 'monthly', OC_RETURN);

    // the ready plan the website waits to pay for counts it, its customer being on none
    expect(ocCounters(OC_COUNTED))->toBe(array_fill_keys(OC_COUNTED, 0))
        ->and(ocCounters(['plan.biz']))->toBe(['plan.biz' => 1]);
    ocCountersInStep();

    app(CancelCheckout::class)->handle($staff, $ready->ulid);
    expect(ocCounters(['plan.biz']))->toBe(['plan.biz' => 0]);
    ocCountersInStep();
});

it('takes a custom plan the gateway did not take off the counters with it', function (): void {
    ocGateway('self', new CheckoutRefused(CheckoutRefused::TRANSFER_ACCOUNT_MISSING));

    expect(ocRefusal(fn () => ocCustom()))->toBe(CheckoutRefused::TRANSFER_ACCOUNT_MISSING)
        ->and(DB::table('billing_checkouts')->value('status'))->toBe('cancelled')
        ->and(ocCounters(OC_COUNTED))->toBe(array_fill_keys(OC_COUNTED, 0));
    ocCountersInStep();
});

it('recounts what running custom plans hold and corrects a drifted counter, a missing one included', function (): void {
    ocCustom();
    DB::table('billing_item_counters')->where('item_id', ocItem('feature.intro'))->update(['active_count' => 5]);
    DB::table('billing_item_counters')->where('item_id', ocItem('plan.custom'))->delete();

    $this->artisan('billing:reconcile-counters', ['--dry-run' => true])
        ->expectsOutputToContain('feature.intro: 5 → 1')
        ->expectsOutputToContain('plan.custom: missing → 1')
        ->expectsOutputToContain('2 item counter(s) drifted (dry run: nothing corrected).')
        ->assertSuccessful();
    $this->artisan('billing:reconcile-counters')->expectsOutputToContain('Corrected 2 item counter(s).')->assertSuccessful();

    expect(ocCounters(OC_COUNTED))->toBe(['feature.intro' => 1, 'feature.news' => 1, 'feature.svc' => 1, 'feature.lp' => 0, 'plan.custom' => 1]);
    ocCountersInStep();

    // a cancelled plan holds nothing, whatever its sets say
    DB::table('billing_checkouts')->update(['status' => 'cancelled']);
    DB::connection('pgsql_admin')->table('subscriptions')->update(['status' => 'cancelled']);
    $this->artisan('billing:reconcile-counters')->expectsOutputToContain('Corrected 4 item counter(s).')->assertSuccessful();
    expect(ocCounters(OC_COUNTED))->toBe(array_fill_keys(OC_COUNTED, 0));
});

it('records no commitment its discount never reached: the cap took it away', function (): void {
    $admin = DB::connection('pgsql_admin');
    $admin->table('billing_discount_rules')->insert([
        ['group_key' => 'custom_pack', 'basis' => 'commitment_months', 'min_value' => 12, 'discount_bp' => 300,
            'effective_from' => DB::raw("clock_timestamp() - interval '1 minute'")],
        // two tasks give 5 % already: a 5 % cap leaves the commitment nothing to add
        ['group_key' => 'custom_pack', 'basis' => 'cap', 'min_value' => 0, 'discount_bp' => 500,
            'effective_from' => DB::raw("clock_timestamp() - interval '1 minute'")],
    ]);
    $opened = ocCustom(commitment: 12);

    expect(DB::table('subscriptions')->value('commitment_months'))->toBeNull()
        ->and(json_decode((string) DB::table('billing_checkouts')->where('ulid', $opened->ulid)->value('composition'), true)['commitment_months'])->toBeNull()
        ->and((int) DB::table('billing_checkouts')->where('ulid', $opened->ulid)->value('net_vnd'))->toBe(349_000);
});

it('records on the checkout line and the set line the part of the discount the tiers take off', function (): void {
    $opened = ocCustom(null, [...OC_CUSTOM, 'feature.lang' => 3]);
    $saving = fn (string $table, string $item): array => DB::table($table)->orderBy($item)->pluck('tier_saving_vnd', $item)->map(fn ($v): int => (int) $v)->all();
    $lang = ocItem('feature.lang');

    // three languages: 199 000 + 2 × 149 000, so 100 000 of the line's discount is the tiers'
    $expected = [ocItem('feature.intro') => 0, ocItem('feature.news') => 0, ocItem('feature.svc') => 0, $lang => 100_000];
    ksort($expected);
    expect($saving('billing_checkout_lines', 'item_id'))->toBe($expected)
        ->and($saving('subscription_items', 'feature_item_id'))->toBe($saving('billing_checkout_lines', 'item_id'))
        ->and((int) DB::table('billing_checkout_lines')->where('item_id', $lang)->value('discount_vnd'))->toBeGreaterThanOrEqual(100_000)
        ->and(ocSetLines((int) DB::table('subscription_item_sets')->value('id')))->toBe(ocCheckoutLines($opened->ulid));
});
