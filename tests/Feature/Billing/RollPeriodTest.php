<?php

use App\Modules\Billing\Actions\CancelSubscription;
use App\Modules\Billing\Actions\ConfirmPayment;
use App\Modules\Billing\Actions\OpenCheckout;
use App\Modules\Billing\Actions\OpenRenewal;
use App\Modules\Billing\Actions\RollPeriod;
use App\Modules\Billing\Actions\SchedulePlanChange;
use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Billing\Exceptions\RenewalHeldBack;
use App\Modules\Billing\Support\CatalogSettings;
use App\Modules\Billing\Support\CheckoutSwitch;
use App\Modules\Billing\Support\ConfirmedPayment;
use App\Modules\Billing\Support\SiteComposition;
use App\Modules\Billing\Support\TransferAccount;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Actions\ChangeCustomerPlan;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\Plan;
use App\Modules\Tenancy\Models\SiteFeature;
use App\Modules\Tenancy\Models\Tenant;
use Database\Seeders\BillingCatalogSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * The end of a plan period (billing:roll, RollPeriod): a paid renewal starts the next period, at the price
 * row it paid, with what waited for that period applied and the website following; an unpaid period falls
 * past due and the website keeps its plan; a plan set to stop ends and the website goes back to its
 * customer's plan. Renewal orders are payable (the payment is recorded for its period only), a late one
 * is never lost, and the renewal pass refuses to run while checkout is switched off. On the starting
 * catalog with lpk, biz and ind open, a bank account, the customer's invoice details and checkout on.
 */

const ROLL_SITE = 'SITEA000000000000000000001';

const ROLL_RETURN = 'https://a.test/admin/thanh-toan';

beforeEach(function (): void {
    rollReset();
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
    rollReset();
});

function rollReset(): void
{
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate tenant_history restart identity cascade');
    deleteAllPlans();
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_discount_groups, audit_logs restart identity cascade');
    $admin->table('platform_settings')->where('group_name', 'billing')->delete();
}

function rollStaff(): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole('billing'));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh() ?? $user;
}

function rollItem(string $code): int
{
    return (int) DB::table('billing_items')->where('code', $code)->value('id');
}

function rollPlanOf(string $code): int
{
    return (int) DB::table('billing_items')->where('code', $code)->value('plan_id');
}

function rollPriceNow(string $code): int
{
    return (int) DB::table('billing_item_prices')->where('item_id', rollItem($code))->whereRaw('effective_from <= clock_timestamp()')
        ->whereNull('cancelled_at')->orderByDesc('effective_from')->orderByDesc('id')->value('id');
}

/** Website $site on the ready plan $code (the website put on it), active, its period ending in 5 days; its id. */
function rollRunning(string $code = 'plan.biz', int $site = 1, array $with = []): int
{
    DB::connection('pgsql_admin')->table('sites')->where('id', $site)->update(['plan_id' => rollPlanOf($code)]);

    return (int) DB::table('subscriptions')->insertGetId([
        'ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'site_id' => $site, 'item_id' => rollItem($code), 'kind' => 'plan', 'quantity' => 1,
        'cycle' => 'monthly', 'status' => 'active', 'price_id' => rollPriceNow($code),
        'current_period_start' => DB::raw("now() - interval '25 days'"), 'current_period_end' => DB::raw("now() + interval '5 days'"),
        ...$with,
    ]);
}

/** Website 1 on a custom plan of $features (code => quantity), bought and paid through checkout; its subscription id. */
function rollCustom(User $staff, array $features): int
{
    $opened = app(OpenCheckout::class)->composition($staff, ROLL_SITE, $features, null, 'monthly', ROLL_RETURN);
    expect(app(ConfirmPayment::class)->handle($staff, $opened->ulid, $opened->amountVnd, 'FTROLL'.Str::upper(Str::random(6)), now())->result)
        ->toBe(ConfirmedPayment::APPLIED);

    return (int) DB::table('billing_checkouts')->where('ulid', $opened->ulid)->value('subscription_id');
}

/**
 * Subscription $sub's period planted at [$start, $end] (SQL), with the guards off (privileged role only), as
 * time passing would leave it: the renewal orders priced for its old end follow it.
 */
function rollPlant(int $sub, string $start, string $end): void
{
    DB::connection('pgsql_admin')->transaction(function ($admin) use ($sub, $start, $end): void {
        $admin->statement('set local session_replication_role = replica');
        $old = $admin->scalar('select current_period_end from subscriptions where id = ?', [$sub]);
        $admin->update("update subscriptions set current_period_start = {$start}, current_period_end = {$end} where id = ?", [$sub]);
        $admin->update(<<<'SQL'
            update billing_checkouts c
            set composition = jsonb_set(composition, '{renewal,from}',
                to_jsonb(to_char(s.current_period_end at time zone 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.US"Z"')))
            from subscriptions s
            where s.id = c.subscription_id and c.subscription_id = ? and c.purpose = 'renew'
                and (c.composition->'renewal'->>'from')::timestamptz = ?::timestamptz
            SQL, [$sub, $old]);
    });
}

/** Subscription $sub's period over a minute ago, a month long. */
function rollLapse(int $sub): void
{
    rollPlant($sub, "now() - interval '1 minute' - interval '1 month'", "now() - interval '1 minute'");
}

/** Subscription $sub's renewal order opened and paid; its reference. */
function rollPaid(User $staff, int $sub): string
{
    app(OpenRenewal::class)->handle($sub);
    $order = DB::table('billing_checkouts')->where('subscription_id', $sub)->where('purpose', 'renew')->where('status', 'open')->sole(['ulid', 'amount_vnd']);
    expect(app(ConfirmPayment::class)->handle($staff, $order->ulid, (int) $order->amount_vnd, 'FTROLL'.Str::upper(Str::random(6)), now())->result)
        ->toBe(ConfirmedPayment::APPLIED);

    return (string) $order->ulid;
}

/** The roll; what it printed. */
function rollRun(int $exit = 0): string
{
    expect(Artisan::call('billing:roll'))->toBe($exit);

    return Artisan::output();
}

/** @return array<string, string> the values website 1 holds, by key, with why */
function rollOwn(): array
{
    return app(Tenancy::class)->enter(1, fn (): array => SiteFeature::query()->orderBy('feature_key')->pluck('reason', 'feature_key')->all());
}

function rollSub(int $sub): object
{
    return DB::table('subscriptions')->where('id', $sub)
        ->first(['item_id', 'price_id', 'cycle', 'status', 'next_item_id', 'next_cycle', 'current_period_start', 'current_period_end', 'cancel_at_period_end']);
}

it('records a paid renewal for its period only, then renews on time at the price row in force when the period ended, once', function (): void {
    $staff = rollStaff();
    $sub = rollRunning();
    $rise = (int) DB::connection('pgsql_admin')->table('billing_item_prices')->insertGetId([
        'item_id' => rollItem('plan.biz'), 'effective_from' => DB::raw("clock_timestamp() + interval '2 days'"), 'price_vnd' => 319_000,
        'apply_to' => 'renewal', 'yearly_months' => 10,
    ]);
    $before = rollSub($sub);
    $ulid = rollPaid($staff, $sub);

    expect(rollSub($sub))->toEqual($before)
        ->and(DB::table('audit_logs')->where('action', 'billing.subscription.renewal_paid')->count())->toBe(1)
        ->and(DB::table('einvoices')->count())->toBe(1);
    rollRun();
    expect(rollSub($sub))->toEqual($before);

    // the period ends; the newer price for renewals came into force before it did
    rollLapse($sub);
    DB::connection('pgsql_admin')->transaction(function ($admin) use ($rise): void {
        $admin->statement('set local session_replication_role = replica');
        $admin->update("update billing_item_prices set effective_from = now() - interval '1 day' where id = ?", [$rise]);
    });
    $lapsed = rollSub($sub);
    $output = rollRun();
    $again = rollRun();

    $after = rollSub($sub);
    expect($output)->toContain('Renewed 1 plan(s)')
        ->and($again)->toContain('Renewed 0 plan(s)')
        ->and([$after->status, $after->item_id, $after->price_id, $after->cycle])->toBe(['active', rollItem('plan.biz'), $rise, 'monthly'])
        ->and($after->current_period_start)->toBe($lapsed->current_period_end)
        ->and((bool) DB::scalar("select current_period_end = current_period_start + interval '1 month' from subscriptions where id = ?", [$sub]))->toBeTrue()
        ->and(DB::table('sites')->where('id', 1)->value('plan_id'))->toBe(rollPlanOf('plan.biz'))
        ->and(DB::table('billing_checkouts')->where('ulid', $ulid)->value('status'))->toBe('paid')
        ->and(DB::table('audit_logs')->where('action', 'billing.subscription.renewed')->count())->toBe(1)
        ->and(app(OpenRenewal::class)->handle($sub))->toBeNull();
});

it('applies a move to a smaller plan and the other cycle waiting for the next period, clears them, and puts the website on it', function (): void {
    $staff = rollStaff();
    $sub = rollRunning();
    app(SchedulePlanChange::class)->plan($staff, ROLL_SITE, 'plan.lpk', 'yearly');
    rollPaid($staff, $sub);
    rollPlant($sub, "timestamptz '2024-01-31 03:00:00+00'", "timestamptz '2024-02-29 03:00:00+00'");

    rollRun();

    $after = rollSub($sub);
    expect([$after->status, $after->item_id, $after->price_id, $after->cycle, $after->next_item_id, $after->next_cycle])
        ->toBe(['active', rollItem('plan.lpk'), rollPriceNow('plan.lpk'), 'yearly', null, null])
        ->and(DB::scalar("select to_char(current_period_end at time zone 'UTC', 'YYYY-MM-DD HH24:MI') from subscriptions where id = ?", [$sub]))->toBe('2025-02-28 03:00')
        ->and(DB::table('sites')->where('id', 1)->value('plan_id'))->toBe(rollPlanOf('plan.lpk'));
});

it('keeps a period on the day of the month it started on across February, in a leap year too', function (): void {
    $staff = rollStaff();
    $sub = rollRunning();
    rollPaid($staff, $sub);
    rollPlant($sub, "timestamptz '2024-01-31 03:00:00+00'", "timestamptz '2024-02-29 03:00:00+00'");

    rollRun();

    expect(DB::scalar("select to_char(current_period_end at time zone 'UTC', 'YYYY-MM-DD HH24:MI') from subscriptions where id = ?", [$sub]))->toBe('2024-03-31 03:00');
});

it('renews a custom plan into a renewal set holding what was paid, the next set it waited for applied, and takes away what the dropped feature gave', function (): void {
    $staff = rollStaff();
    $sub = rollCustom($staff, ['feature.intro' => 1, 'feature.lang' => 1]);
    rollPlant($sub, "now() - interval '25 days'", "now() + interval '5 days'");
    expect(rollOwn())->toHaveKey('locales.extra');
    app(SchedulePlanChange::class)->composition($staff, ROLL_SITE, ['feature.intro' => 1]);
    $next = (int) DB::table('subscription_item_sets')->where('subscription_id', $sub)->where('state', 'next')->value('id');
    rollPaid($staff, $sub);
    rollLapse($sub);

    rollRun();

    $sets = DB::table('subscription_item_sets')->where('subscription_id', $sub)->orderBy('id')->get(['id', 'state', 'reason', 'replaces_set_id']);
    $renewal = $sets->last();
    $after = rollSub($sub);
    expect($sets->pluck('state')->all())->toBe(['retired', 'retired', 'current'])
        ->and([$renewal->reason, $renewal->replaces_set_id])->toBe(['renewal', $next])
        ->and(DB::table('subscription_items')->where('set_id', $renewal->id)->pluck('feature_item_id')->all())->toBe([rollItem('feature.intro')])
        ->and([$after->status, $after->item_id, $after->price_id, $after->next_item_id])->toBe(['active', rollItem('plan.custom'), null, null])
        ->and(rollOwn())->toHaveKey('site.pages_max')
        ->and(rollOwn())->not->toHaveKey('locales.extra')
        ->and(array_unique(array_values(rollOwn())))->toBe([SiteComposition::REASON]);
});

it('moves an unpaid period past due, the website keeping its plan, opens no order for it, and renews it once its renewal is paid late', function (): void {
    $staff = rollStaff();
    $sub = rollRunning();
    app(OpenRenewal::class)->handle($sub);
    $order = DB::table('billing_checkouts')->where('subscription_id', $sub)->where('purpose', 'renew')->sole(['ulid', 'amount_vnd']);
    rollLapse($sub);

    expect(Artisan::call('billing:renew'))->toBe(0);
    $output = rollRun();
    rollRun();

    expect(rollSub($sub)->status)->toBe('past_due')
        ->and($output)->toContain('past due')
        ->and(DB::table('sites')->where('id', 1)->value('plan_id'))->toBe(rollPlanOf('plan.biz'))
        ->and(DB::table('billing_checkouts')->where('subscription_id', $sub)->pluck('status')->all())->toBe(['open'])
        ->and(DB::table('audit_logs')->where('action', 'billing.subscription.past_due')->count())->toBe(1);

    $late = app(ConfirmPayment::class)->handle($staff, $order->ulid, (int) $order->amount_vnd, 'FTROLLLATE', now());
    rollRun();

    expect($late->result)->toBe(ConfirmedPayment::APPLIED)
        ->and(rollSub($sub)->status)->toBe('active')
        ->and((bool) DB::scalar("select current_period_end > now() + interval '25 days' from subscriptions where id = ?", [$sub]))->toBeTrue()
        ->and(DB::table('billing_attention_items')->count())->toBe(0);
});

it('leaves alone a plan whose period another pass rolled on between its first read and its locks', function (): void {
    $sub = rollRunning();
    rollLapse($sub);
    $moved = false;
    DB::listen(function (QueryExecuted $query) use (&$moved, $sub): void {
        if (! $moved && $query->connectionName !== 'pgsql_admin' && str_contains($query->sql, 'select s.site_id, s.item_id, s.next_item_id')) {
            $moved = true;
            rollPlant($sub, "now() - interval '1 minute'", "now() - interval '1 minute' + interval '1 month'");
        }
    });

    expect(app(RollPeriod::class)->handle($sub))->toBeNull()
        ->and($moved)->toBeTrue()
        ->and(rollSub($sub)->status)->toBe('active')
        ->and(DB::table('audit_logs')->whereIn('action', ['billing.subscription.past_due', 'billing.subscription.renewed'])->count())->toBe(0);
});

it('opens no renewal order for a period already over', function (): void {
    $sub = rollRunning();
    rollLapse($sub);

    expect(app(OpenRenewal::class)->handle($sub))->toBeNull()
        ->and(DB::table('billing_checkouts')->where('subscription_id', $sub)->count())->toBe(0);
});

it('records for staff, never applies, a renewal paid for a period its plan no longer waits for', function (): void {
    $staff = rollStaff();
    $sub = rollRunning();
    app(OpenRenewal::class)->handle($sub);
    $order = DB::table('billing_checkouts')->where('subscription_id', $sub)->where('purpose', 'renew')->sole(['ulid', 'amount_vnd']);
    // the plan has moved on to another period since the order was priced
    DB::connection('pgsql_admin')->transaction(function ($admin) use ($sub): void {
        $admin->statement('set local session_replication_role = replica');
        $admin->update("update subscriptions set current_period_start = current_period_end, current_period_end = current_period_end + interval '1 month' where id = ?", [$sub]);
    });
    $before = rollSub($sub);

    $paid = app(ConfirmPayment::class)->handle($staff, $order->ulid, (int) $order->amount_vnd, 'FTROLLGONE', now());

    expect($paid->result)->toBe(ConfirmedPayment::RECORDED)
        ->and(DB::table('billing_checkouts')->where('ulid', $order->ulid)->value('status'))->not->toBe('paid')
        ->and(DB::table('billing_attention_items')->where('kind', 'transfer')->count())->toBe(1)
        ->and(rollSub($sub))->toEqual($before);
});

it('ends a plan set to stop at its period end: its checkouts cancelled, its sets retired, the website back on its customer\'s plan without what the plan gave', function (): void {
    // room for both websites once this one pays no more: it is not past its customer's limit
    $admin = DB::connection('pgsql_admin');
    $admin->table('plan_features')->updateOrInsert(['plan_id' => rollPlanOf('plan.lpk'), 'feature_key' => 'sites.max'], ['value' => '2']);
    $admin->table('tenants')->where('id', 1)->update(['plan_id' => rollPlanOf('plan.lpk')]);
    $staff = rollStaff();
    $sub = rollCustom($staff, ['feature.intro' => 1, 'feature.lang' => 1]);
    app(CancelSubscription::class)->atPeriodEnd($staff, ROLL_SITE);
    rollLapse($sub);

    $output = rollRun();
    rollRun();

    expect(rollSub($sub)->status)->toBe('cancelled')
        ->and($output)->toContain('ended')
        ->and(DB::table('subscription_item_sets')->where('subscription_id', $sub)->where('state', '<>', 'retired')->count())->toBe(0)
        ->and(DB::table('sites')->where('id', 1)->value('plan_id'))->toBe(DB::table('tenants')->where('id', 1)->value('plan_id'))
        ->and(rollOwn())->toBe([])
        ->and(DB::table('audit_logs')->where('action', 'billing.subscription.ended')->count())->toBe(1);
});

it('puts a website whose paid plan ended back on the free trial only under the trial guard: paused while the customer\'s trial website is open, open with its owner\'s claim when there is room', function (bool $room): void {
    config(['billing.trial_claim_keys' => ['current' => ['version' => 1, 'key' => 'base64:'.'YWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWE='], 'previous' => ['version' => 0, 'key' => '']]]);
    $staff = rollStaff();
    $free = Plan::query()->create(['key' => 'roll-trial', 'name' => 'Dùng thử', 'is_active' => true, 'sort_order' => 1, 'is_free' => true]);
    $owner = User::factory()->create();
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['plan_id' => $free->id, 'owner_user_id' => $owner->id]);
    $sub = rollRunning();
    if ($room) {
        rollRunning('plan.biz', 2);                                              // website B pays too: no trial open
    }
    app(CancelSubscription::class)->atPeriodEnd($staff, ROLL_SITE);
    rollLapse($sub);

    rollRun();

    $status = DB::table('sites')->orderBy('id')->pluck('status', 'id')->all();
    expect(rollSub($sub)->status)->toBe('cancelled')
        ->and((int) DB::table('sites')->where('id', 1)->value('plan_id'))->toBe((int) $free->id)
        ->and($status)->toBe([1 => $room ? 'active' : 'paused', 2 => 'active'])
        ->and(json_decode((string) DB::table('audit_logs')->where('action', 'billing.subscription.ended')->value('meta'), true))
        ->toMatchArray(['trial' => $room ? 'open' : 'over_limit', 'claim' => $room ? 'recorded' : null])
        ->and(DB::table('trial_claims')->where('kind', 'email')->pluck('site_id')->all())->toBe($room ? [1] : []);
})->with(['no room' => false, 'room' => true]);

/** Customer 1 on plan.lpk, which allows one website, with website B on it; website A's own plan ends. */
function rollEndPastOne(array $other = []): void
{
    $admin = DB::connection('pgsql_admin');
    $admin->table('plan_features')->updateOrInsert(['plan_id' => rollPlanOf('plan.lpk'), 'feature_key' => 'sites.max'], ['value' => '1']);
    $admin->table('tenants')->where('id', 1)->update(['plan_id' => rollPlanOf('plan.lpk')]);
    $admin->table('sites')->where('id', 2)->update(['plan_id' => rollPlanOf('plan.lpk'), ...$other]);
    $sub = rollRunning();
    app(CancelSubscription::class)->atPeriodEnd(rollStaff(), ROLL_SITE);
    rollLapse($sub);
    rollRun();
    expect(rollSub($sub)->status)->toBe('cancelled');
}

it('leaves a website whose paid plan ended past its customer\'s limit on the free plan, paused, when the customer\'s plan then changes and with --resync', function (): void {
    $free = Plan::query()->where('is_free', true)->firstOrFail();
    rollEndPastOne();
    $ended = fn (): array => array_values((array) DB::table('sites')->where('id', 1)->first(['plan_id', 'status']));
    expect($ended())->toBe([$free->id, 'paused']);

    $change = app(ChangeCustomerPlan::class)->handle(Tenant::query()->findOrFail(1), Plan::query()->findOrFail(rollPlanOf('plan.ind')), 'Nâng gói');

    expect($change->freeSites)->toBe([ROLL_SITE])->and($change->keptSites)->toBe([])
        ->and($ended())->toBe([$free->id, 'paused'])
        ->and(DB::table('sites')->where('id', 2)->value('plan_id'))->toBe(rollPlanOf('plan.ind'));
    $this->artisan('tenancy:backfill-site-plans')->expectsOutput('Filled 0 website(s); already set 2; no plan 0; drift 0.')->assertSuccessful();
    $this->artisan('tenancy:backfill-site-plans', ['--resync' => true])
        ->expectsOutput("Resynced 0 website(s) to their customer's plan; drift 0.")
        ->assertSuccessful();
    expect($ended())->toBe([$free->id, 'paused']);
});

it('puts a website whose paid plan ended back on its customer\'s plan, open, when the only other website is a paused one', function (): void {
    rollEndPastOne(['plan_id' => Plan::query()->where('is_free', true)->firstOrFail()->id, 'status' => 'paused']);

    expect((array) DB::table('sites')->where('id', 1)->first(['plan_id', 'status']))->toBe(['plan_id' => rollPlanOf('plan.lpk'), 'status' => 'active'])
        ->and(DB::table('sites')->where('id', 2)->value('status'))->toBe('paused');
});

/** The reason $run refused with, or null when it did not. */
function rollRefusal(Closure $run): ?string
{
    try {
        $run();
    } catch (CheckoutRefused $e) {
        return $e->reason;
    }

    return null;
}

/** Subscription $sub's renewal orders, oldest first: status, the price its plan line names, whether it prices the period from the plan's end now. */
function rollOwed(int $sub): array
{
    return array_map(static fn (object $r): array => [(string) $r->status, (int) $r->price_id, (bool) $r->current],
        DB::select(<<<'SQL'
            select c.status, l.price_id, (c.composition->'renewal'->>'from')::timestamptz = s.current_period_end as current
            from billing_checkouts c join subscriptions s on s.id = c.subscription_id join billing_checkout_lines l on l.checkout_id = c.id
            where c.subscription_id = ? and c.purpose = 'renew'
            order by c.id
            SQL, [$sub]));
}

it('opens a past due plan\'s renewal for each period it owes in turn, priced at what was in force at that period\'s end, kept payable once expired, and rolls it one period at a time when paid more than a period late', function (): void {
    $staff = rollStaff();
    $sub = rollRunning();
    $held = rollPriceNow('plan.biz');
    // two periods behind: the first ended about a month ago, the one after it a few days ago. Both ends are
    // counted from the same start: taking months off today's date gives a period that is no month long at a
    // month's end (29/10 to 28/11 on 31/12)
    $start = "now() - interval '2 months' - interval '2 days'";
    rollPlant($sub, $start, "{$start} + interval '1 month'");
    ['current_period_start' => $begun, 'current_period_end' => $first] = (array) rollSub($sub);
    // a price for renewals that came into force between the two ends
    $rise = (int) DB::connection('pgsql_admin')->table('billing_item_prices')->insertGetId([
        'item_id' => rollItem('plan.biz'), 'effective_from' => DB::raw("clock_timestamp() + interval '2 days'"), 'price_vnd' => 319_000,
        'apply_to' => 'renewal', 'yearly_months' => 10,
    ]);
    DB::connection('pgsql_admin')->transaction(function ($admin) use ($rise): void {
        $admin->statement('set local session_replication_role = replica');
        $admin->update("update billing_item_prices set effective_from = now() - interval '20 days' where id = ?", [$rise]);
    });

    rollRun();
    expect(rollSub($sub)->status)->toBe('past_due');
    expect(Artisan::call('billing:renew'))->toBe(0);
    expect(Artisan::call('billing:renew'))->toBe(0);

    expect(rollOwed($sub))->toBe([['open', $held, true]])
        ->and(rollSub($sub)->status)->toBe('past_due');

    // its time to pay ended long ago: the expiry sweep only marks it expired, never cancels it
    DB::connection('pgsql_admin')->transaction(function ($admin) use ($sub): void {
        $admin->statement('set local session_replication_role = replica');
        $admin->update("update billing_checkouts set created_at = created_at - interval '20 days', expires_at = expires_at - interval '20 days' where subscription_id = ? and purpose = 'renew'", [$sub]);
    });
    expect(Artisan::call('billing:expire'))->toBe(0);
    expect(Artisan::call('billing:expire'))->toBe(0);
    expect(Artisan::call('billing:renew'))->toBe(0);
    expect(rollOwed($sub))->toBe([['expired', $held, true]]);

    $order = DB::table('billing_checkouts')->where('subscription_id', $sub)->where('purpose', 'renew')->sole(['ulid', 'amount_vnd']);
    expect(app(ConfirmPayment::class)->handle($staff, $order->ulid, (int) $order->amount_vnd, 'FTROLLOWED1', now())->result)->toBe(ConfirmedPayment::APPLIED);
    $output = rollRun();
    $again = rollRun();

    // renewed from the old end, and that period is over too: past due again for the next one it owes
    $after = rollSub($sub);
    expect($output)->toContain('Renewed 1 plan(s)')
        ->and($again)->toContain('1 past due')
        ->and($after->status)->toBe('past_due')
        ->and($after->current_period_start)->toBe($first)
        ->and((bool) DB::scalar("select current_period_end = ?::timestamptz + interval '2 months' and current_period_end <= now() from subscriptions where id = ?", [$begun, $sub]))->toBeTrue()
        ->and(DB::table('audit_logs')->where('action', 'billing.subscription.past_due')->count())->toBe(2);

    expect(Artisan::call('billing:renew'))->toBe(0);
    expect(rollOwed($sub))->toBe([['paid', $held, false], ['open', $rise, true]]);

    $next = DB::table('billing_checkouts')->where('subscription_id', $sub)->where('purpose', 'renew')->where('status', 'open')->sole(['ulid', 'amount_vnd']);
    expect(app(ConfirmPayment::class)->handle($staff, $next->ulid, (int) $next->amount_vnd, 'FTROLLOWED2', now())->result)->toBe(ConfirmedPayment::APPLIED);
    rollRun();

    $done = rollSub($sub);
    expect([$done->status, $done->price_id])->toBe(['active', $rise])
        ->and((bool) DB::scalar('select current_period_end > now() from subscriptions where id = ?', [$sub]))->toBeTrue()
        ->and(DB::table('audit_logs')->where('action', 'billing.subscription.renewed')->count())->toBe(2)
        ->and(DB::table('sites')->where('id', 1)->value('plan_id'))->toBe(rollPlanOf('plan.biz'))
        ->and(DB::table('billing_attention_items')->count())->toBe(0);
});

it('opens no renewal for a past due plan while checkout is switched off, and opens it once checkout is on', function (): void {
    $sub = rollRunning();
    rollLapse($sub);
    rollRun();
    DB::table('platform_settings')->where('group_name', 'billing')->where('key', CheckoutSwitch::KEY)->delete();

    expect(Artisan::call('billing:renew'))->toBe(0)
        ->and(rollOwed($sub))->toBe([]);

    DB::table('platform_settings')->insert(['group_name' => 'billing', 'key' => CheckoutSwitch::KEY, 'value' => 'true', 'created_at' => now(), 'updated_at' => now()]);
    expect(Artisan::call('billing:renew'))->toBe(0)
        ->and(rollOwed($sub))->toBe([['open', rollPriceNow('plan.biz'), true]]);
});

it('lets staff stop a past due plan, never the customer nor going on again, dropping its owed renewal; the next roll ends it and the website goes back to its customer\'s plan, the trial', function (): void {
    $staff = rollStaff();
    $owner = blockLibraryUser(1, 'owner');
    $trial = rollPlanOf('plan.free');
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['plan_id' => $trial]);
    $sub = rollRunning();
    rollLapse($sub);
    rollRun();
    expect(Artisan::call('billing:renew'))->toBe(0);
    $owed = (string) DB::table('billing_checkouts')->where('subscription_id', $sub)->where('purpose', 'renew')->value('ulid');

    expect(rollRefusal(fn () => app(CancelSubscription::class)->atPeriodEnd($owner, ROLL_SITE)))->toBe(CheckoutRefused::PLAN_NOT_RUNNING)
        ->and(rollRefusal(fn () => app(CancelSubscription::class)->atPeriodEnd($staff, ROLL_SITE, false)))->toBe(CheckoutRefused::PLAN_PAST_DUE)
        ->and((new CheckoutRefused(CheckoutRefused::PLAN_PAST_DUE))->text())->not->toBe('billing.refusal.'.CheckoutRefused::PLAN_PAST_DUE)
        ->and((bool) rollSub($sub)->cancel_at_period_end)->toBeFalse();

    expect(app(CancelSubscription::class)->atPeriodEnd($staff, ROLL_SITE))->toBeTrue()
        ->and(DB::table('billing_checkouts')->where('ulid', $owed)->value('status'))->toBe('cancelled')
        ->and(rollRefusal(fn () => app(CancelSubscription::class)->atPeriodEnd($staff, ROLL_SITE, false)))->toBe(CheckoutRefused::PLAN_PAST_DUE)
        ->and(app(OpenRenewal::class)->handle($sub))->toBeNull();

    $output = rollRun();

    expect(rollSub($sub)->status)->toBe('cancelled')
        ->and($output)->toContain('ended')
        ->and(DB::table('sites')->where('id', 1)->value('plan_id'))->toBe($trial)
        ->and(DB::table('billing_checkouts')->where('subscription_id', $sub)->pluck('status')->all())->toBe(['cancelled'])
        ->and(DB::table('audit_logs')->where('action', 'billing.subscription.ended')->count())->toBe(1);
});

it('moves past due, telling staff to price it by hand, a committed custom plan whose commitment ends with its period', function (): void {
    $feature = (int) DB::table('billing_items as i')->where('i.kind', 'feature')
        ->whereExists(fn ($q) => $q->from('billing_item_prices as p')->whereColumn('p.item_id', 'i.id')->whereRaw('p.effective_from <= clock_timestamp()'))
        ->whereNotExists(fn ($q) => $q->from('billing_item_price_tiers as t')->join('billing_item_prices as p', 'p.id', '=', 't.price_id')->whereColumn('p.item_id', 'i.id'))
        ->orderBy('i.id')->value('i.id');
    $price = DB::table('billing_item_prices')->where('item_id', $feature)->whereRaw('effective_from <= clock_timestamp()')->orderByDesc('effective_from')->first(['id', 'price_vnd', 'tax_code', 'vat_rate_bp']);
    $sub = DB::transaction(function () use ($feature, $price): int {
        $sub = (int) DB::table('subscriptions')->insertGetId([
            'ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'site_id' => 1, 'item_id' => rollItem('plan.custom'), 'kind' => 'plan', 'quantity' => 1,
            'cycle' => 'monthly', 'price_id' => null, 'status' => 'active', 'commitment_months' => 6,
            'commitment_ends_at' => DB::raw("now() + interval '1 day'"),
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
    // the period, and the commitment with it, ended
    rollLapse($sub);
    DB::connection('pgsql_admin')->transaction(function ($admin) use ($sub): void {
        $admin->statement('set local session_replication_role = replica');
        $admin->update("update subscriptions set commitment_ends_at = now() - interval '2 minutes' where id = ?", [$sub]);
    });

    $output = rollRun();

    expect(rollSub($sub)->status)->toBe('past_due')
        ->and($output)->toContain(RenewalHeldBack::COMMITMENT_ENDED)
        ->and($output)->toContain('staff price the next period by hand')
        ->and(json_decode((string) DB::table('audit_logs')->where('action', 'billing.subscription.past_due')->value('meta'), true))
        ->toMatchArray(['renewal_held_back' => RenewalHeldBack::COMMITMENT_ENDED]);
});

it('rolls a paid period while checkout is switched off, while the renewal pass refuses to run and says so', function (): void {
    $staff = rollStaff();
    $sub = rollRunning();
    $other = rollRunning(site: 2);
    rollPaid($staff, $sub);
    rollLapse($sub);
    DB::table('platform_settings')->where('group_name', 'billing')->where('key', CheckoutSwitch::KEY)->delete();
    $reads = 0;
    DB::listen(function (QueryExecuted $query) use (&$reads): void {
        $reads += str_contains($query->sql, 'from subscriptions') ? 1 : 0;
    });

    expect(Artisan::call('billing:renew'))->toBe(0);
    $renew = Artisan::output();
    $readsByRenew = $reads;
    rollRun();

    expect($renew)->toContain('Checkout is switched off')
        ->and($readsByRenew)->toBe(0)
        ->and(DB::table('billing_checkouts')->where('subscription_id', $other)->count())->toBe(0)
        ->and(rollSub($sub)->status)->toBe('active')
        ->and(DB::table('audit_logs')->where('action', 'billing.subscription.renewed')->count())->toBe(1);
});

it('goes on with the next plan when one fails, reporting it and ending with a failure status', function (): void {
    $first = rollRunning();
    $second = rollRunning(site: 2);
    rollLapse($first);
    rollLapse($second);
    DB::listen(function (QueryExecuted $query) use ($first): void {
        if (str_contains($query->sql, "set status = 'past_due'") && ($query->bindings[0] ?? null) === $first) {
            throw new RuntimeException('a row that fails');
        }
    });

    $output = rollRun(1);

    expect(rollSub($first)->status)->toBe('active')
        ->and(rollSub($second)->status)->toBe('past_due')
        ->and($output)->toContain('the period roll failed');
});

it('goes on with the next checkout when one fails to expire, reporting it and ending with a failure status', function (): void {
    $ids = [];
    foreach ([1, 2] as $site) {
        $sub = (int) DB::table('subscriptions')->insertGetId([
            'ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'site_id' => $site, 'item_id' => rollItem('plan.biz'), 'kind' => 'plan', 'quantity' => 1,
            'cycle' => 'monthly', 'price_id' => rollPriceNow('plan.biz'), 'status' => 'pending',
        ]);
        $ids[] = (int) DB::transaction(function () use ($sub, $site): int {
            $id = DB::table('billing_checkouts')->insertGetId([
                'ulid' => (string) Str::ulid(), 'code' => 'ROLLEXP'.$site, 'tenant_id' => 1, 'site_id' => $site, 'subscription_id' => $sub,
                'purpose' => 'new', 'cycle' => 'monthly', 'net_vnd' => 299_000, 'vat_vnd' => 29_900, 'amount_vnd' => 328_900, 'pricing_version' => 1,
                'status' => 'open', 'gateway' => 'self', 'expires_at' => DB::raw("now() + interval '1 millisecond'"),
            ]);
            DB::table('billing_checkout_lines')->insert([
                'checkout_id' => $id, 'item_id' => rollItem('plan.biz'), 'price_id' => rollPriceNow('plan.biz'), 'label' => 'Website doanh nghiệp, tổ chức',
                'quantity' => 1, 'unit_price_vnd' => 299_000, 'net_vnd' => 299_000, 'tax_code' => 'vat', 'vat_rate_bp' => 1000,
            ]);

            return $id;
        });
    }
    for ($i = 0; $i < 100 && ! DB::scalar('select bool_and(expires_at < clock_timestamp()) from billing_checkouts'); $i++) {
        usleep(2_000);
    }
    DB::listen(function (QueryExecuted $query) use ($ids): void {
        if (str_contains($query->sql, "set status = 'expired'") && ($query->bindings[0] ?? null) === $ids[0]) {
            throw new RuntimeException('a row that fails');
        }
    });

    expect(Artisan::call('billing:expire'))->toBe(1);

    expect(DB::table('billing_checkouts')->whereIn('id', $ids)->orderBy('id')->pluck('status')->all())->toBe(['open', 'expired'])
        ->and(Artisan::output())->toContain("The checkout with id {$ids[0]} failed");
});
