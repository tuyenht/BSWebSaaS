<?php

use App\Modules\Audit\AuditService;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * P0.7 — audit trail (design.md §29). Records sensitive actions with a ulid + action
 * taxonomy + context, and is BEST-EFFORT: a failure must never bubble to the caller — except a
 * concurrency error inside a transaction, which is the caller's to handle.
 */

beforeEach(fn () => DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity cascade'));

it('records an audit entry with action + context', function (): void {
    Audit::record('rbac.role.granted', ['site_id' => null, 'meta' => ['role' => 'super_admin']]);

    $log = AuditLog::sole();

    expect($log->action)->toBe('rbac.role.granted')
        ->and($log->ulid)->toBeString()->toHaveLength(26)
        ->and($log->meta)->toBe(['role' => 'super_admin']);
});

it('says on the row that the platform did it: staff signed in on the console, acting on a website', function (string $host, ?int $site, bool $asThemselves, bool $said, string $action = 'cms.menu.saved', array $more = []): void {
    seedTenancy();
    $user = User::factory()->create();
    auth()->login($user);
    app()->instance('request', Request::create('http://'.($host === 'console' ? config('tenancy.platform_host') : $host).'/'));
    Audit::record($action, $more + ['site_id' => $site, 'actor_id' => $asThemselves ? $user->id : $user->id + 1]);

    expect(array_key_exists(AuditService::BY_PLATFORM, AuditLog::sole()->meta))->toBe($said);
})->with([
    'on a website, from the console' => ['console', 1, true, true],
    'on the platform itself' => ['console', null, true, false],
    'on the website’s own host' => ['a.test', 1, true, false],
    'written for someone else' => ['console', 1, false, false],
    'a support session, which names the person' => ['console', 1, true, false, 'support.session.issued'],
    'claimed in the details, on the website’s own host' => ['a.test', 1, true, false, 'cms.menu.saved', ['meta' => [AuditService::BY_PLATFORM => true]]],
    'said by a command that acts for staff' => ['a.test', 1, true, true, 'cms.menu.saved', [AuditService::BY_PLATFORM => true]],
    'said by a command, on the platform itself' => ['a.test', null, true, false, 'cms.menu.saved', [AuditService::BY_PLATFORM => true]],
]);

it('never throws and writes nothing when the entry is invalid (best-effort)', function (): void {
    // action exceeds varchar(255) → DB error → swallowed (no exception bubbles here),
    // and nothing is persisted.
    Audit::record(str_repeat('x', 300));

    expect(AuditLog::count())->toBe(0);
});

it('leaves the request transaction usable when an entry cannot be written', function (): void {
    // Every tenant request runs inside one transaction (Tenancy::enter). On PostgreSQL a failed
    // statement aborts the whole transaction: a swallowed audit error must not silently roll back
    // the request's own writes at COMMIT, nor turn its next query into an error.
    seedTenancy();

    $answer = app(Tenancy::class)->enter(1, function (): int {
        DB::table('tenant_probes')->insert(['site_id' => 1, 'value' => 'saved-by-the-request', 'created_at' => now(), 'updated_at' => now()]);
        Audit::record(str_repeat('x', 300));

        return (int) DB::scalar('select 1');
    });

    expect($answer)->toBe(1)
        ->and(DB::connection('pgsql_admin')->table('tenant_probes')->where('value', 'saved-by-the-request')->count())->toBe(1);
});

it('reports a failed entry and lets the request carry on', function (): void {
    Exceptions::fake();
    seedTenancy();

    $answer = app(Tenancy::class)->enter(1, function (): int {
        Audit::record(str_repeat('x', 300));

        return (int) DB::scalar('select 1');
    });

    expect($answer)->toBe(1);
    Exceptions::assertReportedCount(1);
});

it('hands a concurrency error back to the caller instead of keeping the change without its row', function (): void {
    // A lock conflict is momentary: the owner of the transaction can run the change again and write
    // its row with it, which a swallowed failure would not allow. A trigger raises the real SQLSTATE.
    seedTenancy();
    $admin = DB::connection('pgsql_admin');
    $admin->unprepared(<<<'SQL'
        create or replace function test_audit_lock_conflict() returns trigger language plpgsql as $fn$
        begin
            raise exception 'could not serialize access due to concurrent update' using errcode = '40001';
        end
        $fn$;
        drop trigger if exists test_audit_lock_conflict on audit_logs;
        create trigger test_audit_lock_conflict before insert on audit_logs
            for each row when (new.action = 'test.audit.conflict')
            execute function test_audit_lock_conflict();
        SQL);

    try {
        expect(fn () => app(Tenancy::class)->enter(1, function (): void {
            DB::table('tenant_probes')->insert(['site_id' => 1, 'value' => 'lost-with-the-request', 'created_at' => now(), 'updated_at' => now()]);
            Audit::record('test.audit.conflict');
        }))->toThrow(DeadlockException::class);
    } finally {
        $admin->unprepared('drop trigger if exists test_audit_lock_conflict on audit_logs; drop function if exists test_audit_lock_conflict();');
    }

    expect(DB::connection('pgsql_admin')->table('tenant_probes')->where('value', 'lost-with-the-request')->count())->toBe(0)
        ->and(AuditLog::count())->toBe(0);
});

it('drops a request id that is not a plain token instead of losing the entry', function (string $sent, ?string $stored): void {
    // X-Request-Id comes from the client: an oversized or odd value is not ours to keep.
    request()->headers->set('X-Request-Id', $sent);

    Audit::record('auth.login.succeeded');

    expect(AuditLog::sole()->getAttribute('request_id'))->toBe($stored);
})->with([
    'a plain id is kept' => ['9f1c2d3e-4b5a-6789-abcd-ef0123456789', '9f1c2d3e-4b5a-6789-abcd-ef0123456789'],
    'too long' => [str_repeat('a', 300), null],
    'markup' => ['<script>alert(1)</script>', null],
]);

it('adds and removes the impersonator columns reversibly', function (): void {
    /** @var Migration $migration */
    $migration = require database_path('migrations/2028_01_01_000000_add_impersonator_to_audit_logs.php');
    // Rolled back newest first, as the migrator would: the monthly split comes off before this one.
    $monthly = auditMonthlyMigration();
    $columns = ['impersonator_id', 'impersonator_label'];

    // Migrations run on the privileged connection (DDL needs table ownership). Restore the columns
    // before asserting so a failing assertion never leaves them dropped for the rest of the suite.
    $original = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');
    try {
        auditSiteView()->down();
        $monthly->down();
        $migration->down();
        $dropped = ! Schema::hasColumns('audit_logs', $columns);
        $migration->up();
        $migration->up();   // re-runnable after a mid-run failure
    } finally {
        rebuildAuditFilterIndexes();
        $monthly->up();
        auditSiteView()->up();
        DB::setDefaultConnection($original);
    }

    Audit::record('cms.entry.updated');

    expect($dropped)->toBeTrue()
        ->and(Schema::hasColumns('audit_logs', $columns))->toBeTrue()
        ->and(DB::table('audit_logs')->select($columns)->sole())
        ->toEqual((object) ['impersonator_id' => null, 'impersonator_label' => null]);
});

it('adds and removes the support session column reversibly', function (): void {
    /** @var Migration $migration */
    $migration = require database_path('migrations/2037_01_01_000000_add_support_session_to_audit_logs.php');
    // Rolled back newest first, as the migrator would: the monthly split comes off before this one.
    $monthly = auditMonthlyMigration();

    $original = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');
    try {
        auditSiteView()->down();
        $monthly->down();
        $migration->down();
        $dropped = ! Schema::hasColumn('audit_logs', 'support_session_ulid');
    } finally {
        $migration->up();
        $migration->up();   // re-runnable after a mid-run failure
        rebuildAuditFilterIndexes();
        $monthly->up();
        auditSiteView()->up();
        DB::setDefaultConnection($original);
    }

    Audit::record('cms.entry.updated');

    expect($dropped)->toBeTrue()
        ->and(Schema::hasColumn('audit_logs', 'support_session_ulid'))->toBeTrue()
        ->and(DB::table('audit_logs')->select('support_session_ulid')->sole())->toEqual((object) ['support_session_ulid' => null]);
});

it('refuses an audit row without a time, so paging by time never skips one', function (): void {
    $insert = fn () => DB::transaction(fn () => DB::table('audit_logs')->insert(['ulid' => (string) Str::ulid(), 'action' => 'cms.entry.updated', 'meta' => '{}', 'created_at' => null]));

    expect($insert)->toThrow(QueryException::class, 'created_at');
});

it('keeps the not-null time reversible and re-runnable', function (): void {
    /** @var Migration $migration */
    $migration = require database_path('migrations/2037_01_01_000100_require_created_at_on_audit_logs.php');
    // Rolled back newest first, as the migrator would: the monthly split comes off before this one.
    $monthly = auditMonthlyMigration();
    $nullable = fn (): mixed => DB::connection('pgsql_admin')->scalar("select is_nullable from information_schema.columns where table_name = 'audit_logs' and column_name = 'created_at'");

    $original = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');
    try {
        auditSiteView()->down();
        $monthly->down();
        $migration->down();
        $before = $nullable();
    } finally {
        $migration->up();
        $migration->up();
        $monthly->up();
        auditSiteView()->up();
        DB::setDefaultConnection($original);
    }

    expect($before)->toBe('YES')
        ->and($nullable())->toBe('NO')
        ->and(DB::connection('pgsql_admin')->scalar("select count(*) from pg_constraint where conrelid = 'audit_logs'::regclass and conname = 'audit_logs_created_at_not_null'"))->toBe(0);
});

it('lets the application add audit rows but never change or delete one', function (string $change): void {
    Audit::record('cms.entry.updated');

    $run = fn () => DB::transaction(fn () => $change === 'update'
        ? DB::table('audit_logs')->update(['action' => 'rewritten'])
        : DB::table('audit_logs')->delete());

    expect($run)->toThrow(QueryException::class, 'permission denied')
        ->and(AuditLog::query()->where('action', 'cms.entry.updated')->count())->toBe(1);
})->with(['update', 'delete']);

it('keeps the append-only grant reversible', function (): void {
    /** @var Migration $migration */
    $migration = require database_path('migrations/2037_01_01_000200_make_audit_logs_append_only_for_the_app.php');
    $can = fn (string $privilege): bool => (bool) DB::connection('pgsql_admin')->scalar("select has_table_privilege('app_user', 'audit_logs', ?)", [$privilege]);

    $original = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');
    try {
        $migration->down();
        $restored = $can('UPDATE') && $can('DELETE');
    } finally {
        $migration->up();
        $migration->up();
        DB::setDefaultConnection($original);
    }

    expect($restored)->toBeTrue()
        ->and($can('UPDATE'))->toBeFalse()
        ->and($can('DELETE'))->toBeFalse()
        ->and($can('INSERT'))->toBeTrue()
        ->and($can('SELECT'))->toBeTrue();
});

it('has no foreign key into or out of the audit log, so no cascade needs the revoked rights', function (): void {
    $fks = DB::connection('pgsql_admin')->scalar("select count(*) from pg_constraint where contype = 'f' and (conrelid = 'audit_logs'::regclass or confrelid = 'audit_logs'::regclass)");

    expect($fks)->toBe(0);
});

it('tells the owner of a transaction that it went with the connection, and nobody when there is none', function (bool $inside): void {
    Exceptions::fake();
    $met = connectionLostOnce('insert into "audit_logs"', ['test.audit.lost']);
    $came = false;
    $write = function () use (&$came): void {
        Audit::record('test.audit.lost');
        $came = true;
    };

    if ($inside) {
        // what came after would be saved on its own, though all before it is undone
        expect(fn () => DB::transaction($write))->toThrow(PDOException::class);
    } else {
        $write();
        Exceptions::assertReported(PDOException::class);
        Exceptions::assertReportedCount(1);
    }

    expect($met())->toBeTrue()->and($came)->toBe(! $inside)
        ->and(DB::transactionLevel())->toBe(0)
        ->and(AuditLog::query()->where('action', 'test.audit.lost')->exists())->toBeFalse();
})->with(['in a transaction' => [true], 'in none' => [false]]);

it('stays best-effort for a lock conflict outside any transaction, where nothing is left aborted', function (): void {
    // A CLI command or a queued job's failed() hook writes its audit line at transaction level 0.
    // Laravel has then rolled the insert back in full, so the caller's flow must carry on.
    $admin = DB::connection('pgsql_admin');
    $admin->unprepared(<<<'SQL'
        create or replace function test_audit_lock_conflict() returns trigger language plpgsql as $fn$
        begin
            raise exception 'could not serialize access due to concurrent update' using errcode = '40001';
        end
        $fn$;
        drop trigger if exists test_audit_lock_conflict on audit_logs;
        create trigger test_audit_lock_conflict before insert on audit_logs
            for each row when (new.action = 'test.audit.conflict')
            execute function test_audit_lock_conflict();
        SQL);

    try {
        expect(DB::transactionLevel())->toBe(0);
        Audit::record('test.audit.conflict');   // must not throw
        expect(DB::transactionLevel())->toBe(0)
            ->and(DB::selectOne('select 1 as ok')->ok)->toBe(1);
    } finally {
        $admin->unprepared('drop trigger if exists test_audit_lock_conflict on audit_logs; drop function if exists test_audit_lock_conflict();');
    }

    expect(AuditLog::count())->toBe(0);
});

/**
 * Dropping a column drops the filter indexes built on it, and putting the column back does not
 * bring them back. Rebuild them so the tests that pin those indexes do not depend on test order.
 */
function rebuildAuditFilterIndexes(): void
{
    /** @var Migration $indexes */
    $indexes = require database_path('migrations/2038_01_01_000000_add_filter_indexes_to_audit_logs.php');
    $indexes->up();
}

/** The websites' view over the log: rolled back before the log's own migrations, put back after them. */
function auditSiteView(): Migration
{
    /** @var Migration $view */
    $view = require database_path('migrations/2170_01_01_000000_create_site_activity_view.php');

    return $view;
}

/** The migration that splits the audit log by month: older audit migrations act on the plain table. */
function auditMonthlyMigration(): Migration
{
    /** @var Migration $migration */
    $migration = require database_path('migrations/2046_01_01_000000_partition_audit_logs_by_month.php');

    return $migration;
}

it('keeps one record of a refused try, however its transaction ends', function (Closure $work, bool $commits): void {
    $committed = false;
    try {
        DB::transaction(function () use ($work, &$committed): void {
            DB::afterCommit(function () use (&$committed): void {
                $committed = true;
            });
            $work(fn () => Audit::record('auth.login.failed', ['actor_label' => 'a@example.test']));
        });
    } catch (RuntimeException) {
        // the outcome asked for (a failed statement's QueryException is one too)
    }

    expect(AuditLog::query()->pluck('actor_label')->all())->toBe(['a@example.test'])
        ->and(DB::transactionLevel())->toBe(0)
        // nothing that waited for a commit runs after a rollback
        ->and($committed)->toBe($commits);
})->with([
    'committed' => [fn (Closure $refuse) => $refuse(), true],
    'rolled back' => [function (Closure $refuse): never {
        $refuse();
        throw new RuntimeException('broken');
    }, false],
    'savepoint alone rolled back' => [fn (Closure $refuse) => rescue(fn () => DB::transaction(function () use ($refuse): never {
        $refuse();
        throw new RuntimeException('broken');
    }), report: false), true],
    'both rolled back' => [function (Closure $refuse): never {
        rescue(fn () => DB::transaction(function () use ($refuse): never {
            $refuse();
            throw new RuntimeException('broken');
        }), report: false);
        throw new RuntimeException('broken');
    }, false],
    'aborted by a failed statement' => [function (Closure $refuse): void {
        $refuse();
        DB::statement('select no_such_function()');
    }, false],
]);

it('leaves the transaction around a rolled back savepoint usable when the record cannot be written again', function (): void {
    Exceptions::fake();
    $tries = 0;
    AuditLog::creating(function (AuditLog $row) use (&$tries): void {
        if (++$tries === 2) {
            $row->action = str_repeat('x', 300);
        }
    });

    $answer = DB::transaction(function (): int {
        rescue(fn () => DB::transaction(function (): never {
            Audit::record('auth.login.failed', ['actor_label' => 'a@example.test']);
            throw new LogicException('broken');
        }), report: false);

        return (int) DB::scalar('select 1');
    });

    expect([$answer, $tries, DB::transactionLevel(), AuditLog::count()])->toBe([1, 2, 0, 0]);
    Exceptions::assertReportedCount(1);
});

it('lists every try the app refuses among the records kept after a rollback', function (): void {
    $refusals = [];
    foreach (File::allFiles(app_path('Modules')) as $file) {
        preg_match_all("/Audit::record\\('((?:auth|identity)\\.[a-z0-9_.]*(?:throttled|locked|denied|login\\.failed|captcha_failed))'/", $file->getContents(), $found);
        array_push($refusals, ...$found[1]);
    }

    expect($refusals)->toContain('auth.login.failed', 'auth.2fa.locked', 'identity.email.change_locked')
        ->and(array_values(array_diff($refusals, AuditService::REFUSALS)))->toBe([]);
});
