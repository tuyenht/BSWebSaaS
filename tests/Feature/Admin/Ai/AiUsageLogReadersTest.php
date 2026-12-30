<?php

declare(strict_types=1);

use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Pdo\Pgsql;

beforeEach(function (): void {
    seedTenancy();
    resetAiLedger();
    DB::connection('pgsql_admin')->statement("select public.ai_usage_month_create('2026-12-01'::date)");
});

afterEach(function (): void {
    resetAiLedger();
});

/** @param  array<string, mixed>  $values */
function aulEvent(string $at, array $values = []): string
{
    $ulid = (string) Str::ulid();
    DB::connection('pgsql_admin')->table('ai_usage_events')->insert($values + [
        'ulid' => $ulid, 'site_id' => 1, 'tenant_id' => 1, 'request_ulid' => $ulid, 'attempt' => 1, 'task' => 'translate', 'channel_id' => 0,
        'status' => 'ok', 'book' => 'words', 'units_charged' => 10, 'cost_micro_usd' => 6_200, 'latency_ms' => 2_000, 'created_at' => $at,
    ]);

    return $ulid;
}

/** @return list<string> the ulids of a page of the last week of 20 December */
function aulPage(?string $anchor = null, bool $newer = false, int $limit = 2, string $sites = 'null', ?string $statuses = null): array
{
    return array_column(DB::select(
        "select ulid from public.ai_usage_log_page('2026-12-14 00:00+07', '2026-12-20 23:59+07', {$sites}::bigint[], ?::text[], ?::text, ".($newer ? 'true' : 'false').', ?::integer)',
        [$statuses, $anchor, $limit],
    ), 'ulid');
}

function aulState(string $sql): ?string
{
    try {
        DB::select($sql);
    } catch (QueryException $e) {
        return is_string($e->errorInfo[0] ?? null) ? $e->errorInfo[0] : 'unknown';
    }

    return null;
}

function aulMigrate(string $file, string $way): void
{
    $migration = require database_path("migrations/{$file}.php");
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');
    try {
        $file === AUL_FUNCTIONS ? DB::transaction(fn () => $migration->{$way}()) : $migration->{$way}();
    } finally {
        DB::setDefaultConnection($default);
    }
}

/** @return array{valid: bool|null, months: int, indexed: int} the time index of the log: the parent's state, the months, the months whose own index is valid and attached */
function aulIndex(): array
{
    $row = DB::connection('pgsql_admin')->selectOne(<<<'SQL'
        select (select indisvalid from pg_index where indexrelid = to_regclass('public.ai_usage_events_created_at_id_idx')) as valid,
               (select count(*) from pg_inherits where inhparent = 'public.ai_usage_events'::regclass) as months,
               (select count(*) from pg_inherits h join pg_index i on i.indexrelid = h.inhrelid
                where h.inhparent = to_regclass('public.ai_usage_events_created_at_id_idx') and i.indisvalid) as indexed
        SQL);

    return ['valid' => $row->valid, 'months' => (int) $row->months, 'indexed' => (int) $row->indexed];
}

/**
 * How the database reads one page of the log: the sorts and index scans of the reader's own query, as it ran.
 *
 * @return list<string>
 */
function aulPlan(string $anchor, string $newer): array
{
    $admin = DB::connection('pgsql_admin');
    $pdo = $admin->getPdo();
    assert($pdo instanceof Pgsql);
    $plans = [];
    $pdo->setNoticeCallback(function (string $notice) use (&$plans): void {
        if (preg_match('/plan:\s*(\{.*\})/s', $notice, $m) === 1) {
            $plan = json_decode($m[1], true, flags: JSON_THROW_ON_ERROR);
            // the reader's other queries look up the edge and check the range
            if (str_contains($plan['Query Text'], 'ORDER BY')) {
                $plans[] = $plan['Plan'];
            }
        }
    });
    try {
        $admin->unprepared("load 'auto_explain'");
        $admin->transaction(function () use ($admin, $anchor, $newer): void {
            // a small table is read whole, and sorted, whatever its indexes
            foreach (['enable_seqscan' => 'off', 'enable_sort' => 'off', 'auto_explain.log_min_duration' => '0', 'auto_explain.log_nested_statements' => 'on', 'auto_explain.log_format' => 'json', 'auto_explain.log_level' => 'notice'] as $name => $value) {
                $admin->statement("set local {$name} = '{$value}'");
            }
            $admin->select("select * from public.ai_usage_log_page('2026-12-14 00:00+07', '2026-12-20 23:59+07', null, null, {$anchor}, {$newer}, 2)");
        });
    } finally {
        $pdo->setNoticeCallback(null);
        // auto_explain stays loaded in its session: the next use of the connection opens another
        DB::purge('pgsql_admin');
    }
    expect($plans)->toHaveCount(1);
    $steps = [];
    $walk = function (array $node) use (&$walk, &$steps): void {
        if (isset($node['Index Name'])) {
            $steps[] = "{$node['Node Type']} {$node['Scan Direction']} {$node['Index Name']} {$node['Index Cond']}";
        } elseif (str_contains($node['Node Type'], 'Sort')) {
            $steps[] = $node['Node Type'];
        }
        array_map($walk, $node['Plans'] ?? []);
    };
    $walk($plans[0]);

    return $steps;
}

const AUL_FUNCTIONS = '2173_01_01_000000_let_the_console_read_the_ai_usage_log';

const AUL_INDEX = '2173_01_01_000100_index_the_ai_usage_log_by_time';

it('gives the app the log of every website through its readers only, a website being set or not', function (): void {
    $a = aulEvent('2026-12-20 08:00+07');
    $b = aulEvent('2026-12-20 09:00+07', ['site_id' => 2]);

    expect(DB::table('ai_usage_events')->count())->toBe(0)
        ->and(aulPage())->toBe([$b, $a]);
    app(Tenancy::class)->enter(1, function () use ($a, $b): void {
        expect(DB::table('ai_usage_events')->pluck('ulid')->all())->toBe([$a])
            ->and(aulPage())->toBe([$b, $a])
            ->and((int) DB::scalar("select sum(calls) from public.ai_usage_log_counts('2026-12-20', '2026-12-21', null)"))->toBe(2);
    });
    expect(aulPage(sites: "'{2}'"))->toBe([$b])->and(aulPage(sites: "'{}'"))->toBe([]);
});

it('keeps the readers to the app, owned by ai_owner, and what a call cost out of the page', function (): void {
    $procs = collect(DB::connection('pgsql_admin')->select(<<<'SQL'
        select p.proname, pg_get_userbyid(p.proowner) as owner, p.prosecdef, p.provolatile, array_to_string(p.proconfig, '|') as config,
               has_function_privilege('app_user', p.oid, 'EXECUTE') as app,
               coalesce(array_to_string(p.proacl, ',') ~ '(^|,)=X', true) as public_exec
        from pg_proc p join pg_namespace n on n.oid = p.pronamespace
        where n.nspname = 'public' and p.proname like 'ai\_usage\_log\_%' order by p.proname
        SQL))->map(fn (object $p): string => implode(' ', [$p->proname, $p->owner, $p->prosecdef ? 'definer' : 'invoker', $p->provolatile, $p->config, $p->app ? 'app' : 'no-app', $p->public_exec ? 'public' : 'no-public']))->all();
    $reader = 'ai_owner definer s search_path=pg_catalog, pg_temp|TimeZone=UTC|plan_cache_mode=force_custom_plan app no-public';

    expect($procs)->toBe([
        'ai_usage_log_costs '.$reader, 'ai_usage_log_counts '.$reader, 'ai_usage_log_page '.$reader,
        'ai_usage_log_range ai_owner invoker i search_path=pg_catalog, pg_temp no-app no-public',
        'ai_usage_log_waits '.$reader,
    ]);

    aulEvent('2026-12-20 08:00+07', ['user_id' => 77, 'error_code' => 'x']);
    $row = DB::selectOne("select * from public.ai_usage_log_page('2026-12-20', '2026-12-21', null, null, null, false, 1)");
    expect(array_keys((array) $row))->toBe(['ulid', 'created_at', 'site_id', 'task', 'channel_id', 'status', 'book', 'units_charged']);
});

it('opens no write to the app or to another website', function (): void {
    aulEvent('2026-12-20 08:00+07');
    $policies = DB::connection('pgsql_admin')->select("select polname, polcmd, array_to_string(array(select pg_get_userbyid(r) from unnest(polroles) r), ',') as roles from pg_policy where polrelid = 'public.ai_usage_events'::regclass order by polname");

    expect(array_map(fn (object $p): string => implode(' ', [$p->polname, $p->polcmd, $p->roles]), $policies)[0])->toBe('ai_usage_events_log_read r ai_owner')
        ->and(aulState("update ai_usage_events set status = 'failed'"))->toBe('42501')
        ->and(aulState('delete from ai_usage_events'))->toBe('42501');
});

it('pages without losing or repeating a call when several were written at the same moment', function (): void {
    $ulids = [];
    foreach (['08:00', '09:00', '09:00', '09:00', '09:00', '10:00', '11:00'] as $at) {
        array_unshift($ulids, aulEvent("2026-12-20 {$at}+07"));
    }
    $walk = [];
    $page = aulPage();
    while ($page !== []) {
        array_push($walk, ...$page);
        $page = aulPage(end($page) ?: null);
    }

    expect($walk)->toBe($ulids)
        // the calls just before an edge, newest first
        ->and(aulPage($ulids[4], true))->toBe([$ulids[2], $ulids[3]])
        ->and(aulPage($ulids[0], true))->toBe([])
        // an edge that is not in the log, or lies outside the range
        ->and(aulPage((string) Str::ulid()))->toBe([])
        ->and(aulPage(aulEvent('2026-12-13 23:59:59+07')))->toBe([]);
});

it('narrows the page to a result, and counts how the calls ended', function (): void {
    aulEvent('2026-12-20 08:00+07');
    $failed = aulEvent('2026-12-20 09:00+07', ['status' => 'failed']);
    $skipped = aulEvent('2026-12-20 10:00+07', ['status' => 'skipped', 'site_id' => 2]);

    expect(aulPage(statuses: '{failed,skipped}'))->toBe([$skipped, $failed])
        ->and(collect(DB::select("select * from public.ai_usage_log_counts('2026-12-20', '2026-12-21', '{1}')"))->pluck('calls', 'status')->sortKeys()->all())->toBe(['failed' => 1, 'ok' => 1]);
});

it('gives the cost of the calls asked for, and how long half and 95% of a day waited', function (): void {
    $dear = aulEvent('2026-12-20 08:00+07', ['cost_micro_usd' => 9_000_000_000, 'latency_ms' => 1_000]);
    aulEvent('2026-12-20 09:00+07', ['latency_ms' => 5_000, 'status' => 'fallback']);
    aulEvent('2026-12-20 10:00+07', ['latency_ms' => null, 'status' => 'refused']);

    expect((array) DB::selectOne("select * from public.ai_usage_log_costs('2026-12-20', '2026-12-21', ?::text[])", ['{'.$dear.'}']))->toBe(['ulid' => $dear, 'cost_micro_usd' => 9_000_000_000])
        ->and((array) DB::selectOne("select * from public.ai_usage_log_waits('2026-12-20', '2026-12-21')"))
        ->toBe(['calls' => 3, 'ok' => 1, 'fallback' => 1, 'refused' => 1, 'half_ms' => 1_000, 'most_ms' => 5_000]);
});

it('refuses a range over 31 days, an open one, and more than 1000 calls at once', function (string $call): void {
    $refused = [
        str_replace(':range', "'2026-11-19', '2026-12-20 00:00:01'", $call), str_replace(':range', "null, '2026-12-20'", $call),
        str_replace(':range', "'2026-12-20', null", $call), str_replace(':range', "'-infinity', '2026-12-20'", $call),
        str_replace(':range', "'2026-12-20', 'infinity'", $call), str_replace(':range', "'2026-12-20', '2026-12-19'", $call),
    ];
    foreach ($refused as $sql) {
        expect(aulState($sql))->toBe('22023');
    }
    expect(aulState(str_replace(':range', "'2026-11-19', '2026-12-20'", $call)))->toBeNull();
})->with([
    'page' => ['select * from public.ai_usage_log_page(:range, null, null, null, false, 20)'],
    'costs' => ["select * from public.ai_usage_log_costs(:range, '{}')"],
    'counts' => ['select * from public.ai_usage_log_counts(:range, null)'],
    'waits' => ['select * from public.ai_usage_log_waits(:range)'],
]);

it('caps a page and the costs read at once', function (): void {
    foreach (['0', '1001', 'null'] as $limit) {
        expect(aulState("select * from public.ai_usage_log_page('2026-12-19', '2026-12-20', null, null, null, false, {$limit})"))->toBe('22023');
    }
    expect(aulState("select * from public.ai_usage_log_costs('2026-12-19', '2026-12-20', array(select g::text from generate_series(1, 1001) g))"))->toBe('22023')
        ->and(aulState("select * from public.ai_usage_log_costs('2026-12-19', '2026-12-20', null)"))->toBe('22023');
});

it('takes the readers back and gives them again', function (): void {
    $ulid = aulEvent('2026-12-20 08:00+07');
    aulMigrate(AUL_FUNCTIONS, 'down');
    try {
        expect((int) DB::connection('pgsql_admin')->scalar("select count(*) from pg_proc where proname like 'ai\\_usage\\_log\\_%'"))->toBe(0)
            ->and(DB::connection('pgsql_admin')->table('pg_policies')->where('tablename', 'ai_usage_events')->orderBy('policyname')->pluck('policyname')->all())
            ->toBe(['ai_usage_events_platform_write', 'ai_usage_events_site_isolation']);
    } finally {
        aulMigrate(AUL_FUNCTIONS, 'up');
    }
    aulMigrate(AUL_FUNCTIONS, 'up');

    expect(aulPage())->toBe([$ulid]);
});

it('indexes every month, picks up a build that stopped half way, and goes back', function (): void {
    $admin = DB::connection('pgsql_admin');
    $whole = aulIndex();
    expect($whole['valid'])->toBeTrue()->and($whole['indexed'])->toBe($whole['months']);

    aulMigrate(AUL_INDEX, 'down');
    try {
        expect(aulIndex()['valid'])->toBeNull();
        // a run that stopped after the parent's index and one month's, the next one left invalid
        $admin->statement('create index ai_usage_events_created_at_id_idx on only public.ai_usage_events (created_at, id)');
        $admin->statement('create index ai_usage_events_y2026m12_created_at_id_idx on public.ai_usage_events_y2026m12 (created_at, id)');
        $admin->statement("update pg_index set indisvalid = false where indexrelid = 'public.ai_usage_events_y2026m12_created_at_id_idx'::regclass");
        expect(aulIndex()['valid'])->toBeFalse();
    } finally {
        aulMigrate(AUL_INDEX, 'up');
    }
    expect(aulIndex())->toBe($whole);
    aulMigrate(AUL_INDEX, 'up');
    expect(aulIndex())->toBe($whole);
});

it('defines the time index as an append-only log wants it, on the table and on every month', function (): void {
    $definitions = array_column(DB::connection('pgsql_admin')->select(<<<'SQL'
        select regexp_replace(pg_get_indexdef(i.indexrelid), '^CREATE INDEX \S+ ON (ONLY )?public\.ai_usage_events\S* ', '') as def
        from pg_index i
        where i.indexrelid = to_regclass('public.ai_usage_events_created_at_id_idx')
           or i.indexrelid in (select inhrelid from pg_inherits where inhparent = to_regclass('public.ai_usage_events_created_at_id_idx'))
        SQL), 'def');

    expect($definitions)->toHaveCount(aulIndex()['months'] + 1)
        ->and(array_values(array_unique($definitions)))->toBe(['USING btree (created_at, id)']);
});

it('reads a page on the time index, backwards for the newest calls and forwards for the newer ones', function (): void {
    $edge = aulEvent('2026-12-20 08:00+07');
    aulEvent('2026-12-20 09:00+07');
    $index = 'ai_usage_events_y2026m12_created_at_id_idx';

    $first = aulPlan('null', 'false');
    expect($first)->toHaveCount(1)->and($first[0])->toStartWith("Index Scan Backward {$index} ");
    $older = aulPlan("'{$edge}'", 'false');
    expect($older)->toHaveCount(1)->and($older[0])->toStartWith("Index Scan Backward {$index} ")->toContain('(ROW(created_at, id) < ROW(');
    // turned round at the end: only the page itself is sorted
    $newer = aulPlan("'{$edge}'", 'true');
    expect($newer)->toHaveCount(2)->and($newer[0])->toBe('Sort')
        ->and($newer[1])->toStartWith("Index Scan Forward {$index} ")->toContain('(ROW(created_at, id) > ROW(');
});

it('gives up on a lock after five seconds instead of making the websites wait, and can be run again', function (string $step): void {
    $whole = aulIndex();
    config(['database.connections.aul_request' => config('database.connections.pgsql_admin')]);
    $request = DB::connection('aul_request');
    if ($step !== 'down') {
        aulMigrate(AUL_INDEX, 'down');
    }
    try {
        if ($step === 'attach') {
            DB::connection('pgsql_admin')->statement('create index ai_usage_events_y2026m12_created_at_id_idx on public.ai_usage_events_y2026m12 (created_at, id)');
        }
        // a request still open that has written to the log, or read it
        $request->beginTransaction();
        $request->statement($step === 'attach'
            ? 'select count(*) from public.ai_usage_events_y2026m12'
            : "insert into public.ai_usage_events (ulid, site_id, tenant_id, request_ulid, attempt, task, channel_id, status, created_at) values (repeat('A', 26), 1, 1, repeat('A', 26), 1, 'translate', 0, 'ok', '2026-12-20')");
        $state = null;
        $start = microtime(true);
        try {
            aulMigrate(AUL_INDEX, $step === 'down' ? 'down' : 'up');
        } catch (QueryException $e) {
            $state = $e->errorInfo[0] ?? null;
        }
        $waited = microtime(true) - $start;
        $left = aulIndex()['valid'];
    } finally {
        $request->rollBack();
        $request->disconnect();
        aulMigrate(AUL_INDEX, 'up');
    }

    expect($state)->toBe('55P03')->and($waited)->toBeGreaterThan(4.5)->toBeLessThan(15.0)
        // nothing half done is left in use: no index yet, one that waits for its last month, or the whole one
        ->and($left)->toBe(['parent' => null, 'attach' => false, 'down' => true][$step])
        ->and(aulIndex())->toBe($whole);
})->with(['the table\'s index' => ['parent'], 'attaching a month\'s' => ['attach'], 'going back' => ['down']]);
