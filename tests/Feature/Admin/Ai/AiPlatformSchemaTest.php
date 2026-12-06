<?php

use App\Modules\Admin\Support\Ai\AiUsageMonths;
use App\Modules\Tenancy\Context\Tenancy;
use Database\Seeders\AiPlatformDefaultsSeeder;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * The AI platform tables (issue #1260). The catalog and the ledgers are platform-wide (D6); the
 * attempts log `ai_usage_events` is a website table (RLS FORCE, fail closed), one table per UTC month
 * from birth (the signed ADR-18 exception), kept 13 months: the database refuses to drop the running
 * month or the 12 before it, whatever it is asked.
 */

beforeEach(function (): void {
    seedTenancy();
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate ai_usage_events, ai_usage_monthly, ai_usage_daily restart identity');
    $admin->statement('truncate ai_providers, ai_models, ai_plan_economics, ai_fx_rates restart identity cascade');
    $admin->statement('select public.ai_usage_months_ensure()');
});

afterEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate ai_usage_events restart identity');
});

/** 'YYYY-MM' of the UTC month $offset months from the running one. */
function aisMonth(int $offset): string
{
    return now('UTC')->startOfMonth()->addMonthsNoOverflow($offset)->format('Y-m');
}

function aisTable(string $month): string
{
    return 'ai_usage_events_y'.str_replace('-', 'm', $month);
}

/** The SQLSTATE $run fails with, or null when it does not fail. */
function aisFailure(Closure $run): ?string
{
    try {
        $run();
    } catch (QueryException $e) {
        return is_string($e->errorInfo[0] ?? null) ? $e->errorInfo[0] : 'unknown';
    }

    return null;
}

/** @param  array<string, mixed>  $with */
function aisEvent(string $createdAt, int $site = 1, array $with = []): void
{
    DB::connection('pgsql_admin')->table('ai_usage_events')->insert([
        'ulid' => (string) Str::ulid(), 'site_id' => $site, 'tenant_id' => 1, 'request_ulid' => (string) Str::ulid(),
        'attempt' => 1, 'task' => 'translate', 'channel_id' => 1, 'status' => 'ok', 'created_at' => $createdAt, ...$with,
    ]);
}

it('has the running month and the three after it ready', function (): void {
    $months = app(AiUsageMonths::class)->months();

    foreach (range(0, 3) as $offset) {
        expect($months)->toContain(aisMonth($offset));
    }
    expect(app(AiUsageMonths::class)->monthsAhead())->toBeGreaterThanOrEqual(3);
});

it('routes each attempt to the table of its UTC month', function (): void {
    $admin = DB::connection('pgsql_admin');
    $previous = now('UTC')->startOfMonth()->subMonthNoOverflow();
    $admin->statement('select public.ai_usage_month_create(?::date)', [$previous->toDateString()]);

    aisEvent($previous->copy()->endOfMonth()->toIso8601String());                  // last moment of last month
    aisEvent(now('UTC')->startOfMonth()->toIso8601String());                       // first moment of this one
    aisEvent(now('UTC')->startOfMonth()->addMonthNoOverflow()->addDays(2)->toIso8601String());

    $where = $admin->table('ai_usage_events')->selectRaw('tableoid::regclass::text as part')->orderBy('created_at')->pluck('part')->all();
    expect($where)->toBe([aisTable(aisMonth(-1)), aisTable(aisMonth(0)), aisTable(aisMonth(1))]);

    // a moment past the months that exist has nowhere to go
    expect(aisFailure(fn () => aisEvent(now('UTC')->addYears(3)->toIso8601String())))->toBe('23514');
});

it('forces row security on the log and each of its months, fail closed', function (): void {
    $tables = ['ai_usage_events', ...array_map(fn (string $m): string => aisTable($m), app(AiUsageMonths::class)->months())];

    foreach ($tables as $table) {
        $row = DB::connection('pgsql_admin')->selectOne(
            'select c.relrowsecurity as rls, c.relforcerowsecurity as force,
                (select count(*) from pg_policies p where p.schemaname = \'public\' and p.tablename = c.relname) as policies
            from pg_class c where c.oid = ?::regclass',
            ['public.'.$table],
        );
        expect($row->rls)->toBeTrue("{$table} rls")
            ->and($row->force)->toBeTrue("{$table} force")
            ->and((int) $row->policies)->toBeGreaterThan(0);
    }

    aisEvent(now('UTC')->toIso8601String(), 1);
    aisEvent(now('UTC')->toIso8601String(), 2);

    expect(DB::table('ai_usage_events')->count())->toBe(0)  // no website, no row
        ->and(app(Tenancy::class)->enter(1, fn (): array => DB::table('ai_usage_events')->pluck('site_id')->all()))->toBe([1])
        ->and(app(Tenancy::class)->enter(2, fn (): array => DB::table('ai_usage_events')->pluck('site_id')->all()))->toBe([2]);
});

it('does not let the app change the log or its months', function (): void {
    $month = aisTable(aisMonth(0));

    expect(aisFailure(fn () => DB::statement("drop table public.{$month}")))->toBe('42501')
        ->and(aisFailure(fn () => DB::statement("alter table public.ai_usage_events detach partition public.{$month}")))->toBe('42501')
        ->and(aisFailure(fn () => DB::statement("select count(*) from public.{$month}")))->toBe('42501')
        ->and(aisFailure(fn () => DB::statement('truncate ai_usage_events')))->toBe('42501')
        ->and(aisFailure(fn () => DB::statement("select public.ai_usage_month_create('2030-01-01'::date)")))->toBe('42501');
});

it('keeps 13 months: refuses to drop the running month or the 12 before it, whatever it is asked', function (): void {
    foreach ([0, -1, -6, -12, 1] as $offset) {
        expect(aisFailure(fn () => DB::transaction(fn () => DB::scalar('select public.ai_usage_month_drop(?::date)', [aisMonth($offset).'-01']))))->toBe('AIKPT');
    }
    expect(aisFailure(fn () => DB::scalar("select public.ai_usage_month_drop('2020-01-15'::date)")))->toBe('22023')
        ->and((bool) DB::scalar("select public.ai_usage_month_drop('2020-01-01'::date)"))->toBeFalse();

    $old = now('UTC')->startOfMonth()->subMonthsNoOverflow(13);
    DB::connection('pgsql_admin')->statement('select public.ai_usage_month_create(?::date)', [$old->toDateString()]);
    aisEvent($old->copy()->addDays(3)->toIso8601String());

    $this->artisan('ai:usage-prune')->expectsOutputToContain('Removed 1 AI usage months ('.$old->format('Y-m').')')->assertSuccessful();

    expect(app(AiUsageMonths::class)->months())->not->toContain($old->format('Y-m'))
        ->and(DB::connection('pgsql_admin')->table('ai_usage_events')->count())->toBe(0);

    $this->artisan('ai:usage-prune')->expectsOutputToContain('Removed 0 AI usage months')->assertSuccessful();
});

it('counts a month as expired only past the 13 kept', function (string $month, string $running, bool $expired): void {
    expect(AiUsageMonths::isExpired($month, $running))->toBe($expired);
})->with([
    'the running month' => ['2026-12', '2026-12', false],
    '12 months back' => ['2025-12', '2026-12', false],
    '13 months back' => ['2025-11', '2026-12', true],
    'across years' => ['2025-12', '2027-01', true],
]);

it('creates the missing coming months and counts how many are ready', function (): void {
    $this->artisan('ai:usage-months')->expectsOutputToContain('months are ready after the running one')->assertSuccessful();

    $admin = DB::connection('pgsql_admin');
    try {
        $admin->statement('alter table public.ai_usage_events detach partition public.'.aisTable(aisMonth(1)));
        $admin->statement('drop table public.'.aisTable(aisMonth(1)));

        expect(app(AiUsageMonths::class)->monthsAhead())->toBe(0);
    } finally {
        $this->artisan('ai:usage-months')->assertSuccessful();
    }

    expect(app(AiUsageMonths::class)->months())->toContain(aisMonth(1));
});

it('schedules the months and the prune daily, in UTC', function (string $command, string $expression): void {
    $event = collect(app(Schedule::class)->events())
        ->first(fn (ScheduledEvent $e): bool => str_contains((string) $e->command, $command));

    expect($event)->not->toBeNull()
        ->and($event?->expression)->toBe($expression)
        ->and($event?->timezone)->toBe('UTC')
        ->and($event?->withoutOverlapping)->toBeTrue();
})->with([
    'months' => ['ai:usage-months', '10 3 * * *'],
    'prune' => ['ai:usage-prune', '40 3 * * *'],
]);

it('keeps prices and plan economics append-only for the app', function (): void {
    $providerId = DB::table('ai_providers')->insertGetId(['ulid' => (string) Str::ulid(), 'name' => 'Provider '.Str::random(6), 'vendor' => 'anthropic', 'driver' => 'anthropic', 'org_ref' => 'org-'.Str::random(8), 'data_region' => 'us']);
    $modelId = DB::table('ai_models')->insertGetId(['ulid' => (string) Str::ulid(), 'model_key' => 'model-'.Str::random(6), 'display_name' => 'M', 'lab' => 'anthropic', 'capabilities' => '{text}']);
    $channelId = DB::table('ai_model_channels')->insertGetId(['ulid' => (string) Str::ulid(), 'model_id' => $modelId, 'provider_id' => $providerId, 'model_ref' => 'ref']);
    DB::table('ai_model_prices')->insert(['channel_id' => $channelId, 'input_micro_usd_per_mtok' => 1_000_000, 'effective_from' => now()]);
    DB::table('ai_plan_economics')->insert(['plan_id' => null, 'effective_from' => now(), 'margin_floor_bp' => 3000]);
    DB::table('ai_fx_rates')->insert(['effective_from' => now(), 'vnd_per_usd' => 26_000]);

    expect(aisFailure(fn () => DB::update('update ai_model_prices set input_micro_usd_per_mtok = 1')))->toBe('42501')
        ->and(aisFailure(fn () => DB::delete('delete from ai_model_prices')))->toBe('42501')
        ->and(aisFailure(fn () => DB::update('update ai_plan_economics set margin_floor_bp = 0')))->toBe('42501')
        ->and(aisFailure(fn () => DB::update('update ai_fx_rates set vnd_per_usd = 1')))->toBe('42501')
        // a channel with a price is retired, never deleted
        ->and(aisFailure(fn () => DB::delete('delete from ai_model_channels')))->toBe('23503');
});

it('checks the catalog values: drivers of laravel/ai only (no Vertex), https base URLs, one row per vendor organisation', function (): void {
    $provider = fn (array $with = []): Closure => fn () => DB::table('ai_providers')->insert([
        'ulid' => (string) Str::ulid(), 'name' => 'Provider '.Str::random(8), 'vendor' => 'aws', 'driver' => 'bedrock',
        'org_ref' => 'acct-'.Str::random(8), 'data_region' => 'ap-southeast-1', 'options' => '{"region": "ap-southeast-1"}', ...$with,
    ]);

    expect(aisFailure($provider()))->toBeNull()                                    // Bedrock is a channel option in data
        ->and(aisFailure($provider(['driver' => 'vertex'])))->toBe('23514')
        ->and(aisFailure($provider(['base_url' => 'http://example.test'])))->toBe('23514')
        ->and(aisFailure($provider(['options' => '[]'])))->toBe('23514')
        ->and(aisFailure($provider(['second_org_ack_at' => now()])))->toBe('23514');  // an acknowledgement names its text version

    $org = 'org-'.Str::random(8);
    expect(aisFailure($provider(['vendor' => 'anthropic', 'driver' => 'anthropic', 'org_ref' => $org])))->toBeNull()
        ->and(aisFailure($provider(['vendor' => 'anthropic', 'driver' => 'anthropic', 'org_ref' => $org])))->toBe('23505');

    $model = fn (string $capabilities): Closure => fn () => DB::table('ai_models')->insert([
        'ulid' => (string) Str::ulid(), 'model_key' => 'model-'.Str::random(8), 'display_name' => 'M', 'lab' => 'anthropic', 'capabilities' => $capabilities,
    ]);
    expect(aisFailure($model('{text,image_gen}')))->toBeNull()
        ->and(aisFailure($model('{}')))->toBe('23514')
        ->and(aisFailure($model('{telepathy}')))->toBe('23514');
});

it('seeds the platform default economics once, with the 30% floor and no brand', function (): void {
    $this->seed(AiPlatformDefaultsSeeder::class);
    $this->seed(AiPlatformDefaultsSeeder::class);

    $rows = DB::table('ai_plan_economics')->get();
    expect($rows)->toHaveCount(1)
        ->and($rows[0]->plan_id)->toBeNull()
        ->and($rows[0]->price_vnd)->toBeNull()
        ->and((int) $rows[0]->other_cost_vnd)->toBe(0)
        ->and((int) $rows[0]->margin_floor_bp)->toBe(3000)
        ->and((int) $rows[0]->expected_usage_pct)->toBe(50)
        ->and((int) $rows[0]->sale_vat_bp)->toBe(0)
        ->and((int) $rows[0]->ai_cost_surcharge_bp)->toBe(1000)
        ->and(DB::table('ai_providers')->count() + DB::table('ai_models')->count())->toBe(0);
});

it('keeps the expected usage between 10% and 100%, 50% by default', function (?int $pct, ?string $state): void {
    $row = ['plan_id' => null, 'effective_from' => now()->subSeconds(random_int(1, 1_000_000)), 'margin_floor_bp' => 3000];
    if ($pct !== null) {
        $row['expected_usage_pct'] = $pct;
    }

    expect(aisFailure(fn () => DB::transaction(fn () => DB::table('ai_plan_economics')->insert($row))))->toBe($state);
    if ($state === null) {
        expect((int) DB::table('ai_plan_economics')->value('expected_usage_pct'))->toBe($pct ?? 50);
    }
})->with([
    'default' => [null, null],
    'lowest' => [10, null],
    'highest' => [100, null],
    'below' => [9, '23514'],
    'above' => [101, '23514'],
    'zero' => [0, '23514'],
]);

it('keeps the sale VAT within 0–20% and the AI cost surcharge within 0–50%, defaults 0 and 10%', function (string $column, ?int $value, ?string $state): void {
    $row = ['plan_id' => null, 'effective_from' => now()->subSeconds(random_int(1, 1_000_000)), 'margin_floor_bp' => 3000];
    if ($value !== null) {
        $row[$column] = $value;
    }

    expect(aisFailure(fn () => DB::transaction(fn () => DB::table('ai_plan_economics')->insert($row))))->toBe($state);
    if ($state === null) {
        expect((int) DB::table('ai_plan_economics')->value($column))->toBe($value ?? ($column === 'sale_vat_bp' ? 0 : 1000));
    }
})->with([
    'vat default' => ['sale_vat_bp', null, null],
    'vat 0' => ['sale_vat_bp', 0, null],
    'vat 2000' => ['sale_vat_bp', 2000, null],
    'vat 2001' => ['sale_vat_bp', 2001, '23514'],
    'vat -1' => ['sale_vat_bp', -1, '23514'],
    'surcharge default' => ['ai_cost_surcharge_bp', null, null],
    'surcharge 0' => ['ai_cost_surcharge_bp', 0, null],
    'surcharge 5000' => ['ai_cost_surcharge_bp', 5000, null],
    'surcharge 5001' => ['ai_cost_surcharge_bp', 5001, '23514'],
    'surcharge -1' => ['ai_cost_surcharge_bp', -1, '23514'],
]);
