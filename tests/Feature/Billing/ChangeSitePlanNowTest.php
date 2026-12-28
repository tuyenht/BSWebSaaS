<?php

use App\Modules\Billing\Actions\ChangeSitePlan;
use App\Modules\Billing\Actions\ChangeSitePlanNow;
use App\Modules\Billing\Actions\ConfirmPayment;
use App\Modules\Billing\Actions\OpenCheckout;
use App\Modules\Billing\Actions\OpenRenewal;
use App\Modules\Billing\Actions\SchedulePlanChange;
use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Billing\Exceptions\QuoteRefused;
use App\Modules\Billing\Gateways\SelfGateway;
use App\Modules\Billing\Support\CatalogSettings;
use App\Modules\Billing\Support\CheckoutSwitch;
use App\Modules\Billing\Support\ConfirmedPayment;
use App\Modules\Billing\Support\HeldPeriod;
use App\Modules\Billing\Support\SiteComposition;
use App\Modules\Billing\Support\TransferAccount;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Billing\BillingCustomer;
use App\Modules\Shared\Billing\CheckoutRequest;
use App\Modules\Shared\Billing\CheckoutSession;
use App\Modules\Shared\Contracts\BillingGateway;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteFeature;
use Database\Seeders\BillingCatalogSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Staff change a website's running plan now (ChangeSitePlanNow): another ready plan or the custom plan of
 * some features, from this moment, with no checkout and no money; a reason the history row and the Audit
 * keep with the person; the website on the new plan and given what it gives, in its own tenancy; checkouts
 * that no longer fit cancelled, the gateway told after the commit; what waits for the next period kept
 * unless it conflicts. Run with the tenant assertion strict, on the starting catalog with lpk, biz and ind
 * open, checkout switched on, a bank account and the customer's invoice details.
 */

const SPN_SITE = 'SITEA000000000000000000001';

const SPN_RETURN = 'https://a.test/admin/thanh-toan';

beforeEach(function (): void {
    config(['tenancy.assert' => 'strict']);
    spnReset();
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
    spnReset();
});

function spnReset(): void
{
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate tenant_history restart identity cascade');
    deleteAllPlans();
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_discount_groups, audit_logs restart identity cascade');
    $admin->table('platform_settings')->where('group_name', 'billing')->delete();
}

function spnStaff(): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole('billing'));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh() ?? $user;
}

function spnItem(string $code): int
{
    return (int) DB::table('billing_items')->where('code', $code)->value('id');
}

function spnPlanOf(string $code): int
{
    return (int) DB::table('billing_items')->where('code', $code)->value('plan_id');
}

function spnPriceNow(string $code): int
{
    return (int) DB::table('billing_item_prices')->where('item_id', spnItem($code))->whereRaw('effective_from <= clock_timestamp()')
        ->orderByDesc('effective_from')->orderByDesc('id')->value('id');
}

/** Website 1 on the ready plan $code, $status, its period ending in $endsIn (a Postgres interval, may be negative); its id. */
function spnRunning(string $code, string $cycle = 'monthly', string $endsIn = '20 days', string $status = 'active'): int
{
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['plan_id' => spnPlanOf($code)]);

    return (int) DB::table('subscriptions')->insertGetId([
        'ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'site_id' => 1, 'item_id' => spnItem($code), 'kind' => 'plan', 'quantity' => 1,
        'cycle' => $cycle, 'status' => $status, 'price_id' => spnPriceNow($code),
        'current_period_start' => DB::raw("now() + interval '{$endsIn}' - interval '30 days'"), 'current_period_end' => DB::raw("now() + interval '{$endsIn}'"),
    ]);
}

/** Website 1 on the custom plan of $features, bought and paid now; its subscription id. */
function spnBuyCustom(User $staff, array $features): int
{
    $opened = app(OpenCheckout::class)->composition($staff, SPN_SITE, $features, null, 'monthly', SPN_RETURN);
    expect(app(ConfirmPayment::class)->handle($staff, $opened->ulid, $opened->amountVnd, 'FTSPN'.Str::upper(Str::random(6)), now())->result)
        ->toBe(ConfirmedPayment::APPLIED);

    return (int) DB::table('subscriptions')->where('site_id', 1)->value('id');
}

/** @return array<string, mixed> subscription $id as this change may move it */
function spnSub(int $id): array
{
    return (array) DB::table('subscriptions')->where('id', $id)->first([
        'item_id', 'price_id', 'cycle', 'status', 'next_item_id', 'next_cycle', 'current_period_start', 'current_period_end',
        'commitment_months', 'commitment_ends_at', 'cancel_at_period_end',
    ]);
}

/** @return list<string> subscription $id's sets as state:reason, in id order */
function spnSets(int $id): array
{
    return DB::table('subscription_item_sets')->where('subscription_id', $id)->orderBy('id')->get(['state', 'reason'])
        ->map(fn (object $s): string => $s->state.':'.$s->reason)->all();
}

/** @return list<array<string, mixed>> the Audit lines of staff changes applied now, oldest first */
function spnAudits(): array
{
    return DB::table('audit_logs')->where('action', 'billing.subscription.changed_now')->orderBy('id')->get(['actor_id', 'meta'])
        ->map(fn (object $a): array => ['actor' => (int) $a->actor_id, ...json_decode($a->meta, true)])->all();
}

/** @return array<string, string> the values website 1 holds, by key, with why, read in its own tenancy */
function spnOwn(): array
{
    return app(Tenancy::class)->enter(1, fn (): array => SiteFeature::query()->orderBy('feature_key')->pluck('reason', 'feature_key')->all());
}

function spnRefusal(Closure $run): ?CheckoutRefused
{
    try {
        $run();
    } catch (CheckoutRefused $e) {
        return $e;
    }

    return null;
}

/**
 * The starting gateway, bound in its place, noting each checkout it is told is cancelled and how many
 * transactions were open then (0: after the commit), and whether the checkout was cancelled by then.
 */
function spnGateway(): object
{
    $gateway = new class(app(SelfGateway::class)) implements BillingGateway
    {
        /** @var list<array{0: string, 1: int, 2: string|null}> */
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
            $status = DB::connection('pgsql_admin')->table('billing_checkouts')->where('ulid', $checkoutUlid)->value('status');
            $this->cancelled[] = [$checkoutUlid, DB::transactionLevel(), is_string($status) ? $status : null];
        }
    };
    app()->instance(BillingGateway::class, $gateway);

    return $gateway;
}

it('moves a ready plan up now for staff with a reason, no money, the website on it and the period untouched', function (): void {
    $staff = spnStaff();
    $sub = spnRunning('plan.biz');
    $before = spnSub($sub);

    $done = app(ChangeSitePlanNow::class)->handle($staff, SPN_SITE, ['plan' => 'plan.ind'], '  Tặng gói lớn hơn,  khách bị lỗi  ');

    $history = DB::connection('pgsql_admin')->table('tenant_history')->where('tenant_id', 1)->orderByDesc('id')->first(['kind', 'reason', 'actor_user_id', 'to_plan_id', 'meta']);
    expect($done)->toBe(['item' => spnItem('plan.ind'), 'price' => spnPriceNow('plan.ind'), 'set' => null, 'checkouts_cancelled' => [], 'kept' => []])
        ->and(spnSub($sub))->toBe(array_merge($before, ['item_id' => spnItem('plan.ind'), 'price_id' => spnPriceNow('plan.ind')]))
        ->and(DB::table('billing_checkouts')->count())->toBe(0)
        ->and(spnSets($sub))->toBe([])
        ->and((int) DB::table('sites')->where('id', 1)->value('plan_id'))->toBe(spnPlanOf('plan.ind'))
        ->and([$history->kind, $history->reason, (int) $history->actor_user_id, (int) $history->to_plan_id, json_decode($history->meta, true)['site']])
        ->toBe(['plan_changed', 'Tặng gói lớn hơn, khách bị lỗi', $staff->id, spnPlanOf('plan.ind'), SPN_SITE])
        ->and(spnAudits())->toHaveCount(1)
        ->and(spnAudits()[0])->toMatchArray([
            'actor' => $staff->id, 'reason' => 'Tặng gói lớn hơn, khách bị lỗi', 'site' => 1,
            'from' => ['item' => spnItem('plan.biz'), 'price' => spnPriceNow('plan.biz'), 'set' => null],
            'to' => ['item' => spnItem('plan.ind'), 'price' => spnPriceNow('plan.ind'), 'set' => null],
            'next_cleared' => null, 'checkouts_cancelled' => [],
        ])
        // the next renewal prices the plan now held as usual
        ->and(HeldPeriod::forNextPeriod($sub)->itemId)->toBe(spnItem('plan.ind'));
});

it('moves a website to a plan sold by quote only, which nobody orders', function (): void {
    $sub = spnRunning('plan.biz');
    DB::connection('pgsql_admin')->table('billing_items')->where('code', 'plan.ind')->update(['is_quote_only' => true]);

    $done = app(ChangeSitePlanNow::class)->handle(spnStaff(), SPN_SITE, ['plan' => 'plan.ind'], 'Theo báo giá đã chốt');

    expect($done['item'])->toBe(spnItem('plan.ind'))->and(spnSub($sub)['price_id'])->toBe(spnPriceNow('plan.ind'));
});

it('moves a ready plan to the custom plan and down again now, the website given what each gives in its own tenancy, what it drops hidden', function (): void {
    $staff = spnStaff();
    $sub = spnRunning('plan.biz');
    $change = app(ChangeSitePlanNow::class);

    $up = $change->handle($staff, SPN_SITE, ['features' => ['feature.intro' => 1, 'feature.lang' => 1]], 'Sửa sai gói khi bán');
    $ownUp = spnOwn();
    $custom = spnSub($sub);
    $down = $change->handle($staff, SPN_SITE, ['features' => ['feature.intro' => 1]], 'Khách xin bỏ ngôn ngữ ngay');
    $ownDown = spnOwn();
    $ready = $change->handle($staff, SPN_SITE, ['plan' => 'plan.lpk'], 'Về gói nhỏ nhất');

    $upLines = DB::table('subscription_items')->where('set_id', $up['set'])->orderBy('feature_item_id')->pluck('feature_item_id')->all();
    expect([$custom['item_id'], $custom['price_id'], $custom['cycle']])->toBe([spnItem('plan.custom'), null, 'monthly'])
        ->and(array_map('intval', $upLines))->toBe([spnItem('feature.intro'), spnItem('feature.lang')])
        ->and(DB::table('subscription_items')->where('set_id', $down['set'])->pluck('feature_item_id')->all())->toBe([spnItem('feature.intro')])
        ->and(spnSets($sub))->toBe(['retired:manual', 'retired:manual'])
        ->and($ownUp)->toHaveKey('locales.extra')
        ->and($ownDown)->toHaveKey('site.pages_max')
        ->and($ownDown)->not->toHaveKey('locales.extra')
        // every value is the plan's, written as website 1 and nowhere else
        ->and(array_unique(array_values($ownDown)))->toBe([SiteComposition::REASON])
        ->and(DB::connection('pgsql_admin')->table('site_features')->where('site_id', '<>', 1)->count())->toBe(0)
        ->and($ready['set'])->toBeNull()
        ->and(spnOwn())->toBe([])
        ->and((int) DB::table('sites')->where('id', 1)->value('plan_id'))->toBe(spnPlanOf('plan.lpk'))
        ->and(spnSub($sub)['price_id'])->toBe(spnPriceNow('plan.lpk'))
        ->and(array_column(spnAudits(), 'reason'))->toBe(['Sửa sai gói khi bán', 'Khách xin bỏ ngôn ngữ ngay', 'Về gói nhỏ nhất']);
});

it('keeps the price rows the custom plan holds and its commitment when staff change its features now', function (): void {
    $staff = spnStaff();
    $sub = spnBuyCustom($staff, ['feature.intro' => 1, 'feature.lang' => 1]);
    DB::table('subscriptions')->where('id', $sub)->update(['commitment_months' => 12, 'commitment_ends_at' => DB::raw("now() + interval '12 months'")]);
    $held = DB::table('subscription_items as l')->join('subscription_item_sets as s', 's.id', '=', 'l.set_id')->where('s.state', 'current')
        ->where('l.feature_item_id', spnItem('feature.intro'))->value('l.price_id');
    $before = spnSub($sub);
    $this->artisan('billing:reconcile-counters')->assertSuccessful();
    $newsBefore = (int) DB::table('billing_item_counters')->where('item_id', spnItem('feature.news'))->value('active_count');

    $done = app(ChangeSitePlanNow::class)->handle($staff, SPN_SITE, ['features' => ['feature.intro' => 1, 'feature.lang' => 1, 'feature.news' => 1]], 'Tặng thêm tin tức');
    // the item counters moved with what the plan holds now: nothing for the nightly recount to correct
    $newsAfter = (int) DB::table('billing_item_counters')->where('item_id', spnItem('feature.news'))->value('active_count');
    $this->artisan('billing:reconcile-counters')->expectsOutputToContain('Corrected 0 item counter(s).')->assertSuccessful();
    $ready = app(ChangeSitePlanNow::class)->handle($staff, SPN_SITE, ['plan' => 'plan.ind'], 'Chuyển gói có sẵn, giữ cam kết');

    expect(DB::table('subscription_items')->where('set_id', $done['set'])->where('feature_item_id', spnItem('feature.intro'))->value('price_id'))->toBe($held)
        ->and(spnSets($sub))->toBe(['retired:new', 'retired:manual'])
        // the commitment columns are left as they are, both of them
        ->and([spnSub($sub)['commitment_months'], spnSub($sub)['commitment_ends_at']])->toBe([$before['commitment_months'], $before['commitment_ends_at']])
        ->and($before['commitment_months'])->toBe(12)
        ->and($newsAfter)->toBe($newsBefore + 1)
        ->and($ready['item'])->toBe(spnItem('plan.ind'));
});

it('cancels a plan change waiting for payment, priced from the plan it replaced, and tells the gateway after the commit', function (): void {
    $staff = spnStaff();
    spnRunning('plan.biz');
    $gateway = spnGateway();
    $upgrade = app(ChangeSitePlan::class)->plan($staff, SPN_SITE, 'plan.ind', SPN_RETURN);

    $done = app(ChangeSitePlanNow::class)->handle($staff, SPN_SITE, ['plan' => 'plan.lpk'], 'Khách đổi ý, hạ gói ngay');

    expect($done['checkouts_cancelled'])->toBe([$upgrade->ulid])
        ->and(DB::table('billing_checkouts')->where('ulid', $upgrade->ulid)->value('status'))->toBe('cancelled')
        ->and($gateway->cancelled)->toBe([[$upgrade->ulid, 0, 'cancelled']])
        ->and(DB::table('audit_logs')->where('action', 'billing.checkout.replaced')->count())->toBe(1)
        ->and(spnAudits()[0]['checkouts_cancelled'])->toBe([$upgrade->ulid])
        // paid later, the money waits for staff and moves nothing
        ->and(app(ConfirmPayment::class)->handle($staff, $upgrade->ulid, $upgrade->amountVnd, 'FTSPNLATE', now())->result)->toBe(ConfirmedPayment::RECORDED)
        ->and((int) DB::table('subscriptions')->where('site_id', 1)->value('item_id'))->toBe(spnItem('plan.lpk'));
});

it('keeps what waits for the next period and its renewal order while they still fit, clearing only what conflicts', function (): void {
    $staff = spnStaff();
    $sub = spnRunning('plan.biz', endsIn: '5 days');
    app(SchedulePlanChange::class)->plan($staff, SPN_SITE, 'plan.lpk');
    $renewal = app(OpenRenewal::class)->handle($sub);
    expect($renewal)->not->toBeNull();
    $gateway = spnGateway();
    $change = app(ChangeSitePlanNow::class);

    // a move to another plan now: the move down to lpk still waits, and the renewal priced for it still fits
    $change->handle($staff, SPN_SITE, ['plan' => 'plan.ind'], 'Tặng gói lớn tới hết kỳ');
    $kept = spnSub($sub);
    $renewalKept = DB::table('billing_checkouts')->where('ulid', $renewal?->ulid)->value('status');
    // a move now to the very plan that waits: nothing would change at the period end, so it is cleared, and
    // the renewal priced for that move goes with it (the next renewal pass prices staying on lpk)
    $lpk = $change->handle($staff, SPN_SITE, ['plan' => 'plan.lpk'], 'Hạ ngay theo ý khách');
    $cleared = spnSub($sub);
    $again = app(OpenRenewal::class)->handle($sub);
    expect($again)->not->toBeNull();
    // the custom plan now: the renewal opened again no longer pays for the next period as it stands
    $custom = $change->handle($staff, SPN_SITE, ['features' => ['feature.intro' => 1]], 'Đổi sang gói tự chọn');

    expect([$kept['item_id'], $kept['next_item_id'], $kept['next_cycle']])->toBe([spnItem('plan.ind'), spnItem('plan.lpk'), null])
        ->and($renewalKept)->toBe('open')
        ->and([$cleared['item_id'], $cleared['next_item_id']])->toBe([spnItem('plan.lpk'), null])
        ->and($lpk['checkouts_cancelled'])->toBe([$renewal?->ulid])
        ->and(DB::table('billing_checkouts')->where('ulid', $renewal?->ulid)->value('status'))->toBe('cancelled')
        ->and(array_column(spnAudits(), 'next_cleared'))->toBe([null, ['item' => spnItem('plan.lpk'), 'cycle' => null], null])
        ->and($custom['checkouts_cancelled'])->toBe([$again?->ulid])
        ->and(DB::table('billing_checkouts')->where('ulid', $again?->ulid)->value('status'))->toBe('cancelled')
        ->and($gateway->cancelled)->toBe([[$renewal?->ulid, 0, 'cancelled'], [$again?->ulid, 0, 'cancelled']]);
});

it('leaves no renewal payable at the price of a move it no longer makes, once a change now clears that move', function (): void {
    $staff = spnStaff();
    $sub = spnRunning('plan.biz', endsIn: '5 days');
    $held = spnPriceNow('plan.lpk');
    $heldVnd = (int) DB::table('billing_item_prices')->where('id', $held)->value('price_vnd');
    // lpk sells to new customers at another price from before the period's end; renewals stay on the held row
    DB::connection('pgsql_admin')->table('billing_item_prices')->insert([
        'item_id' => spnItem('plan.lpk'), 'effective_from' => DB::raw("now() + interval '2 days'"), 'price_vnd' => $heldVnd + 50_000,
        'yearly_months' => null, 'apply_to' => 'new_only', 'tax_code' => 'vat', 'vat_rate_bp' => 1000,
    ]);
    CatalogSettings::bumpVersion();
    app(SchedulePlanChange::class)->plan($staff, SPN_SITE, 'plan.lpk');
    // priced as a move to lpk: the row in force at the period end, whatever it is meant for
    $moving = app(OpenRenewal::class)->handle($sub);
    expect($moving)->not->toBeNull();

    $done = app(ChangeSitePlanNow::class)->handle($staff, SPN_SITE, ['plan' => 'plan.lpk'], 'Hạ ngay theo ý khách');
    $payable = DB::table('billing_checkouts')->where('purpose', 'renew')->whereIn('status', ['open', 'expired'])->pluck('ulid')->all();
    // the next renewal pass prices staying on lpk: the row held now
    $staying = app(OpenRenewal::class)->handle($sub);

    expect([spnSub($sub)['item_id'], spnSub($sub)['price_id'], spnSub($sub)['next_item_id']])->toBe([spnItem('plan.lpk'), $held, null])
        ->and($done['checkouts_cancelled'])->toBe([$moving?->ulid])
        ->and(DB::table('billing_checkouts')->where('ulid', $moving?->ulid)->value('status'))->toBe('cancelled')
        ->and($payable)->toBe([])
        ->and($staying)->not->toBeNull()
        ->and($staying?->amountVnd)->toBeLessThan((int) $moving?->amountVnd);
});

it('refuses in plain words, writing nothing, when the website holds a bought value written by hand', function (): void {
    $staff = spnStaff();
    $sub = spnRunning('plan.biz');
    // a language written to the bought key by hand before it held only what is paid
    app(Tenancy::class)->enter(1, fn () => SiteFeature::query()->create([
        'feature_key' => 'locales.extra', 'value' => 2, 'reason' => 'Tặng', 'set_by' => (int) $staff->getKey(),
    ]));

    $refused = spnRefusal(fn () => app(ChangeSitePlanNow::class)->handle($staff, SPN_SITE, ['features' => ['feature.intro' => 1, 'feature.lang' => 1]], 'Đổi sang gói tự chọn'));

    expect($refused?->reason)->toBe(CheckoutRefused::BOUGHT_FOREIGN)
        ->and($refused?->text())->toBe(__('billing.refusal.bought_foreign'))
        ->and(spnSub($sub)['item_id'])->toBe(spnItem('plan.biz'))
        ->and(spnSets($sub))->toBe([])
        ->and(DB::table('sites')->where('id', 1)->value('plan_id'))->toBe(spnPlanOf('plan.biz'))
        ->and(spnAudits())->toBe([]);
});

it('refuses in plain words, writing nothing and telling the gateway nothing, when its transaction was rolled back', function (): void {
    $staff = spnStaff();
    $sub = spnRunning('plan.biz');
    $upgrade = app(ChangeSitePlan::class)->plan($staff, SPN_SITE, 'plan.ind', SPN_RETURN);
    $gateway = spnGateway();
    $failed = false;
    // a failed statement swallowed inside the transaction, after its last write: the tenancy rolls it back quietly
    DB::listen(function ($query) use (&$failed): void {
        if (! $failed && str_contains($query->sql, 'insert into "audit_logs"') && in_array('billing.subscription.changed_now', $query->bindings, true)) {
            $failed = true;
            try {
                DB::select('select 1/0');
            } catch (QueryException) {
            }
        }
    });

    $refused = spnRefusal(fn () => app(ChangeSitePlanNow::class)->handle($staff, SPN_SITE, ['plan' => 'plan.lpk'], 'Hạ gói'));

    expect($failed)->toBeTrue()
        ->and($refused?->reason)->toBe(CheckoutRefused::NOT_APPLIED)
        ->and($refused?->text())->toBe(__('billing.refusal.not_applied'))
        ->and(spnSub($sub)['item_id'])->toBe(spnItem('plan.biz'))
        ->and(DB::table('billing_checkouts')->where('ulid', $upgrade->ulid)->value('status'))->toBe('open')
        ->and(DB::table('sites')->where('id', 1)->value('plan_id'))->toBe(spnPlanOf('plan.biz'))
        ->and($gateway->cancelled)->toBe([])
        ->and(spnAudits())->toBe([]);
});

it('clears a yearly next period only when the plan now running cannot renew yearly', function (): void {
    $staff = spnStaff();
    $sub = spnRunning('plan.biz');
    app(SchedulePlanChange::class)->plan($staff, SPN_SITE, 'plan.biz', 'yearly');
    $change = app(ChangeSitePlanNow::class);

    $change->handle($staff, SPN_SITE, ['plan' => 'plan.ind'], 'Tặng gói lớn');
    $ready = spnSub($sub);
    $change->handle($staff, SPN_SITE, ['features' => ['feature.intro' => 1, 'feature.lang' => 1]], 'Gói tự chọn chỉ trả theo tháng');

    expect([$ready['item_id'], $ready['next_item_id'], $ready['next_cycle']])->toBe([spnItem('plan.ind'), null, 'yearly'])
        ->and([spnSub($sub)['next_item_id'], spnSub($sub)['next_cycle']])->toBe([null, null])
        ->and(array_column(spnAudits(), 'next_cleared'))->toBe([null, ['item' => null, 'cycle' => 'yearly']]);
});

it('keeps a yearly plan yearly, and refuses to move it to the custom plan, which is monthly only', function (): void {
    $staff = spnStaff();
    $sub = spnRunning('plan.biz', 'yearly');

    $refused = null;
    try {
        app(ChangeSitePlanNow::class)->handle($staff, SPN_SITE, ['features' => ['feature.intro' => 1]], 'Thử gói tự chọn');
    } catch (QuoteRefused $e) {
        $refused = $e;
    }
    $done = app(ChangeSitePlanNow::class)->handle($staff, SPN_SITE, ['plan' => 'plan.ind'], 'Tặng gói lớn theo năm');

    expect($refused?->reason)->toBe(QuoteRefused::YEARLY_NOT_OFFERED)
        ->and([spnSub($sub)['item_id'], spnSub($sub)['cycle']])->toBe([spnItem('plan.ind'), 'yearly'])
        ->and($done['price'])->toBe(spnPriceNow('plan.ind'))
        ->and(spnAudits())->toHaveCount(1);
});

it('refuses, in plain words in every language, a plan that is not running in a paid period, writing nothing', function (string $case): void {
    $staff = spnStaff();
    match ($case) {
        'none' => null,
        'pending' => app(OpenCheckout::class)->plan($staff, SPN_SITE, 'plan.biz', 'monthly', SPN_RETURN),
        'past_due' => spnRunning('plan.biz', endsIn: '-1 day', status: 'past_due'),
        'period over' => spnRunning('plan.biz', endsIn: '-1 minute'),
        'cancelled' => DB::table('subscriptions')->where('id', spnRunning('plan.biz', endsIn: '-1 day'))->update(['status' => 'cancelled']),
    };
    $before = DB::table('subscriptions')->orderBy('id')->get()->all();

    $refused = spnRefusal(fn () => app(ChangeSitePlanNow::class)->handle($staff, SPN_SITE, ['plan' => 'plan.ind'], 'Tặng gói'));

    expect($refused?->reason)->toBe(CheckoutRefused::PLAN_NOT_RUNNING)
        ->and($refused?->text())->toBe(__('billing.refusal.plan_not_running'))
        ->and(DB::table('subscriptions')->orderBy('id')->get()->all())->toEqual($before)
        ->and(spnAudits())->toBe([]);
})->with(['none', 'pending', 'past_due', 'period over', 'cancelled']);

it('refuses a change when the next period is paid already, and one that changes nothing', function (): void {
    $staff = spnStaff();
    $sub = spnRunning('plan.biz', endsIn: '5 days');
    $change = app(ChangeSitePlanNow::class);

    $same = spnRefusal(fn () => $change->handle($staff, SPN_SITE, ['plan' => 'plan.biz'], 'Không đổi gì'));
    $renewal = app(OpenRenewal::class)->handle($sub);
    DB::update(<<<'SQL'
        update billing_checkouts set status = 'paid', gateway_ref = 'FTSPNPAID', received_vnd = amount_vnd, paid_at = now(), applied_at = now(), updated_at = now()
        where ulid = ?
        SQL, [$renewal?->ulid]);
    $paid = spnRefusal(fn () => $change->handle($staff, SPN_SITE, ['plan' => 'plan.ind'], 'Tặng gói'));

    expect($same?->reason)->toBe(CheckoutRefused::NO_CHANGE)
        ->and($paid?->reason)->toBe(CheckoutRefused::RENEWAL_PAID)
        ->and($paid?->text())->toBe(__('billing.refusal.renewal_paid'))
        ->and(spnSub($sub)['item_id'])->toBe(spnItem('plan.biz'))
        ->and(spnAudits())->toBe([]);
    // a text of its own in each language
    $texts = array_map(fn (string $locale): string => __('billing.refusal.no_change', [], $locale), ['vi', 'en', 'ja', 'zh']);
    expect(array_unique($texts))->toHaveCount(4)
        ->and($texts)->not->toContain('billing.refusal.no_change');
});

it('refuses the custom plan\'s features as it holds them, whatever their order', function (): void {
    $staff = spnStaff();
    $sub = spnBuyCustom($staff, ['feature.intro' => 1, 'feature.lang' => 1]);

    $same = spnRefusal(fn () => app(ChangeSitePlanNow::class)->handle($staff, SPN_SITE, ['features' => ['feature.lang' => 1, 'feature.intro' => 1]], 'Không đổi gì'));
    $more = app(ChangeSitePlanNow::class)->handle($staff, SPN_SITE, ['features' => ['feature.lang' => 2, 'feature.intro' => 1]], 'Tặng thêm một ngôn ngữ');

    expect($same?->reason)->toBe(CheckoutRefused::NO_CHANGE)
        ->and($more['set'])->not->toBeNull()
        ->and(spnSets($sub))->toBe(['retired:new', 'current:manual']);
});

it('asks for a reason of at most 500 characters, and refuses what the catalog does not sell', function (): void {
    $staff = spnStaff();
    $sub = spnRunning('plan.biz');
    $change = app(ChangeSitePlanNow::class);

    $blank = spnRefusal(fn () => $change->handle($staff, SPN_SITE, ['plan' => 'plan.ind'], "  \n "));
    $long = spnRefusal(fn () => $change->handle($staff, SPN_SITE, ['plan' => 'plan.ind'], str_repeat('a', 501)));
    $unknown = null;
    try {
        $change->handle($staff, SPN_SITE, ['plan' => 'plan.nope'], 'Gói lạ');
    } catch (QuoteRefused $e) {
        $unknown = $e;
    }

    expect($blank?->reason)->toBe(CheckoutRefused::REASON_REQUIRED)
        ->and($blank?->text())->toBe(__('billing.refusal.reason_required'))
        ->and($long?->reason)->toBe(CheckoutRefused::REASON_REQUIRED)
        ->and($unknown?->reason)->toBe(QuoteRefused::UNKNOWN_ITEM)
        ->and(spnSub($sub)['item_id'])->toBe(spnItem('plan.biz'))
        ->and(spnAudits())->toBe([]);
});

it('lets only staff change a plan now, never a member who may pay, a stranger, nor anyone in a support session', function (): void {
    spnRunning('plan.biz');
    $owner = blockLibraryUser(1, 'owner');
    $change = app(ChangeSitePlanNow::class);
    $now = fn (User $actor) => $change->handle($actor, SPN_SITE, ['plan' => 'plan.ind'], 'Tặng gói');

    expect(fn () => $now(User::factory()->create()))->toThrow(AuthorizationException::class)
        ->and(fn () => $now($owner))->toThrow(AuthorizationException::class);

    $session = app('session')->driver();
    request()->setLaravelSession($session);
    auth()->login($owner);
    $agent = spnStaff();
    app(SupportSession::class)->start(User::factory()->create(), $owner, 1, 'Hỗ trợ kiểm tra thanh toán', now()->addMinutes(30));
    app()->rebinding('request', function ($app, Request $request) use ($session): void {
        if (! $request->hasSession()) {
            $request->setLaravelSession($session);
        }
    });
    expect(fn () => $now($agent))->toThrow(AuthorizationException::class, __('admin.support.locked'))
        // before anything else is asked, the reason included
        ->and(fn () => $change->handle($agent, SPN_SITE, ['plan' => 'plan.ind'], ' '))->toThrow(AuthorizationException::class, __('admin.support.locked'))
        ->and(spnAudits())->toBe([])
        ->and((int) DB::table('subscriptions')->where('site_id', 1)->value('item_id'))->toBe(spnItem('plan.biz'));

    app(SupportSession::class)->end();
    $now($agent);

    expect(spnAudits()[0]['actor'])->toBe((int) $agent->getKey());
});

it('refuses a change whose plan moved between the first read and its lock', function (): void {
    $staff = spnStaff();
    $sub = spnRunning('plan.biz');
    $moved = false;
    // another change from the next period lands inside this one's transaction, once its items are locked
    // and before the subscription is read again
    DB::listen(function ($query) use ($sub, &$moved): void {
        if (! $moved && str_contains($query->sql, 'from billing_items where id in') && str_contains($query->sql, 'FOR KEY SHARE')) {
            $moved = true;
            DB::table('subscriptions')->where('id', $sub)->update(['next_cycle' => 'yearly']);
        }
    });

    $refused = spnRefusal(fn () => app(ChangeSitePlanNow::class)->handle($staff, SPN_SITE, ['plan' => 'plan.ind'], 'Tặng gói'));

    expect($moved)->toBeTrue()
        ->and($refused?->reason)->toBe(CheckoutRefused::PLAN_CHANGED)
        ->and(spnSub($sub)['item_id'])->toBe(spnItem('plan.biz'))
        ->and(spnAudits())->toBe([]);
});

it('refuses a plan that fell past due between the first read and its lock', function (): void {
    $staff = spnStaff();
    $sub = spnRunning('plan.biz');
    $moved = false;
    // the plan falls past due (as the roll moves it) once this change has locked its items, before it locks the plan
    DB::listen(function ($query) use ($sub, &$moved): void {
        if (! $moved && str_contains($query->sql, 'from billing_items where id in') && str_contains($query->sql, 'FOR KEY SHARE')) {
            $moved = true;
            DB::connection('pgsql_admin')->transaction(function ($admin) use ($sub): void {
                $admin->statement('set local session_replication_role = replica');
                $admin->table('subscriptions')->where('id', $sub)->update(['status' => 'past_due']);
            });
        }
    });

    $refused = spnRefusal(fn () => app(ChangeSitePlanNow::class)->handle($staff, SPN_SITE, ['plan' => 'plan.ind'], 'Tặng gói'));

    expect($moved)->toBeTrue()
        ->and($refused?->reason)->toBe(CheckoutRefused::PLAN_NOT_RUNNING)
        ->and(spnSub($sub)['item_id'])->toBe(spnItem('plan.biz'))
        ->and(spnAudits())->toBe([]);
});

it('clears a yearly next period when the ready plan now running renews at a row with no yearly figure', function (): void {
    $staff = spnStaff();
    $sub = spnRunning('plan.biz');
    app(SchedulePlanChange::class)->plan($staff, SPN_SITE, 'plan.biz', 'yearly');
    // ind renews from before the period's end at a row sold monthly only
    DB::connection('pgsql_admin')->table('billing_item_prices')->insert([
        'item_id' => spnItem('plan.ind'), 'effective_from' => DB::raw("now() + interval '5 days'"), 'price_vnd' => 509_000, 'yearly_months' => null,
        'apply_to' => 'renewal', 'tax_code' => 'vat', 'vat_rate_bp' => 1000,
    ]);
    CatalogSettings::bumpVersion();
    $change = app(ChangeSitePlanNow::class);

    $change->handle($staff, SPN_SITE, ['plan' => 'plan.lpk'], 'Hạ gói, vẫn trả theo năm từ kỳ sau');
    $kept = spnSub($sub);
    $change->handle($staff, SPN_SITE, ['plan' => 'plan.ind'], 'Tặng gói lớn');

    expect([$kept['item_id'], $kept['next_item_id'], $kept['next_cycle']])->toBe([spnItem('plan.lpk'), null, 'yearly'])
        ->and([spnSub($sub)['item_id'], spnSub($sub)['next_cycle']])->toBe([spnItem('plan.ind'), null])
        ->and(array_column(spnAudits(), 'next_cleared'))->toBe([null, ['item' => null, 'cycle' => 'yearly']]);
});
