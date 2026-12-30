<?php

declare(strict_types=1);

use App\Modules\Admin\Support\Ai\AiAttempt;
use App\Modules\Admin\Support\Ai\AiQuotaBook;
use App\Modules\Admin\Support\Ai\AiUsageLedger;
use App\Modules\Admin\Support\Ai\AiUsageRefused;
use App\Modules\Admin\Support\Ai\Console\AiConsoleData;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * The AI ledger holds the platform's own calls beside the websites': through one function, which refuses
 * inside a website. No website reads or writes such a call, none pays for it, and the month's cost counts it.
 */

beforeEach(function (): void {
    seedTenancy();
    resetAiLedger();
});

afterEach(function (): void {
    resetAiLedger();
});

function apclAttempt(array $values = []): AiAttempt
{
    $ulid = (string) Str::ulid();

    return new AiAttempt(...$values + [
        'ulid' => $ulid, 'requestUlid' => $ulid, 'attempt' => 1, 'task' => 'translate', 'channelId' => 0, 'keyId' => null,
        'status' => 'ok', 'period' => app(AiQuotaBook::class)->period(), 'costMicroUsd' => 900, 'inputTokens' => 300, 'outputTokens' => 100,
    ]);
}

/** @return list<object> */
function apclEvents(): array
{
    return DB::connection('pgsql_admin')->table('ai_usage_events')->orderBy('id')->get(['ulid', 'site_id', 'tenant_id', 'plan_id', 'book', 'units_charged', 'cost_micro_usd'])->all();
}

it('records a platform call once, under no website, in the log, the month and the day', function (): void {
    $attempt = apclAttempt();
    $ledger = app(AiUsageLedger::class);

    expect($ledger->settlePlatform($attempt))->toBeTrue()
        ->and($ledger->settlePlatform($attempt))->toBeFalse()
        ->and($ledger->settlePlatform(apclAttempt(['status' => 'failed', 'errorCode' => 'no_answer', 'costMicroUsd' => 100])))->toBeTrue();

    $admin = DB::connection('pgsql_admin');
    expect(apclEvents())->toHaveCount(2)
        ->and((array) apclEvents()[0])->toBe(['ulid' => $attempt->ulid, 'site_id' => null, 'tenant_id' => null, 'plan_id' => null, 'book' => null, 'units_charged' => 0, 'cost_micro_usd' => 900])
        ->and($admin->table('ai_usage_monthly')->get(['tenant_id', 'cost_micro_usd', 'calls', 'words_used'])->map(fn (object $r): array => (array) $r)->all())
        ->toBe([['tenant_id' => null, 'cost_micro_usd' => 1000, 'calls' => 2, 'words_used' => 0]])
        ->and((array) $admin->table('ai_usage_daily')->sole(['calls', 'failed', 'input_tokens', 'output_tokens', 'cost_micro_usd', 'words_charged']))
        ->toBe(['calls' => 2, 'failed' => 1, 'input_tokens' => 600, 'output_tokens' => 200, 'cost_micro_usd' => 1000, 'words_charged' => 0]);
});

it('adds the platform calls to the month\'s cost beside the websites\', and takes nothing from a website', function (): void {
    aiWordsPlan(1000);
    $ledger = app(AiUsageLedger::class);
    $period = app(AiQuotaBook::class)->period();
    app(Tenancy::class)->enter(1, fn () => $ledger->settle(apclAttempt(['costMicroUsd' => 50, 'book' => 'words', 'units' => 40, 'limit' => 1000])));
    $before = app(Tenancy::class)->enter(1, fn (): array => $ledger->pool($period, 'words'));

    $ledger->settlePlatform(apclAttempt());

    $console = app(AiConsoleData::class);
    expect(app(Tenancy::class)->enter(1, fn (): array => $ledger->pool($period, 'words')))->toBe($before)->toBe(['used' => 40, 'held' => 0])
        ->and($console->monthCost())->toBe(950)
        ->and(array_sum(array_column($console->monthSplit(AiConsoleData::BY_JOB, 950), 'micro')))->toBe(950)
        ->and(DB::connection('pgsql_admin')->table('ai_usage_monthly')->where('tenant_id', 1)->value('cost_micro_usd'))->toBe(50);
});

it('shows a platform call to no website and to nobody reading the table, with or without a website', function (): void {
    app(AiUsageLedger::class)->settlePlatform(apclAttempt());

    foreach ([1, 2] as $site) {
        expect(app(Tenancy::class)->enter($site, fn (): int => DB::table('ai_usage_events')->count()))->toBe(0);
    }
    expect(DB::selectOne('select count(*) as n from ai_usage_events')->n)->toBe(0)
        ->and(apclEvents())->toHaveCount(1);
});

it('refuses a platform call inside a website, and a website call outside one', function (): void {
    $ledger = app(AiUsageLedger::class);

    expect(fn () => app(Tenancy::class)->enter(1, fn () => $ledger->settlePlatform(apclAttempt())))->toThrow(AiUsageRefused::class)
        ->and(fn () => $ledger->settle(apclAttempt()))->toThrow(AiUsageRefused::class)
        ->and(fn () => $ledger->settlePlatform(apclAttempt(['book' => 'words', 'units' => 1])))->toThrow(LogicException::class)
        ->and(apclEvents())->toBe([]);
});

it('lets the application write no platform row by hand, and the table take none that is half a website\'s', function (): void {
    $ulid = (string) Str::ulid();
    $row = ['ulid' => $ulid, 'request_ulid' => $ulid, 'attempt' => 1, 'task' => 'translate', 'channel_id' => 0, 'status' => 'ok', 'created_at' => now()];

    // app_user may only read the log: 42501
    foreach ([null, 1] as $site) {
        $write = fn () => DB::transaction(fn () => DB::table('ai_usage_events')->insert($row));
        expect(fn () => $site === null ? $write() : app(Tenancy::class)->enter($site, $write))->toThrow(QueryException::class, 'permission denied');
    }

    $admin = DB::connection('pgsql_admin');
    foreach ([['site_id' => 1], ['tenant_id' => 1], ['book' => 'words', 'units_charged' => 5], ['plan_id' => 1]] as $half) {
        expect(fn () => $admin->table('ai_usage_events')->insert($row + $half))->toThrow(QueryException::class, 'ai_usage_events_platform_check');
    }
    expect(fn () => $admin->table('ai_usage_monthly')->insert(['tenant_id' => null, 'period' => '2026-01-01', 'words_used' => 1]))
        ->toThrow(QueryException::class, 'ai_usage_monthly_platform_check');
});

it('keeps the log\'s row-level security forced, and the website policy as it was', function (): void {
    $admin = DB::connection('pgsql_admin');
    $policies = $admin->table('pg_policies')->where('tablename', 'ai_usage_events')->orderBy('policyname')->get(['policyname', 'roles', 'cmd', 'qual', 'with_check'])->keyBy('policyname');

    expect($policies->keys()->all())->toBe(['ai_usage_events_log_read', 'ai_usage_events_platform_write', 'ai_usage_events_site_isolation'])
        ->and($policies['ai_usage_events_platform_write']->roles)->toBe('{ai_owner}')
        ->and($policies['ai_usage_events_platform_write']->cmd)->toBe('INSERT')
        ->and($policies['ai_usage_events_platform_write']->with_check)->toContain('site_id IS NULL', 'tenant_id IS NULL', 'app.current_site_id')
        ->and($policies['ai_usage_events_site_isolation']->with_check)->toBe($policies['ai_usage_events_site_isolation']->qual)
        ->and($policies['ai_usage_events_site_isolation']->qual)->toContain('app.current_site_id')
        ->and((array) $admin->selectOne("select relrowsecurity, relforcerowsecurity from pg_class where oid = 'public.ai_usage_events'::regclass"))
        ->toBe(['relrowsecurity' => true, 'relforcerowsecurity' => true]);
});

it('takes a platform row from the ledger\'s owner only while no website is set', function (): void {
    $admin = DB::connection('pgsql_admin');
    $write = function (string $site) use ($admin): void {
        $admin->transaction(function () use ($admin, $site): void {
            $ulid = (string) Str::ulid();
            $admin->statement('set local role ai_owner');
            $admin->select("select set_config('app.current_site_id', ?, true)", [$site]);
            $admin->table('ai_usage_events')->insert(['ulid' => $ulid, 'request_ulid' => $ulid, 'attempt' => 1, 'task' => 'translate', 'channel_id' => 0, 'status' => 'ok', 'created_at' => now()]);
        });
    };

    expect(fn () => $write('1'))->toThrow(QueryException::class, 'row-level security policy')
        ->and(apclEvents())->toBe([]);
    $write('');
    expect(apclEvents())->toHaveCount(1);
});

it('is undone only while no platform call is recorded, and can run again', function (): void {
    $files = ['2204_01_01_000000_let_the_ai_ledger_hold_a_platform_call', '2204_01_01_000100_keep_one_platform_month_in_the_ai_ledger', '2204_01_01_000200_settle_a_platform_call_in_the_ai_ledger'];
    $run = function (string $file, string $way): void {
        $was = DB::getDefaultConnection();
        DB::setDefaultConnection('pgsql_admin');
        try {
            $migration = require database_path("migrations/{$file}.php");
            $migration->withinTransaction ? DB::transaction(fn () => $migration->{$way}()) : $migration->{$way}();
        } finally {
            DB::setDefaultConnection($was);
        }
    };
    app(AiUsageLedger::class)->settlePlatform(apclAttempt());
    expect(fn () => $run($files[0], 'down'))->toThrow(QueryException::class, 'holds calls of the platform');

    resetAiLedger();
    try {
        foreach (array_reverse($files) as $file) {
            $run($file, 'down');
        }
        expect(DB::connection('pgsql_admin')->scalar("select to_regproc('public.ai_usage_settle_platform')"))->toBeNull();
    } finally {
        foreach ([...$files, ...$files] as $file) {
            $run($file, 'up');
        }
    }
    expect(app(AiUsageLedger::class)->settlePlatform(apclAttempt()))->toBeTrue();
});
