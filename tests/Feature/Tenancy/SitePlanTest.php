<?php

use App\Modules\Admin\Support\Ai\AiWordQuota;
use App\Modules\Provisioning\Actions\ProvisionSite;
use App\Modules\Provisioning\Data\ProvisionSiteData;
use App\Modules\Tenancy\Actions\ChangeCustomerPlan;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Models\Plan;
use App\Modules\Tenancy\Models\PlanFeature;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Models\TenantHistory;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use PgSql\Connection;

/*
 * A website carries a copy of its customer's plan, sites.plan_id. The customer's plan (tenants.plan_id)
 * stays the source: ChangeCustomerPlan writes both in one transaction, ProvisionSite gives a new website
 * its customer's plan, and tenancy:backfill-site-plans fills the websites made before the column.
 * Deleting a plan a website is on is refused (RESTRICT). What one website may do (Entitlement) is read
 * from the plan it carries, its customer's while it carries none; what the whole customer may do (the
 * AI word quota, how many websites) from the customer's plan (tests/Feature/Tenancy/WebsitePlanEntitlementTest.php).
 */

const SP_ADD = 'migrations/2115_01_01_000000_add_plan_id_to_sites.php';

const SP_INDEX = 'migrations/2115_01_01_000100_index_and_validate_sites_plan_id.php';

beforeEach(function (): void {
    seedTenancy(); // customer T1 (id 1) with websites A (1) and B (2)
    DB::connection('pgsql_admin')->statement('truncate tenant_history, tenant_users, users restart identity cascade');
    deleteAllPlans();
    truncateRbac();
    Cache::flush();
});

function spPlan(string $name, array $grants = []): Plan
{
    $plan = Plan::query()->create(['key' => 'sp-'.strtolower((string) Str::ulid()), 'name' => $name, 'is_active' => true, 'sort_order' => 1]);
    foreach ($grants as $key => $value) {
        PlanFeature::query()->create(['plan_id' => $plan->id, 'feature_key' => $key, 'value' => $value]);
    }

    return $plan;
}

/** A second customer with one website, written on the privileged connection; returns [tenant id, site id]. */
function spOtherCustomer(?int $planId = null): array
{
    $admin = DB::connection('pgsql_admin');
    $tenant = (int) $admin->table('tenants')->insertGetId([
        'ulid' => (string) Str::ulid(), 'name' => 'T2', 'settings' => '{}', 'plan_id' => $planId, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $site = (int) $admin->table('sites')->insertGetId([
        'ulid' => (string) Str::ulid(), 'tenant_id' => $tenant, 'name' => 'C', 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
    ]);

    return [$tenant, $site];
}

/** @return array<int, int|null> site id => its plan, every website (trashed ones too) */
function spSitePlans(): array
{
    return DB::connection('pgsql_admin')->table('sites')->orderBy('id')->pluck('plan_id', 'id')
        ->map(fn (mixed $plan): ?int => $plan === null ? null : (int) $plan)->all();
}

/** Websites whose plan is not their customer's. */
function spDrift(): int
{
    return (int) DB::connection('pgsql_admin')->scalar(
        'select count(*) from sites s join tenants t on t.id = s.tenant_id where s.plan_id is distinct from t.plan_id',
    );
}

/** Runs $work with the privileged connection as the default (CONCURRENTLY and ALTER need it, outside a transaction). */
function spAsAdmin(Closure $work): void
{
    $original = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');
    try {
        $work();
    } finally {
        DB::setDefaultConnection($original);
    }
}

/** @return array{column: array<string, mixed>|null, key: array<string, mixed>|null, index: array<string, mixed>|null} */
function spSchema(): array
{
    $admin = DB::connection('pgsql_admin');
    $column = $admin->selectOne("select data_type, is_nullable, column_default from information_schema.columns where table_schema = current_schema() and table_name = 'sites' and column_name = 'plan_id'");
    $key = $admin->selectOne(
        "select confrelid::regclass::text as refers_to, confdeltype, convalidated, pg_get_constraintdef(oid) as def
         from pg_constraint where conrelid = 'sites'::regclass and conname = 'sites_plan_id_foreign'",
    );
    $index = $admin->selectOne("select pg_get_indexdef(i.indexrelid) as def, i.indisvalid from pg_index i where i.indexrelid = to_regclass('sites_plan_id_index')");

    return [
        'column' => $column === null ? null : (array) $column,
        'key' => $key === null ? null : (array) $key,
        'index' => $index === null ? null : (array) $index,
    ];
}

const SP_SCHEMA = [
    'column' => ['data_type' => 'bigint', 'is_nullable' => 'YES', 'column_default' => null],
    'key' => ['refers_to' => 'plans', 'confdeltype' => 'r', 'convalidated' => true, 'def' => 'FOREIGN KEY (plan_id) REFERENCES plans(id) ON DELETE RESTRICT'],
    'index' => ['def' => 'CREATE INDEX sites_plan_id_index ON public.sites USING btree (plan_id) WHERE (plan_id IS NOT NULL)', 'indisvalid' => true],
];

it('adds a nullable plan to every website, a validated RESTRICT key to plans and a partial index for the delete lookup', function (): void {
    expect(spSchema())->toBe(SP_SCHEMA);

    // the lookup a plan delete runs (ri_restrict) can take the index
    $plan = DB::connection('pgsql_admin')->transaction(function (): string {
        DB::connection('pgsql_admin')->statement('SET LOCAL enable_seqscan = off');

        return implode("\n", array_map(fn (object $row): string => (string) $row->{'QUERY PLAN'},
            DB::connection('pgsql_admin')->select('EXPLAIN SELECT 1 FROM ONLY sites x WHERE plan_id = 1 FOR KEY SHARE OF x')));
    });
    expect($plan)->toContain('sites_plan_id_index')->not->toContain('Seq Scan');
});

it('goes down and up again cleanly, each twice, and waits for a lock only briefly, retrying before it stops', function (): void {
    /** @var Migration $add */
    $add = require database_path(SP_ADD);
    /** @var Migration $index */
    $index = require database_path(SP_INDEX);
    $admin = DB::connection('pgsql_admin');
    $sessionWait = $admin->scalar('SHOW lock_timeout');
    $holderConfig = config('database.connections.pgsql_admin');

    try {
        spAsAdmin(function () use ($add, $index): void {
            $index->down();
            $index->down();
            $add->down();
            $add->down();
        });
        expect(spSchema())->toBe(['column' => null, 'key' => null, 'index' => null]);

        // another session reads sites in an open transaction for longer than every try waits: the run stops, nothing changed
        $add->lockWait = '200ms';
        $add->attempts = 2;
        $add->pause = 50_000;
        $app = DB::connection();
        $app->beginTransaction();
        try {
            $app->statement('LOCK TABLE sites IN ACCESS SHARE MODE');
            spAsAdmin(fn () => expect(fn () => $add->up())->toThrow(RuntimeException::class, 'lock timeout (55P03) while adding sites.plan_id, on try 2 of 2'));
        } finally {
            $app->rollBack();
        }
        expect(spSchema()['column'])->toBeNull();

        // a lock released while the migration retries: a later try gets through
        config(['database.connections.sp_holder' => $holderConfig]);
        $holder = DB::connection('sp_holder');
        $holder->statement("SET idle_in_transaction_session_timeout = '700ms'");
        $holder->beginTransaction();
        $holder->statement('LOCK TABLE sites IN ACCESS SHARE MODE');
        $add->attempts = 10;
        $add->pause = 200_000;
        spAsAdmin(function () use ($add, $index): void {
            $add->up();
            $add->up();
            $index->up();
            $index->up();
        });
        expect(spSchema())->toBe(SP_SCHEMA);
    } finally {
        DB::purge('sp_holder');
        $add = require database_path(SP_ADD); // a fresh copy: every wait, try count and pause back at its default
        spAsAdmin(function () use ($add, $index): void {
            $add->up();
            $index->up();
        });
    }

    // the lock wait was the steps' own: the session's is as it was
    expect($admin->scalar('SHOW lock_timeout'))->toBe($sessionWait);
})->skip(getenv('CI') !== 'true', 'drops and re-adds a column of sites: runs on CI\'s own database only');

/**
 * A second session of the privileged role, outside Laravel, that can send a query without waiting for
 * it. It is ended $idle after it last did something inside an open transaction, and gives up any lock
 * it waits for after 10s, so a test that goes wrong fails instead of hanging.
 */
function spSession(string $idle): Connection
{
    /** @var array{host: string, port: int|string, database: string, username: string, password: string} $c */
    $c = config('database.connections.pgsql_admin');
    $quote = fn (int|string $v): string => "'".addcslashes((string) $v, "'\\")."'";
    $conn = pg_connect(sprintf('host=%s port=%s dbname=%s user=%s password=%s', $quote($c['host']), $quote($c['port']), $quote($c['database']), $quote($c['username']), $quote($c['password'])), PGSQL_CONNECT_FORCE_NEW);
    expect($conn)->toBeInstanceOf(Connection::class);
    assert($conn instanceof Connection);
    pg_query($conn, "SET idle_in_transaction_session_timeout = '{$idle}'");
    pg_query($conn, "SET lock_timeout = '10s'");

    return $conn;
}

/**
 * Sends, on $conn (inside its open transaction), what commits that transaction as soon as a backend
 * that $waiter picks out (an SQL condition on a pg_locks row `l` of that backend) waits for it. No sleep
 * decides the order: it polls every 10ms, and fails the transaction (spFinish() is then false) if
 * nothing has waited after 20s. pg_locks, not pg_stat_activity: the latter is read once per
 * transaction, so a loop inside one would never see the other backend start to wait.
 */
function spCommitOnceWaitedFor(Connection $conn, string $waiter): void
{
    pg_send_query($conn, sprintf(<<<'SQL'
        DO $$
        BEGIN
            FOR i IN 1..2000 LOOP
                IF EXISTS (SELECT 1 FROM pg_locks l WHERE (%s) AND pg_backend_pid() = ANY (pg_blocking_pids(l.pid))) THEN
                    RETURN;
                END IF;
                PERFORM pg_sleep(0.01);
            END LOOP;
            RAISE EXCEPTION 'nothing waited for this transaction';
        END $$;
        COMMIT
        SQL, $waiter));
}

/**
 * Runs $work on the app connection inside one transaction, with $before given that connection's backend
 * pid first: PgBouncer (transaction mode) hands the connection a backend per transaction, so only inside
 * one is the pid that runs $work known in advance. $work's own transactions become savepoints; each
 * statement still reads what was committed when it starts, as it would on its own.
 */
function spOnOneBackend(Closure $before, Closure $work): mixed
{
    $app = DB::connection();
    $app->beginTransaction();
    try {
        $before((int) $app->scalar('select pg_backend_pid()'));
        $result = $work();
        $app->commit();

        return $result;
    } finally {
        while ($app->transactionLevel() > 0) {
            $app->rollBack();
        }
    }
}

/** Every result of what $conn sent last, then the session closed; true when none failed. */
function spFinish(Connection $conn): bool
{
    $ok = true;
    while (($result = pg_get_result($conn)) !== false) {
        $ok = $ok && in_array(pg_result_status($result), [PGSQL_TUPLES_OK, PGSQL_COMMAND_OK], true);
    }
    pg_close($conn);

    return $ok;
}

/**
 * Another session that reads sites in an open transaction and asks for plans as soon as the migration
 * (the backend $migration) holds plans and waits on sites: what a transaction taking the two tables the
 * other way round from the migration does. That is a deadlock. Postgres fails the session that finds
 * it, and only the migration looks: this session's own check is a minute away, the migration's
 * (deadlock_timeout, set by the caller) comes after the cycle has formed, since this session asks
 * within a poll (10ms) of the migration starting to wait. No sleep decides the order. The session lets
 * go of both tables $idle after it has them; it gives up after 20s if the migration never waits.
 */
function spDeadlockHolder(int $migration, string $idle): Connection
{
    $conn = spSession($idle);
    pg_query($conn, "SET deadlock_timeout = '1min'");
    pg_query($conn, 'BEGIN');
    pg_query($conn, 'LOCK TABLE sites IN ACCESS SHARE MODE');
    pg_send_query($conn, sprintf(<<<'SQL'
        DO $$
        BEGIN
            FOR i IN 1..2000 LOOP
                IF EXISTS (SELECT 1 FROM pg_locks WHERE pid = %d AND NOT granted AND locktype = 'relation' AND relation = 'sites'::regclass) THEN
                    RETURN;
                END IF;
                PERFORM pg_sleep(0.01);
            END LOOP;
            RAISE EXCEPTION 'the migration never waited on sites';
        END $$;
        LOCK TABLE plans IN SHARE MODE
        SQL, $migration));

    return $conn;
}

it('retries a step a deadlock rolled back, and stops after the last try with what happened', function (): void {
    /** @var Migration $add */
    $add = require database_path(SP_ADD);
    /** @var Migration $index */
    $index = require database_path(SP_INDEX);
    $admin = DB::connection('pgsql_admin');
    $migration = (int) $admin->scalar('select pg_backend_pid()');
    $holder = null;

    try {
        spAsAdmin(function () use ($add, $index): void {
            $index->down();
            $add->down();
        });
        // the migration's deadlock check: set here, not left to the server's setting
        $admin->statement("SET deadlock_timeout = '2s'");
        // longer than the deadlock check, so the deadlock is what ends a wait
        $add->lockWait = '10s';
        $add->pause = 100_000;

        // one try only: the deadlock stops the run, and nothing was changed
        $add->attempts = 1;
        $holder = spDeadlockHolder($migration, '10s');
        spAsAdmin(fn () => expect(fn () => $add->up())->toThrow(RuntimeException::class, 'deadlock (40P01) while adding sites.plan_id, on try 1 of 1'));
        expect(spSchema()['column'])->toBeNull();
        // the other session got both tables: it was not the one Postgres failed
        $got = true;
        while (($result = pg_get_result($holder)) !== false) {
            $got = $got && in_array(pg_result_status($result), [PGSQL_TUPLES_OK, PGSQL_COMMAND_OK], true);
        }
        expect($got)->toBeTrue();
        pg_query($holder, 'ROLLBACK');
        pg_close($holder);
        $holder = null;

        // more tries: the first is the deadlock again, the second gets through once the other session
        // lets go. No lock wait limit here, so a deadlock is the only failure a try can be retried for:
        // two tries that each took plans prove the retry ran
        $add->attempts = 4;
        $add->lockWait = '0';
        $holder = spDeadlockHolder($migration, '1s');
        $admin->flushQueryLog();
        $admin->enableQueryLog();
        spAsAdmin(fn () => $add->up());
        $admin->disableQueryLog();
        $tries = count(array_filter($admin->getQueryLog(), fn (array $q): bool => str_starts_with((string) $q['query'], 'LOCK TABLE plans')));
        $admin->flushQueryLog();
        expect($tries)->toBe(2);
        spAsAdmin(fn () => $index->up());
        expect(spSchema())->toBe(SP_SCHEMA);
    } finally {
        if ($holder !== null) {
            @pg_close($holder);
        }
        $admin->disableQueryLog();
        $admin->statement('RESET deadlock_timeout');
        $add = require database_path(SP_ADD); // a fresh copy: every wait, try count and pause back at its default
        spAsAdmin(function () use ($add, $index): void {
            $add->up();
            $index->up();
        });
    }
})->skip(getenv('CI') !== 'true', 'drops and re-adds a column of sites: runs on CI\'s own database only');

it('drops an index an interrupted build left INVALID, then builds it again', function (): void {
    /** @var Migration $index */
    $index = require database_path(SP_INDEX);
    $admin = DB::connection('pgsql_admin');
    $app = DB::connection();

    try {
        spAsAdmin(fn () => $index->down());

        // a write on sites still open: a CONCURRENTLY build waits for it, gives up and leaves its index INVALID
        $app->beginTransaction();
        try {
            $app->statement('LOCK TABLE sites IN ROW EXCLUSIVE MODE');
            $admin->statement("SET lock_timeout = '300ms'");
            expect(fn () => $admin->statement('CREATE INDEX CONCURRENTLY sites_plan_id_index ON sites (plan_id) WHERE plan_id IS NOT NULL'))
                ->toThrow(QueryException::class, '55P03');
        } finally {
            $admin->statement('RESET lock_timeout');
            $app->rollBack();
        }
        expect(spSchema()['index']['indisvalid'] ?? null)->toBeFalse();

        spAsAdmin(fn () => $index->up());
        expect(spSchema())->toBe(SP_SCHEMA);
    } finally {
        spAsAdmin(fn () => $index->up());
    }
})->skip(getenv('CI') !== 'true', 'drops and builds an index on sites: runs on CI\'s own database only');

it('drops the column taking sites before plans, and holding sites waits for plans only briefly', function (): void {
    /** @var Migration $add */
    $add = require database_path(SP_ADD);
    /** @var Migration $index */
    $index = require database_path(SP_INDEX);
    $admin = DB::connection('pgsql_admin');
    $migration = (int) $admin->scalar('select pg_backend_pid()');
    $holder = null;

    try {
        spAsAdmin(fn () => $index->down());
        // one try, and a lock wait longer than the holder keeps its tables: only a deadlock can fail it
        $add->attempts = 1;
        $add->lockWait = '10s';
        $admin->statement("SET deadlock_timeout = '2s'");

        // a request reading sites, then plans: down() waits for sites holding nothing on plans, so the
        // request gets plans and ends. Taking plans first, down() would close a deadlock and fail here
        $holder = spDeadlockHolder($migration, '1s');
        spAsAdmin(fn () => $add->down());
        $requestGotBoth = true;
        while (($result = pg_get_result($holder)) !== false) {
            $requestGotBoth = $requestGotBoth && in_array(pg_result_status($result), [PGSQL_TUPLES_OK, PGSQL_COMMAND_OK], true);
        }
        @pg_close($holder);
        $holder = null;
        expect($requestGotBoth)->toBeTrue()
            ->and(spSchema())->toBe(['column' => null, 'key' => null, 'index' => null]);

        // a long read of plans: holding sites, down() waits for plans only $heldLockWait, not $lockWait,
        // and lets go of sites with nothing changed
        spAsAdmin(fn () => $add->up());
        $add->heldLockWait = '200ms';
        $app = DB::connection();
        $app->beginTransaction();
        try {
            $app->statement('LOCK TABLE plans IN ACCESS SHARE MODE');
            $started = microtime(true);
            spAsAdmin(fn () => expect(fn () => $add->down())->toThrow(RuntimeException::class, 'lock timeout (55P03) while dropping sites.plan_id, on try 1 of 1'));
            $waited = microtime(true) - $started;
        } finally {
            $app->rollBack();
        }
        expect($waited)->toBeLessThan(5.0)
            ->and(spSchema()['column'])->not->toBeNull()
            ->and(spSchema()['key'])->not->toBeNull();
    } finally {
        if ($holder !== null) {
            @pg_close($holder);
        }
        $admin->statement('RESET deadlock_timeout');
        $add = require database_path(SP_ADD); // a fresh copy: every wait, try count and pause back at its default
        spAsAdmin(function () use ($add, $index): void {
            $add->up();
            $index->up();
        });
    }
    expect(spSchema())->toBe(SP_SCHEMA);
})->skip(getenv('CI') !== 'true', 'drops and re-adds a column of sites: runs on CI\'s own database only');

it('puts every website of the customer, trashed ones too, on the plan in the same transaction, and no other customer\'s', function (): void {
    $plan = spPlan('Pro');
    DB::connection('pgsql_admin')->table('sites')->where('id', 2)->update(['deleted_at' => now()]);
    [, $other] = spOtherCustomer();
    $touched = DB::connection('pgsql_admin')->table('sites')->orderBy('id')->pluck('updated_at', 'id')->all();

    app(ChangeCustomerPlan::class)->handle(Tenant::query()->findOrFail(1), $plan, 'Ký hợp đồng');
    expect(spSitePlans())->toBe([1 => $plan->id, 2 => $plan->id, $other => null])
        ->and(spDrift())->toBe(0)
        // the websites' own last change is not moved by their customer's plan
        ->and(DB::connection('pgsql_admin')->table('sites')->orderBy('id')->pluck('updated_at', 'id')->all())->toBe($touched);

    app(ChangeCustomerPlan::class)->handle(Tenant::query()->findOrFail(1), null, 'Hết hợp đồng');
    expect(spSitePlans())->toBe([1 => null, 2 => null, $other => null])
        ->and(spDrift())->toBe(0);
});

it('rolls the websites\' plan back with the customer\'s when the change fails', function (): void {
    $before = spPlan('Cũ');
    $after = spPlan('Mới');
    app(ChangeCustomerPlan::class)->handle(Tenant::query()->findOrFail(1), $before, 'Ký hợp đồng');

    // a failure after the websites were written, inside the change's transaction (the history row comes next)
    Event::listen('eloquent.created: '.TenantHistory::class, fn () => throw new RuntimeException('boom'));
    expect(fn () => app(ChangeCustomerPlan::class)->handle(Tenant::query()->findOrFail(1), $after, 'Nâng cấp'))
        ->toThrow(RuntimeException::class, 'boom');

    expect(DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->value('plan_id'))->toBe($before->id)
        ->and(spSitePlans())->toBe([1 => $before->id, 2 => $before->id]);
});

function spProvision(?int $tenantId, string $host, ?string $newTenant = null): Site
{
    return app(ProvisionSite::class)->handle(new ProvisionSiteData(
        tenantName: $newTenant ?? 'T1',
        siteName: $host,
        hostname: $host,
        ownerEmail: 'owner@'.$host,
        ownerName: 'Owner',
        ownerPassword: 'a-strong-password',
        tenantId: $tenantId,
    ));
}

it('refuses a plan by mass assignment on a website or a customer, and lets the writers force it', function (): void {
    $plan = spPlan('Pro');
    $before = spSitePlans();

    foreach ([
        'a new website' => fn () => Site::query()->create(['tenant_id' => 1, 'name' => 'X', 'status' => 'active', 'plan_id' => $plan->id]),
        'a website updated' => fn () => Site::query()->findOrFail(1)->update(['name' => 'A2', 'plan_id' => $plan->id]),
        'a customer filled' => fn () => Tenant::query()->findOrFail(1)->fill(['plan_id' => $plan->id]),
        'a customer found or made' => fn () => Tenant::query()->firstOrCreate(['name' => 'Khách mới'], ['plan_id' => $plan->id]),
    ] as $write) {
        expect($write)->toThrow(MassAssignmentException::class, '[plan_id] on [');
    }

    expect((new Site)->forceFill(['plan_id' => $plan->id])->plan_id)->toBe($plan->id)
        ->and(Tenant::query()->findOrFail(1)->forceFill(['plan_id' => $plan->id])->plan_id)->toBe($plan->id)
        ->and(Site::query()->findOrFail(1)->fill(['name' => 'A2'])->name)->toBe('A2')
        // nothing reached the database
        ->and(spSitePlans())->toBe($before)
        ->and(Tenant::query()->where('name', 'Khách mới')->exists())->toBeFalse()
        ->and(DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->value('plan_id'))->toBeNull();
});

it('gives a new website its customer\'s plan, and none to the website of a customer on none', function (): void {
    $plan = spPlan('Pro', ['sites.max' => 5]);
    app(ChangeCustomerPlan::class)->handle(Tenant::query()->findOrFail(1), $plan, 'Ký hợp đồng');

    $onPlan = spProvision(1, 'sp1.platform.test');
    $none = spProvision(null, 'sp2.platform.test', 'Khách mới');

    expect(Site::query()->whereKey($onPlan->id)->value('plan_id'))->toBe($plan->id)
        ->and($onPlan->fresh()?->plan?->is($plan))->toBeTrue()
        ->and($none->tenant_id)->not->toBe(1)
        ->and(Site::query()->whereKey($none->id)->value('plan_id'))->toBeNull()
        ->and(spDrift())->toBe(0);
});

it('gives a new website the plan a change committed while the website waited for its customer', function (): void {
    $old = spPlan('Cũ', ['sites.max' => 5]);
    $new = spPlan('Mới', ['sites.max' => 5]);
    app(ChangeCustomerPlan::class)->handle(Tenant::query()->findOrFail(1), $old, 'Ký hợp đồng');

    // a change to «Mới», written as ChangeCustomerPlan writes it (the customer locked, then its
    // websites) and not committed yet. It commits once the new website's run waits for the customer's
    // row (ProvisionSite runs several transactions and enters the website's context, so it is picked
    // out by what it waits for, the tuple lock it holds on tenants while it waits, not by a pid)
    $change = spSession('30s');
    pg_query($change, 'BEGIN');
    pg_query($change, 'SELECT id FROM tenants WHERE id = 1 FOR UPDATE');
    pg_query($change, "UPDATE tenants SET plan_id = {$new->id} WHERE id = 1");
    pg_query($change, "UPDATE sites SET plan_id = {$new->id} WHERE tenant_id = 1");
    spCommitOnceWaitedFor($change, "l.locktype = 'tuple' AND l.relation = 'tenants'::regclass");

    try {
        $site = spProvision(1, 'sp5.platform.test');
    } finally {
        $committed = spFinish($change);
    }

    expect($committed)->toBeTrue()
        ->and(Site::query()->whereKey($site->id)->value('plan_id'))->toBe($new->id)
        ->and(spDrift())->toBe(0);
});

it('puts a website made just before a plan change on the plan the change gives', function (): void {
    $old = spPlan('Cũ', ['sites.max' => 5]);
    $new = spPlan('Mới', ['sites.max' => 5]);
    app(ChangeCustomerPlan::class)->handle(Tenant::query()->findOrFail(1), $old, 'Ký hợp đồng');

    // a new website, written as ProvisionSite writes it (the customer locked, its plan read under the
    // lock) and not committed yet. It commits once the plan change's own backend waits for it
    $provision = spSession('30s');
    pg_query($provision, 'BEGIN');
    $plan = pg_fetch_result(pg_query($provision, 'SELECT plan_id FROM tenants WHERE id = 1 FOR UPDATE'), 0, 0);
    $made = (int) pg_fetch_result(pg_query_params(
        $provision,
        "INSERT INTO sites (ulid, tenant_id, name, status, plan_id, created_at, updated_at) VALUES ($1, 1, 'Mới', 'provisioning', $2, now(), now()) RETURNING id",
        [(string) Str::ulid(), $plan],
    ), 0, 0);
    expect((int) $plan)->toBe($old->id);

    try {
        spOnOneBackend(
            fn (int $change) => spCommitOnceWaitedFor($provision, "l.pid = {$change}"),
            fn () => app(ChangeCustomerPlan::class)->handle(Tenant::query()->findOrFail(1), $new, 'Nâng cấp'),
        );
    } finally {
        $committed = spFinish($provision);
    }

    expect($committed)->toBeTrue()
        ->and(spSitePlans()[$made])->toBe($new->id)
        ->and(spDrift())->toBe(0);
});

it('keeps every website on its customer\'s plan through every writer', function (): void {
    $basic = spPlan('Cơ bản', ['sites.max' => 5]);
    $pro = spPlan('Pro', ['sites.max' => 5]);
    $steps = [];

    // the plans screen and the console both go through ChangeCustomerPlan
    app(ChangeCustomerPlan::class)->handle(Tenant::query()->findOrFail(1), $basic, 'Ký hợp đồng');
    $steps['change'] = spDrift();
    spProvision(1, 'sp3.platform.test');
    $steps['provision'] = spDrift();
    $this->artisan('platform:plan', ['plan' => $pro->key, '--assign-to' => 'a.test', '--reason' => 'Nâng cấp'])->assertSuccessful();
    $steps['console'] = spDrift();
    spProvision(null, 'sp4.platform.test', 'Khách mới');
    $steps['new customer'] = spDrift();
    app(ChangeCustomerPlan::class)->handle(Tenant::query()->findOrFail(1), null, 'Hết hợp đồng');
    $steps['no plan'] = spDrift();
    $this->artisan('tenancy:backfill-site-plans')->assertSuccessful();
    $steps['backfill'] = spDrift();

    expect($steps)->toBe(['change' => 0, 'provision' => 0, 'console' => 0, 'new customer' => 0, 'no plan' => 0, 'backfill' => 0])
        ->and(Site::withTrashed()->where('tenant_id', 1)->count())->toBe(3);
});

it('fills the websites made before the column from their customer, batch by batch, and a second run fills none', function (): void {
    $plan = spPlan('Pro');
    $admin = DB::connection('pgsql_admin');
    // as before the column: the customer is on a plan, its websites (one trashed) carry none
    $admin->table('tenants')->where('id', 1)->update(['plan_id' => $plan->id]);
    $admin->table('sites')->where('id', 2)->update(['deleted_at' => now()]);
    // a website past the first batch of ids, and a customer on no plan
    $far = (int) $admin->table('sites')->insertGetId([
        'id' => (int) $admin->scalar('select max(id) from sites') + 1000, 'ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'name' => 'Xa', 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
    ]);
    [, $other] = spOtherCustomer();

    $this->artisan('tenancy:backfill-site-plans', ['--dry-run' => true])
        ->expectsOutput('Would fill 3 website(s); already set 0; no plan 1; drift 0.')
        ->expectsOutput('3')
        ->assertSuccessful();
    expect(spSitePlans())->toBe([1 => null, 2 => null, $other => null, $far => null]);

    $this->artisan('tenancy:backfill-site-plans')
        ->expectsOutput('Filled 3 website(s); already set 0; no plan 1; drift 0.')
        ->assertSuccessful();
    expect(spSitePlans())->toBe([1 => $plan->id, 2 => $plan->id, $other => null, $far => $plan->id])
        ->and(spDrift())->toBe(0);

    $this->artisan('tenancy:backfill-site-plans')
        ->expectsOutput('Filled 0 website(s); already set 3; no plan 1; drift 0.')
        ->assertSuccessful();
    $this->artisan('tenancy:backfill-site-plans', ['--dry-run' => true])->expectsOutput('0')->assertSuccessful();
});

it('keeps a plan a website already has, and fails when it is not its customer\'s', function (): void {
    $plan = spPlan('Pro');
    $stray = spPlan('Lạc');
    $admin = DB::connection('pgsql_admin');
    $admin->table('tenants')->where('id', 1)->update(['plan_id' => $plan->id]);
    $admin->table('sites')->where('id', 1)->update(['plan_id' => $stray->id]);

    $this->artisan('tenancy:backfill-site-plans', ['--dry-run' => true])
        ->expectsOutput('Would fill 1 website(s); already set 1; no plan 0; drift 1.')
        ->assertSuccessful();
    $this->artisan('tenancy:backfill-site-plans')
        ->expectsOutput('Filled 1 website(s); already set 1; no plan 0; drift 1.')
        ->expectsOutputToContain('1 website(s) are on a plan that is not their customer\'s.')
        ->assertFailed();

    expect(spSitePlans())->toBe([1 => $stray->id, 2 => $plan->id]);
});

it('puts a website left on a stale plan back on its customer\'s with --resync, trashed ones too, and only then', function (): void {
    $old = spPlan('Cũ');
    $now = spPlan('Mới');
    $admin = DB::connection('pgsql_admin');
    // as after a rollback and a redeploy: the customer moved on while its websites kept the old plan
    $admin->table('tenants')->where('id', 1)->update(['plan_id' => $now->id]);
    $admin->table('sites')->where('id', 1)->update(['plan_id' => $old->id]);
    $admin->table('sites')->where('id', 2)->update(['plan_id' => $old->id, 'deleted_at' => now()]);
    // a customer on no plan whose website still carries one, and one already in step
    [, $stale] = spOtherCustomer();
    $admin->table('sites')->where('id', $stale)->update(['plan_id' => $old->id]);
    [, $inStep] = spOtherCustomer($now->id);
    $admin->table('sites')->where('id', $inStep)->update(['plan_id' => $now->id]);
    $before = spSitePlans();

    // the plain run fills only empty values: it leaves the stale ones, says so and fails
    $this->artisan('tenancy:backfill-site-plans')
        ->expectsOutput('Filled 0 website(s); already set 4; no plan 0; drift 3.')
        ->expectsOutputToContain('3 website(s) are on a plan that is not their customer\'s.')
        ->assertFailed();
    expect(spSitePlans())->toBe($before);

    $this->artisan('tenancy:backfill-site-plans', ['--resync' => true, '--dry-run' => true])
        ->expectsOutput("Would resync 3 website(s) to their customer's plan.")
        ->expectsOutput('3')
        ->assertSuccessful();
    expect(spSitePlans())->toBe($before);

    $this->artisan('tenancy:backfill-site-plans', ['--resync' => true])
        ->expectsOutput("Resynced 3 website(s) to their customer's plan; drift 0.")
        ->assertSuccessful();
    expect(spSitePlans())->toBe([1 => $now->id, 2 => $now->id, $stale => null, $inStep => $now->id])
        ->and(spDrift())->toBe(0);

    $this->artisan('tenancy:backfill-site-plans', ['--resync' => true])
        ->expectsOutput("Resynced 0 website(s) to their customer's plan; drift 0.")
        ->assertSuccessful();
    $this->artisan('tenancy:backfill-site-plans')->assertSuccessful();
});

it('leaves a website that appears while a resync batch runs on the plan it was made with', function (): void {
    $old = spPlan('Cũ');
    $now = spPlan('Mới');
    $admin = DB::connection('pgsql_admin');
    $admin->table('tenants')->where('id', 1)->update(['plan_id' => $now->id]);
    $admin->table('sites')->whereIn('id', [1, 2])->update(['plan_id' => $old->id]);
    // a customer with no website in the batch: those of the batch are locked, and take no new website meanwhile
    $other = (int) $admin->table('tenants')->insertGetId([
        'ulid' => (string) Str::ulid(), 'name' => 'T2', 'settings' => '{}', 'plan_id' => $now->id, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $site = static fn (int $id, int $customer): array => ['id' => $id, 'ulid' => (string) Str::ulid(), 'tenant_id' => $customer, 'name' => "Website {$id}", 'status' => 'active',
        'plan_id' => $old->id, 'created_at' => now(), 'updated_at' => now()];
    $admin->table('sites')->insert($site(9, 1));   // so number 5 falls inside the batch
    $made = false;
    DB::listen(function (QueryExecuted $query) use ($admin, $site, $other, &$made): void {
        if (! $made && str_contains($query->sql, 'for no key update')) {
            $made = true;
            $admin->table('sites')->insert($site(5, $other));
        }
    });

    $this->artisan('tenancy:backfill-site-plans', ['--resync' => true])->assertFailed()->run();   // it is on another plan than its customer's, and the command says so

    expect($made)->toBeTrue()
        ->and(spSitePlans())->toBe([1 => $now->id, 2 => $now->id, 5 => $old->id, 9 => $now->id]);
});

it('lets a plan change that commits while a backfill batch runs win', function (array $options, bool $ownTransactions): void {
    $plan = spPlan('Pro');
    $admin = DB::connection('pgsql_admin');
    // as before the column: the customer is on a plan, its websites carry none
    $admin->table('tenants')->where('id', 1)->update(['plan_id' => $plan->id]);

    // a change of the customer to «no plan», written as ChangeCustomerPlan writes it (the customer
    // locked, then its websites) and not committed yet. It commits as soon as another session waits
    // for it: the batch, which without its lock on the customer would then write the plan it read
    // before the change (its update re-reads the website row, not the customer's)
    $change = spSession('30s');
    pg_query($change, 'BEGIN');
    pg_query($change, 'SELECT id FROM tenants WHERE id = 1 FOR UPDATE');
    pg_query($change, 'UPDATE tenants SET plan_id = NULL WHERE id = 1');
    pg_query($change, 'UPDATE sites SET plan_id = NULL WHERE tenant_id = 1');

    $backfill = fn () => $this->artisan('tenancy:backfill-site-plans', $options)->assertSuccessful()->run();
    try {
        if ($ownTransactions) {
            // as in a release: each batch is its own transaction and commits. PgBouncer gives each a
            // backend of its own, so the change commits once any session waits for it; nothing else
            // in this test touches the customer or its websites
            spCommitOnceWaitedFor($change, 'NOT l.granted');
            $backfill();
        } else {
            // the change commits once the backfill's own backend waits for it, not any other; its
            // batches become savepoints of the one transaction that pins that backend
            spOnOneBackend(fn (int $pid) => spCommitOnceWaitedFor($change, "l.pid = {$pid}"), $backfill);
        }
    } finally {
        $committed = spFinish($change);
    }

    expect($committed)->toBeTrue()
        ->and($admin->table('tenants')->where('id', 1)->value('plan_id'))->toBeNull()
        ->and(spSitePlans())->toBe([1 => null, 2 => null])
        ->and(spDrift())->toBe(0);
})->with([
    'a fill' => [[]],
    'a resync' => [['--resync' => true]],
])->with([
    'each batch committing' => [true],
    'in one outer transaction' => [false],
]);

it('answers what a website may do the same before and after the websites carry their customer\'s plan', function (): void {
    resetAiLedger();
    $plan = spPlan('Pro', ['locales.max' => 3, 'ai.words_monthly' => 7000, 'sites.max' => 4]);
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['plan_id' => $plan->id]);
    $answers = fn (): array => array_map(fn (int $site): array => app(Tenancy::class)->enter($site, fn (): array => [
        'locales.max' => app(Entitlement::class)->featureValue('locales.max'),
        'localeLimit' => app(Entitlement::class)->localeLimit(),
        'ai words' => app(AiWordQuota::class)->state()['limit'],
        'sites.max' => app(Entitlement::class)->tenantFeatureValue(1, 'sites.max'),
    ]), [1, 2]);

    $before = $answers();
    $this->artisan('tenancy:backfill-site-plans')->assertSuccessful();
    Cache::flush();
    $after = $answers();
    // a website carrying a plan its customer is not on: what one website holds follows the website's
    // plan, what the whole customer holds stays on the customer's, and the AI words it shares are the
    // websites' plan once (neither counts per website; the customer's own plan adds nothing of its own
    // while a website is active)
    DB::connection('pgsql_admin')->table('sites')->update(['plan_id' => spPlan('Khác', ['locales.max' => 9, 'ai.words_monthly' => 1, 'sites.max' => 1])->id]);
    Cache::flush();
    $stray = $answers();

    expect($before)->toBe([
        ['locales.max' => 3, 'localeLimit' => 3, 'ai words' => 7000, 'sites.max' => 4],
        ['locales.max' => 3, 'localeLimit' => 3, 'ai words' => 7000, 'sites.max' => 4],
    ])->and($after)->toBe($before)
        ->and($stray)->toBe([
            ['locales.max' => 9, 'localeLimit' => 9, 'ai words' => 1, 'sites.max' => 4],
            ['locales.max' => 9, 'localeLimit' => 9, 'ai words' => 1, 'sites.max' => 4],
        ]);
});
