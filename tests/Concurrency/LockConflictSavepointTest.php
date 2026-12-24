<?php

use App\Modules\Shared\Support\ConcurrencyError;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PgSql\Connection;

/*
 * What a lock conflict inside a savepoint (a nested DB::transaction) leaves behind, on real
 * PostgreSQL and the app's own connection (the pooler, where there is one): Laravel rolls back to the savepoint before it throws, so the outer
 * transaction runs on and commits. A statement refused with no savepoint of its own leaves it aborted.
 */
beforeEach(function (): void {
    seedTenancy();
});

function svpProbe(string $value): void
{
    DB::table('tenant_probes')->insert(['site_id' => 1, 'value' => $value, 'created_at' => now(), 'updated_at' => now()]);
}

/** @return list<mixed> what was committed, in the order written */
function svpCommitted(): array
{
    return DB::connection('pgsql_admin')->table('tenant_probes')->orderBy('id')->pluck('value')->all();
}

/** Runs $work in a savepoint and returns what it threw. */
function svpThrownFromSavepoint(Closure $work): Throwable
{
    try {
        DB::transaction($work);
    } catch (Throwable $e) {
        return $e;
    }

    throw new RuntimeException('Nothing was thrown.');
}

/** A second session, straight to PostgreSQL, so it can wait for a lock while this process carries on. */
function svpSession(): Connection
{
    /** @var array{host: string, port: int|string, database: string, username: string, password: string} $c */
    $c = config('database.connections.pgsql_admin');
    $quote = fn (int|string $v): string => "'".addcslashes((string) $v, "'\\")."'";
    $conn = pg_connect(sprintf('host=%s port=%s dbname=%s user=%s password=%s', $quote($c['host']), $quote($c['port']), $quote($c['database']), $quote($c['username']), $quote($c['password'])), PGSQL_CONNECT_FORCE_NEW);
    assert($conn instanceof Connection);

    return $conn;
}

it('keeps the outer transaction usable after a real deadlock inside a savepoint', function (): void {
    $rival = svpSession();
    // only the app's session looks for the deadlock, so it is the one PostgreSQL fails
    pg_query($rival, "SET deadlock_timeout = '1min'");
    pg_query($rival, "SET lock_timeout = '15s'");
    pg_query($rival, 'BEGIN');
    pg_query($rival, 'SELECT pg_advisory_xact_lock(770002)');
    $rivalPid = pg_get_pid($rival);

    try {
        app(Tenancy::class)->enter(1, function () use ($rival, $rivalPid): void {
            svpProbe('before');

            $thrown = svpThrownFromSavepoint(function () use ($rival, $rivalPid): void {
                svpProbe('inside');
                DB::select('select pg_advisory_xact_lock(770001)');
                pg_send_query($rival, 'SELECT pg_advisory_xact_lock(770001)');

                $waiting = false;
                for ($i = 0; $i < 1000 && ! $waiting; $i++) {
                    usleep(10_000);
                    $waiting = DB::selectOne("select 1 from pg_locks where pid = ? and locktype = 'advisory' and not granted", [$rivalPid]) !== null;
                }
                expect($waiting)->toBeTrue();

                DB::select('select pg_advisory_xact_lock(770002)'); // closes the cycle
            });

            expect($thrown)->toBeInstanceOf(DeadlockException::class)
                ->and($thrown->getPrevious()?->getCode())->toBe('40P01')
                ->and(ConcurrencyError::is($thrown))->toBeTrue()
                ->and(DB::transactionLevel())->toBe(1);

            // the savepoint's lock was given back with it: the rival now gets what it waited for
            $granted = pg_get_result($rival);
            assert($granted !== false);
            expect(pg_result_status($granted))->toBe(PGSQL_TUPLES_OK);

            svpProbe('after');
        });
    } finally {
        pg_close($rival);
    }

    expect(svpCommitted())->toBe(['before', 'after']);
});

it('keeps the outer transaction usable after a real serialization failure inside a savepoint', function (): void {
    $admin = DB::connection('pgsql_admin');
    $admin->table('tenant_probes')->insert(['site_id' => 1, 'value' => 'contended', 'created_at' => now(), 'updated_at' => now()]);

    DB::transaction(function () use ($admin): void {
        DB::statement('set transaction isolation level repeatable read');
        DB::select("select set_config('app.current_site_id', '1', true)");
        svpProbe('before'); // the snapshot is taken by now
        $admin->table('tenant_probes')->where('value', 'contended')->update(['value' => 'changed-meanwhile']);

        $thrown = svpThrownFromSavepoint(function (): void {
            svpProbe('inside');
            DB::table('tenant_probes')->where('value', 'contended')->update(['value' => 'mine']);
        });

        expect($thrown)->toBeInstanceOf(DeadlockException::class)
            ->and($thrown->getPrevious()?->getCode())->toBe('40001')
            ->and(ConcurrencyError::is($thrown))->toBeTrue();

        svpProbe('after');
    });

    expect(svpCommitted())->toBe(['changed-meanwhile', 'before', 'after']);
});

it('recovers a savepoint that ends on "current transaction is aborted"', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        svpProbe('before');

        $thrown = svpThrownFromSavepoint(function (): void {
            svpProbe('inside');
            try {
                DB::select('select 1/0');
            } catch (QueryException) {
                // swallowed with no savepoint of its own
            }
            DB::select('select 1');
        });

        expect($thrown->getCode())->toBe('25P02')
            ->and(ConcurrencyError::is($thrown))->toBeTrue();

        svpProbe('after');
    });

    expect(svpCommitted())->toBe(['before', 'after']);
});

it('leaves the transaction aborted when the refused statement had no savepoint', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        svpProbe('before');

        try {
            DB::statement("do \$\$ begin raise exception 'deadlock detected' using errcode = '40P01'; end \$\$");
        } catch (QueryException) {
            // nothing to roll back to
        }

        expect(fn () => svpProbe('after'))->toThrow(QueryException::class, 'current transaction is aborted');
    });

    expect(svpCommitted())->toBe([]);
});
