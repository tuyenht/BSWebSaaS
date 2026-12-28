<?php

use App\Modules\Tenancy\Models\Site;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PgSql\Connection;

/*
 * `tenants.live_site_count` counts each customer's websites that are not in the trash, kept by the trigger
 * sites_live_site_count (2070_01_01_000100) in the writer's own transaction, whatever writes `sites`.
 * The writes here go through the app's own connection (app_user), so the trigger is shown to run with the
 * app's rights. customers:reconcile-site-counts corrects a count that drifted, and a second run finds
 * nothing. The migration's fill counts by exactly the trigger's rule. Two writers on one customer, and a
 * writer with the reconcile, are interleaved on two real sessions (the second a libpq session, so a
 * statement can be sent without waiting for it); no sleep decides the order, a wait on the lock does.
 */

beforeEach(function (): void {
    seedTenancy(); // customer T1 (id 1) with websites A (1) and B (2)
    DB::connection('pgsql_admin')->table('tenants')->insert([
        'ulid' => (string) Str::ulid(), 'name' => 'T2', 'settings' => '{}', 'created_at' => now(), 'updated_at' => now(),
    ]);
});

/** @return array<int, int> live_site_count by customer id */
function lscCounts(): array
{
    return array_map('intval', DB::table('tenants')->orderBy('id')->pluck('live_site_count', 'id')->all());
}

/** A website of $tenant, written by the app (app_user); its id. */
function lscSite(int $tenant, string $name, array $attributes = []): int
{
    return (int) DB::table('sites')->insertGetId($attributes + [
        'ulid' => (string) Str::ulid(), 'tenant_id' => $tenant, 'name' => $name, 'status' => 'active',
        'created_at' => now(), 'updated_at' => now(),
    ]);
}

it('counts the live websites of each customer through every change a website goes through', function (): void {
    expect(lscCounts())->toBe([1 => 2, 2 => 0]);

    $c = lscSite(1, 'C');
    expect(lscCounts())->toBe([1 => 3, 2 => 0]);

    // into the trash and back, through the model as the screens do it
    Site::query()->findOrFail($c)->delete();
    expect(lscCounts())->toBe([1 => 2, 2 => 0]);
    Site::withTrashed()->findOrFail($c)->restore();
    expect(lscCounts())->toBe([1 => 3, 2 => 0]);

    // a rename, or a second trash time, changes nothing
    DB::table('sites')->where('id', $c)->update(['name' => 'C mới']);
    expect(lscCounts())->toBe([1 => 3, 2 => 0]);

    // handed over to another customer: one leaves, one arrives
    DB::table('sites')->where('id', $c)->update(['tenant_id' => 2]);
    expect(lscCounts())->toBe([1 => 2, 2 => 1]);

    // a website in the trash handed over counts for neither
    $d = lscSite(1, 'D', ['deleted_at' => now()]);
    expect(lscCounts())->toBe([1 => 2, 2 => 1]);
    DB::table('sites')->where('id', $d)->update(['tenant_id' => 2, 'deleted_at' => now()->addMinute()]);
    expect(lscCounts())->toBe([1 => 2, 2 => 1]);
    // restored and handed back in one write
    DB::table('sites')->where('id', $d)->update(['tenant_id' => 1, 'deleted_at' => null]);
    expect(lscCounts())->toBe([1 => 3, 2 => 1]);

    // deleted for good, live or from the trash
    DB::table('sites')->where('id', $c)->delete();
    expect(lscCounts())->toBe([1 => 3, 2 => 0]);
    DB::table('sites')->where('id', $d)->update(['deleted_at' => now()]);
    DB::table('sites')->where('id', $d)->delete();
    expect(lscCounts())->toBe([1 => 2, 2 => 0]);

    // one statement over many websites
    DB::table('sites')->where('tenant_id', 1)->update(['deleted_at' => now()]);
    expect(lscCounts())->toBe([1 => 0, 2 => 0]);
    DB::table('sites')->where('tenant_id', 1)->update(['deleted_at' => null, 'tenant_id' => 2]);
    expect(lscCounts())->toBe([1 => 0, 2 => 2]);
});

it('never fails a website delete over a count that drifted low, and lets a customer be deleted with its websites', function (): void {
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['live_site_count' => 0]);

    DB::table('sites')->where('id', 1)->delete();
    expect(lscCounts()[1])->toBe(0);

    lscSite(2, 'E');
    DB::connection('pgsql_admin')->table('tenants')->where('id', 2)->delete(); // ON DELETE CASCADE takes E
    expect(DB::table('tenants')->where('id', 2)->exists())->toBeFalse()
        ->and(DB::table('sites')->where('name', 'E')->exists())->toBeFalse();
});

it('refuses a negative count', function (): void {
    expect(fn () => DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['live_site_count' => -1]))
        ->toThrow(QueryException::class, 'tenants_live_site_count_check');
});

it('corrects a drifted count, logs it, and finds nothing on the next run', function (): void {
    $admin = DB::connection('pgsql_admin');
    // T1 (two live websites) says 7, a trashed customer with one live website says 0
    $admin->table('tenants')->where('id', 1)->update(['live_site_count' => 7]);
    $admin->table('tenants')->where('id', 2)->update(['deleted_at' => now()]);
    lscSite(2, 'F');
    $admin->table('tenants')->where('id', 2)->update(['live_site_count' => 0]);
    $t1 = trim((string) $admin->table('tenants')->where('id', 1)->value('ulid'));

    $this->artisan('customers:reconcile-site-counts', ['--chunk' => 1])
        ->expectsOutputToContain("{$t1}: 7 → 2")
        ->expectsOutputToContain('Checked 2 customer(s); corrected 2.')
        ->assertSuccessful();
    expect(lscCounts())->toBe([1 => 2, 2 => 1]);

    $this->artisan('customers:reconcile-site-counts')->expectsOutputToContain('corrected 0.')->assertSuccessful();
});

it('fills the count of the customers that exist by the trigger\'s own rule, and runs down and up again', function (): void {
    $fill = require base_path('database/migrations/2070_01_01_000100_add_live_site_count_to_tenants.php');
    $index = require base_path('database/migrations/2070_01_01_000200_index_and_validate_live_site_count.php');
    $admin = DB::connection('pgsql_admin');
    $previous = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');

    try {
        $index->down();
        $fill->down();
        expect($admin->getSchemaBuilder()->hasColumn('tenants', 'live_site_count'))->toBeFalse();

        // written before the column: a website in the trash, a customer with none, a customer in the
        // trash with a live website, a customer with three
        $admin->table('sites')->where('id', 2)->update(['deleted_at' => now()]);
        $admin->table('tenants')->where('id', 2)->update(['deleted_at' => now()]);
        foreach (['G', 'H', 'I'] as $name) {
            $admin->table('sites')->insert(['ulid' => (string) Str::ulid(), 'tenant_id' => 2, 'name' => $name, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        }
        $admin->table('tenants')->insert(['ulid' => (string) Str::ulid(), 'name' => 'T3', 'settings' => '{}', 'created_at' => now(), 'updated_at' => now()]);

        $fill->up();
        $index->up();
    } finally {
        if (! $admin->getSchemaBuilder()->hasColumn('tenants', 'live_site_count')) {
            $fill->up();
        }
        $index->up();
        DB::setDefaultConnection($previous);
    }

    expect(lscCounts())->toBe([1 => 1, 2 => 3, 3 => 0])
        ->and($admin->scalar("select convalidated from pg_constraint where conname = 'tenants_live_site_count_check'"))->toBeTrue()
        ->and($admin->scalar("select indisvalid from pg_index where indexrelid = to_regclass('tenants_live_site_count_order_index')"))->toBeTrue();

    // a second run writes nothing and changes nothing
    DB::setDefaultConnection('pgsql_admin');
    try {
        $fill->up();
        $index->up();
    } finally {
        DB::setDefaultConnection($previous);
    }
    expect(lscCounts())->toBe([1 => 1, 2 => 3, 3 => 0]);
    $this->artisan('customers:reconcile-site-counts')->expectsOutputToContain('corrected 0.')->assertSuccessful();
});

/** A second session of the privileged role, outside Laravel, that can send a statement without waiting for it. */
function lscSession(): Connection
{
    /** @var array{host: string, port: int|string, database: string, username: string, password: string} $c */
    $c = config('database.connections.pgsql_admin');
    $quote = fn (int|string $v): string => "'".addcslashes((string) $v, "'\\")."'";
    $conn = pg_connect(sprintf('host=%s port=%s dbname=%s user=%s password=%s', $quote($c['host']), $quote($c['port']), $quote($c['database']), $quote($c['username']), $quote($c['password'])), PGSQL_CONNECT_FORCE_NEW);
    expect($conn)->toBeInstanceOf(Connection::class);
    assert($conn instanceof Connection);
    // a test that goes wrong fails instead of hanging: a lock wait ends after 20s, an idle open transaction after 30s
    pg_query($conn, "SET lock_timeout = '20s'");
    pg_query($conn, "SET idle_in_transaction_session_timeout = '30s'");

    return $conn;
}

/** Every result of what $conn sent last, then the session closed; true when none failed. */
function lscFinish(Connection $conn): bool
{
    $ok = true;
    while (($result = pg_get_result($conn)) !== false) {
        $ok = $ok && in_array(pg_result_status($result), [PGSQL_TUPLES_OK, PGSQL_COMMAND_OK], true);
    }
    pg_close($conn);

    return $ok;
}

it('keeps the count exact when two writers change the same customer at once', function (): void {
    $other = lscSession();
    $otherPid = (int) pg_fetch_result((pg_query($other, 'select pg_backend_pid()') ?: throw new RuntimeException('no pid')), 0, 0);
    $committed = false;

    $app = DB::connection();
    $app->beginTransaction();
    try {
        // writer A adds a website to customer 1 and has not committed: it holds the customer's row
        lscSite(1, 'C');
        // writer B trashes another website of the same customer and commits; its trigger must wait for A
        pg_send_query($other, 'BEGIN; UPDATE sites SET deleted_at = now() WHERE id = 2; COMMIT');
        for ($i = 0; $i < 2000 && (int) $app->scalar('select count(*) from pg_locks where pid = ? and not granted', [$otherPid]) === 0; $i++) {
            usleep(10_000);
        }
        expect($app->scalar('select count(*) from pg_locks where pid = ? and not granted', [$otherPid]))->toBeGreaterThan(0, 'B never waited for A')
            ->and(pg_connection_busy($other))->toBeTrue();
        $app->commit();
    } finally {
        while ($app->transactionLevel() > 0) {
            $app->rollBack();
        }
        $committed = lscFinish($other);
    }

    expect($committed)->toBeTrue()
        ->and(lscCounts())->toBe([1 => 2, 2 => 0])  // two before, +1 (C), -1 (B): neither change lost nor counted twice
        ->and(DB::table('sites')->where('tenant_id', 1)->whereNull('deleted_at')->count())->toBe(2);
});

it('lets the reconcile wait for a writer that has not committed, then count it and correct only what drifted', function (): void {
    $writer = lscSession();
    // customer 2 drifted; customer 1 is written by a transaction that is still open when the reconcile starts
    DB::connection('pgsql_admin')->table('tenants')->where('id', 2)->update(['live_site_count' => 5]);
    pg_query($writer, 'BEGIN');
    pg_query($writer, sprintf("INSERT INTO sites (ulid, tenant_id, name, status, created_at, updated_at) VALUES ('%s', 1, 'C', 'active', now(), now())", (string) Str::ulid()));
    // the writer commits as soon as another backend waits for it: the reconcile locking customer 1
    pg_send_query($writer, <<<'SQL'
        DO $$
        BEGIN
            FOR i IN 1..2000 LOOP
                IF EXISTS (SELECT 1 FROM pg_locks l WHERE NOT l.granted AND pg_backend_pid() = ANY (pg_blocking_pids(l.pid))) THEN
                    RETURN;
                END IF;
                PERFORM pg_sleep(0.01);
            END LOOP;
            RAISE EXCEPTION 'nothing waited for this transaction';
        END $$;
        COMMIT
        SQL);

    try {
        $this->artisan('customers:reconcile-site-counts')
            ->expectsOutputToContain('Checked 2 customer(s); corrected 1.')
            ->assertSuccessful();
    } finally {
        $committed = lscFinish($writer);
    }

    expect($committed)->toBeTrue('the writer never saw the reconcile wait')
        ->and(lscCounts())->toBe([1 => 3, 2 => 0]); // the writer's website counted once; the drift corrected
    $this->artisan('customers:reconcile-site-counts')->expectsOutputToContain('corrected 0.')->assertSuccessful();
});
