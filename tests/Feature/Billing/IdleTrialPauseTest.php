<?php

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Billing\Actions\PauseIdleTrialSites;
use App\Modules\Shared\Contracts\PausedSiteReopener;
use App\Modules\Tenancy\Actions\ChangeCustomerPlan;
use App\Modules\Tenancy\Actions\SetSitePlan;
use App\Modules\Tenancy\Events\PublicSiteChanged;
use App\Modules\Tenancy\Models\Plan;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

/*
 * The daily pass that pauses free-trial websites left idle (customer sign-up, decision H): only an
 * active website, not in the trash, on the free plan (its own plan, else its customer's), holding no
 * running subscription of any kind, that no member has opened in its admin for trial.idle_pause_days days
 * (its last visit, else its creation) is paused; each pause is audited and the storefront told. Staff
 * suspension is untouched. The pass is off unless trial.idle_pause_enabled; --dry-run only counts. A paid
 * plan put on a paused website opens it again (audited), and a website coming onto the free plan starts
 * its idle days then.
 */

beforeEach(function (): void {
    config(['tenancy.assert' => 'strict']);
    idleReset();
    config(['trial.idle_pause_days' => 60, 'trial.idle_pause_enabled' => true]);
});

afterEach(function (): void {
    idleReset();
});

function idleReset(): void
{
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_checkouts, subscriptions, billing_discount_groups, billing_items, tenant_history, audit_logs restart identity cascade');
    seedTenancy(); // customer T1 (id 1) with websites A (1) and B (2)
    deleteAllPlans();
}

function idlePlan(bool $free): int
{
    return (int) Plan::query()->create([
        'key' => 'idle-'.strtolower((string) Str::ulid()), 'name' => $free ? 'Dùng thử' : 'Doanh nghiệp',
        'is_active' => true, 'sort_order' => 1, 'is_free' => $free,
    ])->getKey();
}

/** Website $site's row, written on the privileged connection. */
function idleSite(int $site, array $values): void
{
    DB::connection('pgsql_admin')->table('sites')->where('id', $site)->update($values);
}

/** @return array<int, string> site id => status */
function idleStatuses(): array
{
    return DB::connection('pgsql_admin')->table('sites')->orderBy('id')->pluck('status', 'id')->all();
}

it('pauses a trial website no member has opened for the set number of days, audited, and tells the storefront', function (): void {
    Event::fake([PublicSiteChanged::class]);
    $free = idlePlan(true);
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['plan_id' => $free]);
    idleSite(1, ['last_admin_seen_at' => now()->subDays(61)]);
    idleSite(2, ['last_admin_seen_at' => now()->subDays(59)]);

    expect(app(PauseIdleTrialSites::class)->handle())->toBe(1)
        ->and(idleStatuses())->toBe([1 => 'paused', 2 => 'active']);

    $row = AuditLog::query()->sole();
    expect($row->action)->toBe('billing.site.paused_idle')
        ->and($row->site_id)->toBe(1)
        ->and($row->actor_id)->toBeNull()
        ->and($row->meta['days'])->toBe(60);
    Event::assertDispatched(PublicSiteChanged::class, fn (PublicSiteChanged $e): bool => $e->siteId === 1);
    Event::assertDispatchedTimes(PublicSiteChanged::class, 1);

    // a second run finds nothing more
    expect(app(PauseIdleTrialSites::class)->handle())->toBe(0)
        ->and(AuditLog::query()->count())->toBe(1);
});

it('counts from the website\'s creation while no member has ever opened its admin', function (): void {
    $free = idlePlan(true);
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['plan_id' => $free]);
    idleSite(1, ['created_at' => now()->subDays(70), 'last_admin_seen_at' => null]);
    idleSite(2, ['created_at' => now()->subDays(10), 'last_admin_seen_at' => null]);

    expect(app(PauseIdleTrialSites::class)->handle())->toBe(1)
        ->and(idleStatuses())->toBe([1 => 'paused', 2 => 'active']);
});

it('reads the number of days from trial.idle_pause_days', function (): void {
    $free = idlePlan(true);
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['plan_id' => $free]);
    idleSite(1, ['last_admin_seen_at' => now()->subDays(20)]);
    idleSite(2, ['last_admin_seen_at' => now()->subDays(5)]);

    expect(config('trial.idle_pause_days'))->toBe(60)
        ->and(app(PauseIdleTrialSites::class)->handle())->toBe(0);

    config(['trial.idle_pause_days' => 14]);
    expect(app(PauseIdleTrialSites::class)->handle())->toBe(1)
        ->and(idleStatuses())->toBe([1 => 'paused', 2 => 'active']);
});

it('never pauses a website on a paid plan, its own or its customer\'s', function (): void {
    $free = idlePlan(true);
    $paid = idlePlan(false);
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['plan_id' => $paid]);
    idleSite(1, ['last_admin_seen_at' => now()->subDays(400)]); // the customer's paid plan
    idleSite(2, ['last_admin_seen_at' => now()->subDays(400)]);
    DB::connection('pgsql_admin')->statement('update sites set plan_id = ? where id = 2', [$paid]);

    expect(app(PauseIdleTrialSites::class)->handle())->toBe(0)
        ->and(idleStatuses())->toBe([1 => 'active', 2 => 'active']);

    // the website's own plan wins over its customer's: a free customer, a website on a paid plan
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['plan_id' => $free]);
    expect(app(PauseIdleTrialSites::class)->handle())->toBe(1)
        ->and(idleStatuses())->toBe([1 => 'paused', 2 => 'active'])
        ->and(AuditLog::query()->pluck('site_id')->all())->toBe([1]);
});

/**
 * A subscription of website $site to a new monthly item of $kind (a plan item on a paid plan, or a
 * service), in $status; a running one has its period.
 */
function idleSubscription(int $site, string $kind, string $status): void
{
    $item = (int) DB::table('billing_items')->insertGetId([
        'code' => $kind.'.idle'.Str::lower(Str::random(6)), 'kind' => $kind, 'recurrence' => 'monthly', 'scope' => 'site',
        ...($kind === 'plan' ? ['plan_id' => idlePlan(false)] : []),
    ]);
    $price = (int) DB::connection('pgsql_admin')->table('billing_item_prices')->insertGetId([
        'item_id' => $item, 'effective_from' => DB::raw("clock_timestamp() - interval '1 day'"), 'price_vnd' => 100_000, 'apply_to' => 'renewal',
    ]);
    $running = in_array($status, ['active', 'past_due', 'cancelled', 'expired'], true);
    DB::table('subscriptions')->insert([
        'ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'site_id' => $site, 'item_id' => $item, 'kind' => $kind, 'quantity' => 1,
        'cycle' => 'monthly', 'price_id' => $price, 'status' => $status,
        'current_period_start' => $running ? now()->subDays(10) : null, 'current_period_end' => $running ? now()->addDays(20) : null,
    ]);
}

it('never pauses a website holding a running subscription of any kind, even on the free plan', function (string $kind, string $status, bool $kept): void {
    $free = idlePlan(true);
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['plan_id' => $free]);
    idleSite(1, ['last_admin_seen_at' => now()->subDays(90)]);
    idleSite(2, ['last_admin_seen_at' => now()->subDays(90)]);
    idleSubscription(2, $kind, $status);

    expect(app(PauseIdleTrialSites::class)->handle())->toBe($kept ? 1 : 2)
        ->and(idleStatuses())->toBe([1 => 'paused', 2 => $kept ? 'active' : 'paused']);
})->with([
    'a plan, paid' => ['plan', 'active', true],
    'a plan, past due' => ['plan', 'past_due', true],
    'a service, paid' => ['service', 'active', true],
    'a service, past due' => ['service', 'past_due', true],
    'a plan waiting for its first payment' => ['plan', 'pending', false],
    'a service that ended' => ['service', 'expired', false],
]);

it('leaves a website staff suspended, one being set up, one closed and one in the trash as they are', function (string $status, bool $trashed): void {
    $free = idlePlan(true);
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['plan_id' => $free]);
    idleSite(1, ['status' => $status, 'last_admin_seen_at' => now()->subDays(90), 'deleted_at' => $trashed ? now() : null]);
    idleSite(2, ['last_admin_seen_at' => now()]);

    expect(app(PauseIdleTrialSites::class)->handle())->toBe(0)
        ->and(idleStatuses())->toBe([1 => $status, 2 => 'active'])
        ->and(AuditLog::query()->count())->toBe(0);
})->with([
    'suspended' => ['suspended', false],
    'provisioning' => ['provisioning', false],
    'archived' => ['archived', false],
    'trashed' => ['active', true],
]);

it('walks every website batch by batch', function (): void {
    $free = idlePlan(true);
    $admin = DB::connection('pgsql_admin');
    $admin->table('tenants')->where('id', 1)->update(['plan_id' => $free]);
    $extra = PauseIdleTrialSites::BATCH + 1;
    $admin->statement(
        "insert into sites (ulid, tenant_id, name, status, created_at, updated_at)
         select 'IDLE' || lpad(g::text, 22, '0'), 1, 'S' || g, 'active', now() - interval '90 days', now()
         from generate_series(1, ?) g",
        [$extra],
    );
    idleSite(2, ['last_admin_seen_at' => now()]);
    idleSite(1, ['last_admin_seen_at' => now()->subDays(90)]);

    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        if (str_contains($query->sql, 'limit ?')) {
            $queries[] = $query->sql;
        }
    });
    expect(app(PauseIdleTrialSites::class)->handle())->toBe($extra + 1)
        ->and($admin->table('sites')->where('status', 'paused')->count())->toBe($extra + 1)
        ->and($admin->table('sites')->where('id', 2)->value('status'))->toBe('active')
        ->and(AuditLog::query()->count())->toBe($extra + 1)
        ->and(count($queries))->toBe(2); // two batches, keyset: no OFFSET, no COUNT
    expect(implode("\n", $queries))->not->toContain('offset')->not->toContain('count(');
});

it('pauses nothing while the switch is off, the scheduled command included', function (): void {
    $free = idlePlan(true);
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['plan_id' => $free]);
    idleSite(1, ['last_admin_seen_at' => now()->subDays(90)]);
    config(['trial.idle_pause_enabled' => false]);

    expect(app(PauseIdleTrialSites::class)->handle())->toBe(0);
    $this->artisan('billing:pause-idle-trials')->expectsOutputToContain('is off (TRIAL_IDLE_PAUSE_ENABLED)')->assertSuccessful();

    expect(idleStatuses())->toBe([1 => 'active', 2 => 'active'])
        ->and(AuditLog::query()->count())->toBe(0);
});

it('counts in a dry run what a run would pause, changing nothing, whether the switch is on or not', function (bool $on): void {
    $free = idlePlan(true);
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['plan_id' => $free]);
    idleSite(1, ['last_admin_seen_at' => now()->subDays(90)]);
    idleSite(2, ['last_admin_seen_at' => now()->subDays(90)]);
    idleSubscription(2, 'service', 'active');
    config(['trial.idle_pause_enabled' => $on]);

    expect(app(PauseIdleTrialSites::class)->count())->toBe(1);
    $this->artisan('billing:pause-idle-trials', ['--dry-run' => true])
        ->expectsOutputToContain('Dry run: 1 idle trial website(s) would be paused now (pausing is '.($on ? 'on' : 'off').').')
        ->assertSuccessful();

    expect(idleStatuses())->toBe([1 => 'active', 2 => 'active'])
        ->and(AuditLog::query()->count())->toBe(0);
})->with(['switch on' => true, 'switch off' => false]);

it('ships with the switch off', function (): void {
    expect((require config_path('trial.php'))['idle_pause_enabled'])->toBeFalse();
});

// ── a paid plan and the pause, whichever comes first ───────────────────────────────────────────

it('opens a paused website again when a paid plan is put on it, audited, and keeps a trial paused', function (): void {
    Event::fake([PublicSiteChanged::class]);
    $free = idlePlan(true);
    $paid = idlePlan(false);
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['plan_id' => $free]);
    idleSite(1, ['status' => 'paused']);
    idleSite(2, ['status' => 'paused']);

    // the payment waited for the website row while the pause held it, then commits a paid plan
    app(SetSitePlan::class)->handle(1, $paid, 'Khách thanh toán gói website');
    // another free plan is still the trial
    app(SetSitePlan::class)->handle(2, idlePlan(true), 'Đổi gói dùng thử');

    expect(idleStatuses())->toBe([1 => 'active', 2 => 'paused']);
    $row = AuditLog::query()->sole();
    expect($row->action)->toBe('billing.site.reopened_paid')
        ->and($row->site_id)->toBe(1);
    Event::assertDispatched(PublicSiteChanged::class, fn (PublicSiteChanged $e): bool => $e->siteId === 1);
});

it('reopens only a paused website that is off the free plan, whoever asks', function (): void {
    $free = idlePlan(true);
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['plan_id' => $free]);
    idleSite(1, ['status' => 'paused']);
    idleSite(2, ['status' => 'paused']);
    DB::connection('pgsql_admin')->statement('update sites set plan_id = ? where id = 2', [idlePlan(false)]);

    expect(app(PausedSiteReopener::class)->reopenSite(1))->toBeFalse()
        ->and(app(PausedSiteReopener::class)->reopenCustomerSites(1))->toBe(1)
        ->and(idleStatuses())->toBe([1 => 'paused', 2 => 'active'])
        ->and(AuditLog::query()->pluck('site_id')->all())->toBe([2]);
});

it('leaves a website suspended by staff suspended when a paid plan is put on it', function (): void {
    $free = idlePlan(true);
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['plan_id' => $free]);
    idleSite(1, ['status' => 'suspended']);

    app(SetSitePlan::class)->handle(1, idlePlan(false), 'Khách thanh toán gói website');

    expect(idleStatuses()[1])->toBe('suspended')
        ->and(AuditLog::query()->count())->toBe(0);
});

it('never pauses a website whose payment came first', function (): void {
    $free = idlePlan(true);
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['plan_id' => $free]);
    idleSite(1, ['last_admin_seen_at' => now()->subDays(90)]);
    idleSite(2, ['last_admin_seen_at' => now()]);
    idleSubscription(1, 'plan', 'active');
    app(SetSitePlan::class)->handle(1, idlePlan(false), 'Khách thanh toán gói website');

    expect(app(PauseIdleTrialSites::class)->handle())->toBe(0)
        ->and(idleStatuses())->toBe([1 => 'active', 2 => 'active']);
});

it('opens a customer\'s paused websites again when staff move the customer to a paid plan, not to another free one', function (): void {
    $free = idlePlan(true);
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['plan_id' => $free]);
    DB::connection('pgsql_admin')->table('sites')->update(['plan_id' => $free]);
    idleSite(1, ['status' => 'paused']);
    idleSite(2, ['status' => 'suspended']);
    $customer = Tenant::query()->findOrFail(1);

    app(ChangeCustomerPlan::class)->handle($customer, Plan::query()->findOrFail(idlePlan(true)), 'Đổi gói dùng thử');
    expect(idleStatuses())->toBe([1 => 'paused', 2 => 'suspended']);

    app(ChangeCustomerPlan::class)->handle($customer, Plan::query()->findOrFail(idlePlan(false)), 'Khách mua gói');
    expect(idleStatuses())->toBe([1 => 'active', 2 => 'suspended'])
        ->and(AuditLog::query()->pluck('action', 'site_id')->all())->toBe([1 => 'billing.site.reopened_paid']);
});

// ── back on the free plan: the idle days start then ──────────────────────────────────────────

it('starts the idle days of a website that stops paying when it goes back to the free plan', function (): void {
    $free = idlePlan(true);
    $paid = idlePlan(false);
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['plan_id' => $free]);
    idleSite(1, ['last_admin_seen_at' => now()->subDays(200)]);
    idleSite(2, ['last_admin_seen_at' => now()->subDays(200)]);
    DB::connection('pgsql_admin')->statement('update sites set plan_id = ? where id = 1', [$paid]);
    DB::connection('pgsql_admin')->statement('update sites set plan_id = ? where id = 2', [$free]);

    // its paid plan ended: back on its customer's plan, the free one
    app(SetSitePlan::class)->backToCustomer(1, 'Gói website dừng ở cuối kỳ');

    $seen = DB::connection('pgsql_admin')->table('sites')->orderBy('id')->pluck('last_admin_seen_at', 'id')->all();
    expect($seen[1])->not->toBeNull()
        ->and(now()->diffInMinutes((string) $seen[1], true))->toBeLessThan(5)
        ->and(now()->diffInDays($seen[2], true))->toBeGreaterThan(199);

    // the next night: the one long on the trial is paused, the one just back is not
    expect(app(PauseIdleTrialSites::class)->handle())->toBe(1)
        ->and(idleStatuses())->toBe([1 => 'active', 2 => 'paused']);
});

it('moves a website back to a customer with no plan without a deprecation', function (): void {
    $paid = idlePlan(false);
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['plan_id' => null]);
    DB::connection('pgsql_admin')->statement('update sites set plan_id = ? where id = 1', [$paid]);

    $raised = [];
    set_error_handler(static function (int $level, string $message) use (&$raised): bool {
        $raised[] = $message;

        return true;
    }, E_DEPRECATED | E_USER_DEPRECATED);
    try {
        app(SetSitePlan::class)->backToCustomer(1, 'Gói website dừng ở cuối kỳ');
    } finally {
        restore_error_handler();
    }

    expect($raised)->toBe([])
        ->and(DB::connection('pgsql_admin')->table('sites')->where('id', 1)->value('plan_id'))->toBeNull();
});

it('starts the idle days of the websites coming onto the free plan when staff move the customer there', function (): void {
    $free = idlePlan(true);
    $paid = idlePlan(false);
    $admin = DB::connection('pgsql_admin');
    $admin->table('tenants')->where('id', 1)->update(['plan_id' => $paid]);
    $admin->table('sites')->update(['plan_id' => $paid, 'last_admin_seen_at' => now()->subDays(200)]);

    app(ChangeCustomerPlan::class)->handle(Tenant::query()->findOrFail(1), Plan::query()->findOrFail($free), 'Hết hạn gói');

    expect(app(PauseIdleTrialSites::class)->handle())->toBe(0)
        ->and(idleStatuses())->toBe([1 => 'active', 2 => 'active']);

    // staying on a free plan keeps counting: another free plan starts nothing
    $admin->table('sites')->update(['last_admin_seen_at' => now()->subDays(200)]);
    app(ChangeCustomerPlan::class)->handle(Tenant::query()->findOrFail(1), Plan::query()->findOrFail(idlePlan(true)), 'Đổi gói dùng thử');
    expect(app(PauseIdleTrialSites::class)->handle())->toBe(2);
});

it('is scheduled once a day', function (): void {
    $this->artisan('billing:pause-idle-trials')->expectsOutputToContain('Paused 0 idle trial website(s).')->assertSuccessful();

    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($event): bool => str_contains((string) $event->command, 'billing:pause-idle-trials'));
    expect($events)->toHaveCount(1)
        ->and($events->first()->expression)->toBe('40 2 * * *');
});
