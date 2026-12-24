<?php

use App\Modules\Monitoring\Support\EventCapture;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SitesFailed;
use App\Modules\Tenancy\Context\SiteWorkFailed;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Context\TenantContextMismatch;
use App\Modules\Tenancy\Database\LostConnection;
use App\Modules\Tenancy\Models\TenantProbe;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/*
 * Background sweeps (retention, scheduled publishing, view counters) reach every site through
 * Tenancy — never by loading the site registry: ids come by keyset, a chunk at a time, and
 * eachSite() runs the work inside that site's own tenant context. One site's fault costs that site
 * only; a fault of the isolation or of the connection ends the sweep.
 */

beforeEach(function (): void {
    seedTenancy();
    DB::connection('pgsql_admin')->table('sites')->insert([
        'ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'name' => 'C', 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
    ]);
});

afterEach(fn () => app(CurrentSite::class)->clear());

/** Site id => the probe rows stored there, read past RLS. @return array<int, string> */
function sweepStoredProbes(): array
{
    return DB::connection('pgsql_admin')->table('tenant_probes')->orderBy('site_id')->pluck('value', 'site_id')->all();
}

it('lists every site id in order across chunk boundaries, without entering a site', function (): void {
    expect(app(Tenancy::class)->siteIds(2)->all())->toBe([1, 2, 3])
        ->and(app(Tenancy::class)->siteIds(1)->all())->toBe([1, 2, 3])
        ->and(app(CurrentSite::class)->hasId())->toBeFalse();
});

it('runs the work inside each site\'s own tenant context, one chunk at a time', function (): void {
    $seen = [];

    $visited = app(Tenancy::class)->eachSite(function (int $siteId) use (&$seen): void {
        $seen[] = [
            $siteId,
            app(CurrentSite::class)->id(),
            (int) DB::selectOne("select current_setting('app.current_site_id') as id")->id,
        ];
    }, 2);

    expect($visited)->toBe(3)
        ->and($seen)->toBe([[1, 1, 1], [2, 2, 2], [3, 3, 3]])
        ->and(app(CurrentSite::class)->hasId())->toBeFalse();
});

it('rolls back the site whose work faults, does the others, reports it once and fails at the end', function (): void {
    Exceptions::fake();
    $kept = [];
    $failure = null;

    try {
        app(Tenancy::class)->eachSite(
            function (int $siteId): string {
                TenantProbe::create(['value' => "site {$siteId}"]);
                if ($siteId === 2) {
                    DB::select('select ?::integer', ['Khách Bí Mật']);
                }

                return "done {$siteId}";
            },
            kept: function (string $result, int $siteId) use (&$kept): void {
                $kept[$siteId] = $result;
            },
        );
    } catch (SitesFailed $failure) {
        // looked at below
    }

    expect($failure)->toBeInstanceOf(SitesFailed::class)
        ->and($failure->siteIds)->toBe([2])
        ->and($failure->done)->toBe(2)
        ->and($failure->getMessage())->toContain('1 of 3 website(s): 2')
        ->and($failure->getPrevious())->toBeInstanceOf(SiteWorkFailed::class)
        ->and($kept)->toBe([1 => 'done 1', 3 => 'done 3'])
        ->and(sweepStoredProbes())->toBe([1 => 'site 1', 3 => 'site 3'])
        ->and(app(CurrentSite::class)->hasId())->toBeFalse();

    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(fn (SiteWorkFailed $e): bool => $e === $failure->getPrevious()
        && $e->context() === ['site_id' => 2]
        && $e->sqlState === '22P02'
        && $e->getPrevious() === null
        && str_contains($e->getMessage(), QueryException::class.' [22P02] at tests/Feature/Tenancy/SiteSweepTest.php:')
        && ! str_contains((string) $e, 'Bí Mật'));
});

it('counts work the database undid behind a swallowed failure as a fault, not as done', function (): void {
    Exceptions::fake();
    $kept = [];

    $sweep = function () use (&$kept): void {
        app(Tenancy::class)->eachSite(
            function (int $siteId): void {
                TenantProbe::create(['value' => "site {$siteId}"]);
                if ($siteId === 2) {
                    rescue(fn () => DB::select('select 1/0'), report: false);
                }
            },
            kept: function (mixed $result, int $siteId) use (&$kept): void {
                $kept[] = $siteId;
            },
        );
    };

    expect($sweep)->toThrow(SitesFailed::class, '1 of 3 website(s): 2');
    expect($kept)->toBe([1, 3])
        ->and(sweepStoredProbes())->toBe([1 => 'site 1', 3 => 'site 3']);
    Exceptions::assertReportedCount(1);
});

it('counts work that was kept even when its after-commit step faults, and still fails', function (): void {
    Exceptions::fake();
    $kept = [];

    $sweep = function () use (&$kept): void {
        app(Tenancy::class)->eachSite(
            function (int $siteId): void {
                TenantProbe::create(['value' => "site {$siteId}"]);
                DB::afterCommit(fn () => $siteId === 2 ? throw new RuntimeException('the queue is away') : null);
            },
            kept: function (mixed $result, int $siteId) use (&$kept): void {
                $kept[] = $siteId;
            },
        );
    };

    expect($sweep)->toThrow(SitesFailed::class, '1 of 3 website(s): 2');
    expect($kept)->toBe([1, 2, 3])
        ->and(sweepStoredProbes())->toBe([1 => 'site 1', 2 => 'site 2', 3 => 'site 3']);
});

it('stops at once when the database sees another site than the one resolved', function (): void {
    Exceptions::fake();
    config(['tenancy.assert' => 'strict']);
    $armed = true;
    $visited = [];
    DB::connection()->beforeExecuting(function (string $sql, array $bindings, Connection $connection) use (&$armed): void {
        if ($armed && str_contains($sql, "current_setting('app.current_site_id', true)") && app(CurrentSite::class)->id() === 2) {
            $armed = false;
            $connection->select('select set_config(?, ?, true)', ['app.current_site_id', '1']);
        }
    });

    $sweep = function () use (&$visited): void {
        app(Tenancy::class)->eachSite(function (int $siteId) use (&$visited): void {
            $visited[] = $siteId;
        });
    };

    expect($sweep)->toThrow(TenantContextMismatch::class, "DB site_id '1' != resolved '2'");

    expect($visited)->toBe([1])
        ->and($armed)->toBeFalse()
        ->and(app(CurrentSite::class)->hasId())->toBeFalse();
    Exceptions::assertNothingReported();
});

it('stops at once when the database connection is lost, naming the site and not the statement', function (): void {
    $visited = [];
    $stopped = null;

    try {
        app(Tenancy::class)->eachSite(function (int $siteId) use (&$visited): void {
            $visited[] = $siteId;
            TenantProbe::create(['value' => "site {$siteId}"]);
            if ($siteId === 2) {
                $pid = DB::scalar('select pg_backend_pid()');
                DB::connection('pgsql_admin')->select('select pg_terminate_backend(?::integer)', [$pid]);
                usleep(200_000);
                DB::select('select ?::text', ['Khách Bí Mật']);
            }
        });
    } catch (Throwable $stopped) {
        // looked at below
    }

    expect($stopped)->toBeInstanceOf(SiteWorkFailed::class)
        ->and($stopped->siteId)->toBe(2)
        ->and((string) $stopped)->not->toContain('Bí Mật')
        ->and($visited)->toBe([1, 2])
        ->and(sweepStoredProbes())->toBe([1 => 'site 1'])
        ->and(DB::transactionLevel())->toBe(0);
});

it('reports a fault of every site for the first ones only and counts the rest in one line', function (): void {
    Exceptions::fake();
    Log::spy();
    $all = Tenancy::REPORTED_FAULTS + 3;
    $failure = null;

    try {
        app(Tenancy::class)->eachSite(fn () => throw new RuntimeException('always'), siteIds: range(1, $all));
    } catch (SitesFailed $failure) {
        // looked at below
    }

    expect($failure?->siteIds)->toBe(range(1, $all))
        ->and($failure->done)->toBe(0);
    Exceptions::assertReportedCount(Tenancy::REPORTED_FAULTS);
    Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context): bool => $context === [
        'failed' => $all, 'not_reported' => 3, 'site_ids' => range(Tenancy::REPORTED_FAULTS + 1, $all),
    ]);
});

it('refuses to sweep inside an open transaction', function (): void {
    $visited = 0;

    $sweep = function () use (&$visited): void {
        app(Tenancy::class)->eachSite(function () use (&$visited): void {
            $visited++;
        });
    };

    expect(fn () => DB::transaction($sweep))->toThrow(LogicException::class);

    expect($visited)->toBe(0);
});

it('takes only the database\'s own word for a lost connection', function (Throwable $e, bool $lost): void {
    expect(LostConnection::is($e))->toBe($lost);
})->with([
    'the server ended the session' => [fn () => new PDOException('SQLSTATE[57P01]: Admin shutdown: 7 FATAL:  terminating connection due to administrator command'), true],
    'the server could not be reached' => [fn () => new PDOException('SQLSTATE[08006] [7] connection to server failed'), true],
    'the driver found no connection' => [fn () => new RuntimeException('x', 0, new PDOException('SQLSTATE[HY000]: General error: 7 no connection to the server')), true],
    'a failed query that holds the words' => [fn () => new QueryException('pgsql', 'select ?', ['Lost connection'], new PDOException('SQLSTATE[23505]: Unique violation: Lost connection')), false],
    'a lock conflict' => [fn () => new PDOException('SQLSTATE[40P01]: Deadlock detected: 7 ERROR:  deadlock detected'), false],
    'a missing file' => [fn () => new RuntimeException('fopen(x): No such file or directory'), false],
]);

it('tells the operator\'s notice which site failed, with the state and the line of the work', function (): void {
    $cause = null;
    try {
        DB::select('select 1/0');
    } catch (QueryException $cause) {
        // carried below
    }

    $event = app(EventCapture::class)->fromThrowable(new SiteWorkFailed(2, $cause), null, 'menus:purge-trash');

    expect($event->siteId)->toBe(2)
        ->and($event->sqlState)->toBe('22012')
        ->and($event->location)->toStartWith('tests/Feature/Tenancy/SiteSweepTest.php:');
});
