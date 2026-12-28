<?php

use App\Modules\Billing\Actions\CancelScheduledPrice;
use App\Modules\Billing\Actions\CancelSubscription;
use App\Modules\Billing\Actions\ChangeSitePlan;
use App\Modules\Billing\Actions\ConfirmPayment;
use App\Modules\Billing\Actions\OpenCheckout;
use App\Modules\Billing\Actions\SchedulePlanChange;
use App\Modules\Billing\Exceptions\CatalogChangeRejected;
use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Billing\Exceptions\RenewalHeldBack;
use App\Modules\Billing\Gateways\SelfGateway;
use App\Modules\Billing\Support\BillingRefusal;
use App\Modules\Billing\Support\CatalogSettings;
use App\Modules\Billing\Support\CheckoutSwitch;
use App\Modules\Billing\Support\ConfirmedPayment;
use App\Modules\Billing\Support\TransferAccount;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Billing\BillingCustomer;
use App\Modules\Shared\Billing\CheckoutRequest;
use App\Modules\Shared\Billing\CheckoutSession;
use App\Modules\Shared\Contracts\BillingGateway;
use Database\Seeders\BillingCatalogSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * The renewal pass (billing:renew: a running plan's renewal order opened a week before its period ends,
 * priced as HeldPeriod reads it), what changes the next period does to a renewal waiting, a renewal order
 * paid for its period only (the period roll applies it: RollPeriodTest), the expiry pass (billing:expire) and a plan set to stop at
 * its period end (CancelSubscription). On the starting catalog with lpk, biz and ind open, a bank account,
 * the customer's invoice details and checkout switched on.
 */

const RNW_SITE = 'SITEA000000000000000000001';

const RNW_RETURN = 'https://a.test/admin/thanh-toan';

beforeEach(function (): void {
    rnwReset();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    (new BillingCatalogSeeder)->run();
    DB::connection('pgsql_admin')->table('plans')->whereIn('key', ['lpk', 'biz', 'ind'])->update(['is_active' => true]);
    CatalogSettings::bumpVersion();
    TransferAccount::tidy('970436', '0123456789', 'Công ty TNHH Bảo Sơn')->save();
    DB::table('billing_accounts')->insert([
        'tenant_id' => 1, 'gateway' => 'self', 'gateway_client_ref' => 'TENANT0000000000000000001', 'buyer_kind' => 'person',
        'buyer_name' => 'Nguyễn Văn An', 'invoice_email' => 'an@anvinh.test',
    ]);
    DB::table('platform_settings')->insert(['group_name' => 'billing', 'key' => CheckoutSwitch::KEY, 'value' => 'true', 'created_at' => now(), 'updated_at' => now()]);
});

afterEach(function (): void {
    rnwReset();
});

function rnwReset(): void
{
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate tenant_history restart identity cascade');
    deleteAllPlans();
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_discount_groups, audit_logs restart identity cascade');
    $admin->table('platform_settings')->where('group_name', 'billing')->delete();
}

function rnwStaff(): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole('billing'));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh() ?? $user;
}

function rnwItem(string $code): int
{
    return (int) DB::table('billing_items')->where('code', $code)->value('id');
}

function rnwPriceNow(string $code): int
{
    return (int) DB::table('billing_item_prices')->where('item_id', rnwItem($code))->whereRaw('effective_from <= clock_timestamp()')
        ->whereNull('cancelled_at')->orderByDesc('effective_from')->orderByDesc('id')->value('id');
}

/** A price row of $code starting $when from now (a Postgres interval); its id. */
function rnwPrice(string $code, int $vnd, string $when, string $applyTo = 'renewal', ?int $yearly = 10): int
{
    return (int) DB::connection('pgsql_admin')->table('billing_item_prices')->insertGetId([
        'item_id' => rnwItem($code), 'effective_from' => DB::raw("clock_timestamp() + interval '{$when}'"), 'price_vnd' => $vnd,
        'apply_to' => $applyTo, 'yearly_months' => $yearly,
    ]);
}

/** Website 1 on the ready plan $code, active, its period ending in $endsIn (a Postgres interval); its id. */
function rnwRunning(string $code = 'plan.biz', string $cycle = 'monthly', string $endsIn = '5 days', array $with = []): int
{
    return (int) DB::table('subscriptions')->insertGetId([
        'ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'site_id' => 1, 'item_id' => rnwItem($code), 'kind' => 'plan', 'quantity' => 1,
        'cycle' => $cycle, 'status' => 'active', 'price_id' => rnwPriceNow($code),
        'current_period_start' => DB::raw("now() - interval '25 days'"), 'current_period_end' => DB::raw("now() + interval '{$endsIn}'"),
        ...$with,
    ]);
}

/** The renewal pass; what it printed. */
function rnwRenew(): string
{
    expect(Artisan::call('billing:renew'))->toBe(0);

    return Artisan::output();
}

/** @return list<array{status: string, item: int, price: int|null, unit: int, amount: int, ulid: string}> subscription $id's renewal orders, oldest first */
function rnwRenewals(int $id): array
{
    return DB::table('billing_checkouts as c')->join('billing_checkout_lines as l', 'l.checkout_id', '=', 'c.id')
        ->where('c.subscription_id', $id)->where('c.purpose', 'renew')->orderBy('c.id')
        ->get(['c.status', 'l.item_id', 'l.price_id', 'l.unit_price_vnd', 'c.amount_vnd', 'c.ulid'])
        ->map(fn (object $r): array => ['status' => $r->status, 'item' => (int) $r->item_id, 'price' => $r->price_id === null ? null : (int) $r->price_id,
            'unit' => (int) $r->unit_price_vnd, 'amount' => (int) $r->amount_vnd, 'ulid' => $r->ulid])->all();
}

function rnwRefusal(Closure $run): ?string
{
    try {
        $run();
    } catch (CheckoutRefused $e) {
        return $e->reason;
    }

    return null;
}

/**
 * A renewal order marked paid in the database, as a payment marks it: what the writers that change the next
 * period must then refuse.
 */
function rnwPaidByHand(string $ulid, int $amount, string $reference): void
{
    DB::update(<<<'SQL'
        update billing_checkouts set status = 'paid', gateway_ref = ?, received_vnd = ?, paid_at = now(), applied_at = now(), updated_at = now()
        where ulid = ? and purpose = 'renew' and status = 'open'
        SQL, [$reference, $amount, $ulid]);
}

/**
 * The starting gateway, bound in its place, noting each checkout it is told is cancelled and how many
 * transactions were open then (0: after the commit).
 */
function rnwGateway(): object
{
    $gateway = new class(app(SelfGateway::class)) implements BillingGateway
    {
        /** @var list<array{0: string, 1: int}> */
        public array $cancelled = [];

        public function __construct(private readonly BillingGateway $inner) {}

        public function key(): string
        {
            return $this->inner->key();
        }

        public function ensureCustomer(BillingCustomer $customer): string
        {
            return $this->inner->ensureCustomer($customer);
        }

        public function openCheckout(CheckoutRequest $request): CheckoutSession
        {
            return $this->inner->openCheckout($request);
        }

        public function cancelCheckout(string $checkoutUlid): void
        {
            $this->cancelled[] = [$checkoutUlid, DB::transactionLevel()];
        }
    };
    app()->instance(BillingGateway::class, $gateway);

    return $gateway;
}

it('opens a running plan\'s renewal a week before its period ends, at the newest price for renewals in force by then, once', function (): void {
    $held = rnwPriceNow('plan.biz');
    $sub = rnwRunning();
    $due = rnwPrice('plan.biz', 319_000, '2 days');
    rnwPrice('plan.biz', 339_000, '10 days');
    rnwPrice('plan.biz', 159_000, '1 day', 'new_only');

    rnwRenew();
    rnwRenew();

    $orders = rnwRenewals($sub);
    $row = DB::table('billing_checkouts')->where('subscription_id', $sub)->first(['created_by', 'cycle', 'expires_at', 'composition']);
    $renewal = json_decode($row->composition, true)['renewal'];
    expect($orders)->toHaveCount(1)
        ->and([$orders[0]['status'], $orders[0]['item'], $orders[0]['price'], $orders[0]['unit']])->toBe(['open', rnwItem('plan.biz'), $due, 319_000])
        ->and([$row->created_by, $row->cycle, $renewal['item'], $renewal['cycle'], $renewal['set']])->toBe([null, 'monthly', rnwItem('plan.biz'), 'monthly', null])
        ->and((bool) DB::scalar("select (composition->'renewal'->>'from')::timestamptz = (select current_period_end from subscriptions where id = ?) from billing_checkouts where subscription_id = ?", [$sub, $sub]))->toBeTrue()
        ->and(DB::table('subscriptions')->where('id', $sub)->value('price_id'))->toBe($held)
        ->and(DB::table('audit_logs')->where('action', 'billing.checkout.opened')->pluck('actor_label')->all())->toBe(['system']);
});

it('opens nothing for a period ending in more than a week, or a plan stopping at its period end', function (string $endsIn, bool $stopping): void {
    $sub = rnwRunning(endsIn: $endsIn, with: ['cancel_at_period_end' => $stopping]);

    rnwRenew();

    expect(rnwRenewals($sub))->toBe([]);
})->with([
    'a period ending in 9 days' => ['9 days', false],
    'a plan stopping at its period end' => ['5 days', true],
]);

it('never moves a running customer to a price for new buyers', function (): void {
    $held = rnwPriceNow('plan.biz');
    $sub = rnwRunning();
    rnwPrice('plan.biz', 159_000, '1 day', 'new_only');

    rnwRenew();

    expect(array_map(fn (array $o): ?int => $o['price'], rnwRenewals($sub)))->toBe([$held]);
});

it('opens again, at the new price, a renewal priced before a newer price for renewals was scheduled, cancelling the first', function (): void {
    $sub = rnwRunning();
    rnwRenew();
    $rise = rnwPrice('plan.biz', 319_000, '3 days');

    rnwRenew();
    rnwRenew();

    $orders = rnwRenewals($sub);
    expect(array_map(fn (array $o): array => [$o['status'], $o['price']], $orders))->toBe([['cancelled', rnwPriceNow('plan.biz')], ['open', $rise]])
        ->and(DB::table('audit_logs')->where('action', 'billing.checkout.replaced')->count())->toBe(1);
});

it('records a renewal order paid for its period only: the running plan unchanged, its invoice requested, the next pass opening nothing new', function (): void {
    $staff = rnwStaff();
    $sub = rnwRunning();
    rnwRenew();
    $before = DB::table('subscriptions')->where('id', $sub)->first(['item_id', 'price_id', 'current_period_start', 'current_period_end', 'status']);
    $order = rnwRenewals($sub)[0];

    $paid = app(ConfirmPayment::class)->handle($staff, $order['ulid'], $order['amount'], 'FTRNW1', now());
    rnwRenew();

    expect($paid->result)->toBe(ConfirmedPayment::APPLIED)
        ->and(DB::table('subscriptions')->where('id', $sub)->first(['item_id', 'price_id', 'current_period_start', 'current_period_end', 'status']))->toEqual($before)
        ->and(array_map(fn (array $o): string => $o['status'], rnwRenewals($sub)))->toBe(['paid'])
        ->and(DB::table('einvoices')->count())->toBe(1)
        ->and(DB::table('billing_attention_items')->count())->toBe(0)
        ->and(DB::table('audit_logs')->where('action', 'billing.subscription.renewal_paid')->count())->toBe(1);
});

it('cancels a waiting renewal when the next period changes, telling the gateway after the commit, opens it again at what was asked, and refuses changes once it is paid', function (): void {
    $staff = rnwStaff();
    $gateway = rnwGateway();
    $sub = rnwRunning();
    rnwRenew();

    app(SchedulePlanChange::class)->plan($staff, RNW_SITE, 'plan.lpk');
    rnwRenew();

    $orders = rnwRenewals($sub);
    expect(array_map(fn (array $o): array => [$o['status'], $o['item']], $orders))->toBe([['cancelled', rnwItem('plan.biz')], ['open', rnwItem('plan.lpk')]])
        ->and($gateway->cancelled)->toBe([[$orders[0]['ulid'], 0]]);

    rnwPaidByHand($orders[1]['ulid'], $orders[1]['amount'], 'FTRNW2');
    rnwRenew();
    expect(array_map(fn (array $o): string => $o['status'], rnwRenewals($sub)))->toBe(['cancelled', 'paid'])
        ->and(rnwRefusal(fn () => app(SchedulePlanChange::class)->plan($staff, RNW_SITE, 'plan.biz')))->toBe(CheckoutRefused::RENEWAL_PAID)
        ->and(rnwRefusal(fn () => app(ChangeSitePlan::class)->plan($staff, RNW_SITE, 'plan.ind', RNW_RETURN)))->toBe(CheckoutRefused::RENEWAL_PAID)
        ->and(rnwRefusal(fn () => app(CancelSubscription::class)->atPeriodEnd($staff, RNW_SITE)))->toBe(CheckoutRefused::RENEWAL_PAID)
        ->and(DB::table('subscriptions')->where('id', $sub)->value('next_item_id'))->toBe(rnwItem('plan.lpk'));
});

it('lets a plan change paid now replace an open renewal, which the next pass opens again once nothing waits', function (): void {
    $staff = rnwStaff();
    $sub = rnwRunning();
    rnwRenew();

    $upgrade = app(ChangeSitePlan::class)->plan($staff, RNW_SITE, 'plan.ind', RNW_RETURN);
    rnwRenew();

    expect(array_map(fn (array $o): string => $o['status'], rnwRenewals($sub)))->toBe(['cancelled']);

    expect(app(ConfirmPayment::class)->handle($staff, $upgrade->ulid, $upgrade->amountVnd, 'FTRNW3', now())->result)->toBe(ConfirmedPayment::APPLIED);
    rnwRenew();

    expect(array_map(fn (array $o): array => [$o['status'], $o['item']], rnwRenewals($sub)))->toBe([['cancelled', rnwItem('plan.biz')], ['open', rnwItem('plan.ind')]]);
});

it('turns into a transfer for staff a late payment of a renewal order cancelled since', function (): void {
    $staff = rnwStaff();
    $sub = rnwRunning();
    rnwRenew();
    $order = rnwRenewals($sub)[0];
    app(CancelSubscription::class)->atPeriodEnd($staff, RNW_SITE);

    $paid = app(ConfirmPayment::class)->handle($staff, $order['ulid'], $order['amount'], 'FTRNW4', now());

    expect($paid->result)->toBe(ConfirmedPayment::RECORDED)
        ->and(DB::table('billing_checkouts')->where('ulid', $order['ulid'])->value('status'))->toBe('cancelled')
        ->and(DB::table('billing_attention_items')->where('kind', 'transfer')->count())->toBe(1);
});

it('opens no renewal while checkout is switched off, as the customers cannot', function (): void {
    $sub = rnwRunning();
    DB::table('platform_settings')->where('group_name', 'billing')->where('key', CheckoutSwitch::KEY)->delete();

    $output = rnwRenew();
    $direct = rnwRefusal(fn () => app(OpenCheckout::class)->forPlatform(['id' => 1, 'tenant' => 1], ['plan.biz'],
        fn () => throw new LogicException('priced while switched off'), fn () => throw new LogicException('held while switched off')));

    expect($output)->toContain(CheckoutRefused::CHECKOUT_OFF)
        ->and($direct)->toBe(CheckoutRefused::CHECKOUT_OFF)
        ->and(rnwRenewals($sub))->toBe([])
        ->and(DB::table('audit_logs')->where('action', 'billing.checkout.opened')->count())->toBe(0);
});

it('reads a renewal already waiting at what the next period costs with no lock, and takes none', function (): void {
    $sub = rnwRunning();
    rnwRenew();
    $locking = [];
    DB::listen(function (QueryExecuted $query) use (&$locking): void {
        if (preg_match('/\bfor\s+(update|share|no\s+key\s+update|key\s+share)\b|pg_advisory/i', $query->sql) === 1) {
            $locking[] = $query->sql;
        }
    });

    rnwRenew();

    expect($locking)->toBe([])
        ->and(array_map(fn (array $o): string => $o['status'], rnwRenewals($sub)))->toBe(['open']);
});

it('cancels the renewal waiting when the pass cannot open it again at what it costs now, telling the gateway after the commit', function (string $why, bool $printed): void {
    $gateway = rnwGateway();
    $sub = rnwRunning(cycle: 'yearly');
    rnwRenew();
    $first = rnwRenewals($sub)[0];
    // a newer price for renewals by the period end: with no yearly figure (held back), or of nothing (refused)
    rnwPrice('plan.biz', $why === RenewalHeldBack::NO_YEARLY_FIGURE ? 319_000 : 0, '1 day', yearly: $why === RenewalHeldBack::NO_YEARLY_FIGURE ? null : 10);

    $output = rnwRenew();
    rnwRenew();

    expect(array_map(fn (array $o): string => $o['status'], rnwRenewals($sub)))->toBe(['cancelled'])
        ->and(str_contains($output, $why))->toBe($printed)
        ->and($gateway->cancelled)->toBe([[$first['ulid'], 0]])
        ->and(DB::table('audit_logs')->where('action', 'billing.checkout.cancelled')->pluck('actor_label')->all())->toBe(['system']);
})->with([
    'held back: no yearly figure' => [RenewalHeldBack::NO_YEARLY_FIGURE, true],
    'refused: nothing to pay' => [CheckoutRefused::ZERO_TOTAL, false],
]);

it('holds back for staff a yearly plan whose price for renewals in force by the period end has no yearly figure', function (): void {
    $sub = rnwRunning(cycle: 'yearly');
    rnwPrice('plan.biz', 319_000, '1 day', yearly: null);

    $output = rnwRenew();

    expect($output)->toContain(RenewalHeldBack::NO_YEARLY_FIGURE)
        ->and(rnwRenewals($sub))->toBe([]);
});

it('holds back for staff a custom plan whose commitment ends with its period while its lines carry a discount, and renews it while it is committed', function (string $commitmentEnds, bool $opened): void {
    $feature = (int) DB::table('billing_items as i')->where('i.kind', 'feature')
        ->whereExists(fn ($q) => $q->from('billing_item_prices as p')->whereColumn('p.item_id', 'i.id')->whereRaw('p.effective_from <= clock_timestamp()'))
        ->whereNotExists(fn ($q) => $q->from('billing_item_price_tiers as t')->join('billing_item_prices as p', 'p.id', '=', 't.price_id')->whereColumn('p.item_id', 'i.id'))
        ->orderBy('i.id')->value('i.id');
    $price = DB::table('billing_item_prices')->where('item_id', $feature)->whereRaw('effective_from <= clock_timestamp()')->orderByDesc('effective_from')->first(['id', 'price_vnd', 'tax_code', 'vat_rate_bp']);
    $sub = DB::transaction(function () use ($feature, $price, $commitmentEnds): int {
        $sub = (int) DB::table('subscriptions')->insertGetId([
            'ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'site_id' => 1, 'item_id' => rnwItem('plan.custom'), 'kind' => 'plan', 'quantity' => 1,
            'cycle' => 'monthly', 'price_id' => null, 'status' => 'active', 'commitment_months' => 6,
            'commitment_ends_at' => DB::raw("now() + interval '{$commitmentEnds}'"),
            'current_period_start' => DB::raw("now() - interval '25 days'"), 'current_period_end' => DB::raw("now() + interval '5 days'"),
        ]);
        $set = (int) DB::table('subscription_item_sets')->insertGetId([
            'subscription_id' => $sub, 'state' => 'current', 'reason' => 'manual', 'ai_words' => 0, 'ai_images' => 0, 'current_from' => now(),
        ]);
        DB::table('subscription_items')->insert([
            'subscription_id' => $sub, 'set_id' => $set, 'feature_item_id' => $feature, 'price_id' => (int) $price->id, 'qty' => 1,
            'unit_price_vnd' => (int) $price->price_vnd, 'discount_vnd' => 1_000, 'net_vnd' => (int) $price->price_vnd - 1_000,
            'tax_code' => $price->tax_code, 'vat_rate_bp' => (int) $price->vat_rate_bp,
        ]);

        return $sub;
    });

    $output = rnwRenew();

    expect(count(rnwRenewals($sub)))->toBe($opened ? 1 : 0)
        ->and(str_contains($output, RenewalHeldBack::COMMITMENT_ENDED))->toBe(! $opened);
})->with([
    'the commitment ends before the period does' => ['1 day', false],
    'the commitment runs past the period end' => ['40 days', true],
]);

it('expires checkouts past their time to pay, once, keeping what they hold', function (): void {
    $sub = (int) DB::table('subscriptions')->insertGetId([
        'ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'site_id' => 1, 'item_id' => rnwItem('plan.biz'), 'kind' => 'plan', 'quantity' => 1,
        'cycle' => 'monthly', 'price_id' => rnwPriceNow('plan.biz'), 'status' => 'pending',
    ]);
    $ulid = rnwHandCheckout($sub, rnwPriceNow('plan.biz'), "now() + interval '1 millisecond'");

    expect(Artisan::call('billing:expire'))->toBe(0);
    expect(Artisan::call('billing:expire'))->toBe(0);

    expect(DB::table('billing_checkouts')->where('ulid', $ulid)->value('status'))->toBe('expired')
        ->and(DB::table('subscriptions')->where('id', $sub)->value('status'))->toBe('pending')
        ->and(DB::table('audit_logs')->where('action', 'billing.checkout.expired')->value('actor_label'))->toBe('system')
        ->and(DB::table('audit_logs')->where('action', 'billing.checkout.expired')->count())->toBe(1);
});

it('expires a first plan never paid, its checkout\'s late days and the days staff have to confirm over, with its checkouts, which releases the scheduled price it held', function (): void {
    $staff = rnwStaff();
    $scheduled = rnwPrice('plan.biz', 319_000, '20 days');
    $sub = (int) DB::table('subscriptions')->insertGetId([
        'ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'site_id' => 1, 'item_id' => rnwItem('plan.biz'), 'kind' => 'plan', 'quantity' => 1,
        'cycle' => 'monthly', 'price_id' => $scheduled, 'status' => 'pending', 'created_at' => now()->subDays(8),
    ]);
    $ulid = rnwHandCheckout($sub, $scheduled, "now() + interval '7 days'", '19 days');
    $cancelPrice = function () use ($staff): ?string {
        try {
            app(CancelScheduledPrice::class)->handle($staff, 'plan.biz');
        } catch (CatalogChangeRejected $e) {
            return $e->reason;
        }

        return null;
    };
    $plan = DB::table('sites')->where('id', 1)->value('plan_id');
    expect($cancelPrice())->toBe(BillingRefusal::HELD_BY_SUBSCRIPTION);

    expect(Artisan::call('billing:expire'))->toBe(0);
    expect(Artisan::call('billing:expire'))->toBe(0);

    expect(DB::table('subscriptions')->where('id', $sub)->value('status'))->toBe('expired')
        ->and(DB::table('billing_checkouts')->where('ulid', $ulid)->value('status'))->toBe('cancelled')
        ->and(DB::table('sites')->where('id', 1)->value('plan_id'))->toBe($plan)
        ->and(DB::table('audit_logs')->where('action', 'billing.subscription.expired')->count())->toBe(1)
        ->and($cancelPrice())->toBeNull();
});

it('leaves a first plan pending while a checkout of it can still be paid', function (): void {
    $sub = (int) DB::table('subscriptions')->insertGetId([
        'ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'site_id' => 1, 'item_id' => rnwItem('plan.biz'), 'kind' => 'plan', 'quantity' => 1,
        'cycle' => 'monthly', 'price_id' => rnwPriceNow('plan.biz'), 'status' => 'pending', 'created_at' => now()->subDays(8),
    ]);
    rnwHandCheckout($sub, rnwPriceNow('plan.biz'), "now() + interval '2 days'");

    expect(Artisan::call('billing:expire'))->toBe(0)
        ->and(DB::table('subscriptions')->where('id', $sub)->value('status'))->toBe('pending');
});

it('keeps a first plan pending for a week after its last order\'s time to pay ended, so a transfer sent in time and confirmed late still starts it', function (): void {
    $staff = rnwStaff();
    $sub = (int) DB::table('subscriptions')->insertGetId([
        'ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'site_id' => 1, 'item_id' => rnwItem('plan.biz'), 'kind' => 'plan', 'quantity' => 1,
        'cycle' => 'monthly', 'price_id' => rnwPriceNow('plan.biz'), 'status' => 'pending', 'created_at' => now()->subDays(20),
    ]);
    $ulid = rnwHandCheckout($sub, rnwPriceNow('plan.biz'), "now() + interval '7 days'", '10 days');

    expect(Artisan::call('billing:expire'))->toBe(0);
    expect([DB::table('subscriptions')->where('id', $sub)->value('status'), DB::table('billing_checkouts')->where('ulid', $ulid)->value('status')])->toBe(['pending', 'expired']);

    expect(app(ConfirmPayment::class)->handle($staff, $ulid, 328_900, 'FTRNW5', now())->result)->toBe(ConfirmedPayment::APPLIED)
        ->and(DB::table('subscriptions')->where('id', $sub)->value('status'))->toBe('active');
});

it('expires a first plan once its last order\'s late days and the days staff have to confirm are over, cancelling the order: a transfer after that waits for staff', function (): void {
    $staff = rnwStaff();
    $sub = (int) DB::table('subscriptions')->insertGetId([
        'ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'site_id' => 1, 'item_id' => rnwItem('plan.biz'), 'kind' => 'plan', 'quantity' => 1,
        'cycle' => 'monthly', 'price_id' => rnwPriceNow('plan.biz'), 'status' => 'pending', 'created_at' => now()->subDays(20),
    ]);
    $ulid = rnwHandCheckout($sub, rnwPriceNow('plan.biz'), "now() + interval '7 days'", '19 days');

    expect(Artisan::call('billing:expire'))->toBe(0);

    expect([DB::table('subscriptions')->where('id', $sub)->value('status'), DB::table('billing_checkouts')->where('ulid', $ulid)->value('status')])->toBe(['expired', 'cancelled'])
        ->and(app(ConfirmPayment::class)->handle($staff, $ulid, 328_900, 'FTRNW6', now())->result)->toBe(ConfirmedPayment::RECORDED)
        ->and(DB::table('billing_attention_items')->where('kind', 'transfer')->count())->toBe(1);
});

it('cancels a plan change order a week after its time to pay ended, telling the gateway after the commit, and keeps a younger one', function (): void {
    $gateway = rnwGateway();
    $sub = rnwRunning();
    $old = rnwHandCheckout($sub, rnwPriceNow('plan.biz'), "now() + interval '7 days'", '15 days', 'upgrade');
    DB::table('billing_checkouts')->where('ulid', $old)->update(['status' => 'expired']);
    $young = rnwHandCheckout($sub, rnwPriceNow('plan.biz'), "now() + interval '7 days'", '10 days', 'addon');

    expect(Artisan::call('billing:expire'))->toBe(0);
    expect(Artisan::call('billing:expire'))->toBe(0);

    expect([DB::table('billing_checkouts')->where('ulid', $old)->value('status'), DB::table('billing_checkouts')->where('ulid', $young)->value('status')])->toBe(['cancelled', 'expired'])
        ->and($gateway->cancelled)->toBe([[$old, 0]])
        ->and(DB::table('audit_logs')->where('action', 'billing.checkout.cancelled')->pluck('actor_label')->all())->toBe(['system'])
        ->and(DB::table('subscriptions')->where('id', $sub)->value('status'))->toBe('active');
});

it('stops a running plan at its period end, cancelling its waiting renewal; going on again lets the next pass open it', function (): void {
    $staff = rnwStaff();
    $sub = rnwRunning();
    rnwRenew();

    expect(app(CancelSubscription::class)->atPeriodEnd($staff, RNW_SITE))->toBeTrue()
        ->and(app(CancelSubscription::class)->atPeriodEnd($staff, RNW_SITE))->toBeFalse();
    rnwRenew();
    expect(array_map(fn (array $o): string => $o['status'], rnwRenewals($sub)))->toBe(['cancelled'])
        ->and((bool) DB::table('subscriptions')->where('id', $sub)->value('cancel_at_period_end'))->toBeTrue();

    expect(app(CancelSubscription::class)->atPeriodEnd($staff, RNW_SITE, false))->toBeTrue();
    rnwRenew();
    expect(array_map(fn (array $o): string => $o['status'], rnwRenewals($sub)))->toBe(['cancelled', 'open'])
        ->and(DB::table('audit_logs')->where('action', 'billing.subscription.cancel_at_period_end')->count())->toBe(2);
});

it('lets nobody but staff or who may pay for the website stop its plan', function (): void {
    rnwRunning();

    expect(fn () => app(CancelSubscription::class)->atPeriodEnd(User::factory()->create(), RNW_SITE))->toThrow(AuthorizationException::class)
        ->and(fn () => app(CancelSubscription::class)->atPeriodEnd(blockLibraryUser(1, 'editor'), RNW_SITE))->toThrow(AuthorizationException::class)
        ->and((bool) DB::table('subscriptions')->value('cancel_at_period_end'))->toBeFalse();
});

it('lets who may pay for the website stop its plan at the period end and go on again, in their name', function (): void {
    $sub = rnwRunning();
    $owner = blockLibraryUser(1, 'owner');

    expect(app(CancelSubscription::class)->atPeriodEnd($owner, RNW_SITE))->toBeTrue()
        ->and((bool) DB::table('subscriptions')->where('id', $sub)->value('cancel_at_period_end'))->toBeTrue()
        ->and(app(CancelSubscription::class)->atPeriodEnd($owner, RNW_SITE, false))->toBeTrue()
        ->and((bool) DB::table('subscriptions')->where('id', $sub)->value('cancel_at_period_end'))->toBeFalse()
        ->and(DB::table('audit_logs')->where('action', 'billing.subscription.cancel_at_period_end')->pluck('actor_id')->all())->toBe([$owner->id, $owner->id]);
});

it('refuses who may pay for the website to stop its plan while a commitment runs past the period, not staff', function (): void {
    $sub = rnwRunning();
    $owner = blockLibraryUser(1, 'owner');
    $until = fn (string $end) => DB::connection('pgsql_admin')->table('subscriptions')->where('id', $sub)->update(['commitment_months' => 12, 'commitment_ends_at' => DB::raw($end)]);
    $stops = fn (): bool => (bool) DB::table('subscriptions')->where('id', $sub)->value('cancel_at_period_end');

    $until("current_period_end + interval '1 month'");
    expect(rnwRefusal(fn () => app(CancelSubscription::class)->atPeriodEnd($owner, RNW_SITE)))->toBe(CheckoutRefused::COMMITTED)
        ->and($stops())->toBeFalse()
        ->and(DB::table('audit_logs')->where('action', 'billing.subscription.cancel_at_period_end')->count())->toBe(0);

    // staff may, and the customer may have it go on again
    expect(app(CancelSubscription::class)->atPeriodEnd(rnwStaff(), RNW_SITE))->toBeTrue()
        ->and(app(CancelSubscription::class)->atPeriodEnd($owner, RNW_SITE, false))->toBeTrue();

    // the last period of the commitment: the customer may
    $until('current_period_end');
    expect(app(CancelSubscription::class)->atPeriodEnd($owner, RNW_SITE))->toBeTrue()->and($stops())->toBeTrue();
});

it('refuses to stop a plan inside a support session, to the customer and to staff, before reading the website', function (): void {
    $sub = rnwRunning();
    $owner = blockLibraryUser(1, 'owner');
    $staff = rnwStaff();
    $session = app('session')->driver();
    request()->setLaravelSession($session);
    auth()->login($owner);
    app(SupportSession::class)->start(User::factory()->create(), $owner, 1, 'Hỗ trợ kiểm tra thanh toán', now()->addMinutes(30));
    app()->rebinding('request', function ($app, Request $request) use ($session): void {
        if (! $request->hasSession()) {
            $request->setLaravelSession($session);
        }
    });

    expect(fn () => app(CancelSubscription::class)->atPeriodEnd($owner, RNW_SITE))->toThrow(AuthorizationException::class, __('admin.support.locked'))
        ->and(fn () => app(CancelSubscription::class)->atPeriodEnd($staff, RNW_SITE))->toThrow(AuthorizationException::class, __('admin.support.locked'))
        // a website that does not exist: the support session is refused first
        ->and(fn () => app(CancelSubscription::class)->atPeriodEnd($staff, 'SITEZ000000000000000000009'))->toThrow(AuthorizationException::class, __('admin.support.locked'))
        ->and((bool) DB::table('subscriptions')->where('id', $sub)->value('cancel_at_period_end'))->toBeFalse()
        ->and(DB::table('audit_logs')->where('action', 'billing.subscription.cancel_at_period_end')->count())->toBe(0);

    app(SupportSession::class)->end();
});

/**
 * A checkout of subscription $sub written by hand: purpose $purpose, one plan.biz line on $priceId, open until
 * $expires (SQL); with $back (a Postgres interval), its opening and its deadline are then planted that much
 * earlier. Its reference.
 */
function rnwHandCheckout(int $sub, int $priceId, string $expires, ?string $back = null, string $purpose = 'new'): string
{
    $ulid = (string) Str::ulid();
    DB::transaction(function () use ($ulid, $sub, $priceId, $expires, $purpose): void {
        $id = DB::table('billing_checkouts')->insertGetId([
            'ulid' => $ulid, 'code' => 'HAND'.Str::upper(Str::random(8)), 'tenant_id' => 1, 'site_id' => 1, 'subscription_id' => $sub,
            'purpose' => $purpose, 'cycle' => 'monthly', 'net_vnd' => 299_000, 'vat_vnd' => 29_900, 'amount_vnd' => 328_900, 'pricing_version' => 1,
            'status' => 'open', 'gateway' => 'self', 'expires_at' => DB::raw($expires),
        ]);
        DB::table('billing_checkout_lines')->insert([
            'checkout_id' => $id, 'item_id' => rnwItem('plan.biz'), 'price_id' => $priceId, 'label' => 'Website doanh nghiệp, tổ chức', 'quantity' => 1,
            'unit_price_vnd' => 299_000, 'net_vnd' => 299_000, 'tax_code' => 'vat', 'vat_rate_bp' => 1000,
        ]);
    });
    for ($i = 0; $i < 100 && str_contains($expires, 'millisecond') && ! DB::scalar('select expires_at < clock_timestamp() from billing_checkouts where ulid = ?', [$ulid]); $i++) {
        usleep(2_000);
    }
    if ($back !== null) {
        // the opening time is frozen: planted back with the checks switched off, privileged role only
        DB::connection('pgsql_admin')->transaction(function ($admin) use ($ulid, $back): void {
            $admin->statement('set local session_replication_role = replica');
            $admin->update('update billing_checkouts set created_at = created_at - ?::interval, expires_at = expires_at - ?::interval where ulid = ?', [$back, $back, $ulid]);
        });
    }

    return $ulid;
}
