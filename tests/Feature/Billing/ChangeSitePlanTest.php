<?php

use App\Modules\Billing\Actions\ApplyPaidCheckout;
use App\Modules\Billing\Actions\CancelCheckout;
use App\Modules\Billing\Actions\ChangeSitePlan;
use App\Modules\Billing\Actions\ConfirmPayment;
use App\Modules\Billing\Actions\OpenCheckout;
use App\Modules\Billing\Actions\QuoteSiteComposition;
use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Billing\Exceptions\QuoteRefused;
use App\Modules\Billing\Support\CatalogSettings;
use App\Modules\Billing\Support\CheckoutSwitch;
use App\Modules\Billing\Support\ConfirmedPayment;
use App\Modules\Billing\Support\OpenedCheckout;
use App\Modules\Billing\Support\TransferAccount;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteFeature;
use Database\Seeders\BillingCatalogSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * A website's running plan changed in the middle of its period and paid now (ChangeSitePlan), and the
 * payment applied (ConfirmPayment → ApplyPaidCheckout): one bill line, the new plan for the days left less
 * what is left of the old one, rounded down, VAT at the plan's rate; nothing of the plan changes until it
 * is paid; then the subscription, the custom plan's sets and the website move in the transaction that
 * marks it paid, dropping whatever waited for the next period. Run with the tenant assertion strict, on
 * the starting catalog with lpk, biz and ind open, a bank account and the customer's invoice details.
 */

const CHG_RETURN = 'https://a.test/admin/thanh-toan';

const CHG_SITE = 'SITEA000000000000000000001';

beforeEach(function (): void {
    config(['tenancy.assert' => 'strict']);
    chgReset();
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
    chgReset();
});

function chgReset(): void
{
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate tenant_history restart identity cascade');
    deleteAllPlans();
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_discount_groups, audit_logs restart identity cascade');
    $admin->table('platform_settings')->where('group_name', 'billing')->delete();
}

function chgStaff(): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole('billing'));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh() ?? $user;
}

function chgItem(string $code): int
{
    return (int) DB::table('billing_items')->where('code', $code)->value('id');
}

/** The id of $code's price in force. */
function chgPrice(string $code): int
{
    return (int) DB::table('billing_item_prices')->where('item_id', chgItem($code))->whereRaw('effective_from <= clock_timestamp()')
        ->orderByDesc('effective_from')->orderByDesc('id')->value('id');
}

function chgPlanId(string $key): int
{
    return (int) DB::table('plans')->where('key', $key)->value('id');
}

/**
 * Website 1's ready plan $code running $cycle, in a period from $start to $end (SQL expressions), written by
 * hand as the renewal run writes it; its id.
 */
function chgRunning(string $code, string $cycle, string $start, string $end): int
{
    return (int) DB::table('subscriptions')->insertGetId([
        'ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'site_id' => 1, 'item_id' => chgItem($code), 'kind' => 'plan', 'quantity' => 1,
        'cycle' => $cycle, 'price_id' => chgPrice($code), 'status' => 'active',
        'current_period_start' => DB::raw($start), 'current_period_end' => DB::raw($end),
    ]);
}

/** Website 1 on the custom plan of $features, bought and paid now; its subscription id. */
function chgBuyCustom(User $staff, array $features): int
{
    $opened = app(OpenCheckout::class)->composition($staff, CHG_SITE, $features, null, 'monthly', CHG_RETURN);
    expect(chgPay($staff, $opened, 'FTBUY'.Str::upper(Str::random(6)))->result)->toBe(ConfirmedPayment::APPLIED);

    return (int) DB::table('subscriptions')->where('site_id', 1)->value('id');
}

function chgPay(User $staff, OpenedCheckout $opened, string $ref): ConfirmedPayment
{
    return app(ConfirmPayment::class)->handle($staff, $opened->ulid, $opened->amountVnd, $ref);
}

function chgRefusal(Closure $run): ?CheckoutRefused
{
    try {
        $run();
    } catch (CheckoutRefused $e) {
        return $e;
    }

    return null;
}

/** @return array<string, mixed> the checkout's row, its one line and its snapshot */
function chgCheckout(OpenedCheckout $opened): array
{
    $c = DB::table('billing_checkouts')->where('ulid', $opened->ulid)->first(['id', 'purpose', 'cycle', 'status', 'net_vnd', 'vat_vnd', 'amount_vnd', 'composition']);
    $line = DB::table('billing_checkout_lines')->where('checkout_id', $c->id)->sole(['item_id', 'price_id', 'unit_price_vnd', 'discount_vnd', 'net_vnd', 'vat_rate_bp', 'label']);

    return ['purpose' => $c->purpose, 'cycle' => $c->cycle, 'status' => $c->status, 'net' => (int) $c->net_vnd, 'vat' => (int) $c->vat_vnd, 'amount' => (int) $c->amount_vnd,
        'line' => ['item' => (int) $line->item_id, 'price' => $line->price_id === null ? null : (int) $line->price_id, 'unit' => (int) $line->unit_price_vnd,
            'credit' => (int) $line->discount_vnd, 'net' => (int) $line->net_vnd, 'rate' => (int) $line->vat_rate_bp],
        'label' => $line->label, 'snapshot' => json_decode((string) $c->composition, true)];
}

/** @return array{item: int, price: int|null, status: string, next_item: int|null, next_cycle: string|null, end: string} */
function chgSub(int $id): array
{
    $s = DB::table('subscriptions')->where('id', $id)->first(['item_id', 'price_id', 'status', 'next_item_id', 'next_cycle', 'current_period_end']);

    return ['item' => (int) $s->item_id, 'price' => $s->price_id === null ? null : (int) $s->price_id, 'status' => $s->status,
        'next_item' => $s->next_item_id === null ? null : (int) $s->next_item_id, 'next_cycle' => $s->next_cycle, 'end' => (string) $s->current_period_end];
}

/** @return list<string> the states of subscription $id's sets, in id order */
function chgSets(int $id): array
{
    return DB::table('subscription_item_sets')->where('subscription_id', $id)->orderBy('id')->pluck('state')->all();
}

it('bills a move up mid-period as the new plan for the days left less what is left of the old one, and changes nothing before it is paid', function (): void {
    $staff = chgStaff();
    $sub = chgRunning('plan.biz', 'monthly', "now() - interval '15 days'", "now() + interval '15 days'");
    $before = chgSub($sub);

    $opened = app(ChangeSitePlan::class)->plan($staff, CHG_SITE, 'plan.ind', CHG_RETURN);

    $checkout = chgCheckout($opened);
    expect($checkout)->toMatchArray([
        'purpose' => 'upgrade', 'cycle' => 'monthly', 'status' => 'open', 'net' => 100_000, 'vat' => 10_000, 'amount' => 110_000,
        'line' => ['item' => chgItem('plan.ind'), 'price' => chgPrice('plan.ind'), 'unit' => 249_500, 'credit' => 149_500, 'net' => 100_000, 'rate' => 1000],
    ])
        ->and($opened->amountVnd)->toBe(110_000)
        ->and($checkout['label'])->toContain('15/30')
        ->and($checkout['snapshot'])->toMatchArray(['kind' => 'change', 'days' => ['left' => 15, 'total' => 30], 'credit_vnd' => 149_500, 'cycle' => 'monthly'])
        ->and($checkout['snapshot']['from'])->toMatchArray(['item' => chgItem('plan.biz'), 'price' => chgPrice('plan.biz'), 'set' => null, 'net_vnd' => 299_000])
        ->and($checkout['snapshot']['to'])->toMatchArray(['item' => chgItem('plan.ind'), 'net_vnd' => 499_000])
        ->and(chgSub($sub))->toBe($before)
        ->and(DB::table('sites')->where('id', 1)->value('plan_id'))->toBeNull();
});

it('moves the subscription and the website to the plan paid for, keeping the period, in the transaction that marks it paid', function (): void {
    $staff = chgStaff();
    $sub = chgRunning('plan.biz', 'monthly', "now() - interval '15 days'", "now() + interval '15 days'");
    $end = chgSub($sub)['end'];
    $opened = app(ChangeSitePlan::class)->plan($staff, CHG_SITE, 'plan.ind', CHG_RETURN);

    $done = chgPay($staff, $opened, 'FT5I0001');

    $audit = DB::table('audit_logs')->where('action', 'billing.subscription.changed')->sole();
    expect($done->result)->toBe(ConfirmedPayment::APPLIED)
        ->and(chgSub($sub))->toBe(['item' => chgItem('plan.ind'), 'price' => chgPrice('plan.ind'), 'status' => 'active', 'next_item' => null, 'next_cycle' => null, 'end' => $end])
        ->and(DB::table('sites')->where('id', 1)->value('plan_id'))->toBe(chgPlanId('ind'))
        ->and(DB::table('tenant_history')->where('kind', 'plan_changed')->count())->toBe(1)
        ->and(DB::table('einvoices')->count())->toBe(1)
        ->and(json_decode($audit->meta, true))->toMatchArray([
            'code' => $opened->code, 'purpose' => 'upgrade', 'from_item' => chgItem('plan.biz'), 'to_item' => chgItem('plan.ind'), 'dropped_next' => null,
        ])
        ->and((int) $audit->actor_id)->toBe($staff->id);
});

it('prices a yearly plan on its yearly figures, by the days of the year left', function (): void {
    $staff = chgStaff();
    chgRunning('plan.biz', 'yearly', "now() - interval '100 days'", "now() + interval '265 days'");

    $checkout = chgCheckout(app(ChangeSitePlan::class)->plan($staff, CHG_SITE, 'plan.ind', CHG_RETURN));

    // (4 990 000 − 2 990 000) × 265 / 365, rounded down; VAT 10 % rounded half up
    expect($checkout)->toMatchArray([
        'cycle' => 'yearly', 'net' => 1_452_054, 'vat' => 145_205, 'amount' => 1_597_259,
        'line' => ['item' => chgItem('plan.ind'), 'price' => chgPrice('plan.ind'), 'unit' => 3_622_876, 'credit' => 2_170_822, 'net' => 1_452_054, 'rate' => 1000],
    ])->and($checkout['snapshot']['days'])->toBe(['left' => 265, 'total' => 365]);
});

it('charges the last day of the period as one day', function (): void {
    $staff = chgStaff();
    chgRunning('plan.biz', 'monthly', "now() - interval '30 days' + interval '1 hour'", "now() + interval '1 hour'");

    $checkout = chgCheckout(app(ChangeSitePlan::class)->plan($staff, CHG_SITE, 'plan.ind', CHG_RETURN));

    expect($checkout)->toMatchArray(['net' => 6_666, 'vat' => 667, 'amount' => 7_333])
        ->and($checkout['line'])->toMatchArray(['unit' => 16_633, 'credit' => 9_967, 'net' => 6_666])
        ->and($checkout['snapshot']['days'])->toBe(['left' => 1, 'total' => 30]);
});

it('holds a move to the custom plan as a set waiting on the checkout, in force and given to the website once paid', function (): void {
    $staff = chgStaff();
    $sub = chgRunning('plan.biz', 'monthly', "now() - interval '10 days'", "now() + interval '20 days'");
    $features = ['feature.intro' => 1, 'feature.news' => 1, 'feature.svc' => 1, 'feature.proj' => 1, 'feature.lang' => 1];
    $quote = app(QuoteSiteComposition::class)->composition($features);

    $opened = app(ChangeSitePlan::class)->composition($staff, CHG_SITE, $features, CHG_RETURN);

    $checkout = chgCheckout($opened);
    $staged = DB::table('subscription_item_sets')->where('subscription_id', $sub)->sole(['id', 'state', 'reason', 'checkout_id']);
    $held = DB::table('subscription_items')->where('set_id', $staged->id)->orderBy('feature_item_id')->get(['feature_item_id', 'net_vnd'])
        ->map(fn (object $r): array => [(int) $r->feature_item_id, (int) $r->net_vnd])->all();
    $quoted = collect($quote->lines)->sortBy('itemId')->map(fn ($l): array => [$l->itemId, $l->line->netVnd])->values()->all();
    expect($checkout)->toMatchArray(['purpose' => 'upgrade', 'net' => intdiv(($quote->totals['net'] - 299_000) * 20, 30)])
        ->and($checkout['line'])->toMatchArray(['item' => chgItem('plan.custom'), 'price' => null])
        ->and([$staged->state, $staged->reason])->toBe(['staged', 'upgrade'])
        ->and($held)->toBe($quoted)
        ->and(chgSub($sub)['item'])->toBe(chgItem('plan.biz'));

    expect(chgPay($staff, $opened, 'FT5I0002')->result)->toBe(ConfirmedPayment::APPLIED);

    $own = app(Tenancy::class)->enter(1, fn (): array => SiteFeature::query()->pluck('value', 'feature_key')->all());
    expect(chgSets($sub))->toBe(['current'])
        ->and(chgSub($sub))->toMatchArray(['item' => chgItem('plan.custom'), 'price' => null])
        ->and(DB::table('sites')->where('id', 1)->value('plan_id'))->toBe(DB::table('billing_items')->where('code', 'plan.custom')->value('plan_id'))
        ->and($own)->toHaveKey('locales.extra');
});

it('adds to a custom plan as an add-on, and refuses one that takes a feature away', function (): void {
    $staff = chgStaff();
    $sub = chgBuyCustom($staff, ['feature.intro' => 1, 'feature.lang' => 1]);

    $dropped = chgRefusal(fn () => app(ChangeSitePlan::class)->composition($staff, CHG_SITE, ['feature.intro' => 1, 'feature.roles' => 1], CHG_RETURN));
    $opened = app(ChangeSitePlan::class)->composition($staff, CHG_SITE, ['feature.intro' => 1, 'feature.lang' => 1, 'feature.news' => 1], CHG_RETURN);

    $checkout = chgCheckout($opened);
    expect($dropped?->reason)->toBe(CheckoutRefused::NOT_AN_UPGRADE)
        ->and($checkout['purpose'])->toBe('addon')
        ->and($checkout['snapshot']['days']['left'])->toBe($checkout['snapshot']['days']['total'])
        ->and($checkout['line']['net'])->toBe($checkout['snapshot']['to']['net_vnd'] - $checkout['snapshot']['from']['net_vnd'])
        ->and(chgSets($sub))->toBe(['current', 'staged']);

    expect(chgPay($staff, $opened, 'FT5I0003')->result)->toBe(ConfirmedPayment::APPLIED)
        ->and(chgSets($sub))->toBe(['retired', 'current'])
        ->and(DB::table('subscription_items as l')->join('subscription_item_sets as s', 's.id', '=', 'l.set_id')->where('s.state', 'current')->count())->toBe(3);
});

it('refuses a change it cannot bill now, in plain words, opening nothing', function (): void {
    $staff = chgStaff();
    $change = app(ChangeSitePlan::class);

    $none = chgRefusal(fn () => $change->plan($staff, CHG_SITE, 'plan.ind', CHG_RETURN));
    $bought = app(OpenCheckout::class)->plan($staff, CHG_SITE, 'plan.biz', 'monthly', CHG_RETURN);
    $pending = chgRefusal(fn () => $change->plan($staff, CHG_SITE, 'plan.ind', CHG_RETURN));
    app(CancelCheckout::class)->handle($staff, $bought->ulid);

    chgRunning('plan.ind', 'monthly', "now() - interval '5 days'", "now() + interval '25 days'");
    $cheaper = chgRefusal(fn () => $change->plan($staff, CHG_SITE, 'plan.biz', CHG_RETURN));
    $same = chgRefusal(fn () => $change->plan($staff, CHG_SITE, 'plan.ind', CHG_RETURN));

    expect($none?->reason)->toBe(CheckoutRefused::PLAN_NOT_RUNNING)
        ->and($pending?->reason)->toBe(CheckoutRefused::PLAN_NOT_RUNNING)
        ->and($cheaper?->reason)->toBe(CheckoutRefused::NOT_AN_UPGRADE)
        ->and($cheaper?->text())->toBe(__('billing.refusal.not_an_upgrade'))
        ->and($same?->reason)->toBe(CheckoutRefused::NOT_AN_UPGRADE)
        ->and(DB::table('billing_checkouts')->pluck('ulid')->all())->toBe([$bought->ulid]);
});

it('refuses a second change while one waits for payment', function (): void {
    $staff = chgStaff();
    $sub = chgRunning('plan.biz', 'monthly', "now() - interval '5 days'", "now() + interval '25 days'");
    $first = app(ChangeSitePlan::class)->composition($staff, CHG_SITE, ['feature.intro' => 1, 'feature.news' => 1, 'feature.svc' => 1, 'feature.proj' => 1, 'feature.lang' => 1], CHG_RETURN);

    $open = chgRefusal(fn () => app(ChangeSitePlan::class)->plan($staff, CHG_SITE, 'plan.ind', CHG_RETURN));

    expect($open?->reason)->toBe(CheckoutRefused::OPEN_EXISTS)
        ->and(DB::table('billing_checkouts')->pluck('ulid')->all())->toBe([$first->ulid])
        ->and(chgSets($sub))->toBe(['staged']);
});

it('refuses a change between plans taxed at different rates, for staff to make by hand', function (): void {
    $staff = chgStaff();
    chgRunning('plan.biz', 'monthly', "now() - interval '5 days'", "now() + interval '25 days'");
    DB::connection('pgsql_admin')->table('billing_item_prices')->insert([
        'item_id' => chgItem('plan.ind'), 'effective_from' => DB::raw('now()'), 'price_vnd' => 499_000, 'yearly_months' => 10, 'tax_code' => 'vat', 'vat_rate_bp' => 800,
    ]);
    CatalogSettings::bumpVersion();

    $refused = chgRefusal(fn () => app(ChangeSitePlan::class)->plan($staff, CHG_SITE, 'plan.ind', CHG_RETURN));

    expect($refused?->reason)->toBe(CheckoutRefused::TWO_TAX_RATES)
        ->and(DB::table('billing_checkouts')->count())->toBe(0);
});

it('refuses a yearly plan moving to the custom plan, which is paid monthly only', function (): void {
    $staff = chgStaff();
    chgRunning('plan.biz', 'yearly', "now() - interval '5 days'", "now() + interval '360 days'");

    expect(fn () => app(ChangeSitePlan::class)->composition($staff, CHG_SITE, ['feature.intro' => 1, 'feature.lang' => 1, 'feature.news' => 1], CHG_RETURN))
        ->toThrow(QuoteRefused::class);
});

it('lets a member with billing.manage move the plan up while checkout is switched on, never an editor nor in a support session', function (): void {
    chgRunning('plan.biz', 'monthly', "now() - interval '5 days'", "now() + interval '25 days'");
    DB::table('platform_settings')->insert(['group_name' => 'billing', 'key' => CheckoutSwitch::KEY, 'value' => 'true', 'created_at' => now(), 'updated_at' => now()]);
    $owner = blockLibraryUser(1, 'owner');
    $change = fn (User $actor) => app(ChangeSitePlan::class)->plan($actor, CHG_SITE, 'plan.ind', CHG_RETURN);

    expect(fn () => $change(User::factory()->create()))->toThrow(AuthorizationException::class)
        ->and(fn () => $change(blockLibraryUser(1, 'editor')))->toThrow(AuthorizationException::class);

    $session = app('session')->driver();
    request()->setLaravelSession($session);
    auth()->login($owner);
    app(SupportSession::class)->start(User::factory()->create(), $owner, 1, 'Hỗ trợ kiểm tra thanh toán', now()->addMinutes(30));
    app()->rebinding('request', function ($app, Request $request) use ($session): void {
        if (! $request->hasSession()) {
            $request->setLaravelSession($session);
        }
    });
    expect(fn () => $change($owner))->toThrow(AuthorizationException::class, __('admin.support.locked'))
        ->and(DB::table('billing_checkouts')->count())->toBe(0);

    app(SupportSession::class)->end();
    $opened = $change($owner);

    expect((int) DB::table('billing_checkouts')->where('ulid', $opened->ulid)->value('created_by'))->toBe((int) $owner->getKey());
});

it('drops a move to a smaller plan waiting for the next period when a move up is paid', function (): void {
    $staff = chgStaff();
    $sub = chgRunning('plan.biz', 'monthly', "now() - interval '5 days'", "now() + interval '25 days'");
    DB::table('subscriptions')->where('id', $sub)->update(['next_item_id' => chgItem('plan.lpk')]);
    $opened = app(ChangeSitePlan::class)->plan($staff, CHG_SITE, 'plan.ind', CHG_RETURN);

    chgPay($staff, $opened, 'FT5I0004');

    $meta = json_decode(DB::table('audit_logs')->where('action', 'billing.subscription.changed')->value('meta'), true);
    expect(chgSub($sub))->toMatchArray(['item' => chgItem('plan.ind'), 'next_item' => null, 'next_cycle' => null])
        ->and($meta['dropped_next'])->toBe(['item' => chgItem('plan.lpk'), 'cycle' => null]);
});

it('retires the custom plan set waiting for the next period when a move up is paid', function (): void {
    $staff = chgStaff();
    $sub = chgRunning('plan.biz', 'monthly', "now() - interval '5 days'", "now() + interval '25 days'");
    DB::transaction(function () use ($sub): void {
        DB::table('subscriptions')->where('id', $sub)->update(['next_item_id' => chgItem('plan.custom')]);
        $set = DB::table('subscription_item_sets')->insertGetId([
            'subscription_id' => $sub, 'state' => 'next', 'reason' => 'downgrade', 'ai_words' => 0, 'ai_images' => 0,
        ]);
        DB::table('subscription_items')->insert([
            'subscription_id' => $sub, 'set_id' => $set, 'feature_item_id' => chgItem('feature.intro'), 'qty' => 1, 'price_id' => chgPrice('feature.intro'),
            'unit_price_vnd' => 229_000, 'discount_vnd' => 0, 'net_vnd' => 229_000, 'tax_code' => 'vat', 'vat_rate_bp' => 1000,
        ]);
    });
    $opened = app(ChangeSitePlan::class)->plan($staff, CHG_SITE, 'plan.ind', CHG_RETURN);

    chgPay($staff, $opened, 'FT5I0005');

    $meta = json_decode(DB::table('audit_logs')->where('action', 'billing.subscription.changed')->value('meta'), true);
    expect(chgSets($sub))->toBe(['retired'])
        ->and(chgSub($sub))->toMatchArray(['item' => chgItem('plan.ind'), 'next_item' => null])
        ->and($meta['sets_retired'])->toHaveCount(1)
        ->and($meta['sets_retired'][0]['was'])->toBe('next');
});

it('records the money for staff instead of applying a change whose plan moved since it was priced', function (): void {
    $staff = chgStaff();
    $sub = chgRunning('plan.biz', 'monthly', "now() - interval '5 days'", "now() + interval '25 days'");
    $opened = app(ChangeSitePlan::class)->plan($staff, CHG_SITE, 'plan.ind', CHG_RETURN);
    DB::connection('pgsql_admin')->table('billing_item_prices')->insert([
        'item_id' => chgItem('plan.biz'), 'effective_from' => DB::raw('now()'), 'price_vnd' => 319_000, 'yearly_months' => 10, 'tax_code' => 'vat', 'vat_rate_bp' => 1000,
    ]);
    DB::table('subscriptions')->where('id', $sub)->update(['price_id' => chgPrice('plan.biz')]);

    $done = chgPay($staff, $opened, 'FT5I0006');

    expect($done->result)->toBe(ConfirmedPayment::RECORDED)
        ->and(chgCheckout($opened)['status'])->toBe('open')
        ->and(chgSub($sub)['item'])->toBe(chgItem('plan.biz'))
        ->and(DB::table('billing_attention_items')->where('kind', 'transfer')->value('bank_ref'))->toBe('FT5I0006')
        ->and(json_decode(DB::table('audit_logs')->where('action', 'billing.checkout.transfer_recorded')->value('meta'), true)['why'])->toBe('changed')
        ->and(ApplyPaidCheckout::changeStillFits((int) DB::table('billing_checkouts')->where('ulid', $opened->ulid)->value('id'), $sub))->toBeFalse();
});

it('retires the set a move to the custom plan waits as when its checkout is cancelled, the running plan kept', function (): void {
    $staff = chgStaff();
    $sub = chgRunning('plan.biz', 'monthly', "now() - interval '5 days'", "now() + interval '25 days'");
    $opened = app(ChangeSitePlan::class)->composition($staff, CHG_SITE, ['feature.intro' => 1, 'feature.news' => 1, 'feature.svc' => 1, 'feature.proj' => 1, 'feature.lang' => 1], CHG_RETURN);

    app(CancelCheckout::class)->handle($staff, $opened->ulid);

    expect(chgSets($sub))->toBe(['retired'])
        ->and(chgSub($sub))->toMatchArray(['item' => chgItem('plan.biz'), 'status' => 'active']);
});
