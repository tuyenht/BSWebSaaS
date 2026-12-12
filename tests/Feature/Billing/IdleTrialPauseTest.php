<?php

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Billing\Actions\PauseIdleTrialSites;
use App\Modules\Shared\Contracts\SitePlanHolder;
use App\Modules\Tenancy\Events\PublicSiteChanged;
use App\Modules\Tenancy\Models\Plan;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

/*
 * The daily pass that pauses free-trial websites left idle (customer sign-up, decision H): only an
 * active website, not in the trash, on the free plan (its own plan, else its customer's), paying for no
 * plan, that no member has opened in its admin for trial.idle_pause_days days (its last visit, else its
 * creation) is paused; each pause is audited and the storefront told. Staff suspension is untouched.
 */

beforeEach(function (): void {
    config(['tenancy.assert' => 'strict']);
    seedTenancy(); // customer T1 (id 1) with websites A (1) and B (2)
    deleteAllPlans();
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity cascade');
    config(['trial.idle_pause_days' => 60]);
});

afterEach(function (): void {
    seedTenancy();
    deleteAllPlans();
});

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

it('never pauses a website paying for a plan, whatever plan it carries', function (): void {
    $free = idlePlan(true);
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['plan_id' => $free]);
    idleSite(1, ['last_admin_seen_at' => now()->subDays(90)]);
    idleSite(2, ['last_admin_seen_at' => now()->subDays(90)]);
    app()->instance(SitePlanHolder::class, new class implements SitePlanHolder
    {
        public function paidSiteIds(int $customerId): array
        {
            return [2];
        }

        public function paidSiteIdsBetween(int $fromSiteId, int $toSiteId): array
        {
            return $fromSiteId <= 2 && $toSiteId >= 2 ? [2] : [];
        }
    });

    expect(app(PauseIdleTrialSites::class)->handle())->toBe(1)
        ->and(idleStatuses())->toBe([1 => 'paused', 2 => 'active']);
});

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

it('is scheduled once a day', function (): void {
    $this->artisan('billing:pause-idle-trials')->expectsOutputToContain('Paused 0 idle trial website(s).')->assertSuccessful();

    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($event): bool => str_contains((string) $event->command, 'billing:pause-idle-trials'));
    expect($events)->toHaveCount(1)
        ->and($events->first()->expression)->toBe('40 2 * * *');
});
