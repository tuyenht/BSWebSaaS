<?php

declare(strict_types=1);

namespace Tests;

use App\Modules\Shared\Http\SafeHttp;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\ConfigurationUrlParser;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PDO;

abstract class TestCase extends BaseTestCase
{
    /** Postgres advisory-lock key serializing Pest runs on the shared test database. */
    public const int SUITE_LOCK_KEY = 7_020_923;

    /** Inherited by child processes (mutation/parallel workers): the parent already holds the lock. */
    private const string LOCK_HELD_ENV = 'BSWEB_TEST_DB_LOCK_HELD';

    /**
     * Set only by plans/tools/pest-scratch.sh, to the name of its private compose project. Closing the
     * pooler's server connections is allowed only then, and only when both database hosts are that
     * project's own containers: on the shared dev database the same pool serves dev Octane and Horizon.
     */
    public const string SCRATCH_STACK_ENV = 'BSWEB_TEST_SCRATCH_STACK';

    /** Hosts of the shared dev stack (compose service and container names): never closed from a test. */
    private const array SHARED_DEV_HOSTS = ['pgbouncer', 'postgres', 'bsweb_dev_pgbouncer', 'bsweb_dev_pg'];

    /** The connection holding the suite lock — kept for the life of the process, released on exit. */
    private static ?PDO $suiteLock = null;

    /** Whether the role tables were seen; asked again while they are not there yet. */
    private static bool $rolesExist = false;

    /**
     * Direct pgsql_admin handle that watches the column catalog, or null when the app connection
     * reaches PostgreSQL directly (CI) and there is nothing to watch.
     */
    private static ?PDO $catalogWatch = null;

    /** The address PostgreSQL sees for the pooler's server connections, and the role they log in as. */
    private static string $poolerAddress = '';

    private static string $appUser = '';

    /** Fingerprint of every column of the public relations, taken after the last test. */
    private static string $columnsPrint = '';

    private static bool $poolerChecked = false;

    /** Whether the app connection reaches PostgreSQL through a pooler (known after the first setUp). */
    private static bool $behindPooler = false;

    /** How much memory a process may gain before the applications of the tests before are thrown away. */
    private const int GARBAGE_BYTES = 256 * 1024 * 1024;

    /** The memory in use after the last time that was done. */
    private static int $memoryKept = 0;

    protected function setUp(): void
    {
        parent::setUp();

        self::holdSharedDatabaseLock();
        self::watchPooledStatements();
        self::forgetHeldRoles();

        // Livewire keeps per-request flags in static properties, and a test's application does not reset
        // them: "a component rendered, so inject the scripts into this page" and "send no-cache headers"
        // are turned off only at the end of Livewire::test's own render or when an HTTP response passes
        // Livewire's middleware. A component rendered any other way leaves them on, and the next test's
        // first page would then carry Livewire's scripts, styles or no-cache headers. Clear them all.
        Livewire::flushState();

        // Admin views use @vite; under test there is no asset build (the pest CI job does
        // not run vite), so stub Vite to render nothing instead of throwing on a missing
        // manifest. Class/text assertions are unaffected (they read the Blade markup).
        $this->withoutVite();

        // The array cache store is a singleton that survives between tests, so RateLimiter
        // counters (login brute-force, OTP send caps, presign throttle) would accumulate across
        // the suite and trip on shared keys (e.g. per-IP). Flush per test to keep them isolated.
        Cache::flush();

        // No test asks real DNS through the outbound guard (a page that starts a background check
        // would otherwise reach out from the sync queue): every host resolves to nothing unless a
        // test binds its own answers.
        $this->app->instance(SafeHttp::class, new SafeHttp(static fn (string $host): array => []));

        // Each test boots its own application. Its database connections would close only when PHP
        // collects that application, which a reference cycle can put off for many tests, so a
        // shard could hold dozens of idle connections and reach the server's limit ("too many
        // clients"). Close them when the test ends.
        $this->beforeApplicationDestroyed(static function (): void {
            foreach (array_keys(DB::getConnections()) as $name) {
                DB::disconnect($name);
            }
        });
        // Registered after the disconnect above, so it runs once this test's clients are gone.
        $this->beforeApplicationDestroyed(static function (): void {
            self::forgetPooledStatementsAfterColumnChange();
        });
    }

    /**
     * Each test leaves its application behind: objects that point at each other, which PHP frees only once it
     * has counted enough of them, whatever their size. A test that prints a page leaves 10 to 15 MB, so a
     * process could pass a gigabyte and then its limit, and end at a test that has no fault.
     */
    protected function tearDown(): void
    {
        parent::tearDown();

        if (memory_get_usage() - self::$memoryKept > self::GARBAGE_BYTES) {
            gc_collect_cycles();
            self::$memoryKept = memory_get_usage();
        }
    }

    /**
     * Local runs reach PostgreSQL through PgBouncer in transaction mode, which keeps every prepared
     * statement on its pooled server connections and hands it to any later client that prepares the
     * same text. A test that changes a table's columns (a migration's down() and up()) leaves each
     * `select *` prepared before it answering "cached plan must not change result type" for every
     * later test, until those server connections close. Find out once per process whether the app
     * connection goes through a pooler: PostgreSQL then sees it come from another address than the
     * direct admin connection. CI talks to PostgreSQL directly, where a statement dies with its
     * connection, so the watch stays off there. It also stays off unless this is a private scratch
     * stack (mayClosePooledConnections): a plain run on the shared dev database keeps the old risk
     * and should go through plans/tools/pest-scratch.sh instead.
     */
    private static function watchPooledStatements(): void
    {
        if (self::$poolerChecked) {
            return;
        }
        self::$poolerChecked = true;

        $admin = self::connect('pgsql_admin');
        $app = self::connect('pgsql');
        $seenFromApp = $app->query('select inet_client_addr()::text');
        $seenFromAdmin = $admin->query('select inet_client_addr()::text');
        $poolerAddress = $seenFromApp === false ? null : $seenFromApp->fetchColumn();
        $adminAddress = $seenFromAdmin === false ? null : $seenFromAdmin->fetchColumn();
        $app = null;

        if (! is_string($poolerAddress) || $poolerAddress === $adminAddress) {
            return;
        }
        self::$behindPooler = true;

        if (! self::mayClosePooledConnections()) {
            return;
        }

        self::$catalogWatch = $admin;
        self::$poolerAddress = $poolerAddress;
        self::$appUser = self::connectionConfig('pgsql')['username'];
        self::$columnsPrint = self::columnsPrint($admin);
    }

    /**
     * True when the app connection goes through a pooler but this run may not close its server
     * connections (a plain run on the shared dev database): a test that needs that cleanup skips then.
     */
    public static function poolerWithoutStatementCleanup(): bool
    {
        return self::$behindPooler && self::$catalogWatch === null;
    }

    /**
     * After a test that changed any column of a public table or view, close the pooler's idle server
     * connections of the app role, so PgBouncer opens fresh ones that hold no statement prepared for
     * the old columns. Costs one catalog read per test, and only behind a pooler.
     */
    private static function forgetPooledStatementsAfterColumnChange(): void
    {
        $admin = self::$catalogWatch;
        if ($admin === null || ! self::mayClosePooledConnections()) {
            return;
        }

        $print = self::columnsPrint($admin);
        if ($print === self::$columnsPrint) {
            return;
        }
        self::$columnsPrint = $print;

        $terminate = $admin->prepare(
            // Materialized, so the filter is applied before any backend is signalled.
            'with idle as materialized (select pid from pg_stat_activity'
            ." where usename = ? and client_addr = ?::inet and datname = current_database() and state = 'idle')"
            .' select pid from idle where pg_terminate_backend(pid)'
        );
        $terminate->execute([self::$appUser, self::$poolerAddress]);
        $pids = array_map(intval(...), $terminate->fetchAll(PDO::FETCH_COLUMN));
        if ($pids === []) {
            return;
        }

        // Wait (at most 2 s) for those backends to exit, so the next test never borrows a dying one.
        $alive = $admin->prepare('select count(*) from pg_stat_activity where pid = any(?::int[])');
        for ($tries = 0; $tries < 80; $tries++) {
            $alive->execute(['{'.implode(',', $pids).'}']);
            if ((int) $alive->fetchColumn() === 0) {
                break;
            }
            usleep(25_000);
        }
    }

    /** What `select *` returns, for every public table and view: names, types and order of the columns. */
    private static function columnsPrint(PDO $admin): string
    {
        $print = $admin->query(
            "select md5(coalesce(string_agg(a.attrelid::text||'.'||a.attnum||'.'||a.attname||'.'||a.atttypid||'.'||a.atttypmod, ',' order by a.attrelid, a.attnum), ''))
             from pg_attribute a join pg_class c on c.oid = a.attrelid
             where c.relnamespace = 'public'::regnamespace and c.relkind in ('r', 'p', 'v', 'm', 'f')
               and a.attnum > 0 and not a.attisdropped"
        );

        return $print === false ? '' : (string) $print->fetchColumn();
    }

    /**
     * Whether this run may close the pooler's idle server connections: only when pest-scratch.sh named
     * its private stack and both database hosts are that stack's containers, never a shared dev host.
     * Read again before every close, so a test can take the opt-in away.
     */
    private static function mayClosePooledConnections(): bool
    {
        $stack = getenv(self::SCRATCH_STACK_ENV);
        if (! is_string($stack) || preg_match('/^bsweb-pest-\d{6}-\d{6}-\d+$/', $stack) !== 1) {
            return false;
        }

        foreach (['pgsql', 'pgsql_admin'] as $connection) {
            $host = strtolower(self::connectionConfig($connection)['host']);
            if (in_array($host, self::SHARED_DEV_HOSTS, true) || ! str_starts_with($host, $stack.'-')) {
                return false;
            }
        }

        return true;
    }

    /**
     * A connection's settings as Laravel resolves them, DB_URL / DB_ADMIN_URL included (the url's
     * parts win over host, port and database, as in Laravel's own connection manager).
     *
     * @return array{host: string, port: string, database: string, username: string, password: string}
     */
    private static function connectionConfig(string $connection): array
    {
        $raw = config('database.connections.'.$connection);
        /** @var array<string, mixed> $config */
        $config = (new ConfigurationUrlParser)->parseConfiguration(is_array($raw) ? $raw : []);
        $text = static fn (string $key): string => is_scalar($config[$key] ?? null) ? (string) $config[$key] : '';

        return [
            'host' => $text('host'),
            'port' => $text('port'),
            'database' => $text('database'),
            'username' => $text('username'),
            'password' => $text('password'),
        ];
    }

    /** A PDO of its own on one of the configured connections, outside Laravel's connection manager. */
    private static function connect(string $connection): PDO
    {
        $config = self::connectionConfig($connection);

        return new PDO(
            sprintf('pgsql:host=%s;port=%s;dbname=%s', $config['host'], $config['port'], $config['database']),
            $config['username'],
            $config['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
    }

    /**
     * The suite runs on a shared, never-rolled-back database whose helpers TRUNCATE … CASCADE, so
     * two Pest runs at once (two sessions on one dev box) wipe each other's rows mid-test. Take a
     * session-level advisory lock before the first test and keep it until this process exits: a
     * second run waits here instead of corrupting the first. It uses its own PDO on the direct
     * pgsql_admin connection — a session lock through PgBouncer transaction mode would be lost
     * the moment the pooled server connection is handed to someone else — and Laravel's own
     * connections are rebuilt per test, which would release it.
     */
    private static function holdSharedDatabaseLock(): void
    {
        if (self::$suiteLock !== null || getenv(self::LOCK_HELD_ENV) === '1') {
            return;
        }

        $pdo = self::connect('pgsql_admin');

        $acquired = $pdo->query(sprintf('select pg_try_advisory_lock(%d)::int', self::SUITE_LOCK_KEY));
        if ($acquired === false || (int) $acquired->fetchColumn() !== 1) {
            fwrite(STDERR, PHP_EOL.'Another Pest run is using the shared test database — waiting for it to finish…'.PHP_EOL);

            // Ask again every few seconds instead of blocking inside pg_advisory_lock(): a statement
            // left waiting holds a snapshot, and the run that owns the lock can then never finish a
            // CREATE INDEX CONCURRENTLY (it waits for every older snapshot) — both runs hang.
            do {
                sleep(3);
                $acquired = $pdo->query(sprintf('select pg_try_advisory_lock(%d)::int', self::SUITE_LOCK_KEY));
            } while ($acquired === false || (int) $acquired->fetchColumn() !== 1);
        }

        self::$suiteLock = $pdo;
        putenv(self::LOCK_HELD_ENV.'=1');

        self::freezeLegacyTestFolders($pdo);
    }

    /**
     * A test that truncates the accounts restarts their numbers, and no foreign key ties a role to its
     * holder: the role rows stay, and the next account made under an old number would hold them (a plain
     * member read as platform staff, depending on which test files run one after the other). So every
     * test starts with nobody holding a role or a right; the roles themselves stay. All rows, not only
     * those of accounts that are gone: the truncate may come after this, in the file's own beforeEach.
     */
    private static function forgetHeldRoles(): void
    {
        if (self::$suiteLock === null) {
            return; // a child process of a run: the parent, which holds the lock, cleans
        }
        if (! self::$rolesExist) {
            $exists = self::$suiteLock->query("select (to_regclass('public.model_has_roles') is not null)::int");
            self::$rolesExist = $exists !== false && (int) $exists->fetchColumn() === 1;
        }
        if (self::$rolesExist) {
            self::$suiteLock->exec('delete from public.model_has_roles');
            self::$suiteLock->exec('delete from public.model_has_permissions');
        }
    }

    /**
     * Many tests write media rows under hand-picked first folders (`s/library/…`) — the key layout from
     * before website codes, which the database still accepts only under frozen folders. On a real
     * database the site-code migration records the folders its existing keys use; a fresh test
     * database has none, so the folders these tests use are recorded here as seeded folders (open to
     * any website, never to two at once), once per run. Idempotent; skipped before that migration ran.
     */
    private static function freezeLegacyTestFolders(PDO $pdo): void
    {
        $exists = $pdo->query("select (to_regclass('public.reserved_site_codes') is not null)::int");
        if ($exists === false || (int) $exists->fetchColumn() !== 1) {
            return;
        }

        $folders = "ARRAY['a', 'b', 's', 's1', 's2', 's3', 'tenant', 'cu', 'a-vinh', 'khac', 'demo']";
        // The migration that closes the seeded folders turns these into old folders of whichever test
        // website held rows there (or of none); the tests need them open again.
        $pdo->exec("DELETE FROM public.reserved_site_codes WHERE reason = 'legacy_key' AND code = ANY ({$folders})");
        $pdo->exec(
            "INSERT INTO public.reserved_site_codes (code, reason) SELECT folder, 'seed_folder' FROM unnest({$folders}) AS folder "
            .'WHERE NOT EXISTS (SELECT 1 FROM public.reserved_site_codes r WHERE r.code = folder) ON CONFLICT DO NOTHING'
        );
    }
}
