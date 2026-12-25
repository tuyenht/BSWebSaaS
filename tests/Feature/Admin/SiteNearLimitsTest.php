<?php

use App\Modules\Admin\Models\SiteNearLimit;
use App\Modules\Admin\Support\PlatformSettings;
use App\Modules\Admin\Support\Sites\SiteFeatureRows;
use App\Modules\Media\Support\MediaStorage;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Models\SiteFeature;
use App\Modules\Tenancy\Registry\FeatureRegistry;
use App\Modules\Tenancy\Services\SiteCounters;
use App\Modules\Tenancy\Support\SiteTurns;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/*
 * The limits a website has used 80 % or more of (site_near_limits), found every night by
 * sites:measure-limits with the figures of the «Tính năng» tab, and read across websites only through the
 * database function sites_near_limit().
 */

beforeEach(function (): void {
    DB::connection('pgsql_admin')->table('platform_settings')->where('group_name', 'site_limits')->delete();
    seedTenancy(); // customer T1 with the open websites A (1) and B (2), one language each
    deleteAllPlans();
    $admin = DB::connection('pgsql_admin');
    $this->plan = (int) $admin->table('plans')->insertGetId(['key' => 'near', 'name' => 'Near', 'is_active' => true, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]);
    foreach (['locales.max' => 5, 'custom_domains.max' => 5, 'media.storage_mb' => 1000] as $key => $value) {
        $admin->table('plan_features')->insert(['plan_id' => $this->plan, 'feature_key' => $key, 'value' => json_encode($value)]);
    }
    $admin->table('tenants')->where('id', 1)->update(['plan_id' => $this->plan]);
});

afterEach(function (): void {
    // the time of measuring outlives the tables a later file empties
    DB::connection('pgsql_admin')->table('platform_settings')->where('group_name', 'site_limits')->delete();
});

/** The website now stores $megabytes. */
function nearStore(int $site, float $megabytes): void
{
    app(Tenancy::class)->enter($site, function () use ($megabytes): void {
        $counters = app(SiteCounters::class);
        $counters->add(MediaStorage::BYTES, (int) round($megabytes * 1048576) - $counters->read([MediaStorage::BYTES])['values'][MediaStorage::BYTES]);
    });
}

/** The website's own value for a limit. */
function nearOwn(int $site, string $key, int $value): void
{
    app(Tenancy::class)->enter($site, fn () => SiteFeature::query()->updateOrCreate(['feature_key' => $key], ['value' => $value]));
}

/** @param list<string> $locales languages the website has besides its own */
function nearLocales(int $site, array $locales): void
{
    foreach ($locales as $locale) {
        DB::connection('pgsql_admin')->table('site_locales')->insert(['site_id' => $site, 'locale' => $locale, 'is_default' => false, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    }
}

/** The time of measuring the platform keeps. */
function nearMeasuredAt(): ?string
{
    return app(PlatformSettings::class)->get('site_limits', 'measured')['at'] ?? null;
}

function nearMeasure(): void
{
    test()->artisan('sites:measure-limits')->assertSuccessful();
}

/** @return array<int, array<string, array{0: int, 1: int}>> website → limit → used and limit, every website's rows */
function nearRows(): array
{
    $out = [];
    foreach (DB::connection('pgsql_admin')->table('site_near_limits')->orderBy('site_id')->orderBy('feature_key')->get() as $row) {
        $out[$row->site_id][$row->feature_key] = [$row->used, $row->limit_value];
    }

    return $out;
}

/** @return list<array{0: int, 1: string, 2: int, 3: int, 4: int}> what the function answers app_user */
function nearAsked(int $most = 20): array
{
    return array_map(fn (object $row): array => [$row->site_id, $row->feature_key, $row->used, $row->limit_value, $row->total],
        DB::select('select * from public.sites_near_limit(?::integer)', [$most]));
}

/** Rows as a measuring left them. */
function nearPlant(int $site, string $key, int $used, int $limit): void
{
    DB::connection('pgsql_admin')->table('site_near_limits')->insert(['site_id' => $site, 'feature_key' => $key, 'used' => $used, 'limit_value' => $limit]);
}

function nearState(Closure $statement): string
{
    try {
        DB::transaction($statement);
    } catch (QueryException $e) {
        return (string) $e->getCode();
    }

    return 'ok';
}

it('keeps a limit from exactly 80 % of it, and nothing under', function (): void {
    nearStore(1, 800);
    nearStore(2, 799);

    nearMeasure();

    expect(nearRows())->toBe([1 => ['media.storage_mb' => [800, 1000]]]);
});

it('forgets a limit once the website is under 80 % again, or once the limit was raised', function (): void {
    nearStore(1, 950);
    nearStore(2, 950);
    nearMeasure();
    expect(nearRows())->toHaveKeys([1, 2]);

    nearStore(1, 300);
    nearOwn(2, 'media.storage_mb', 5000);
    nearMeasure();

    expect(nearRows())->toBe([]);
});

it('keeps the new figures of a limit still near, and the other limits of the website apart', function (): void {
    nearStore(1, 900);
    nearLocales(1, ['en']);
    nearOwn(1, 'locales.max', 2);
    nearMeasure();
    expect(nearRows())->toBe([1 => ['locales.max' => [2, 2], 'media.storage_mb' => [900, 1000]]]);

    nearStore(1, 1200);
    nearOwn(1, 'locales.max', 3);
    nearMeasure();

    expect(nearRows())->toBe([1 => ['media.storage_mb' => [1200, 1000]]]);
});

it('leaves out the one language and the one domain name of a plan that gives one of each', function (): void {
    nearOwn(1, 'locales.max', 1);
    nearOwn(1, 'custom_domains.max', 1);
    DB::connection('pgsql_admin')->table('domains')->insert(['site_id' => 1, 'hostname' => 'mot.vn', 'kind' => 'custom', 'is_primary' => false, 'created_at' => now(), 'updated_at' => now()]);
    nearMeasure();
    expect(nearRows())->toBe([]);

    // a second language, more than the plan gives, is kept
    nearLocales(1, ['en']);
    nearMeasure();
    expect(nearRows())->toBe([1 => ['locales.max' => [2, 1]]]);
});

it('leaves out a limit of 0 and one as wide as a limit goes', function (): void {
    nearStore(1, 900);
    nearStore(2, 900);
    nearMeasure();
    expect(nearRows())->toHaveKeys([1, 2]);

    nearOwn(1, 'media.storage_mb', 0);
    nearOwn(2, 'media.storage_mb', FeatureRegistry::LIMIT_MAX);
    nearStore(2, FeatureRegistry::LIMIT_MAX);
    nearMeasure();

    expect(nearRows())->toBe([]);
});

it('drops the rows of a website that is no longer open, and measures it again once it is', function (array $closed): void {
    nearStore(1, 900);
    nearStore(2, 900);
    nearMeasure();
    $site = fn () => DB::connection('pgsql_admin')->table('sites')->where('id', 1);
    $site()->update($closed);
    nearMeasure();
    expect(array_keys(nearRows()))->toBe([2]);

    $site()->update(['status' => 'active', 'deleted_at' => null]);
    nearMeasure();
    expect(array_keys(nearRows()))->toBe([1, 2]);
})->with([
    'in the Trash' => [['deleted_at' => '2026-01-01 00:00:00+00']],
    'suspended' => [['status' => 'suspended']],
    'archived' => [['status' => 'archived']],
    'paused' => [['status' => 'paused']],
    'being made' => [['status' => 'provisioning']],
]);

it('goes on with the other websites when one fails, keeps what that one had, and says so', function (): void {
    nearStore(1, 900);
    nearMeasure();
    nearStore(1, 950);
    nearStore(2, 850);
    $broken = [950]; // the uses that cannot be written: a website each
    DB::listen(function (QueryExecuted $query) use (&$broken): void {
        if (str_contains($query->sql, 'insert into "site_near_limits"') && array_intersect($broken, $query->bindings) !== []) {
            throw new RuntimeException('disk full');
        }
    });

    $at = nearMeasuredAt();
    $this->travel(1)->days();
    $this->artisan('sites:measure-limits')->expectsOutputToContain('Failed on 1 site(s)')->assertFailed();
    // the others were measured: the time moves on
    expect($at)->not->toBeNull()->and(nearMeasuredAt())->not->toBe($at);
    expect(nearRows())->toBe([1 => ['media.storage_mb' => [900, 1000]], 2 => ['media.storage_mb' => [850, 1000]]]);

    // no website measured at all: the time stays
    $broken = [950, 850];
    $at = nearMeasuredAt();
    $this->travel(1)->days();
    $this->artisan('sites:measure-limits')->assertFailed();
    expect(nearMeasuredAt())->toBe($at);
    // a website in the Trash is passed over, not measured: it does not move the time either
    $trash = fn (?string $when) => DB::connection('pgsql_admin')->table('sites')->where('id', 2)->update(['deleted_at' => $when]);
    $trash('2026-01-01 00:00:00+00');
    $broken = [950];
    $this->artisan('sites:measure-limits')->assertFailed();
    expect(nearMeasuredAt())->toBe($at);
    $trash(null);

    // a first measuring with a failure gives no time: the one that failed was never looked at
    DB::connection('pgsql_admin')->table('platform_settings')->where('group_name', 'site_limits')->delete();
    $this->artisan('sites:measure-limits')->assertFailed();
    expect(nearMeasuredAt())->toBeNull();

    $broken = [];
    nearMeasure();
    expect(nearRows()[1])->toBe(['media.storage_mb' => [950, 1000]])->and(nearMeasuredAt())->not->toBe($at);
});

it('moves the time when no website is open', function (): void {
    nearMeasure();
    $at = nearMeasuredAt();
    DB::connection('pgsql_admin')->table('sites')->update(['deleted_at' => '2026-01-01 00:00:00+00']);

    $this->travel(1)->days();
    $this->artisan('sites:measure-limits')->expectsOutputToContain('Measured 0 site(s)')->assertSuccessful();
    expect($at)->not->toBeNull()->and(nearMeasuredAt())->not->toBe($at);
});

it('changes nothing but the time of measuring on a second run', function (): void {
    nearStore(1, 900);
    nearStore(2, 1100);
    $rows = fn (): array => DB::connection('pgsql_admin')->table('site_near_limits')->orderBy('id')->get(['id', 'site_id', 'feature_key', 'used', 'limit_value'])->all();
    $time = fn (): string => DB::connection('pgsql_admin')->table('site_near_limits')->min('measured_at');
    nearMeasure();
    $before = $rows();
    $at = $time();

    $this->travel(1)->days();
    nearMeasure();

    expect($before)->toHaveCount(2)->and($rows())->toEqual($before)->and($time())->toBeGreaterThan($at);
});

it('counts and limits as the «Tính năng» tab does: added languages, a name with its www., the website\'s own values', function (): void {
    $admin = DB::connection('pgsql_admin');
    foreach (['en', 'ja', 'zh'] as $locale) {
        $admin->table('site_locales')->insert(['site_id' => 1, 'locale' => $locale, 'is_default' => false, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    }
    foreach (['locales.max' => 3, 'locales.extra' => 1, 'locales.gift' => 1, 'custom_domains.max' => 2] as $key => $value) {
        nearOwn(1, $key, $value);
    }
    foreach (['mot.example', 'www.mot.example', 'hai.example'] as $host) {
        $admin->table('domains')->insert(['site_id' => 1, 'hostname' => $host, 'kind' => 'custom', 'is_primary' => false, 'created_at' => now(), 'updated_at' => now()]);
    }
    nearStore(1, 1234.4);
    // website B carries a plan of its own, not its customer's
    $own = (int) $admin->table('plans')->insertGetId(['key' => 'own', 'name' => 'Own', 'is_active' => true, 'sort_order' => 1, 'created_at' => now(), 'updated_at' => now()]);
    $admin->table('plan_features')->insert(['plan_id' => $own, 'feature_key' => 'media.storage_mb', 'value' => json_encode(200)]);
    $admin->table('plan_features')->insert(['plan_id' => $own, 'feature_key' => 'locales.max', 'value' => json_encode(4)]);
    $admin->table('sites')->where('id', 2)->update(['plan_id' => $own]);
    nearStore(2, 170);

    nearMeasure();

    expect(nearRows())->toBe([
        1 => ['custom_domains.max' => [2, 2], 'locales.max' => [4, 5], 'media.storage_mb' => [1234, 1000]],
        2 => ['media.storage_mb' => [170, 200]],
    ]);
    foreach (nearRows() as $siteId => $near) {
        $site = Site::query()->findOrFail($siteId);
        $tab = collect(app(SiteFeatureRows::class)->rows($site, $site->plan_id ?? $this->plan, $this->plan))->keyBy('key');
        foreach ($near as $key => [$used, $limit]) {
            expect($tab[$key]['used'])->toBe($used)->and((int) $tab[$key]['value'] + $tab[$key]['extra'] + $tab[$key]['gift'])->toBe($limit);
        }
    }
});

it('measures by the plan the «Tính năng» tab reads', function (Closure $state, ?int $megabytes, array $expected): void {
    $admin = DB::connection('pgsql_admin');
    $state($admin, $this->plan);
    nearStore(1, $megabytes);
    nearLocales(1, ['en']);

    nearMeasure();

    expect(nearRows())->toBe([1 => $expected]);
    $site = Site::query()->findOrFail(1);
    $planId = $admin->table('tenants')->where('id', 1)->value('plan_id');
    $tab = collect(app(SiteFeatureRows::class)->rows($site, $planId, $planId))->keyBy('key');
    foreach ($expected as $key => [$used, $limit]) {
        expect($tab[$key]['used'])->toBe($used)->and((int) $tab[$key]['value'] + $tab[$key]['extra'] + $tab[$key]['gift'])->toBe($limit);
    }
})->with([
    'a customer in the Trash, the website still open' => [
        fn ($admin) => $admin->table('tenants')->where('id', 1)->update(['deleted_at' => now()]),
        900, ['media.storage_mb' => [900, 1000]],
    ],
    'an archived plan' => [
        fn ($admin, int $plan) => $admin->table('plans')->where('id', $plan)->update(['is_active' => false]),
        900, ['media.storage_mb' => [900, 1000]],
    ],
    // the defaults: 500 MB and one language
    'no plan at all' => [
        fn ($admin) => $admin->table('tenants')->where('id', 1)->update(['plan_id' => null]),
        450, ['locales.max' => [2, 1], 'media.storage_mb' => [450, 500]],
    ],
]);

it('stops on time and goes on with the next website the next run', function (): void {
    Cache::forget(SiteTurns::cursorKey('sites:measure-limits'));
    nearStore(1, 900);
    nearStore(2, 900);
    // the clock moves two minutes each time a website's context is entered
    DB::listen(function (QueryExecuted $query): void {
        if (str_contains($query->sql, 'set_config')) {
            $this->travel(2)->minutes();
        }
    });

    $this->artisan('sites:measure-limits', ['--minutes' => '1'])->expectsOutputToContain('Time was up')->assertSuccessful();
    expect(array_keys(nearRows()))->toBe([1])
        ->and(Cache::get(SiteTurns::cursorKey('sites:measure-limits')))->toEqual(1)
        // the first measuring is not over: no time yet
        ->and(nearMeasuredAt())->toBeNull();

    $this->artisan('sites:measure-limits', ['--minutes' => '1'])->assertSuccessful();
    expect(array_keys(nearRows()))->toBe([1, 2])
        ->and(Cache::get(SiteTurns::cursorKey('sites:measure-limits')))->toEqual(2);

    // once the time is kept, a run cut short moves it on too
    app(PlatformSettings::class)->put('site_limits', 'measured', ['at' => '2026-01-01T00:00:00+00:00']);
    $this->artisan('sites:measure-limits', ['--minutes' => '1'])->expectsOutputToContain('Time was up')->assertSuccessful();
    expect(nearMeasuredAt())->not->toBe('2026-01-01T00:00:00+00:00');

    // cut short after a closed website alone: nothing was measured, the time stays
    app(PlatformSettings::class)->put('site_limits', 'measured', ['at' => '2026-01-01T00:00:00+00:00']);
    Cache::forget(SiteTurns::cursorKey('sites:measure-limits'));
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['deleted_at' => '2026-01-01 00:00:00+00']);
    $this->artisan('sites:measure-limits', ['--minutes' => '1'])->expectsOutputToContain('Time was up')->assertSuccessful();
    expect(nearMeasuredAt())->toBe('2026-01-01T00:00:00+00:00');
});

it('costs the same few statements for every website', function (): void {
    $run = function (): int {
        $this->travel(1)->minutes(); // a time of measuring that is the same second is not written again
        $n = 0;
        $on = true;
        DB::listen(function () use (&$n, &$on): void {
            $n += $on ? 1 : 0;
        });
        nearMeasure();
        $on = false;

        return $n;
    };
    nearStore(1, 900);
    nearStore(2, 900);
    nearMeasure(); // the first time ever writes the time of measuring anew
    $two = $run();
    for ($i = 1; $i <= 5; $i++) {
        $id = (int) DB::connection('pgsql_admin')->table('sites')->insertGetId(['ulid' => sprintf('NL%024d', $i), 'tenant_id' => 1, 'code' => sprintf('zw%04d', $i), 'name' => 'Site '.$i, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        nearStore($id, 900);
    }
    $seven = $run();

    expect(($seven - $two) % 5)->toBe(0)->and(intdiv($seven - $two, 5))->toBeLessThanOrEqual(12)
        ->and(nearRows())->toHaveCount(7);
});

it('runs at night, clear of the backups and the morning jobs', function (): void {
    $event = collect(app(Schedule::class)->events())->sole(fn (Event $event): bool => str_contains((string) $event->command, 'sites:measure-limits'));

    // 05:40 in Vietnam, over by 06:40
    expect($event->expression)->toBe('40 22 * * *')->and($event->timezone)->toBe('UTC')
        ->and((string) $event->command)->toContain('--minutes=60')->and($event->withoutOverlapping)->toBeTrue();
    $this->artisan('sites:measure-limits', ['--minutes' => '0'])->assertExitCode(2);
});

it('shows a website its own rows only, and none without a website', function (): void {
    nearPlant(1, 'media.storage_mb', 900, 1000);
    nearPlant(2, 'locales.max', 5, 5);
    $tenancy = app(Tenancy::class);

    expect(DB::table('site_near_limits')->count())->toBe(0)
        ->and(SiteNearLimit::query()->count())->toBe(0)
        ->and($tenancy->enter(1, fn (): array => DB::table('site_near_limits')->pluck('feature_key')->all()))->toBe(['media.storage_mb'])
        ->and($tenancy->enter(2, fn (): array => SiteNearLimit::query()->pluck('feature_key')->all()))->toBe(['locales.max'])
        // no write for another website, nor without one
        ->and(nearState(fn () => $tenancy->enter(1, fn () => DB::table('site_near_limits')->insert(['site_id' => 2, 'feature_key' => 'x', 'used' => 1, 'limit_value' => 1]))))->toBe('42501')
        ->and(nearState(fn () => DB::table('site_near_limits')->insert(['site_id' => 1, 'feature_key' => 'x', 'used' => 1, 'limit_value' => 1])))->toBe('42501')
        ->and($tenancy->enter(1, fn (): int => DB::table('site_near_limits')->where('site_id', 2)->delete()))->toBe(0)
        ->and(nearRows())->toHaveKeys([1, 2]);
});

it('refuses a use under 0, a limit of 0 and the same limit twice, and goes with its website', function (): void {
    $row = fn (array $with): string => nearState(fn () => app(Tenancy::class)->enter(1, fn () => DB::table('site_near_limits')->insert(['site_id' => 1, 'feature_key' => 'locales.max', 'used' => 1, 'limit_value' => 1, ...$with])));

    expect($row(['used' => -1]))->toBe('23514')->and($row(['limit_value' => 0]))->toBe('23514')
        ->and($row([]))->toBe('ok')->and($row([]))->toBe('23505');

    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->delete();
    expect(nearRows())->toBe([]);
});

it('answers the most used websites first, each once with its most used limit, and how many there are', function (): void {
    $admin = DB::connection('pgsql_admin');
    foreach ([3, 4] as $id) {
        $admin->table('sites')->insert(['id' => $id, 'ulid' => sprintf('NL%024d', $id), 'tenant_id' => 1, 'code' => 'zw000'.$id, 'name' => 'S'.$id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    }
    nearPlant(1, 'media.storage_mb', 850, 1000);
    nearPlant(1, 'locales.max', 9, 10);
    nearPlant(2, 'media.storage_mb', 1300, 1000);
    // two websites alike keep their order; two limits alike: the one the tab lists first
    nearPlant(4, 'locales.max', 5, 5);
    nearPlant(4, 'custom_domains.max', 2, 2);
    nearPlant(3, 'custom_domains.max', 1, 1);
    nearPlant(3, 'media.storage_mb', 500, 500);

    expect(nearAsked())->toBe([
        [2, 'media.storage_mb', 1300, 1000, 4], [3, 'media.storage_mb', 500, 500, 4], [4, 'locales.max', 5, 5, 4], [1, 'locales.max', 9, 10, 4],
    ])->and(nearAsked(2))->toBe([[2, 'media.storage_mb', 1300, 1000, 4], [3, 'media.storage_mb', 500, 500, 4]]);
});

it('never answers a closed website, whatever the last measuring left', function (): void {
    nearPlant(1, 'media.storage_mb', 900, 1000);
    nearPlant(2, 'media.storage_mb', 900, 1000);
    $site = fn () => DB::connection('pgsql_admin')->table('sites')->where('id', 1);

    foreach (['suspended', 'archived', 'paused', 'provisioning'] as $status) {
        $site()->update(['status' => $status]);
        expect(nearAsked())->toBe([[2, 'media.storage_mb', 900, 1000, 1]]);
    }
    $site()->update(['status' => 'active', 'deleted_at' => now()]);
    expect(nearAsked())->toBe([[2, 'media.storage_mb', 900, 1000, 1]]);
});

it('refuses more than its bound', function (): void {
    foreach ([0, -1, 101, 1_000_000] as $most) {
        expect(nearState(fn () => nearAsked($most)))->toBe('22023');
    }
    expect(nearState(fn () => nearAsked(100)))->toBe('ok');
});

it('is called by the application role only, and runs as its owner with its names and row policies fixed', function (): void {
    $grantees = array_column(DB::connection('pgsql_admin')->select(<<<'SQL'
        select coalesce(r.rolname, 'PUBLIC') as grantee
        from pg_proc p
        cross join lateral aclexplode(p.proacl) a
        left join pg_roles r on r.oid = a.grantee
        where p.oid = 'public.sites_near_limit(integer)'::regprocedure
          and a.privilege_type = 'EXECUTE' and a.grantee <> p.proowner
        SQL), 'grantee');
    $function = DB::selectOne("select prosecdef, array_to_string(proconfig, '; ') as settings from pg_proc where oid = 'public.sites_near_limit(integer)'::regprocedure");

    expect($grantees)->toBe(['app_user'])->and($function->prosecdef)->toBeTrue()
        ->and($function->settings)->toBe('search_path=pg_catalog, pg_temp; row_security=off');
});

it('goes down and up again, its row policy forced', function (): void {
    $previous = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');
    $migration = require database_path('migrations/2175_01_01_000000_create_site_near_limits_table.php');
    $there = fn (): array => array_map(fn (mixed $name): ?string => $name === null ? null : Cast::string($name), (array) DB::selectOne("select to_regclass('public.site_near_limits')::text as t, to_regprocedure('public.sites_near_limit(integer)')::text as f"));

    try {
        DB::transaction(fn () => $migration->down());
        expect($there())->toBe(['t' => null, 'f' => null]);
    } finally {
        DB::transaction(fn () => $migration->up());
        DB::setDefaultConnection($previous);
    }

    expect((array) DB::selectOne("select relrowsecurity, relforcerowsecurity from pg_class where relname = 'site_near_limits' and relkind = 'r'"))
        ->toBe(['relrowsecurity' => true, 'relforcerowsecurity' => true])
        ->and(nearAsked())->toBe([]);
});
