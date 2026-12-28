<?php

use App\Modules\Billing\Actions\CancelCheckout;
use App\Modules\Billing\Actions\ConfirmPayment;
use App\Modules\Billing\Actions\ExpireBilling;
use App\Modules\Billing\Actions\OpenCheckout;
use App\Modules\Billing\Actions\ResolveAttentionItem;
use App\Modules\Billing\Events\CheckoutPaid;
use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Billing\Notifications\PaymentReceived;
use App\Modules\Billing\Support\CatalogSettings;
use App\Modules\Billing\Support\ConfirmedPayment;
use App\Modules\Billing\Support\OpenedCheckout;
use App\Modules\Billing\Support\PaymentDesk;
use App\Modules\Billing\Support\SiteComposition;
use App\Modules\Billing\Support\TransferAccount;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteFeature;
use App\Modules\Tenancy\Models\TenantHistory;
use Carbon\CarbonImmutable;
use Database\Seeders\BillingCatalogSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/*
 * Staff confirming a bank transfer for a checkout (ConfirmPayment), and what the payment applies
 * (ApplyPaidCheckout): the checkout paid once, with the transfer's reference in one spelling; a website's
 * first plan started, the website put on it and given what its custom plan gives, inside the website's
 * tenancy, in the one transaction that marks it paid; the original invoice requested from the customer's
 * invoice details at that moment; money that cannot pay the checkout recorded for staff; every refusal a
 * plain reason that leaves the checkout unpaid. Run with the tenant assertion strict, on the starting
 * catalog with the plans lpk and biz open, a bank account to receive the money and the customer's invoice
 * details.
 */

const CP_RETURN = 'https://a.test/admin/thanh-toan';

beforeEach(function (): void {
    config(['tenancy.assert' => 'strict']);
    cpReset();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    (new BillingCatalogSeeder)->run();
    DB::connection('pgsql_admin')->table('plans')->whereIn('key', ['lpk', 'biz'])->update(['is_active' => true]);
    CatalogSettings::bumpVersion();
    TransferAccount::tidy('970436', '0123456789', 'Công ty TNHH Bảo Sơn')->save();
    DB::table('billing_accounts')->insert([
        'tenant_id' => 1, 'gateway' => 'self', 'gateway_client_ref' => 'TENANT0000000000000000001', 'buyer_kind' => 'person',
        'buyer_name' => 'Nguyễn Văn An', 'invoice_email' => 'an@anvinh.test',
    ]);
});

afterEach(function (): void {
    cpReset();
});

function cpReset(): void
{
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate tenant_history restart identity cascade');
    deleteAllPlans();
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_discount_groups, audit_logs restart identity cascade');
    $admin->table('platform_settings')->where('group_name', 'billing')->delete();
}

function cfpStaff(): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole('billing'));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh() ?? $user;
}

/** Website $site's ready plan biz, opened by staff and waiting for payment. */
function cfpPlan(User $staff, string $site = 'SITEA000000000000000000001'): OpenedCheckout
{
    return app(OpenCheckout::class)->plan($staff, $site, 'plan.biz', 'monthly', CP_RETURN);
}

/** The reason $run is refused with, and what staff read; null when it goes through. */
function cpRefusal(Closure $run): ?CheckoutRefused
{
    try {
        $run();
    } catch (CheckoutRefused $e) {
        return $e;
    }

    return null;
}

function cpConfirm(User $staff, OpenedCheckout|string $checkout, int $vnd, string $ref, ?string $note = null): ConfirmedPayment
{
    return app(ConfirmPayment::class)->handle($staff, is_string($checkout) ? $checkout : $checkout->ulid, $vnd, $ref, now(), $note);
}

/** @return object{status: string, gateway_ref: string|null, received_vnd: int|null, attention: string|null, applied: bool} */
function cpCheckout(OpenedCheckout $opened): object
{
    $row = DB::table('billing_checkouts')->where('ulid', $opened->ulid)->first(['status', 'gateway_ref', 'received_vnd', 'attention', 'applied_at']);

    return (object) ['status' => $row->status, 'gateway_ref' => $row->gateway_ref, 'received_vnd' => $row->received_vnd === null ? null : (int) $row->received_vnd,
        'attention' => $row->attention, 'applied' => $row->applied_at !== null];
}

/** @return list<array{checkout: string, vnd: int, ref: string, resolution: string|null}> */
function cpTransfers(): array
{
    return DB::table('billing_attention_items as i')->join('billing_checkouts as c', 'c.id', '=', 'i.checkout_id')->where('i.kind', 'transfer')->orderBy('i.id')
        ->get(['c.code', 'i.received_vnd', 'i.bank_ref', 'i.resolution'])
        ->map(fn (object $r): array => ['checkout' => $r->code, 'vnd' => (int) $r->received_vnd, 'ref' => $r->bank_ref, 'resolution' => $r->resolution])->all();
}

function cpItem(string $code): int
{
    return (int) DB::table('billing_items')->where('code', $code)->value('id');
}

/** The id of $code's price in force. */
function cpPriceNow(string $code): int
{
    return (int) DB::table('billing_item_prices')->where('item_id', cpItem($code))->whereRaw('effective_from <= clock_timestamp()')
        ->orderByDesc('effective_from')->value('id');
}

/**
 * Website 1's plan.biz subscription in $status (active: in its period), written by hand as the openers and
 * the renewal run write it; its id.
 */
function cpSubscription(string $status): int
{
    return (int) DB::table('subscriptions')->insertGetId([
        'ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'site_id' => 1, 'item_id' => cpItem('plan.biz'), 'kind' => 'plan', 'quantity' => 1,
        'cycle' => 'monthly', 'price_id' => cpPriceNow('plan.biz'), 'status' => $status,
        ...($status === 'active' ? ['current_period_start' => now()->subDays(27), 'current_period_end' => now()->addDays(3)] : []),
    ]);
}

/**
 * A checkout of subscription $subscriptionId written by hand (purpose $purpose, one plan.biz line at its
 * price in force, 299 000 đ a month and VAT 10 %), open until $expires (an SQL expression); its reference.
 * When it expires at once, it is marked expired once the deadline has passed by the database clock (its
 * created_at is the opening transaction's start, so a deadline already past cannot be written).
 */
function cpCheckoutOf(int $subscriptionId, string $purpose, string $expires = "now() + interval '7 days'"): string
{
    $ulid = (string) Str::ulid();
    DB::transaction(function () use ($ulid, $subscriptionId, $purpose, $expires): void {
        $id = DB::table('billing_checkouts')->insertGetId([
            'ulid' => $ulid, 'code' => 'HAND'.Str::upper(Str::random(8)), 'tenant_id' => 1, 'site_id' => 1, 'subscription_id' => $subscriptionId,
            'purpose' => $purpose, 'cycle' => 'monthly', 'net_vnd' => 299_000, 'vat_vnd' => 29_900, 'amount_vnd' => 328_900, 'pricing_version' => 1,
            'status' => 'open', 'gateway' => 'self', 'expires_at' => DB::raw($expires),
        ]);
        DB::table('billing_checkout_lines')->insert([
            'checkout_id' => $id, 'item_id' => cpItem('plan.biz'), 'price_id' => cpPriceNow('plan.biz'), 'label' => 'Website doanh nghiệp, tổ chức',
            'quantity' => 1, 'unit_price_vnd' => 299_000, 'net_vnd' => 299_000, 'tax_code' => 'vat', 'vat_rate_bp' => 1000,
        ]);
    });

    return $ulid;
}

function cpPlanId(string $key): int
{
    return (int) DB::table('plans')->where('key', $key)->value('id');
}

it('refuses anyone without the right to manage billing, and changes nothing', function (): void {
    $opened = cfpPlan(cfpStaff());
    $member = User::factory()->create();

    expect(fn () => cpConfirm($member, $opened, $opened->amountVnd, 'FT26345B'))->toThrow(AuthorizationException::class)
        ->and(cpCheckout($opened)->status)->toBe('open')
        ->and(DB::table('subscriptions')->value('status'))->toBe('pending');
});

it('starts a ready plan paid for: the checkout paid with the reference in one spelling, the plan running a month, the website on it, the invoice requested, the customer told', function (): void {
    Event::fake([CheckoutPaid::class]);
    Notification::fake();
    $staff = cfpStaff();
    $opened = cfpPlan($staff);

    $done = cpConfirm($staff, $opened, $opened->amountVnd, " ft 263\u{00A0}45b\u{200B} ");

    $subscription = DB::table('subscriptions')->first();
    $invoice = DB::table('einvoices')->sole();
    expect($done->result)->toBe(ConfirmedPayment::APPLIED)
        ->and($done->invoiceRequested)->toBeTrue()
        ->and(cpCheckout($opened))->toEqual((object) ['status' => 'paid', 'gateway_ref' => 'FT26345B', 'received_vnd' => $opened->amountVnd, 'attention' => null, 'applied' => true])
        ->and($subscription->status)->toBe('active')
        ->and((bool) DB::scalar("select current_period_end = current_period_start + interval '1 month' and current_period_start <= now() from subscriptions"))->toBeTrue()
        ->and(DB::table('sites')->orderBy('id')->pluck('plan_id')->all())->toBe([cpPlanId('biz'), null])
        ->and(TenantHistory::query()->where('kind', TenantHistory::KIND_PLAN_CHANGED)->count())->toBe(1)
        ->and([$invoice->kind, $invoice->provider, $invoice->status])->toBe(['original', 'bkav', 'requested'])
        ->and(json_decode($invoice->buyer_snapshot, true))->toBe(['buyer_kind' => 'person', 'buyer_name' => 'Nguyễn Văn An', 'invoice_email' => 'an@anvinh.test'])
        ->and(DB::table('billing_attention_items')->count())->toBe(0)
        ->and(DB::table('audit_logs')->where('action', 'billing.checkout.paid')->value('actor_id'))->toBe($staff->id);
    Event::assertDispatchedTimes(CheckoutPaid::class, 1);
    Event::assertDispatched(CheckoutPaid::class, fn (CheckoutPaid $e): bool => $e->checkoutUlid === $opened->ulid && $e->invoiceRequested);
    Notification::assertSentOnDemand(PaymentReceived::class, function (PaymentReceived $mail, array $channels, AnonymousNotifiable $to) use ($opened): bool {
        $text = implode(' ', $mail->toMail($to)->introLines);

        return $to->routes['mail'] === 'an@anvinh.test' && str_contains($text, $opened->code) && str_contains($text, PaymentReceived::vnd($opened->amountVnd));
    });
});

it('writes what a custom plan gives its website in the transaction that marks it paid, the website on the custom plan', function (): void {
    $staff = cfpStaff();
    $opened = app(OpenCheckout::class)->composition($staff, 'SITEA000000000000000000001', ['feature.intro' => 1, 'feature.lang' => 1], null, 'monthly', CP_RETURN);

    $done = cpConfirm($staff, $opened, $opened->amountVnd, 'FT26345C');

    $own = app(Tenancy::class)->enter(1, fn (): array => SiteFeature::query()->pluck('reason', 'feature_key')->all());
    expect($done->result)->toBe(ConfirmedPayment::APPLIED)
        ->and($done->kept)->toBe([])
        ->and($own)->toHaveKey('locales.extra')
        ->and(array_unique(array_values($own)))->toBe([SiteComposition::REASON])
        ->and(DB::table('sites')->where('id', 1)->value('plan_id'))->toBe(DB::table('billing_items')->where('is_composition', true)->value('plan_id'))
        ->and(DB::table('subscription_item_sets')->pluck('state')->all())->toBe(['current']);
});

it('reports a value given by hand that hides what the plan gives, in the Audit staff list, never silently', function (): void {
    $staff = cfpStaff();
    app(Tenancy::class)->enter(1, fn () => SiteFeature::query()->create([
        'feature_key' => 'site.pages_max', 'value' => 999, 'reason' => 'Ưu đãi riêng', 'set_by' => (int) $staff->getKey(),
    ]));
    $opened = app(OpenCheckout::class)->composition($staff, 'SITEA000000000000000000001', ['feature.intro' => 1], null, 'monthly', CP_RETURN);

    $done = cpConfirm($staff, $opened, $opened->amountVnd, 'FT26345D');

    $kept = DB::table('audit_logs')->where('action', 'billing.site.values_kept')->sole();
    expect($done->kept)->toBe(['site.pages_max'])
        ->and(json_decode($kept->meta, true))->toMatchArray(['code' => $opened->code, 'keys' => ['site.pages_max']]);
});

it('marks a payment of more than is due as overpaid, and refuses less, leaving the checkout unpaid', function (): void {
    $staff = cfpStaff();
    $opened = cfpPlan($staff);

    $refused = cpRefusal(fn () => cpConfirm($staff, $opened, $opened->amountVnd - 1, 'FT26345E'));
    expect($refused?->reason)->toBe(CheckoutRefused::UNDERPAID)
        ->and(cpCheckout($opened)->status)->toBe('open')
        ->and(DB::table('subscriptions')->value('status'))->toBe('pending');

    cpConfirm($staff, $opened, $opened->amountVnd + 50_000, 'FT26345E');
    expect(cpCheckout($opened))->toEqual((object) ['status' => 'paid', 'gateway_ref' => 'FT26345E', 'received_vnd' => $opened->amountVnd + 50_000, 'attention' => 'overpaid', 'applied' => true]);
});

it('answers the same transfer confirmed again as applied already, and records another transfer for a paid checkout for staff', function (): void {
    Notification::fake();
    $staff = cfpStaff();
    $opened = cfpPlan($staff);
    cpConfirm($staff, $opened, $opened->amountVnd, 'FT26345F');

    $again = cpConfirm($staff, $opened, $opened->amountVnd, 'ft 26345 f');
    expect($again->result)->toBe(ConfirmedPayment::ALREADY_APPLIED)
        ->and(DB::table('einvoices')->count())->toBe(1)
        ->and(TenantHistory::query()->count())->toBe(1)
        ->and(cpTransfers())->toBe([]);

    $second = cpConfirm($staff, $opened, 20_000, 'FT99999');
    expect($second->result)->toBe(ConfirmedPayment::RECORDED)
        ->and(cpCheckout($opened)->gateway_ref)->toBe('FT26345F')
        ->and(cpCheckout($opened)->received_vnd)->toBe($opened->amountVnd)
        ->and(cpTransfers())->toBe([['checkout' => $opened->code, 'vnd' => 20_000, 'ref' => 'FT99999', 'resolution' => null]])
        ->and(json_decode((string) DB::table('audit_logs')->where('action', 'billing.checkout.transfer_recorded')->value('meta'), true)['why'])->toBe('paid')
        ->and(DB::table('einvoices')->count())->toBe(1);
    Notification::assertSentOnDemandTimes(PaymentReceived::class, 1);
});

it('refuses a transfer that already paid another order, whatever its spacing or case, naming that order', function (): void {
    $staff = cfpStaff();
    $first = cfpPlan($staff);
    siteBToSecondCustomer();                                                        // one customer, one website waiting for payment
    $second = cfpPlan($staff, 'SITEB000000000000000000001');
    cpConfirm($staff, $first, $first->amountVnd, 'FT26345G');

    $refused = cpRefusal(fn () => cpConfirm($staff, $second, $second->amountVnd, ' Ft 26345 g'));

    expect($refused?->reason)->toBe(CheckoutRefused::REFERENCE_USED)
        ->and($refused?->text())->toContain($first->code)
        ->and(cpCheckout($second)->status)->toBe('open')
        ->and(cpTransfers())->toBe([]);
});

it('records money for a cancelled order for staff: «paid_cancelled» once, one transfer item per transfer', function (): void {
    $staff = cfpStaff();
    $opened = cfpPlan($staff);
    app(CancelCheckout::class)->handle($staff, $opened->ulid);

    expect(cpConfirm($staff, $opened, $opened->amountVnd, 'FT1')->result)->toBe(ConfirmedPayment::RECORDED)
        ->and(cpConfirm($staff, $opened, $opened->amountVnd, 'ft1')->result)->toBe(ConfirmedPayment::ALREADY_RECORDED)
        ->and(cpConfirm($staff, $opened, 10_000, 'FT2')->result)->toBe(ConfirmedPayment::RECORDED);

    expect(cpCheckout($opened))->toEqual((object) ['status' => 'cancelled', 'gateway_ref' => null, 'received_vnd' => null, 'attention' => 'paid_cancelled', 'applied' => false])
        ->and(cpTransfers())->toBe([
            ['checkout' => $opened->code, 'vnd' => $opened->amountVnd, 'ref' => 'FT1', 'resolution' => null],
            ['checkout' => $opened->code, 'vnd' => 10_000, 'ref' => 'FT2', 'resolution' => null],
        ])
        ->and(DB::table('subscriptions')->value('status'))->toBe('cancelled')
        ->and(DB::table('sites')->where('id', 1)->value('plan_id'))->toBeNull()
        ->and(DB::table('audit_logs')->where('action', 'billing.checkout.transfer_recorded')->count())->toBe(2);
});

it('moves a transfer waiting on another order of the same customer to an order it pays in full, and refuses one it cannot', function (): void {
    $staff = cfpStaff();
    $old = cfpPlan($staff);
    app(CancelCheckout::class)->handle($staff, $old->ulid);
    cpConfirm($staff, $old, $old->amountVnd, 'FTMOVE');
    cpConfirm($staff, $old, $old->amountVnd + 1, 'FTMORE');
    $new = cfpPlan($staff);

    // the amount the transfer brought is what the new order must record: not another one
    $refused = cpRefusal(fn () => cpConfirm($staff, $new, $new->amountVnd, 'FTMORE'));
    expect($refused?->reason)->toBe(CheckoutRefused::REFERENCE_WAITING)
        ->and($refused?->text())->toContain($old->code)
        ->and(cpCheckout($new)->status)->toBe('open');

    $done = cpConfirm($staff, $new, $new->amountVnd, 'FTMOVE');

    expect($done->result)->toBe(ConfirmedPayment::APPLIED)
        ->and(cpCheckout($new)->gateway_ref)->toBe('FTMOVE')
        ->and(cpTransfers()[0])->toBe(['checkout' => $old->code, 'vnd' => $old->amountVnd, 'ref' => 'FTMOVE', 'resolution' => 'moved'])
        ->and(DB::table('billing_attention_items')->where('bank_ref', 'FTMOVE')->value('resolved_by'))->toBe($staff->id)
        ->and(json_decode((string) DB::table('audit_logs')->where('action', 'billing.checkout.paid')->value('meta'), true)['moved_from'])->toBe($old->code);
});

it('needs a note to use again a transfer once dismissed, and refuses one refunded', function (): void {
    $staff = cfpStaff();
    $old = cfpPlan($staff);
    app(CancelCheckout::class)->handle($staff, $old->ulid);
    cpConfirm($staff, $old, 5_000, 'FTDROP');
    cpConfirm($staff, $old, 6_000, 'FTBACK');
    DB::table('billing_attention_items')->where('bank_ref', 'FTDROP')->update(['resolution' => 'dismissed', 'resolved_by' => $staff->id, 'resolution_note' => 'Ghi nhầm đơn']);
    DB::table('billing_attention_items')->where('bank_ref', 'FTBACK')->update(['resolution' => 'refunded', 'resolved_by' => $staff->id]);
    $new = cfpPlan($staff);

    expect(cpRefusal(fn () => cpConfirm($staff, $new, $new->amountVnd, 'FTBACK'))?->reason)->toBe(CheckoutRefused::REFERENCE_SETTLED)
        ->and(cpRefusal(fn () => cpConfirm($staff, $new, $new->amountVnd, 'FTDROP'))?->reason)->toBe(CheckoutRefused::REFERENCE_DISMISSED)
        ->and(cpCheckout($new)->status)->toBe('open');

    expect(cpConfirm($staff, $new, $new->amountVnd, 'FTDROP', '  Khách chuyển lại đúng mã  ')->result)->toBe(ConfirmedPayment::APPLIED)
        ->and(json_decode((string) DB::table('audit_logs')->where('action', 'billing.checkout.paid')->value('meta'), true)['note'])->toBe('Khách chuyển lại đúng mã');
});

it('still applies the payment when the invoice details cannot be read into an invoice: no invoice, a buyer_details item for staff', function (): void {
    Event::fake([CheckoutPaid::class]);
    $staff = cfpStaff();
    $opened = cfpPlan($staff);
    DB::connection('pgsql_admin')->table('billing_accounts')->update(['buyer_name' => "\u{0001}"]);

    $done = cpConfirm($staff, $opened, $opened->amountVnd, 'FT26345H');

    expect($done->result)->toBe(ConfirmedPayment::APPLIED)
        ->and($done->invoiceRequested)->toBeFalse()
        ->and(cpCheckout($opened)->status)->toBe('paid')
        ->and(DB::table('subscriptions')->value('status'))->toBe('active')
        ->and(DB::table('einvoices')->count())->toBe(0)
        ->and(DB::table('billing_attention_items')->where('kind', 'buyer_details')->value('created_by'))->toBe($staff->id)
        ->and(DB::table('audit_logs')->where('action', 'billing.invoice.buyer_unreadable')->count())->toBe(1);
    Event::assertDispatched(CheckoutPaid::class, fn (CheckoutPaid $e): bool => ! $e->invoiceRequested);
});

it('applies nothing for a plan whose subscription has ended: the money waits for staff', function (): void {
    $staff = cfpStaff();
    $opened = cfpPlan($staff);
    DB::connection('pgsql_admin')->table('subscriptions')->update(['status' => 'cancelled']);

    $done = cpConfirm($staff, $opened, $opened->amountVnd, 'FT26345I');

    expect($done->result)->toBe(ConfirmedPayment::RECORDED)
        ->and(cpCheckout($opened)->status)->toBe('open')
        ->and(DB::table('sites')->where('id', 1)->value('plan_id'))->toBeNull()
        ->and(cpTransfers())->toBe([['checkout' => $opened->code, 'vnd' => $opened->amountVnd, 'ref' => 'FT26345I', 'resolution' => null]])
        ->and(json_decode((string) DB::table('audit_logs')->where('action', 'billing.checkout.transfer_recorded')->value('meta'), true)['why'])->toBe('ended');
});

it('rolls the whole payment back when what the plan gives cannot be written, and says why in plain words', function (): void {
    Notification::fake();
    $staff = cfpStaff();
    // a language written to the bought key by hand before it held only what is paid
    app(Tenancy::class)->enter(1, fn () => SiteFeature::query()->create([
        'feature_key' => 'locales.extra', 'value' => 2, 'reason' => 'Tặng', 'set_by' => (int) $staff->getKey(),
    ]));
    $opened = app(OpenCheckout::class)->composition($staff, 'SITEA000000000000000000001', ['feature.intro' => 1, 'feature.lang' => 1], null, 'monthly', CP_RETURN);

    $refused = cpRefusal(fn () => cpConfirm($staff, $opened, $opened->amountVnd, 'FT26345J'));

    expect($refused?->reason)->toBe(CheckoutRefused::BOUGHT_FOREIGN)
        ->and($refused?->text())->toBe(__('billing.refusal.bought_foreign'))
        ->and(cpCheckout($opened))->toEqual((object) ['status' => 'open', 'gateway_ref' => null, 'received_vnd' => null, 'attention' => null, 'applied' => false])
        ->and(DB::table('subscriptions')->value('status'))->toBe('pending')
        ->and(DB::table('sites')->where('id', 1)->value('plan_id'))->toBeNull()
        ->and(DB::table('einvoices')->count())->toBe(0)
        ->and(TenantHistory::query()->count())->toBe(0)
        ->and(DB::table('audit_logs')->where('action', 'like', 'billing.checkout.%')->where('action', '<>', 'billing.checkout.opened')->count())->toBe(0);
    Notification::assertNothingSent();
});

it('applies an order of services: paid and invoiced, no subscription changed', function (): void {
    $staff = cfpStaff();
    $opened = app(OpenCheckout::class)->services($staff, 'SITEA000000000000000000001', ['service.write' => 1], null, CP_RETURN);

    expect(cpConfirm($staff, $opened, $opened->amountVnd, 'FT26345K')->result)->toBe(ConfirmedPayment::APPLIED)
        ->and(cpCheckout($opened)->status)->toBe('paid')
        ->and(DB::table('subscriptions')->count())->toBe(0)
        ->and(DB::table('einvoices')->count())->toBe(1)
        ->and(DB::table('sites')->where('id', 1)->value('plan_id'))->toBeNull();
});

/**
 * Website 1's order of services, its time to pay over 20 days ago, and that time.
 *
 * @return array{0: OpenedCheckout, 1: CarbonImmutable}
 */
function cpOldServices(User $staff): array
{
    $opened = app(OpenCheckout::class)->services($staff, 'SITEA000000000000000000001', ['service.write' => 1], null, CP_RETURN);
    $due = CarbonImmutable::now()->startOfMinute()->subDays(20);
    backdateCheckout($opened->ulid, $due->subDays(7), $due);

    return [$opened, $due];
}

/** The last minute, on Vietnam's clock, of the last day an order due at $due takes late money. */
function cpLastLate(CarbonImmutable $due): CarbonImmutable
{
    return $due->setTimezone('Asia/Ho_Chi_Minh')->addDays(ExpireBilling::LATE_DAYS)->setTime(23, 59);
}

it('applies an order of services with money the bank received by the end of its late days, however long after staff confirm it', function (Closure $received): void {
    $staff = cfpStaff();
    [$opened, $due] = cpOldServices($staff);

    $done = app(ConfirmPayment::class)->handle($staff, $opened->ulid, $opened->amountVnd, 'FTSERVICE', $received($due));

    expect($done->result)->toBe(ConfirmedPayment::APPLIED)
        ->and(cpCheckout($opened)->status)->toBe('paid')
        ->and(cpTransfers())->toBe([]);
})->with(['in its time to pay' => [fn (CarbonImmutable $due): CarbonImmutable => $due->subDay()], 'the last minute of its last late day' => [cpLastLate(...)]]);

it('keeps for staff the money of an order of services received a minute after its late days: nothing applied, invoiced or mailed, then refunded', function (): void {
    Event::fake([CheckoutPaid::class]);
    Notification::fake();
    $staff = cfpStaff();
    [$opened, $due] = cpOldServices($staff);

    $done = app(ConfirmPayment::class)->handle($staff, $opened->ulid, $opened->amountVnd, 'FTSERVICE', cpLastLate($due)->addMinute());

    $rows = app(PaymentDesk::class)->review($staff)['rows'];
    expect($done->result)->toBe(ConfirmedPayment::RECORDED)
        ->and($done->why)->toBe('late')
        ->and($done->mailed)->toBeFalse()
        ->and(cpCheckout($opened))->toEqual((object) ['status' => 'open', 'gateway_ref' => null, 'received_vnd' => null, 'attention' => null, 'applied' => false])
        ->and(DB::table('einvoices')->count())->toBe(0)
        ->and(json_decode((string) DB::table('audit_logs')->where('action', 'billing.checkout.transfer_recorded')->value('meta'), true)['why'])->toBe('late')
        ->and(array_map(fn (array $r): array => [$r['kind'], $r['code'], $r['amount_vnd'], $r['reference']], $rows))
        ->toBe([['transfer', $opened->code, $opened->amountVnd, 'FTSERVICE']]);
    Event::assertNotDispatched(CheckoutPaid::class);
    Notification::assertNothingSent();

    app(ResolveAttentionItem::class)->refund($staff, (string) $rows[0]['item']);
    expect(app(PaymentDesk::class)->review($staff)['rows'])->toBe([])
        ->and(cpTransfers()[0]['resolution'])->toBe('refunded')
        ->and(cpCheckout($opened)->status)->toBe('open');
});

/** A first plan never paid, made 20 days ago or at $made, its order due at $due. */
function cpOldFirstPlan(CarbonImmutable $due, ?CarbonImmutable $made = null): string
{
    $made ??= CarbonImmutable::now()->subDays(20);
    $plan = cpSubscription('pending');
    $ulid = cpCheckoutOf($plan, 'new');
    DB::connection('pgsql_admin')->transaction(function ($admin) use ($plan, $made): void {
        $admin->statement('set local session_replication_role = replica');
        $admin->table('subscriptions')->where('id', $plan)->update(['created_at' => $made]);
    });
    backdateCheckout($ulid, $made, $due);

    return $ulid;
}

it('holds a first plan to its late days by the bank\'s time, though the pass that ends it is still to come', function (int $minutes, string $result, ?string $why, string $plan): void {
    $staff = cfpStaff();
    $due = CarbonImmutable::now()->startOfMinute()->subDays(10);
    $ulid = cpOldFirstPlan($due);

    $done = app(ConfirmPayment::class)->handle($staff, $ulid, 328_900, 'FTFIRST', cpLastLate($due)->addMinutes($minutes));

    expect($done->result)->toBe($result)
        ->and($done->why)->toBe($why)
        ->and(DB::table('subscriptions')->value('status'))->toBe($plan);
})->with([
    'the last minute of its last late day' => [0, ConfirmedPayment::APPLIED, null, 'active'],
    'a minute later' => [1, ConfirmedPayment::RECORDED, 'late', 'pending'],
]);

it('takes no money for a first plan in the last days kept for staff, though its order was due later, and names no late days', function (int $minutes, string $result, ?string $why): void {
    $staff = cfpStaff();
    // confirmed on the last of those days: its last money came two days ago, its last order was due the day before
    $last = CarbonImmutable::now()->startOfMinute()->subDays(ExpireBilling::CONFIRM_DAYS)->addHour();
    $ulid = cpOldFirstPlan($last->subDay(), $last->subDays(ExpireBilling::PENDING_MAX_DAYS - ExpireBilling::CONFIRM_DAYS));
    expect(app(ExpireBilling::class)->pendingSubscriptions())->toBe(0);

    $done = app(ConfirmPayment::class)->handle($staff, $ulid, 328_900, 'FTFIRST', $last->addMinutes($minutes));

    expect([$done->result, $done->why])->toBe([$result, $why]);
})->with(['that minute' => [0, ConfirmedPayment::APPLIED, null], 'a minute later' => [1, ConfirmedPayment::RECORDED, 'ended']]);

it('ends a first plan never paid once staff had their days after its late days, and not during them', function (int $minutes, int $ended): void {
    cpOldFirstPlan(CarbonImmutable::now('Asia/Ho_Chi_Minh')->startOfDay()->subDays(ExpireBilling::LATE_DAYS + ExpireBilling::CONFIRM_DAYS)->subMinutes($minutes)->utc());

    expect(app(ExpireBilling::class)->pendingSubscriptions())->toBe($ended);
})->with(['due as that day began' => [0, 0], 'due the day before' => [1, 1]]);

it('moves a transfer to an order of services by the same rule: refused after its late days, naming the order it waits on, applied when it came in time', function (): void {
    $staff = cfpStaff();
    [$gone] = cpOldServices($staff);
    app(CancelCheckout::class)->handle($staff, $gone->ulid);
    cpConfirm($staff, $gone, $gone->amountVnd, 'FTMOVE');
    [$opened, $due] = cpOldServices($staff);
    $limit = cpLastLate($due);
    $item = (string) DB::table('billing_attention_items')->value('ulid');

    $refused = cpRefusal(fn () => app(ConfirmPayment::class)->move($staff, $item, $opened->ulid, $limit->addMinute()));
    expect($refused?->reason)->toBe(CheckoutRefused::REFERENCE_WAITING)
        ->and($refused?->text())->toContain($gone->code)
        ->and(cpCheckout($opened)->status)->toBe('open')
        ->and(cpTransfers())->toBe([['checkout' => $gone->code, 'vnd' => $gone->amountVnd, 'ref' => 'FTMOVE', 'resolution' => null]]);

    expect(app(ConfirmPayment::class)->move($staff, $item, $opened->ulid, $limit)->result)->toBe(ConfirmedPayment::APPLIED)
        ->and(cpTransfers()[0]['resolution'])->toBe('moved');
});

it('refuses what cannot be a transfer before anything is read: a reference not plain ASCII, an amount of nothing, an unknown order', function (string $ref, int $vnd, string $reason): void {
    $staff = cfpStaff();
    $opened = cfpPlan($staff);

    expect(cpRefusal(fn () => cpConfirm($staff, $opened, $vnd, $ref))?->reason)->toBe($reason)
        ->and(cpCheckout($opened)->status)->toBe('open');
})->with([
    'only spaces' => [" \u{00A0}\t", 100, CheckoutRefused::REFERENCE_INVALID],
    'full-width letters' => ['ＦＴ１', 100, CheckoutRefused::REFERENCE_INVALID],
    'too long' => [str_repeat('A', 81), 100, CheckoutRefused::REFERENCE_INVALID],
    'nothing received' => ['FT1', 0, CheckoutRefused::AMOUNT_INVALID],
    'more than a transfer carries' => ['FT1', 10_000_000_000_000, CheckoutRefused::AMOUNT_INVALID],
]);

it('refuses an unknown order, and one paid through a gateway that records its payments itself', function (): void {
    $staff = cfpStaff();
    $opened = cfpPlan($staff);
    $item = (int) DB::table('billing_items')->insertGetId(['code' => 'cp.whmcs', 'kind' => 'service', 'recurrence' => 'once', 'scope' => 'site']);
    $ulid = (string) Str::ulid();
    DB::transaction(function () use ($item, $ulid): void {
        $id = (int) DB::table('billing_checkouts')->insertGetId([
            'ulid' => $ulid, 'code' => 'WHMCS00001', 'tenant_id' => 1, 'site_id' => 2, 'purpose' => 'service', 'net_vnd' => 100_000,
            'vat_vnd' => 10_000, 'amount_vnd' => 110_000, 'pricing_version' => 1, 'status' => 'open', 'gateway' => 'whmcs', 'expires_at' => now()->addDays(3),
        ]);
        DB::table('billing_checkout_lines')->insert([
            'checkout_id' => $id, 'item_id' => $item, 'label' => 'Dịch vụ', 'quantity' => 1, 'unit_price_vnd' => 100_000,
            'net_vnd' => 100_000, 'tax_code' => 'vat', 'vat_rate_bp' => 1000,
        ]);
    });

    expect(cpRefusal(fn () => cpConfirm($staff, (string) Str::ulid(), 100, 'FT1'))?->reason)->toBe(CheckoutRefused::CHECKOUT_NOT_FOUND)
        ->and(cpRefusal(fn () => cpConfirm($staff, $ulid, 110_000, 'FT1'))?->reason)->toBe(CheckoutRefused::PAID_THROUGH_GATEWAY)
        ->and(cpCheckout($opened)->status)->toBe('open');
});

it('pays an order that expired unpaid with a late transfer: paid, the plan running, the website on it', function (): void {
    $staff = cfpStaff();
    $ulid = cpCheckoutOf(cpSubscription('pending'), 'new', "now() + interval '1 millisecond'");
    for ($i = 0; $i < 100 && ! DB::scalar('select expires_at < clock_timestamp() from billing_checkouts where ulid = ?', [$ulid]); $i++) {
        usleep(2_000);
    }
    DB::table('billing_checkouts')->where('ulid', $ulid)->update(['status' => 'expired']);

    $done = cpConfirm($staff, $ulid, 328_900, 'FT26345L');

    $checkout = DB::table('billing_checkouts')->where('ulid', $ulid)->first(['status', 'gateway_ref', 'applied_at']);
    expect($done->result)->toBe(ConfirmedPayment::APPLIED)
        ->and([$checkout->status, $checkout->gateway_ref, $checkout->applied_at !== null])->toBe(['paid', 'FT26345L', true])
        ->and(DB::table('subscriptions')->value('status'))->toBe('active')
        ->and(DB::table('sites')->where('id', 1)->value('plan_id'))->toBe(cpPlanId('biz'))
        ->and(DB::table('einvoices')->count())->toBe(1)
        ->and(TenantHistory::query()->where('kind', TenantHistory::KIND_PLAN_CHANGED)->count())->toBe(1);
});

it('refuses, writing nothing, when the plan of the subscription changed between the first read and its lock; the next click applies the plan it names', function (): void {
    $staff = cfpStaff();
    $opened = cfpPlan($staff);
    $moved = false;
    // the first read is made outside the transaction: another writer moves the subscription to lpk right after it
    DB::listen(function ($query) use (&$moved): void {
        if (! $moved && str_contains($query->sql, 'left join subscriptions s on s.id = c.subscription_id')) {
            $moved = true;
            DB::connection('pgsql_admin')->table('subscriptions')->update(['item_id' => cpItem('plan.lpk'), 'price_id' => cpPriceNow('plan.lpk')]);
        }
    });

    $refused = cpRefusal(fn () => cpConfirm($staff, $opened, $opened->amountVnd, 'FT26345M'));

    expect($moved)->toBeTrue()
        ->and($refused?->reason)->toBe(CheckoutRefused::NOT_APPLIED)
        ->and(cpCheckout($opened))->toEqual((object) ['status' => 'open', 'gateway_ref' => null, 'received_vnd' => null, 'attention' => null, 'applied' => false])
        ->and(DB::table('subscriptions')->value('status'))->toBe('pending')
        ->and(DB::table('sites')->where('id', 1)->value('plan_id'))->toBeNull()
        ->and(DB::table('einvoices')->count())->toBe(0);

    expect(cpConfirm($staff, $opened, $opened->amountVnd, 'FT26345M')->result)->toBe(ConfirmedPayment::APPLIED)
        ->and(DB::table('sites')->where('id', 1)->value('plan_id'))->toBe(cpPlanId('lpk'));
});

it('answers staff that the payment is applied, and still tells the customer and the invoicing, when the queue is down after the commit', function (): void {
    Event::fake([CheckoutPaid::class]);
    Notification::fake();
    Exceptions::fake();
    edgeCacheRecorder(); // the website's pages are purged through the queue once its plan changes
    $staff = cfpStaff();
    $opened = cfpPlan($staff);
    config(['queue.default' => 'down']); // a connection that cannot be reached: every dispatch throws

    $done = cpConfirm($staff, $opened, $opened->amountVnd, 'FT26345N');

    expect($done->result)->toBe(ConfirmedPayment::APPLIED)
        ->and(cpCheckout($opened)->status)->toBe('paid')
        ->and(DB::table('subscriptions')->value('status'))->toBe('active')
        ->and(DB::table('sites')->where('id', 1)->value('plan_id'))->toBe(cpPlanId('biz'));
    Exceptions::assertReported(InvalidArgumentException::class);
    Event::assertDispatched(CheckoutPaid::class, fn (CheckoutPaid $e): bool => $e->checkoutUlid === $opened->ulid);
    Notification::assertSentOnDemand(PaymentReceived::class);
    expect(cpConfirm($staff, $opened, $opened->amountVnd, 'FT26345N')->result)->toBe(ConfirmedPayment::ALREADY_APPLIED);
});

it('records for staff, never applying it, a renewal order that does not price the period its plan waits for', function (): void {
    $staff = cfpStaff();
    $subscription = cpSubscription('active');
    $ulid = cpCheckoutOf($subscription, 'renew');
    $period = DB::table('subscriptions')->where('id', $subscription)->value('current_period_end');

    $done = cpConfirm($staff, $ulid, 328_900, 'FT26345P');

    $checkout = DB::table('billing_checkouts')->where('ulid', $ulid)->first(['status', 'applied_at']);
    expect($done->result)->toBe(ConfirmedPayment::RECORDED)
        ->and([$checkout->status, $checkout->applied_at])->toBe(['open', null])
        ->and(DB::table('subscriptions')->where('id', $subscription)->value('current_period_end'))->toBe($period)
        ->and(DB::table('einvoices')->count())->toBe(0)
        ->and(DB::table('billing_attention_items')->where('kind', 'transfer')->count())->toBe(1);
});
