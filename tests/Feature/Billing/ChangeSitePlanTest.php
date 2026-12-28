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
use App\Modules\Billing\Support\OrderSubject;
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
 * what is left of the old one, rounded half up, VAT at the plan's rate, the days counted from the
 * checkout's expiry (3 days after it opens, or one day before the period ends when that is sooner) to the period's end, rounded down; nothing of the plan changes
 * until it is paid, and a payment after the expiry is recorded for staff, never applied; then the
 * subscription, the custom plan's sets and the website move in the transaction that marks it paid,
 * dropping whatever waited for the next period. An add-on keeps what the set in force holds at its price
 * rows and amounts and prices only what it adds. A period's ends are written an hour past whole days, so the
 * days counted from the expiry do not depend on the moments between the statements. Run with the tenant assertion strict, on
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
    return app(ConfirmPayment::class)->handle($staff, $opened->ulid, $opened->amountVnd, $ref, now());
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
    $sub = chgRunning('plan.biz', 'monthly', "now() - interval '15 days' + interval '1 hour'", "now() + interval '15 days' + interval '1 hour'");
    $before = chgSub($sub);

    $opened = app(ChangeSitePlan::class)->plan($staff, CHG_SITE, 'plan.ind', CHG_RETURN);

    // payable for 3 days, so 12 of the 15 days left are billed: (499 000 − 299 000) × 12 / 30
    $checkout = chgCheckout($opened);
    expect($checkout)->toMatchArray([
        'purpose' => 'upgrade', 'cycle' => 'monthly', 'status' => 'open', 'net' => 80_000, 'vat' => 8_000, 'amount' => 88_000,
        'line' => ['item' => chgItem('plan.ind'), 'price' => chgPrice('plan.ind'), 'unit' => 199_600, 'credit' => 119_600, 'net' => 80_000, 'rate' => 1000],
    ])
        ->and($opened->amountVnd)->toBe(88_000)
        ->and($checkout['label'])->toContain('12/30')
        ->and($checkout['snapshot'])->toMatchArray(['kind' => 'change', 'days' => ['left' => 12, 'total' => 30], 'credit_vnd' => 119_600, 'cycle' => 'monthly'])
        ->and((bool) DB::scalar("select expires_at = created_at + interval '3 days' and expires_at = (composition->>'expires_at')::timestamptz from billing_checkouts where ulid = ?", [$opened->ulid]))->toBeTrue()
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
    chgRunning('plan.biz', 'yearly', "now() - interval '100 days' + interval '1 hour'", "now() + interval '265 days' + interval '1 hour'");

    $checkout = chgCheckout(app(ChangeSitePlan::class)->plan($staff, CHG_SITE, 'plan.ind', CHG_RETURN));

    // (4 990 000 − 2 990 000) × 262 / 365 = 1 435 616.44, rounded half up; VAT 10 % rounded half up
    expect($checkout)->toMatchArray([
        'cycle' => 'yearly', 'net' => 1_435_616, 'vat' => 143_562, 'amount' => 1_579_178,
        'line' => ['item' => chgItem('plan.ind'), 'price' => chgPrice('plan.ind'), 'unit' => 3_581_863, 'credit' => 2_146_247, 'net' => 1_435_616, 'rate' => 1000],
    ])->and($checkout['snapshot']['days'])->toBe(['left' => 262, 'total' => 365]);
});

it('shortens the time to pay to one day before the period ends, bills that day, and refuses a change in the last day, in plain words', function (): void {
    $staff = chgStaff();
    $sub = chgRunning('plan.biz', 'monthly', "now() - interval '28 days' + interval '1 hour'", "now() + interval '2 days' + interval '1 hour'");

    $checkout = chgCheckout($opened = app(ChangeSitePlan::class)->plan($staff, CHG_SITE, 'plan.ind', CHG_RETURN));
    $expiry = (bool) DB::scalar(<<<'SQL'
        select c.expires_at = s.current_period_end - interval '1 day' from billing_checkouts c join subscriptions s on s.id = c.subscription_id where c.ulid = ?
        SQL, [$opened->ulid]);
    app(CancelCheckout::class)->handle($staff, $opened->ulid);
    DB::table('subscriptions')->where('id', $sub)->update([
        'current_period_start' => DB::raw("now() - interval '29 days' - interval '1 hour'"), 'current_period_end' => DB::raw("now() + interval '23 hours'"),
    ]);
    $late = chgRefusal(fn () => app(ChangeSitePlan::class)->plan($staff, CHG_SITE, 'plan.ind', CHG_RETURN));

    // 200 000 / 30 = 6 666.67 and 499 000 / 30 = 16 633.33, each rounded half up
    expect($expiry)->toBeTrue()
        ->and($checkout)->toMatchArray(['net' => 6_667, 'vat' => 667, 'amount' => 7_334])
        ->and($checkout['line'])->toMatchArray(['unit' => 16_633, 'credit' => 9_966, 'net' => 6_667])
        ->and($checkout['snapshot']['days'])->toBe(['left' => 1, 'total' => 30])
        ->and($late?->reason)->toBe(CheckoutRefused::PERIOD_ENDING)
        ->and($late?->text())->toBe(__('billing.refusal.period_ending'))
        ->and(DB::table('billing_checkouts')->pluck('status')->all())->toBe(['cancelled']);
});

it('holds a move to the custom plan as a set waiting on the checkout, in force and given to the website once paid', function (): void {
    $staff = chgStaff();
    $sub = chgRunning('plan.biz', 'monthly', "now() - interval '10 days' + interval '1 hour'", "now() + interval '20 days' + interval '1 hour'");
    $features = ['feature.intro' => 1, 'feature.news' => 1, 'feature.svc' => 1, 'feature.proj' => 1, 'feature.lang' => 1];
    $quote = app(QuoteSiteComposition::class)->composition($features);

    $opened = app(ChangeSitePlan::class)->composition($staff, CHG_SITE, $features, CHG_RETURN);

    $checkout = chgCheckout($opened);
    $staged = DB::table('subscription_item_sets')->where('subscription_id', $sub)->sole(['id', 'state', 'reason', 'checkout_id']);
    $held = DB::table('subscription_items')->where('set_id', $staged->id)->orderBy('feature_item_id')->get(['feature_item_id', 'net_vnd'])
        ->map(fn (object $r): array => [(int) $r->feature_item_id, (int) $r->net_vnd])->all();
    $quoted = collect($quote->lines)->sortBy('itemId')->map(fn ($l): array => [$l->itemId, $l->line->netVnd])->values()->all();
    expect($checkout)->toMatchArray(['purpose' => 'upgrade', 'net' => intdiv(2 * ($quote->totals['net'] - 299_000) * 17 + 30, 60)])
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

it('refuses a move from a ready plan no longer sold to a custom plan that holds nothing more, however much dearer', function (Closure $close): void {
    $staff = chgStaff();
    chgRunning('plan.biz', 'monthly', "now() - interval '5 days'", "now() + interval '25 days' + interval '1 hour'");
    // the plan holds one more language too: the one feature here that can be held more than once
    DB::table('billing_plan_items')->insert(['plan_item_id' => chgItem('plan.biz'), 'feature_item_id' => chgItem('feature.lang'), 'qty' => 1]);
    $close();
    CatalogSettings::bumpVersion();
    $held = DB::table('billing_plan_items as pi')->join('billing_items as f', 'f.id', '=', 'pi.feature_item_id')
        ->where('pi.plan_item_id', chgItem('plan.biz'))->pluck('pi.qty', 'f.code')->map(fn ($qty): int => (int) $qty)->all();
    $fewer = array_diff_key($held, ['feature.news' => 0]);
    $nets = array_map(fn (array $features): int => app(QuoteSiteComposition::class)->composition($features)->totals['net'], [$held, $fewer]);
    $move = fn (array $features) => app(ChangeSitePlan::class)->composition($staff, CHG_SITE, $features, CHG_RETURN);

    $same = chgRefusal(fn () => $move($held));
    $less = chgRefusal(fn () => $move($fewer));
    $cheaper = chgRefusal(fn () => $move(['feature.intro' => 1]));
    $none = DB::table('billing_checkouts')->count();
    $opened = $move([...$held, 'feature.lang' => 2]);

    // both would cost more than the plan running
    expect($held)->toHaveKey('feature.news')->and(min($nets))->toBeGreaterThan(299_000)
        ->and([$same?->reason, $less?->reason])->toBe([CheckoutRefused::NOTHING_ADDED, CheckoutRefused::NOTHING_ADDED])
        // a smaller plan that costs less waits for the next period, as from any plan
        ->and($cheaper?->reason)->toBe(CheckoutRefused::NOT_AN_UPGRADE)
        ->and($none)->toBe(0)
        // more of a feature the plan holds is a change the customer may pay for
        ->and(chgCheckout($opened))->toMatchArray(['purpose' => 'upgrade', 'status' => 'open']);
})->with([
    'taken off sale' => [fn () => DB::connection('pgsql_admin')->table('plans')->where('key', 'biz')->update(['is_active' => false])],
    'sold by quote only' => [fn () => DB::connection('pgsql_admin')->table('billing_items')->where('code', 'plan.biz')->update(['is_quote_only' => true])],
]);

it('refuses a dearer move to fewer features than a ready plan still sold holds', function (): void {
    $staff = chgStaff();
    chgRunning('plan.biz', 'monthly', "now() - interval '5 days'", "now() + interval '25 days' + interval '1 hour'");
    $fewer = ['feature.intro' => 1, 'feature.svc' => 1, 'feature.proj' => 1];

    expect(app(QuoteSiteComposition::class)->composition($fewer)->totals['net'])->toBeGreaterThan(299_000)
        ->and(chgRefusal(fn () => app(ChangeSitePlan::class)->composition($staff, CHG_SITE, $fewer, CHG_RETURN))?->reason)->toBe(CheckoutRefused::NOTHING_ADDED)
        ->and(DB::table('billing_checkouts')->count())->toBe(0);
});

it('sells no change to features that do not work together, nor one feature more often than it adds anything', function (array $features, string $reason): void {
    $staff = chgStaff();
    chgRunning('plan.lpk', 'monthly', "now() - interval '5 days'", "now() + interval '25 days' + interval '1 hour'");

    expect(chgQuoteRefusal(fn () => app(ChangeSitePlan::class)->composition($staff, CHG_SITE, $features, CHG_RETURN))[0] ?? null)->toBe($reason)
        ->and(DB::table('billing_checkouts')->count())->toBe(0);
})->with([
    'news twice' => [['feature.intro' => 1, 'feature.news' => 2], QuoteRefused::INVALID],
    'one page, and news' => [['feature.lp' => 1, 'feature.news' => 1], QuoteRefused::NEEDS_PAGES],
]);

it('adds to a custom plan that staff gave features that do not work together, judging only what is added', function (array $held): void {
    $staff = chgStaff();
    $sub = chgBuyCustom($staff, $held);
    $change = fn (array $more) => app(ChangeSitePlan::class)->composition($staff, CHG_SITE, [...$held, ...$more], CHG_RETURN);

    expect(chgQuoteRefusal(fn () => $change(['feature.news' => 3]))[0] ?? null)->toBe(QuoteRefused::INVALID)
        ->and(chgCheckout($change(['feature.rfq' => 1]))['purpose'])->toBe('addon')
        ->and(chgSets($sub))->toBe(['current', 'staged']);
})->with([
    'news twice' => [['feature.intro' => 1, 'feature.news' => 2]],
    'one page, and news' => [['feature.lp' => 1, 'feature.news' => 1]],
]);

it('sells no other feature that needs several pages to a custom plan of one page', function (): void {
    $staff = chgStaff();
    chgBuyCustom($staff, ['feature.lp' => 1, 'feature.news' => 1]);

    expect(chgQuoteRefusal(fn () => app(ChangeSitePlan::class)->composition($staff, CHG_SITE, ['feature.lp' => 1, 'feature.news' => 1, 'feature.docs' => 1], CHG_RETURN))[0] ?? null)
        ->toBe(QuoteRefused::NEEDS_PAGES);
});

it('sells no add-on of a feature the custom plan already has in full', function (): void {
    $staff = chgStaff();
    $sub = chgBuyCustom($staff, ['feature.intro' => 1, 'feature.news' => 1]);

    expect(chgQuoteRefusal(fn () => app(ChangeSitePlan::class)->composition($staff, CHG_SITE, ['feature.intro' => 1, 'feature.news' => 2], CHG_RETURN))[0] ?? null)->toBe(QuoteRefused::INVALID)
        ->and(chgSets($sub))->toBe(['current']);
});

it('adds to a custom plan as an add-on, and refuses one that takes a feature away', function (): void {
    $staff = chgStaff();
    $sub = chgBuyCustom($staff, ['feature.intro' => 1, 'feature.lang' => 1]);

    $dropped = chgRefusal(fn () => app(ChangeSitePlan::class)->composition($staff, CHG_SITE, ['feature.intro' => 1, 'feature.roles' => 1], CHG_RETURN));
    $opened = app(ChangeSitePlan::class)->composition($staff, CHG_SITE, ['feature.intro' => 1, 'feature.lang' => 1, 'feature.news' => 1], CHG_RETURN);

    $checkout = chgCheckout($opened);
    expect($dropped?->reason)->toBe(CheckoutRefused::NOT_AN_UPGRADE)
        ->and($checkout['purpose'])->toBe('addon')
        // what every screen says the order buys: the feature added, not the two held already
        ->and(array_values(OrderSubject::of([(int) DB::table('billing_checkouts')->where('ulid', $opened->ulid)->value('id')], 'vi')))
        ->toBe([['title' => 'Mua thêm 1 '.DB::table('billing_item_translations')->where('item_id', chgItem('feature.news'))->where('locale', 'vi')->value('name'), 'term' => null]])
        // bought a moment ago: the whole period less the 3 days to pay and the part of a day gone by
        ->and($checkout['snapshot']['days']['left'])->toBe($checkout['snapshot']['days']['total'] - 4)
        ->and($checkout['snapshot']['to']['net_vnd'] - $checkout['snapshot']['from']['net_vnd'])->toBe(80_000)
        ->and($checkout['line']['net'])->toBe(intdiv(2 * 80_000 * $checkout['snapshot']['days']['left'] + $checkout['snapshot']['days']['total'], 2 * $checkout['snapshot']['days']['total']))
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
        ->and(ApplyPaidCheckout::changeStillFits((int) DB::table('billing_checkouts')->where('ulid', $opened->ulid)->value('id'), $sub, now()))->toBeFalse();
});

it('retires the set a move to the custom plan waits as when its checkout is cancelled, the running plan kept', function (): void {
    $staff = chgStaff();
    $sub = chgRunning('plan.biz', 'monthly', "now() - interval '5 days'", "now() + interval '25 days'");
    $opened = app(ChangeSitePlan::class)->composition($staff, CHG_SITE, ['feature.intro' => 1, 'feature.news' => 1, 'feature.svc' => 1, 'feature.proj' => 1, 'feature.lang' => 1], CHG_RETURN);

    app(CancelCheckout::class)->handle($staff, $opened->ulid);

    expect(chgSets($sub))->toBe(['retired'])
        ->and(chgSub($sub))->toMatchArray(['item' => chgItem('plan.biz'), 'status' => 'active']);
});

/**
 * Plan change $opened cancelled and written again by hand, as it was (its snapshot edited by $edit), open
 * until $expires (an SQL expression): a checkout whose expiry or snapshot no opener writes. Its id and ulid.
 *
 * @return array{id: int, ulid: string}
 */
function chgClone(User $staff, OpenedCheckout $opened, string $expires = "now() + interval '3 days'", ?Closure $edit = null): array
{
    $c = DB::table('billing_checkouts')->where('ulid', $opened->ulid)->first();
    $line = (array) DB::table('billing_checkout_lines')->where('checkout_id', $c->id)->sole();
    app(CancelCheckout::class)->handle($staff, $opened->ulid);
    $snapshot = json_decode((string) $c->composition, true);
    $ulid = (string) Str::ulid();
    $id = DB::transaction(function () use ($c, $line, $snapshot, $edit, $expires, $ulid): int {
        $id = (int) DB::table('billing_checkouts')->insertGetId([
            'ulid' => $ulid, 'code' => 'HAND'.Str::upper(Str::random(8)), 'tenant_id' => $c->tenant_id, 'site_id' => $c->site_id,
            'subscription_id' => $c->subscription_id, 'purpose' => $c->purpose, 'cycle' => $c->cycle, 'net_vnd' => $c->net_vnd, 'vat_vnd' => $c->vat_vnd,
            'amount_vnd' => $c->amount_vnd, 'pricing_version' => $c->pricing_version, 'gateway' => $c->gateway, 'status' => 'open',
            'composition' => json_encode($edit === null ? $snapshot : $edit($snapshot), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'expires_at' => DB::raw($expires), 'created_by' => $c->created_by,
        ]);
        DB::table('billing_checkout_lines')->insert([...array_intersect_key($line, array_flip([
            'item_id', 'price_id', 'label', 'quantity', 'unit_price_vnd', 'discount_vnd', 'tier_saving_vnd', 'net_vnd', 'tax_code', 'vat_rate_bp',
        ])), 'checkout_id' => $id]);

        return $id;
    });

    return ['id' => $id, 'ulid' => $ulid];
}

it('applies a change paid in its time to pay at the amount quoted, and records one paid after it for staff, applying nothing', function (): void {
    $staff = chgStaff();
    $sub = chgRunning('plan.biz', 'monthly', "now() - interval '5 days' + interval '1 hour'", "now() + interval '25 days' + interval '1 hour'");
    $opened = app(ChangeSitePlan::class)->plan($staff, CHG_SITE, 'plan.ind', CHG_RETURN);
    $late = chgClone($staff, $opened, "now() + interval '1 millisecond'");
    usleep(20_000);

    $done = app(ConfirmPayment::class)->handle($staff, $late['ulid'], $opened->amountVnd, 'FT5ILATE', now());

    expect($done->result)->toBe(ConfirmedPayment::RECORDED)
        ->and(DB::table('billing_checkouts')->where('id', $late['id'])->value('status'))->toBe('open')
        ->and(chgSub($sub)['item'])->toBe(chgItem('plan.biz'))
        ->and(DB::table('billing_attention_items')->where('kind', 'transfer')->value('bank_ref'))->toBe('FT5ILATE')
        ->and(json_decode(DB::table('audit_logs')->where('action', 'billing.checkout.transfer_recorded')->value('meta'), true)['why'])->toBe('changed');

    // the late one, its time to pay over though nothing marked it expired, gives way to a new change
    $again = app(ChangeSitePlan::class)->plan($staff, CHG_SITE, 'plan.ind', CHG_RETURN);
    $paid = chgPay($staff, $again, 'FT5IINTIME');

    expect($paid->result)->toBe(ConfirmedPayment::APPLIED)
        ->and(DB::table('billing_checkouts')->where('id', $late['id'])->value('status'))->toBe('cancelled')
        ->and((int) DB::table('billing_checkouts')->where('ulid', $again->ulid)->value('received_vnd'))->toBe(chgCheckout($again)['amount'])
        ->and(chgCheckout($again)['net'])->toBe(chgCheckout($opened)['net'])
        ->and(chgSub($sub)['item'])->toBe(chgItem('plan.ind'));
});

it('tells a change that still fits its subscription from one that does not, by each thing it was priced from', function (string $case): void {
    $staff = chgStaff();
    $sub = chgRunning('plan.biz', 'monthly', "now() - interval '5 days' + interval '1 hour'", "now() + interval '25 days' + interval '1 hour'");
    $opened = app(ChangeSitePlan::class)->plan($staff, CHG_SITE, 'plan.ind', CHG_RETURN);
    $id = (int) DB::table('billing_checkouts')->where('ulid', $opened->ulid)->value('id');
    $fitsBefore = ApplyPaidCheckout::changeStillFits($id, $sub, now());

    switch ($case) {
        case 'item':
            // a ready plan's item moves with its price row: the checkout names another item instead
            $id = chgClone($staff, $opened, "now() + interval '3 days'", fn (array $s): array => ['from' => ['item' => chgItem('plan.lpk')] + $s['from']] + $s)['id'];
            break;
        case 'cycle':
            DB::table('subscriptions')->where('id', $sub)->update(['cycle' => 'yearly']);
            break;
        case 'period end':
            DB::table('subscriptions')->where('id', $sub)->update(['current_period_end' => DB::raw("current_period_end + interval '1 day'")]);
            break;
        case 'period over':
            // the period the checkout names has ended, the checkout's own time to pay not yet
            DB::table('subscriptions')->where('id', $sub)->update([
                'current_period_start' => DB::raw("now() - interval '30 days' - interval '1 hour'"), 'current_period_end' => DB::raw("now() - interval '1 hour'"),
            ]);
            $end = (string) DB::table('subscriptions')->where('id', $sub)->value(DB::raw('current_period_end::text'));
            $id = chgClone($staff, $opened, "now() + interval '1 day'", fn (array $s): array => ['period' => ['start' => $s['period']['start'], 'end' => $end]] + $s)['id'];
            break;
        case 'set in force':
            $id = chgClone($staff, $opened, "now() + interval '3 days'", fn (array $s): array => ['from' => ['set' => 1] + $s['from']] + $s)['id'];
            break;
        case 'price':
            DB::connection('pgsql_admin')->table('billing_item_prices')->insert([
                'item_id' => chgItem('plan.biz'), 'effective_from' => DB::raw('now()'), 'price_vnd' => 319_000, 'yearly_months' => 10, 'tax_code' => 'vat', 'vat_rate_bp' => 1000,
            ]);
            DB::table('subscriptions')->where('id', $sub)->update(['price_id' => chgPrice('plan.biz')]);
            break;
        case 'past due':
            DB::table('subscriptions')->where('id', $sub)->update(['status' => 'past_due']);
            break;
        case 'time to pay':
            $id = chgClone($staff, $opened, "now() + interval '1 millisecond'")['id'];
            usleep(20_000);
            break;
    }

    expect($fitsBefore)->toBeTrue()
        ->and(ApplyPaidCheckout::changeStillFits($id, $sub, now()))->toBeFalse();
})->with(['item', 'cycle', 'period end', 'period over', 'set in force', 'price', 'past due', 'time to pay']);

it('refuses a change whose running plan moved between the first read and its lock', function (): void {
    $staff = chgStaff();
    $sub = chgRunning('plan.biz', 'monthly', "now() - interval '5 days' + interval '1 hour'", "now() + interval '25 days' + interval '1 hour'");
    $moved = false;
    // the plan moves inside the change's transaction, once its items are locked and before the
    // subscription is read again
    DB::listen(function ($query) use ($sub, &$moved): void {
        if (! $moved && str_contains($query->sql, 'from billing_items where id in') && str_contains($query->sql, 'FOR KEY SHARE')) {
            $moved = true;
            DB::table('subscriptions')->where('id', $sub)->update(['item_id' => chgItem('plan.ind'), 'price_id' => chgPrice('plan.ind')]);
        }
    });

    $refused = chgRefusal(fn () => app(ChangeSitePlan::class)->plan($staff, CHG_SITE, 'plan.ind', CHG_RETURN));

    expect($moved)->toBeTrue()
        ->and($refused?->reason)->toBe(CheckoutRefused::PLAN_CHANGED)
        ->and($refused?->text())->toBe(__('billing.refusal.plan_changed'))
        ->and(chgSub($sub)['item'])->toBe(chgItem('plan.biz'))
        ->and(DB::table('billing_checkouts')->count())->toBe(0);
});

it('refuses an add-on whose set in force changed between the first read and its lock', function (): void {
    $staff = chgStaff();
    $sub = chgBuyCustom($staff, ['feature.intro' => 1, 'feature.lang' => 1]);
    $first = (int) DB::table('subscription_item_sets')->where('subscription_id', $sub)->where('state', 'current')->value('id');
    $moved = false;
    // staff put the same features in force again (a set by hand), inside the change's transaction once its
    // items are locked and before the subscription is read again
    DB::listen(function ($query) use ($sub, $first, &$moved): void {
        if (! $moved && str_contains($query->sql, 'from billing_items where id in') && str_contains($query->sql, 'FOR KEY SHARE')) {
            $moved = true;
            DB::table('subscription_item_sets')->where('id', $first)->update(['state' => 'retired']);
            $set = DB::table('subscription_item_sets')->insertGetId([
                'subscription_id' => $sub, 'state' => 'current', 'reason' => 'manual', 'ai_words' => 0, 'ai_images' => 0, 'current_from' => DB::raw('now()'),
            ]);
            DB::statement(<<<'SQL'
                insert into subscription_items (subscription_id, set_id, feature_item_id, qty, price_id, unit_price_vnd, discount_vnd, tier_saving_vnd, net_vnd, tax_code, vat_rate_bp)
                select subscription_id, ?, feature_item_id, qty, price_id, unit_price_vnd, discount_vnd, tier_saving_vnd, net_vnd, tax_code, vat_rate_bp
                from subscription_items where set_id = ?
                SQL, [$set, $first]);
        }
    });

    $refused = chgRefusal(fn () => app(ChangeSitePlan::class)->composition($staff, CHG_SITE, ['feature.intro' => 1, 'feature.lang' => 1, 'feature.news' => 1], CHG_RETURN));

    expect($moved)->toBeTrue()
        ->and($refused?->reason)->toBe(CheckoutRefused::PLAN_CHANGED)
        ->and(chgSets($sub))->toBe(['current'])
        ->and(DB::table('billing_checkouts')->where('purpose', 'addon')->count())->toBe(0);
});

it('keeps the held features at their price rows and amounts when a price rises, and bills only what an add-on adds', function (): void {
    $staff = chgStaff();
    $sub = chgBuyCustom($staff, ['feature.intro' => 1, 'feature.lang' => 1]);
    $heldSet = (int) DB::table('subscription_item_sets')->where('subscription_id', $sub)->where('state', 'current')->value('id');
    $heldLines = DB::table('subscription_items')->where('set_id', $heldSet)->orderBy('feature_item_id')
        ->get(['feature_item_id', 'price_id', 'qty', 'unit_price_vnd', 'discount_vnd', 'tier_saving_vnd', 'net_vnd'])->map(fn ($r): array => (array) $r)->all();
    DB::connection('pgsql_admin')->table('billing_item_prices')->insert([
        'item_id' => chgItem('feature.lang'), 'effective_from' => DB::raw('now()'), 'price_vnd' => 249_000, 'tax_code' => 'vat', 'vat_rate_bp' => 1000,
    ]);
    CatalogSettings::bumpVersion();

    $opened = app(ChangeSitePlan::class)->composition($staff, CHG_SITE, ['feature.intro' => 1, 'feature.lang' => 1, 'feature.news' => 1], CHG_RETURN);

    // today's quotes: intro + lang at 249 000 + news, two tasks at 5 %, 539 000; intro + lang, 469 000. The
    // add-on adds 70 000 a month; the rise is not billed (539 000 − the 419 000 held would add 120 000)
    $checkout = chgCheckout($opened);
    $days = $checkout['snapshot']['days'];
    $staged = (int) DB::table('subscription_item_sets')->where('subscription_id', $sub)->where('state', 'staged')->value('id');
    $stagedLines = DB::table('subscription_items')->where('set_id', $staged)->orderBy('feature_item_id')
        ->get(['feature_item_id', 'price_id', 'qty', 'unit_price_vnd', 'discount_vnd', 'tier_saving_vnd', 'net_vnd'])->map(fn ($r): array => (array) $r)->all();
    $news = collect($stagedLines)->firstWhere('feature_item_id', chgItem('feature.news'));
    expect($checkout['snapshot']['added'])->toBe(['vnd' => 70_000, 'quoted_vnd' => 539_000, 'held_quoted_vnd' => 469_000])
        ->and($checkout['snapshot']['to']['net_vnd'])->toBe(419_000 + 70_000)
        ->and($checkout['line']['net'])->toBe(intdiv(2 * 70_000 * $days['left'] + $days['total'], 2 * $days['total']))
        ->and(array_values(array_filter($stagedLines, fn (array $l): bool => $l['feature_item_id'] !== chgItem('feature.news'))))->toBe($heldLines)
        ->and(collect($heldLines)->firstWhere('feature_item_id', chgItem('feature.lang'))['price_id'])->not->toBe(chgPrice('feature.lang'))
        ->and($news)->toMatchArray(['price_id' => chgPrice('feature.news'), 'qty' => 1, 'unit_price_vnd' => 99_000, 'net_vnd' => 70_000]);

    expect(chgPay($staff, $opened, 'FT5IRISE')->result)->toBe(ConfirmedPayment::APPLIED)
        ->and(chgSets($sub))->toBe(['retired', 'current']);
});

it('adds more of a held feature on its own line and price row, and refuses an add-on that adds nothing', function (): void {
    $staff = chgStaff();
    $sub = chgBuyCustom($staff, ['feature.intro' => 1, 'feature.lang' => 1]);
    $held = DB::table('subscription_items')->where('subscription_id', $sub)->where('feature_item_id', chgItem('feature.lang'))->sole();

    $same = chgRefusal(fn () => app(ChangeSitePlan::class)->composition($staff, CHG_SITE, ['feature.intro' => 1, 'feature.lang' => 1], CHG_RETURN));
    $opened = app(ChangeSitePlan::class)->composition($staff, CHG_SITE, ['feature.intro' => 1, 'feature.lang' => 2], CHG_RETURN);

    // a second language from the tier at 149 000: intro + 2 languages, two tasks at 5 %, 539 000, less the
    // 419 000 held today, adds 120 000 to the language line
    $staged = (int) DB::table('subscription_item_sets')->where('subscription_id', $sub)->where('state', 'staged')->value('id');
    $lang = DB::table('subscription_items')->where('set_id', $staged)->where('feature_item_id', chgItem('feature.lang'))->sole();
    expect($same?->reason)->toBe(CheckoutRefused::NOTHING_ADDED)
        ->and($same?->text())->toBe(__('billing.refusal.nothing_added'))
        ->and(chgCheckout($opened)['snapshot']['added']['vnd'])->toBe(120_000)
        ->and([(int) $lang->price_id, (int) $lang->qty, (int) $lang->unit_price_vnd, (int) $lang->tier_saving_vnd, (int) $lang->net_vnd])
        ->toBe([(int) $held->price_id, 2, 199_000, 50_000, (int) $held->net_vnd + 120_000]);
});

it('retires the custom plan set and keeps its commitment, without its discount, when a move to a ready plan is paid', function (): void {
    $staff = chgStaff();
    $sub = chgBuyCustom($staff, ['feature.intro' => 1, 'feature.lang' => 1]);
    DB::table('subscriptions')->where('id', $sub)->update(['commitment_months' => 12, 'commitment_ends_at' => DB::raw("now() + interval '12 months'")]);
    $endsAt = DB::table('subscriptions')->where('id', $sub)->value('commitment_ends_at');
    $opened = app(ChangeSitePlan::class)->plan($staff, CHG_SITE, 'plan.ind', CHG_RETURN);

    expect(chgPay($staff, $opened, 'FT5IREADY')->result)->toBe(ConfirmedPayment::APPLIED);

    $s = DB::table('subscriptions')->where('id', $sub)->first(['item_id', 'price_id', 'commitment_months', 'commitment_ends_at']);
    $meta = json_decode(DB::table('audit_logs')->where('action', 'billing.subscription.changed')->value('meta'), true);
    expect(chgSets($sub))->toBe(['retired'])
        ->and(DB::table('subscription_item_sets')->where('subscription_id', $sub)->where('state', 'current')->exists())->toBeFalse()
        ->and([(int) $s->item_id, (int) $s->price_id, (int) $s->commitment_months, $s->commitment_ends_at])->toBe([chgItem('plan.ind'), chgPrice('plan.ind'), 12, $endsAt])
        ->and($meta['commitment_discount_dropped'])->toBe(12)
        ->and($meta['sets_retired'][0]['was'])->toBe('current');

    // the commitment kept gives nothing a ready plan's quote: a custom plan bought from it later is quoted
    // without it (no custom_pack step is offered for it)
    $custom = app(ChangeSitePlan::class)->composition($staff, CHG_SITE, [
        'feature.intro' => 1, 'feature.news' => 1, 'feature.svc' => 1, 'feature.proj' => 1, 'feature.prod' => 1, 'feature.docs' => 1, 'feature.rfq' => 1, 'feature.lang' => 1,
    ], CHG_RETURN);
    expect(chgCheckout($custom)['snapshot']['quote']['commitment_months'])->toBeNull();
});

it('prices an add-on with the custom plan\'s commitment step only while the commitment runs', function (): void {
    $staff = chgStaff();
    DB::connection('pgsql_admin')->table('billing_discount_rules')->insert([
        'group_key' => 'custom_pack', 'basis' => 'commitment_months', 'min_value' => 12, 'discount_bp' => 300,
        'effective_from' => DB::raw("clock_timestamp() - interval '1 minute'"),
    ]);
    CatalogSettings::bumpVersion();
    $opened = app(OpenCheckout::class)->composition($staff, CHG_SITE, ['feature.intro' => 1, 'feature.news' => 1, 'feature.lang' => 1], 12, 'monthly', CHG_RETURN);
    expect(chgPay($staff, $opened, 'FT5ICOMMIT')->result)->toBe(ConfirmedPayment::APPLIED);
    $sub = (int) DB::table('subscriptions')->where('site_id', 1)->value('id');
    // the twelve months ended a day ago; the subscription still records them
    DB::table('subscriptions')->where('id', $sub)->update(['commitment_ends_at' => DB::raw("now() - interval '1 day'")]);
    $more = ['feature.intro' => 1, 'feature.news' => 1, 'feature.lang' => 1, 'feature.svc' => 1];

    $addon = chgCheckout(app(ChangeSitePlan::class)->composition($staff, CHG_SITE, $more, CHG_RETURN));

    expect($addon['purpose'])->toBe('addon')
        ->and($addon['snapshot']['quote']['commitment_months'])->toBeNull()
        ->and($addon['snapshot']['added']['quoted_vnd'])->toBe(app(QuoteSiteComposition::class)->composition($more)->totals['net'])
        ->and($addon['snapshot']['added']['quoted_vnd'])->toBeGreaterThan(app(QuoteSiteComposition::class)->composition($more, 12)->totals['net'])
        ->and((int) DB::table('subscriptions')->where('id', $sub)->value('commitment_months'))->toBe(12);
});

/** $code's marginal cost raised to $vnd from now on, as staff write it on the pricing page. */
function chgCostNow(string $code, int $vnd): void
{
    DB::connection('pgsql_admin')->table('billing_item_costs')->insert([
        'item_id' => chgItem($code), 'effective_from' => DB::raw("clock_timestamp() - interval '1 minute'"), 'cost_vnd' => $vnd,
    ]);
    CatalogSettings::bumpVersion();
}

/** @return array{0: string, 1: array<string, mixed>}|null the quote's refusal: its reason and details */
function chgQuoteRefusal(Closure $run): ?array
{
    try {
        $run();
    } catch (QuoteRefused $e) {
        return [$e->reason, $e->details];
    }

    return null;
}

it('prices an add-on to a custom plan whose held part a cost rise put under the floor or the margin, which guard a new sale only', function (int $langCost, ?int $commitment, string $rule, array $added): void {
    $staff = chgStaff();
    $held = ['feature.intro' => 1, 'feature.lang' => 1];
    if ($commitment !== null) {
        DB::connection('pgsql_admin')->table('billing_discount_rules')->insert([
            'group_key' => 'custom_pack', 'basis' => 'commitment_months', 'min_value' => 12, 'discount_bp' => 300,
            'effective_from' => DB::raw("clock_timestamp() - interval '1 minute'"),
        ]);
        CatalogSettings::bumpVersion();
    }
    $opened = app(OpenCheckout::class)->composition($staff, CHG_SITE, $held, $commitment, 'monthly', CHG_RETURN);
    expect(chgPay($staff, $opened, 'FTHELD'.Str::upper(Str::random(6)))->result)->toBe(ConfirmedPayment::APPLIED);
    $sub = (int) DB::table('subscriptions')->where('site_id', 1)->value('id');
    // since the sale a language costs the platform more: intro + a language is no longer sold new
    chgCostNow('feature.lang', $langCost);
    $more = ['feature.intro' => 1, 'feature.lang' => 1, 'feature.roles' => 1, 'feature.flow' => 1];

    $refusedNew = chgQuoteRefusal(fn () => app(QuoteSiteComposition::class)->composition($held, $commitment));
    $addon = app(ChangeSitePlan::class)->composition($staff, CHG_SITE, $more, CHG_RETURN);

    // intro + a language: 428 000, one task, 419 000 (409 000 at the 3 % commitment step). With roles and
    // flow, three tasks at 8 % (11 % committed): 1 219 000 (1 179 000), cost + AI well under 40 % of it. The
    // add-on adds the difference, under the 898 000 roles and flow are worth at retail
    $checkout = chgCheckout($addon);
    $days = $checkout['snapshot']['days'];
    expect($refusedNew)->toBe([QuoteRefused::BELOW_FLOOR, ['rule' => $rule]])
        ->and($checkout['purpose'])->toBe('addon')
        ->and($checkout['snapshot']['added'])->toBe($added)
        ->and($checkout['snapshot']['from']['net_vnd'])->toBe($added['held_quoted_vnd'])
        ->and($checkout['snapshot']['to']['net_vnd'])->toBe($added['held_quoted_vnd'] + $added['vnd'])
        ->and($checkout['line']['net'])->toBe(intdiv(2 * $added['vnd'] * $days['left'] + $days['total'], 2 * $days['total']))
        ->and(chgSets($sub))->toBe(['current', 'staged']);

    expect(chgPay($staff, $addon, 'FTHELDADD'.Str::upper(Str::random(4)))->result)->toBe(ConfirmedPayment::APPLIED)
        ->and(chgSets($sub))->toBe(['retired', 'current']);
})->with([
    'held under the floor' => [370_000, null, 'floor', ['vnd' => 800_000, 'quoted_vnd' => 1_219_000, 'held_quoted_vnd' => 419_000]],
    'held under the margin' => [150_000, null, 'margin', ['vnd' => 800_000, 'quoted_vnd' => 1_219_000, 'held_quoted_vnd' => 419_000]],
    'held under the margin, its commitment running' => [150_000, 12, 'margin', ['vnd' => 770_000, 'quoted_vnd' => 1_179_000, 'held_quoted_vnd' => 409_000]],
]);

it('still refuses an add-on whose new composition is under the floor, opening nothing', function (): void {
    $staff = chgStaff();
    $sub = chgBuyCustom($staff, ['feature.intro' => 1, 'feature.lang' => 1]);
    chgCostNow('feature.lang', 500_000);

    // intro + a language + news: 527 000, raised to the most it may cost (519 000), still under the floor
    // of cost 523 000 + 1.5 × the AI
    $refused = chgQuoteRefusal(fn () => app(ChangeSitePlan::class)->composition($staff, CHG_SITE, ['feature.intro' => 1, 'feature.lang' => 1, 'feature.news' => 1], CHG_RETURN));

    expect($refused)->toBe([QuoteRefused::BELOW_FLOOR, ['rule' => 'floor']])
        ->and(DB::table('billing_checkouts')->where('purpose', 'addon')->exists())->toBeFalse()
        ->and(chgSets($sub))->toBe(['current']);
});

it('never makes an add-on cheaper when what is held costs the platform more: the held part is quoted unraised', function (): void {
    $staff = chgStaff();
    // the business plan and jobs: 299 000 + 39 000, so 329 000 (465 000 at retail)
    $held = ['feature.intro' => 1, 'feature.news' => 1, 'feature.svc' => 1, 'feature.proj' => 1, 'feature.jobs' => 1];
    $more = $held + ['feature.prod' => 1, 'feature.flow' => 1, 'feature.roles' => 1];
    $sub = chgBuyCustom($staff, $held);
    // seven tasks at 15 %: 1 462 000 → 1 239 000, so products, workflow and roles add 910 000
    $before = app(QuoteSiteComposition::class)->composition($more)->totals['net'] - app(QuoteSiteComposition::class)->composition($held)->totals['net'];

    // news now costs the platform 400 000: sold new, the held set would be raised to its cap 459 000 (still
    // under the 489 000 floor, so refused); quoted as sold it stays 329 000, and what is added is not cheaper
    chgCostNow('feature.news', 400_000);
    $refusedHeld = chgQuoteRefusal(fn () => app(QuoteSiteComposition::class)->composition($held));
    $sold = app(QuoteSiteComposition::class)->sold($held);
    $addon = app(ChangeSitePlan::class)->composition($staff, CHG_SITE, $more, CHG_RETURN);
    $checkout = chgCheckout($addon);

    expect($before)->toBe(910_000)
        ->and($checkout['purpose'])->toBe('addon')
        ->and($checkout['snapshot']['added'])->toBe(['vnd' => $before, 'quoted_vnd' => 1_239_000, 'held_quoted_vnd' => 329_000])
        ->and($refusedHeld)->toBe([QuoteRefused::BELOW_FLOOR, ['rule' => 'floor']])
        ->and($sold->totals['net'])->toBe(329_000)
        ->and($sold->composition['floor_raised'] ?? null)->toBeFalse()
        ->and($checkout['snapshot']['from']['net_vnd'])->toBe(329_000)
        ->and(chgSets($sub))->toBe(['current', 'staged']);
});
