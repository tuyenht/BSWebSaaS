<?php

use App\Modules\Billing\Actions\CancelScheduledPrice;
use App\Modules\Billing\Actions\CancelSubscription;
use App\Modules\Billing\Actions\ChangeSitePlan;
use App\Modules\Billing\Actions\ConfirmPayment;
use App\Modules\Billing\Actions\SchedulePlanChange;
use App\Modules\Billing\Exceptions\CatalogChangeRejected;
use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Billing\Exceptions\RenewalHeldBack;
use App\Modules\Billing\Support\BillingRefusal;
use App\Modules\Billing\Support\CatalogSettings;
use App\Modules\Billing\Support\ConfirmedPayment;
use App\Modules\Billing\Support\TransferAccount;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use Database\Seeders\BillingCatalogSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * The renewal pass (billing:renew: a running plan's renewal order opened a week before its period ends,
 * priced as HeldPeriod reads it), what changes the next period does to a renewal waiting, a renewal paid
 * early (recorded on the order only), the expiry pass (billing:expire) and a plan set to stop at its period
 * end (CancelSubscription). On the starting catalog with lpk, biz and ind open, a bank account and the
 * customer's invoice details.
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

it('records a renewal paid early on the order only: the running plan keeps its price and period, the next pass opens nothing', function (): void {
    $staff = rnwStaff();
    $held = rnwPriceNow('plan.biz');
    $sub = rnwRunning();
    $rise = rnwPrice('plan.biz', 319_000, '2 days');
    rnwRenew();
    $before = DB::table('subscriptions')->where('id', $sub)->first(['item_id', 'price_id', 'current_period_start', 'current_period_end', 'status']);
    $order = rnwRenewals($sub)[0];

    $paid = app(ConfirmPayment::class)->handle($staff, $order['ulid'], $order['amount'], 'FTRNW1');
    rnwRenew();

    expect($paid->result)->toBe(ConfirmedPayment::APPLIED)
        ->and(DB::table('subscriptions')->where('id', $sub)->first(['item_id', 'price_id', 'current_period_start', 'current_period_end', 'status']))->toEqual($before)
        ->and($before->price_id)->toBe($held)
        ->and(array_map(fn (array $o): array => [$o['status'], $o['price']], rnwRenewals($sub)))->toBe([['paid', $rise]])
        ->and(DB::table('einvoices')->count())->toBe(1);
});

it('cancels a waiting renewal when the next period changes, opens it again at what was asked, and refuses changes once it is paid', function (): void {
    $staff = rnwStaff();
    $sub = rnwRunning();
    rnwRenew();

    app(SchedulePlanChange::class)->plan($staff, RNW_SITE, 'plan.lpk');
    rnwRenew();

    $orders = rnwRenewals($sub);
    expect(array_map(fn (array $o): array => [$o['status'], $o['item']], $orders))->toBe([['cancelled', rnwItem('plan.biz')], ['open', rnwItem('plan.lpk')]]);

    expect(app(ConfirmPayment::class)->handle($staff, $orders[1]['ulid'], $orders[1]['amount'], 'FTRNW2')->result)->toBe(ConfirmedPayment::APPLIED)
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

    expect(app(ConfirmPayment::class)->handle($staff, $upgrade->ulid, $upgrade->amountVnd, 'FTRNW3')->result)->toBe(ConfirmedPayment::APPLIED);
    rnwRenew();

    expect(array_map(fn (array $o): array => [$o['status'], $o['item']], rnwRenewals($sub)))->toBe([['cancelled', rnwItem('plan.biz')], ['open', rnwItem('plan.ind')]]);
});

it('turns into a transfer for staff a renewal paid for a next period that will not come', function (): void {
    $staff = rnwStaff();
    $sub = rnwRunning();
    rnwRenew();
    $order = rnwRenewals($sub)[0];
    // the plan set to stop by a write that left the order open (CancelSubscription cancels it)
    DB::table('subscriptions')->where('id', $sub)->update(['cancel_at_period_end' => true]);

    $paid = app(ConfirmPayment::class)->handle($staff, $order['ulid'], $order['amount'], 'FTRNW4');

    expect($paid->result)->toBe(ConfirmedPayment::RECORDED)
        ->and(DB::table('billing_checkouts')->where('ulid', $order['ulid'])->value('status'))->toBe('open')
        ->and(DB::table('billing_attention_items')->where('kind', 'transfer')->count())->toBe(1);
});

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

it('expires a first plan never paid within a week with its checkouts, which releases the scheduled price it held', function (): void {
    $staff = rnwStaff();
    $scheduled = rnwPrice('plan.biz', 319_000, '20 days');
    $sub = (int) DB::table('subscriptions')->insertGetId([
        'ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'site_id' => 1, 'item_id' => rnwItem('plan.biz'), 'kind' => 'plan', 'quantity' => 1,
        'cycle' => 'monthly', 'price_id' => $scheduled, 'status' => 'pending', 'created_at' => now()->subDays(8),
    ]);
    $ulid = rnwHandCheckout($sub, $scheduled, "now() + interval '1 millisecond'");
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
        ->and((bool) DB::table('subscriptions')->value('cancel_at_period_end'))->toBeFalse();
});

/** A checkout of subscription $sub written by hand: purpose new, one plan.biz line on $priceId, open until $expires (SQL); its reference. */
function rnwHandCheckout(int $sub, int $priceId, string $expires): string
{
    $ulid = (string) Str::ulid();
    DB::transaction(function () use ($ulid, $sub, $priceId, $expires): void {
        $id = DB::table('billing_checkouts')->insertGetId([
            'ulid' => $ulid, 'code' => 'HAND'.Str::upper(Str::random(8)), 'tenant_id' => 1, 'site_id' => 1, 'subscription_id' => $sub,
            'purpose' => 'new', 'cycle' => 'monthly', 'net_vnd' => 299_000, 'vat_vnd' => 29_900, 'amount_vnd' => 328_900, 'pricing_version' => 1,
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

    return $ulid;
}
