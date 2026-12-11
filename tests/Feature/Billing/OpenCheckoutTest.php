<?php

use App\Modules\Billing\Actions\CancelCheckout;
use App\Modules\Billing\Actions\CancelScheduledPrice;
use App\Modules\Billing\Actions\OpenCheckout;
use App\Modules\Billing\Exceptions\CatalogChangeRejected;
use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Billing\Exceptions\QuoteRefused;
use App\Modules\Billing\Support\BillingRefusal;
use App\Modules\Billing\Support\CatalogSettings;
use App\Modules\Billing\Support\CheckoutSwitch;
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
use Carbon\CarbonImmutable;
use Database\Seeders\BillingCatalogSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Random\Engine\Mt19937;
use Random\Randomizer;

/*
 * Opening a checkout (OpenCheckout) and cancelling one (CancelCheckout): a ready plan for a website
 * (a pending subscription with it) and an order of services. One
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

it('lets a member with billing.manage open a checkout for the website only while the platform switch is on', function (): void {
    $owner = blockLibraryUser(1, 'owner');
    $open = fn () => app(OpenCheckout::class)->plan($owner, 'SITEA000000000000000000001', 'plan.biz', 'monthly', OC_RETURN);

    expect(ocRefusal($open))->toBe(CheckoutRefused::CHECKOUT_OFF)
        ->and(ocCounts()['checkouts'])->toBe(0);

    DB::table('platform_settings')->insert(['group_name' => 'billing', 'key' => CheckoutSwitch::KEY, 'value' => 'true', 'created_at' => now(), 'updated_at' => now()]);
    $opened = $open();

    expect((int) DB::table('billing_checkouts')->where('ulid', $opened->ulid)->value('created_by'))->toBe((int) $owner->getKey());
});

it('refuses who may not pay: a member without billing.manage, a member of another website, anyone else, and renewals by a customer', function (): void {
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
