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
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/*
 * Background sweeps (retention, scheduled publishing, view counters) reach every site through
 * Tenancy — never by loading the site registry: ids come by keyset, a chunk at a time, and
 * eachSite() runs the work inside that site's own tenant context. One site's fault costs that site
 * only; a fault of the isolation or of the connection ends the sweep, also one the work caught.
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

/**
 * Sweep the three sites, each writing its probe row and then doing $then.
 *
 * @param  Closure(int): mixed  $then
 * @return array{failure: Throwable|null, visited: list<int>, kept: list<int>, levels: list<int>} levels: how deep
 *                                                                                                in transactions each site began
 */
function siteSweepOutcome(Closure $then): array
{
    $seen = ['failure' => null, 'visited' => [], 'kept' => [], 'levels' => []];

    try {
        app(Tenancy::class)->eachSite(
            function (int $siteId) use ($then, &$seen): void {
                $seen['visited'][] = $siteId;
                $seen['levels'][] = DB::transactionLevel();
                TenantProbe::create(['value' => "site {$siteId}"]);
                $then($siteId);
            },
            kept: function (mixed $result, int $siteId) use (&$seen): void {
                $seen['kept'][] = $siteId;
            },
        );
    } catch (Throwable $e) {
        $seen['failure'] = $e;
    }

    return $seen;
}

/** End the server side of the connection the work runs on, as a restart of the database would. */
function siteSweepCutConnection(): void
{
    $pid = DB::scalar('select pg_backend_pid()');
    DB::connection('pgsql_admin')->select('select pg_terminate_backend(?::integer)', [$pid]);
    usleep(200_000);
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

it('counts work that was kept even when its after-commit step faults, and still fails', function (bool $nested): void {
    Exceptions::fake();

    $seen = siteSweepOutcome(function (int $siteId) use ($nested): void {
        $step = fn () => DB::afterCommit(fn () => $siteId === 2 ? throw new RuntimeException('the queue is away') : null);
        $nested ? DB::transaction($step) : $step();
    });

    expect($seen['failure'])->toBeInstanceOf(SitesFailed::class)
        ->and($seen['failure']->siteIds)->toBe([2])
        ->and($seen['kept'])->toBe([1, 2, 3])
        ->and(sweepStoredProbes())->toBe([1 => 'site 1', 2 => 'site 2', 3 => 'site 3']);
    Exceptions::assertReportedCount(1);
})->with(['registered by the work itself' => [false], 'registered inside a transaction of the work' => [true]]);

it('takes a transaction left open, or ended by the work, as that site\'s fault and rolls it back before the next', function (string $how): void {
    Exceptions::fake();

    $seen = siteSweepOutcome(function (int $siteId) use ($how): void {
        if ($siteId !== 2) {
            return;
        }
        match ($how) {
            'left open' => DB::beginTransaction(),
            'left open by a fault' => [DB::beginTransaction(), DB::beginTransaction(), throw new RuntimeException('half way')],
            'ended by hand' => DB::rollBack(),
        };
    });

    expect($seen['failure'])->toBeInstanceOf(SitesFailed::class)
        ->and($seen['failure']->siteIds)->toBe([2])
        ->and($seen['kept'])->toBe([1, 3])
        ->and($seen['levels'])->toBe([1, 1, 1])
        ->and(sweepStoredProbes())->toBe([1 => 'site 1', 3 => 'site 3'])
        ->and(DB::transactionLevel())->toBe(0);
    Exceptions::assertReportedCount(1);
})->with(['left open', 'left open by a fault', 'ended by hand']);

it('rolls back a transaction a step after the commit left open, and keeps the work', function (): void {
    Exceptions::fake();

    $seen = siteSweepOutcome(fn (int $siteId) => DB::afterCommit(fn () => $siteId === 2 ? DB::beginTransaction() : null));

    expect($seen['failure'])->toBeInstanceOf(SitesFailed::class)
        ->and($seen['failure']->siteIds)->toBe([2])
        ->and($seen['kept'])->toBe([1, 2, 3])
        ->and($seen['levels'])->toBe([1, 1, 1])
        ->and(sweepStoredProbes())->toBe([1 => 'site 1', 2 => 'site 2', 3 => 'site 3']);
});

it('ends the transaction a fault just before the commit leaves in the database, and does the next sites', function (bool $caughtLater): void {
    Exceptions::fake();
    $site = 0;
    $faulted = false;
    $armed = ! $caughtLater;
    Event::listen(TransactionCommitting::class, function () use (&$site, &$faulted, &$armed): void {
        if ($site === 2 && $armed && ! $faulted) {
            $faulted = true;

            throw new RuntimeException('before the commit');
        }
    });

    $seen = siteSweepOutcome(function (int $siteId) use (&$site, &$armed, $caughtLater): void {
        $site = $siteId;
        if ($caughtLater && $siteId === 2) {
            DB::afterCommit(function () use (&$armed): void {
                $armed = true;
                rescue(fn () => DB::transaction(fn () => DB::select('select 1')), report: false);
            });
        }
    });

    expect($faulted)->toBeTrue()
        ->and($seen['failure'])->toBeInstanceOf(SitesFailed::class)
        ->and($seen['failure']->siteIds)->toBe([2])
        ->and($seen['visited'])->toBe([1, 2, 3])
        ->and($seen['kept'])->toBe($caughtLater ? [1, 2, 3] : [1, 3])
        ->and($seen['levels'])->toBe([1, 1, 1])
        ->and(sweepStoredProbes())->toBe($caughtLater ? [1 => 'site 1', 2 => 'site 2', 3 => 'site 3'] : [1 => 'site 1', 3 => 'site 3']);
})->with(['in the work\'s own transaction' => false, 'in a step after it, which caught the fault' => true]);

it('gives a site another turn, in a transaction of its own, while kept asks for one', function (): void {
    Exceptions::fake();
    $turns = [];
    $kept = [];
    $failure = null;

    try {
        app(Tenancy::class)->eachSite(
            function (int $siteId) use (&$turns): int {
                $turns[$siteId] = ($turns[$siteId] ?? 0) + 1;
                TenantProbe::create(['value' => "turn {$turns[$siteId]}"]);
                if ($siteId === 2 && $turns[$siteId] === 2) {
                    throw new RuntimeException('the second turn faults');
                }

                return $turns[$siteId];
            },
            kept: function (int $turn, int $siteId) use (&$kept): bool {
                $kept[] = [$siteId, $turn];

                return $turn < 3;
            },
        );
    } catch (SitesFailed $failure) {
        // looked at below
    }

    expect($turns)->toBe([1 => 3, 2 => 2, 3 => 3])
        ->and($kept)->toBe([[1, 1], [1, 2], [1, 3], [2, 1], [3, 1], [3, 2], [3, 3]])
        ->and($failure?->siteIds)->toBe([2])
        ->and($failure->done)->toBe(2)
        ->and(DB::connection('pgsql_admin')->table('tenant_probes')->where('site_id', 2)->pluck('value')->all())->toBe(['turn 1']);
});

it('leaves a site for later, unreported, when the caller puts its fault off', function (): void {
    Exceptions::fake();
    $asked = [];

    $done = app(Tenancy::class)->eachSite(
        function (int $siteId): void {
            TenantProbe::create(['value' => "site {$siteId}"]);
            if ($siteId === 2) {
                throw new RuntimeException('busy');
            }
        },
        putOff: function (Throwable $e, int $siteId) use (&$asked): bool {
            $asked[] = [$siteId, $e->getMessage()];

            return true;
        },
    );

    expect($done)->toBe(3)
        ->and($asked)->toBe([[2, 'busy']])
        ->and(sweepStoredProbes())->toBe([1 => 'site 1', 3 => 'site 3']);
    Exceptions::assertNothingReported();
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

it('stops at once on a broken isolation the work wrapped in a fault of its own', function (): void {
    Exceptions::fake();

    $seen = siteSweepOutcome(fn (int $siteId) => $siteId === 2
        ? throw new RuntimeException('wrapped', 0, new TenantContextMismatch('1', 2))
        : null);

    expect($seen['failure'])->toBeInstanceOf(TenantContextMismatch::class)
        ->and($seen['visited'])->toBe([1, 2])
        ->and(DB::transactionLevel())->toBe(0);
    Exceptions::assertNothingReported();
});

it('stops at once when the work caught the loss of the connection and went on', function (bool $thenFaults): void {
    $seen = siteSweepOutcome(function (int $siteId) use ($thenFaults): void {
        if ($siteId !== 2) {
            return;
        }
        foreach (['lost', 'on a new connection'] as $row) {
            rescue(fn () => DB::transaction(function () use ($row): void {
                if ($row === 'lost') {
                    siteSweepCutConnection();
                }
                DB::select('select 1');
            }), report: false);
        }
        if ($thenFaults) {
            throw new RuntimeException('something else');
        }
    });

    expect($seen['failure'])->toBeInstanceOf(SiteWorkFailed::class)
        ->and($seen['failure']->siteId)->toBe(2)
        ->and($seen['visited'])->toBe([1, 2])
        ->and($seen['kept'])->toBe([1])
        ->and(sweepStoredProbes())->toBe([1 => 'site 1'])
        ->and(DB::transactionLevel())->toBe(0);
})->with(['and ended well' => [false], 'and faulted on something else' => [true]]);

it('goes on after a statement whose refusal only reads like a lost connection', function (): void {
    Exceptions::fake();

    // one value for two places: PostgreSQL answers with a code of the connection class
    $seen = siteSweepOutcome(fn (int $siteId) => $siteId === 2 ? DB::select('select ?::text, ?::text', ['one']) : null);

    expect($seen['failure'])->toBeInstanceOf(SitesFailed::class)
        ->and($seen['failure']->siteIds)->toBe([2])
        ->and($seen['failure']->getPrevious()->sqlState)->toBe('08P01')
        ->and($seen['kept'])->toBe([1, 3]);
    Exceptions::assertReportedCount(1);
});

it('stops at once when the database connection is lost, naming the site and not the statement', function (): void {
    $visited = [];
    $stopped = null;

    try {
        app(Tenancy::class)->eachSite(function (int $siteId) use (&$visited): void {
            $visited[] = $siteId;
            TenantProbe::create(['value' => "site {$siteId}"]);
            if ($siteId === 2) {
                siteSweepCutConnection();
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
        ->and($event->exception)->toBe(QueryException::class)
        ->and($event->location)->toStartWith('tests/Feature/Tenancy/SiteSweepTest.php:');
});

it('names the kind of fault behind a site\'s failure, and counts two kinds at one line apart', function (): void {
    $at = static fn (string $class): Throwable => new $class('x');
    $capture = app(EventCapture::class);

    $busy = $capture->fromThrowable(new SiteWorkFailed(1, $at(RuntimeException::class)), null, 'x');
    $same = $capture->fromThrowable(new SiteWorkFailed(2, $at(RuntimeException::class)), null, 'x');
    $wrong = $capture->fromThrowable(new SiteWorkFailed(2, $at(LogicException::class)), null, 'x');
    $undone = $capture->fromThrowable(new SiteWorkFailed(2), null, 'x');

    expect([$busy->exception, $wrong->exception, $undone->exception])->toBe([RuntimeException::class, LogicException::class, SiteWorkFailed::class])
        ->and($wrong->location)->toBe($busy->location)
        ->and($same->fingerprint)->toBe($busy->fingerprint)
        ->and($wrong->fingerprint)->not->toBe($busy->fingerprint);
});
