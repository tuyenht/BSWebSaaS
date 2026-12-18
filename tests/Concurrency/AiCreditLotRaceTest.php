<?php

use App\Modules\Admin\Support\Ai\AiQuotaBook;
use App\Modules\Admin\Support\Ai\AiUsageLedger;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Database\Connection as DbConnection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PgSql\Connection;
use PgSql\Result;

/*
 * AI credit lots under real races (migration 2137_01_01_000100). Every charge of a customer's month
 * locks the month's row first, then the lots that pay, soonest expiry first; a lot shared by two months
 * is re-read after its row lock is granted. A hold locks neither, so a hold and a charge never wait on
 * each other in a cycle.
 *
 * Two sessions: the first works in an open transaction on a Laravel connection; the rival, a session
 * outside Laravel (app_user through PgBouncer), sends its statement without waiting for it; the first
 * commits only once Postgres shows the rival waiting on it (pg_locks), so no sleep decides the order.
 * The rival gives up a lock after 10 s, so a test that goes wrong fails instead of hanging.
 *
 * seedTenancy: tenant 1 owns sites 1 and 2.
 */

beforeEach(function (): void {
    seedTenancy();
    resetAiLedger();
    DB::connection('pgsql_admin')->statement('truncate billing_checkouts, billing_discount_groups, billing_items restart identity cascade');
});

afterEach(function (): void {
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate ai_usage_holds, ai_usage_events, ai_usage_monthly, ai_usage_daily, ai_credit_lots restart identity');
    $admin->statement('truncate billing_checkouts, billing_discount_groups, billing_items restart identity cascade');
});

/** A paid top-up of $units words for tenant 1; its ulid. */
function aclrTopup(int $units): string
{
    $admin = DB::connection('pgsql_admin');
    $item = (int) $admin->table('billing_items')->insertGetId([
        'code' => 'aclr.'.Str::lower(Str::random(12)), 'kind' => 'ai_pack', 'recurrence' => 'once', 'scope' => 'account',
        'book' => 'words', 'units' => $units, 'valid_months' => 12,
    ]);
    $ulid = (string) Str::ulid();
    $admin->transaction(function () use ($admin, $item, $ulid): void {
        $id = (int) $admin->table('billing_checkouts')->insertGetId([
            'ulid' => $ulid, 'code' => Str::upper(Str::random(10)), 'tenant_id' => 1, 'site_id' => 1, 'purpose' => 'topup',
            'net_vnd' => 100_000, 'vat_vnd' => 0, 'amount_vnd' => 100_000, 'pricing_version' => 1,
            'status' => 'open', 'gateway' => 'self', 'expires_at' => now()->addDays(3),
        ]);
        $admin->table('billing_checkout_lines')->insert([
            'checkout_id' => $id, 'item_id' => $item, 'label' => 'Gói AI', 'quantity' => 1, 'unit_price_vnd' => 100_000,
            'net_vnd' => 100_000, 'tax_code' => 'none', 'vat_rate_bp' => 0,
        ]);
    });
    $admin->table('billing_checkouts')->where('ulid', $ulid)->update([
        'status' => 'paid', 'gateway_ref' => 'FT'.Str::upper(Str::random(10)), 'received_vnd' => 100_000, 'paid_at' => now(), 'applied_at' => now(),
    ]);

    return $ulid;
}

/** A lot of $units words for tenant 1, from a paid top-up through the grant; its id. */
function aclrLot(int $units): int
{
    DB::scalar('select public.ai_credit_grant(?)', [aclrTopup($units)]);

    return (int) DB::connection('pgsql_admin')->table('ai_credit_lots')->orderByDesc('id')->value('id');
}

function aclrLeft(int $lot): int
{
    return (int) DB::connection('pgsql_admin')->table('ai_credit_lots')->where('id', $lot)->value('units_left');
}

/** The settle statement for $site (named arguments, literals only). */
function aclrSettleSql(int $site, int $units, int $limit, ?string $hold): string
{
    $ulid = (string) Str::ulid();

    return sprintf(
        "SELECT set_config('app.current_site_id', '%d', true); "
        ."SELECT outcome, used, held, from_lots, lots_left FROM public.ai_usage_settle(p_ulid => '%s', p_request_ulid => '%s', "
        ."p_attempt => 1::smallint, p_part => null, p_task => 'translate', p_channel_id => 1, p_key_id => 1, p_status => 'ok', "
        .'p_error_code => null, p_input_tokens => 0, p_output_tokens => 0, p_cache_read_tokens => 0, p_cache_write_tokens => 0, '
        ."p_images => 0::smallint, p_search_calls => 0::smallint, p_cost_micro_usd => 100, p_book => 'words', p_units => %d, "
        ."p_hold_ulid => %s, p_limit => %d, p_period => '%s'::date, p_latency_ms => null, p_user_id => null)",
        $site, $ulid, $ulid, $units, $hold === null ? 'null' : "'".$hold."'", $limit, app(AiQuotaBook::class)->period(),
    );
}

/**
 * The settle of $site on $db inside the open transaction (its context set locally).
 *
 * @return array<string, int|string>
 */
function aclrSettleOn(DbConnection $db, int $site, int $units, int $limit, ?string $hold): array
{
    [$context, $settle] = explode('; ', aclrSettleSql($site, $units, $limit, $hold), 2);
    $db->select($context);

    return aclrRow((array) $db->selectOne($settle));
}

/**
 * @param  array<string, mixed>  $row
 * @return array<string, int|string>
 */
function aclrRow(array $row): array
{
    return array_map(static fn (mixed $v): int|string => is_numeric($v) ? (int) $v : (string) $v, $row);
}

/** A second app_user session outside Laravel, that can send a query without waiting for it. */
function aclrSession(): Connection
{
    /** @var array{host: string, port: int|string, database: string, username: string, password: string} $c */
    $c = config('database.connections.pgsql');
    $quote = fn (int|string $v): string => "'".addcslashes((string) $v, "'\\")."'";
    $conn = pg_connect(sprintf('host=%s port=%s dbname=%s user=%s password=%s', $quote($c['host']), $quote($c['port']), $quote($c['database']), $quote($c['username']), $quote($c['password'])), PGSQL_CONNECT_FORCE_NEW);
    expect($conn)->toBeInstanceOf(Connection::class);
    assert($conn instanceof Connection);

    return $conn;
}

/**
 * Runs $first in an open transaction on $db, sends $rival (statements, no BEGIN/COMMIT) from a second
 * session, commits once that session waits on $db's transaction, and gives what $first returned and
 * the rival's last result before its COMMIT (a row, or the SQLSTATE it failed with).
 *
 * @return array{first: mixed, rival: array<string, int|string>|string}
 */
function aclrRace(DbConnection $db, Closure $first, string $rival): array
{
    $other = aclrSession();
    $db->beginTransaction();
    try {
        $mine = $first($db);
        $pid = (int) $db->scalar('select pg_backend_pid()');
        expect(pg_send_query($other, "BEGIN; SET LOCAL lock_timeout = '10s'; {$rival}; COMMIT"))->toBeTrue();
        $db->statement(sprintf(<<<'SQL'
            DO $$
            BEGIN
                FOR i IN 1..2000 LOOP
                    IF EXISTS (SELECT 1 FROM pg_locks l WHERE NOT l.granted AND %d = ANY (pg_blocking_pids(l.pid))) THEN
                        RETURN;
                    END IF;
                    PERFORM pg_sleep(0.01);
                END LOOP;
                RAISE EXCEPTION 'the rival never waited on the first';
            END $$
            SQL, $pid));
        $db->commit();
    } finally {
        while ($db->transactionLevel() > 0) {
            $db->rollBack();
        }
    }

    $results = [];
    while (($result = pg_get_result($other)) !== false) {
        $results[] = $result;
    }
    pg_close($other);
    $last = null;
    foreach ($results as $result) {
        if (pg_result_status($result) === PGSQL_FATAL_ERROR) {
            return ['first' => $mine, 'rival' => (string) pg_result_error_field($result, PGSQL_DIAG_SQLSTATE)];
        }
        if (pg_result_status($result) === PGSQL_TUPLES_OK) {
            $last = $result;
        }
    }
    assert($last instanceof Result);
    $row = pg_fetch_assoc($last);

    return ['first' => $mine, 'rival' => aclrRow(is_array($row) ? $row : [])];
}

/** A hold through the app's ledger (its own connection, lock_timeout 3 s): the units left, null, or the SQLSTATE. */
function aclrHold(int $site, int $units, int $limit, ?string $ulid = null): int|string|null
{
    try {
        return app(Tenancy::class)->enter($site, fn (): ?int => app(AiUsageLedger::class)->hold(
            $ulid ?? (string) Str::ulid(), app(AiQuotaBook::class)->period(), 'words', $units, $limit, 300,
        ));
    } catch (QueryException $e) {
        return is_string($e->errorInfo[0] ?? null) ? $e->errorInfo[0] : 'unknown';
    }
}

/**
 * A charge without a hold through the app connection (site context), committed.
 *
 * @return array<string, int|string>
 */
function aclrSettle(int $site, int $units, int $limit): array
{
    return app(Tenancy::class)->enter($site, fn (): array => aclrSettleOn(DB::connection(), $site, $units, $limit, null));
}

it('lets one of two charges of a month take the last lot units: the other waits on the month, then clamps', function (): void {
    $lot = aclrLot(50);
    expect(aclrSettle(1, 140, 100))->toMatchArray(['used' => 140, 'from_lots' => 40, 'lots_left' => 10]);
    $hold = (string) Str::ulid();
    expect(aclrHold(1, 10, 100, $hold))->toBe(0);

    $race = aclrRace(
        DB::connection('pgsql_admin'),
        fn (DbConnection $db): array => aclrSettleOn($db, 1, 10, 100, $hold),
        aclrSettleSql(2, 10, 100, null),
    );

    expect($race['first'])->toBe(['outcome' => 'settled', 'used' => 150, 'held' => 0, 'from_lots' => 50, 'lots_left' => 0])
        ->and($race['rival'])->toBe(['outcome' => 'clamped', 'used' => 150, 'held' => 0, 'from_lots' => 50, 'lots_left' => 0])
        ->and(aclrLeft($lot))->toBe(0)
        ->and((array) DB::connection('pgsql_admin')->table('ai_usage_monthly')->where('tenant_id', 1)->first(['words_used', 'words_from_lots']))
        ->toBe(['words_used' => 150, 'words_from_lots' => 50]);
});

it('makes a charge that waited on a lot another month was spending take only what is left of it', function (): void {
    $lot = aclrLot(15);
    $hold = (string) Str::ulid();
    expect(aclrHold(2, 10, 0, $hold))->toBe(5);

    // another month's charge (at the month boundary) takes 10 of the lot and holds its row
    $race = aclrRace(
        DB::connection('pgsql_admin'),
        fn (DbConnection $db): int => $db->update('update ai_credit_lots set units_left = units_left - 10, updated_at = now() where id = ?', [$lot]),
        aclrSettleSql(2, 10, 0, $hold),
    );

    expect($race['first'])->toBe(1)
        ->and($race['rival'])->toBe(['outcome' => 'clamped', 'used' => 5, 'held' => 0, 'from_lots' => 5, 'lots_left' => 0])
        ->and(aclrLeft($lot))->toBe(0)
        ->and((array) DB::connection('pgsql_admin')->table('ai_usage_events')->first(['units_charged', 'error_code']))
        ->toBe(['units_charged' => 5, 'error_code' => 'over_limit']);
});

it('lets a hold run while a charge holds the month and the lot, counting that charge\'s hold still', function (): void {
    $lot = aclrLot(30);
    $hold = (string) Str::ulid();
    expect(aclrHold(1, 10, 0, $hold))->toBe(20);

    $admin = DB::connection('pgsql_admin');
    $admin->beginTransaction();
    try {
        expect(aclrSettleOn($admin, 1, 10, 0, $hold))->toMatchArray(['outcome' => 'settled', 'from_lots' => 10, 'lots_left' => 20]);
        // the hold waits on nothing (lock_timeout 3 s): it sees the lot and the hold as committed
        expect(aclrHold(2, 21, 0))->toBeNull()
            ->and(aclrHold(2, 20, 0))->toBe(0);
    } finally {
        $admin->commit();
    }

    expect(aclrLeft($lot))->toBe(20)
        ->and(aclrHold(2, 1, 0))->toBeNull();
});

it('makes a charge without a hold wait for a hold being taken, then count it', function (): void {
    $lot = aclrLot(30);

    $race = aclrRace(
        DB::connection('pgsql_admin'),
        function (DbConnection $db): int {
            $db->select("select set_config('app.current_site_id', '1', true)");

            return (int) $db->scalar('select public.ai_usage_hold(?, ?::date, ?, ?::bigint, ?::bigint, ?::integer)', [
                (string) Str::ulid(), app(AiQuotaBook::class)->period(), 'words', 25, 0, 300,
            ]);
        },
        aclrSettleSql(2, 10, 0, null),
    );

    expect($race['first'])->toBe(5)
        ->and($race['rival'])->toBe(['outcome' => 'clamped', 'used' => 5, 'held' => 25, 'from_lots' => 5, 'lots_left' => 25])
        ->and(aclrLeft($lot))->toBe(25);
});

it('gives one lot when two confirmations grant it at the same moment', function (): void {
    $ulid = aclrTopup(700);

    $race = aclrRace(
        DB::connection(),
        fn (DbConnection $db): string => (string) $db->scalar('select public.ai_credit_grant(?)', [$ulid]),
        "SELECT public.ai_credit_grant('{$ulid}') AS lot",
    );

    expect($race['first'])->toBe($ulid)
        ->and($race['rival'])->toBe(['lot' => $ulid])
        ->and(DB::connection('pgsql_admin')->table('ai_credit_lots')->get(['ulid', 'units_total', 'units_left'])->map(fn ($r) => (array) $r)->all())
        ->toBe([['ulid' => $ulid, 'units_total' => 700, 'units_left' => 700]]);
});
