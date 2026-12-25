<?php

use App\Modules\Audit\Facades\Audit;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Billing\Actions\OpenRenewal;
use App\Modules\Catalog\Models\Product;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteWorkFailed;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Database\TrackedPostgresConnection;
use App\Modules\Tenancy\Models\TenantProbe;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\LostConnectionException;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;

/*
 * Gate #1 — a transaction that went with its connection never passes for a saved one. When the connection
 * breaks inside a savepoint, Laravel counts no transaction any more and would connect again at the next
 * statement: that one would be saved on its own, and DB::transaction() would answer as if all of it were.
 * So the connection refuses every statement until the outermost transaction() ends, and that call throws,
 * whoever caught the failure in between.
 */

beforeEach(function (): void {
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity');
});

afterEach(fn () => app(CurrentSite::class)->clear());

/** The connection breaks inside a savepoint, and the caller goes on, as best-effort code does. */
function lostTxSwallowed(): void
{
    try {
        DB::transaction(fn () => DB::select('select pg_terminate_backend(pg_backend_pid())'));
    } catch (PDOException) {
        // reported, then on with the rest
    }
}

/** @return list<string> the audit rows of these tests that were saved */
function lostTxSaved(): array
{
    return AuditLog::query()->where('action', 'like', 'test.lost.%')->orderBy('id')->pluck('action')->all();
}

function lostTxRow(string $action): void
{
    DB::table('audit_logs')->insert(['ulid' => (string) Str::ulid(), 'action' => $action, 'created_at' => now()]);
}

it('refuses whatever follows the loss, saves none of it, and lets the next transaction through', function (Closure $next): void {
    $refused = null;

    $work = function () use ($next, &$refused): void {
        lostTxRow('test.lost.before');
        lostTxSwallowed();
        try {
            $next();
        } catch (LostConnectionException $e) {
            $refused = $e;
        }
    };
    expect(fn () => DB::transaction($work))->toThrow(LostConnectionException::class);

    expect($refused?->getPrevious())->toBeInstanceOf(PDOException::class)
        ->and(lostTxSaved())->toBe([]);

    DB::transaction(fn () => lostTxRow('test.lost.next'));
    expect(lostTxSaved())->toBe(['test.lost.next']);
})->with([
    'a statement' => [fn () => lostTxRow('test.lost.after')],
    'a savepoint' => [fn () => DB::transaction(fn () => lostTxRow('test.lost.after'))],
    'a transaction begun by hand' => [fn () => DB::beginTransaction()],
    'a commit by hand' => [fn () => DB::commit()],
]);

it('throws though nothing is asked of the database after the loss', function (): void {
    expect(function (): void {
        DB::transaction(function (): string {
            lostTxSwallowed();

            return 'saved';
        });
    })->toThrow(LostConnectionException::class);
});

it('does not try the work again after a loss, whatever number of attempts was asked for', function (): void {
    $tries = 0;

    expect(function () use (&$tries): void {
        DB::transaction(function () use (&$tries): void {
            $tries++;
            lostTxSwallowed();
        }, 3);
    })->toThrow(LostConnectionException::class);

    expect($tries)->toBe(1);
});

it('drops the work left for after the commit, and runs once each what was left for a rollback', function (): void {
    $ran = [];
    $say = function (string $what) use (&$ran): Closure {
        return function () use ($what, &$ran): void {
            lostTxRow('test.lost.'.$what);   // connects again
            $ran[] = $what;
        };
    };

    expect(function () use ($say): void {
        DB::transaction(function () use ($say): void {
            DB::afterCommit($say('commit-before'));
            DB::connection()->afterRollBack($say('undo-before'));
            DB::connection()->afterRollBack($say('undo-before-too'));
            lostTxSwallowed();
            DB::afterCommit($say('commit-after'));
            DB::connection()->afterRollBack($say('undo-after'));
            DB::connection()->afterRollBack($say('undo-after-too'));
        });
    })->toThrow(LostConnectionException::class);

    expect($ran)->toBe(['undo-before', 'undo-before-too', 'undo-after', 'undo-after-too'])
        ->and(lostTxSaved())->toBe(['test.lost.undo-before', 'test.lost.undo-before-too', 'test.lost.undo-after', 'test.lost.undo-after-too']);

    // nothing of it is left for the next transaction
    DB::transaction(fn () => DB::afterCommit($say('next')));
    expect(array_slice($ran, 4))->toBe(['next']);
});

it('drops the work left for after the commit when a part of the work caught the loss and went on', function (bool $answered): void {
    $ran = [];
    $say = function (string $what) use (&$ran): Closure {
        return function () use ($what, &$ran): void {
            $ran[] = $what;
        };
    };
    $part = function () use ($answered, $say): string {
        lostTxSwallowed();
        DB::afterCommit($say('commit, in the part'));
        DB::connection()->afterRollBack($say('undo'));
        if ($answered) {
            $connection = DB::connection();
            assert($connection instanceof TrackedPostgresConnection);
            $connection->answerLoss();
        }

        return 'the part\'s answer';
    };
    $work = function () use ($part, $say, $answered): string {
        $answer = '';
        try {
            $answer = DB::transaction($part);
            expect($answered)->toBeTrue();   // only a part that says so itself returns
        } catch (LostConnectionException) {
            expect($answered)->toBeFalse();   // the part does not pass for done
        }
        DB::afterCommit($say('commit, after the part'));

        return $answer;
    };

    $answered
        ? expect(DB::transaction($work))->toBe('the part\'s answer')
        : expect(fn () => DB::transaction($work))->toThrow(LostConnectionException::class);

    expect($ran)->toBe(['undo']);
    DB::transaction(fn () => DB::afterCommit($say('next')));
    expect($ran)->toBe(['undo', 'next']);
})->with(['refused' => [false], 'answered' => [true]]);

it('reports work left for a rollback that throws, runs the rest, and leaves nothing of the transaction behind', function (bool $lost): void {
    Exceptions::fake();
    $ran = [];
    $say = function (string $what) use (&$ran): Closure {
        return function () use ($what, &$ran): void {
            $ran[] = $what;
        };
    };
    $work = function () use ($lost, $say): void {
        DB::afterCommit($say('commit'));
        DB::connection()->afterRollBack(fn () => throw new DomainException('the cleanup failed'));
        DB::connection()->afterRollBack(function () use ($say): void {
            DB::transaction(fn () => lostTxRow('test.lost.undo'));
            $say('undo')();
        });
        $lost && lostTxSwallowed();

        throw new RuntimeException('the work failed');
    };

    expect(fn () => DB::transaction($work))->toThrow(RuntimeException::class, 'the work failed');
    DB::transaction(fn () => lostTxRow('test.lost.next'));

    expect($ran)->toBe(['undo'])
        ->and(lostTxSaved())->toBe(['test.lost.undo', 'test.lost.next']);
    Exceptions::assertReported(DomainException::class);
})->with(['rolled back' => [false], 'lost' => [true]]);

it('keeps a savepoint\'s failed cleanup from the transaction around it and from the next one', function (): void {
    Exceptions::fake();
    $ran = [];
    DB::transaction(function () use (&$ran): void {
        DB::connection()->afterRollBack(function () use (&$ran): void {
            $ran[] = 'outer';
        });
        try {
            DB::transaction(function (): void {
                DB::connection()->afterRollBack(fn () => throw new DomainException('the cleanup failed'));

                throw new RuntimeException('the part failed');
            });
        } catch (RuntimeException) {
            // best effort: on with the rest
        }
    });

    expect(fn () => DB::transaction(fn () => throw new RuntimeException('another one fails')))->toThrow(RuntimeException::class);
    expect($ran)->toBe([]);
    Exceptions::assertReported(DomainException::class);
});

it('runs once the work left for a rollback when the commit is what finds the connection gone', function (): void {
    $ran = [];

    expect(function () use (&$ran): void {
        DB::transaction(function () use (&$ran): void {
            foreach (['one', 'two'] as $what) {
                DB::connection()->afterRollBack(function () use ($what, &$ran): void {
                    lostTxRow('test.lost.'.$what);
                    $ran[] = $what;
                });
            }
            DB::connection('pgsql_admin')->select('select pg_terminate_backend(?)', [DB::scalar('select pg_backend_pid()')]);
        });
    })->toThrow(PDOException::class);

    expect($ran)->toBe(['one', 'two'])->and(lostTxSaved())->toBe(['test.lost.one', 'test.lost.two']);
});

it('does not take a loss for a renewal that staff must price by hand', function (): void {
    $met = false;
    DB::listen(function (QueryExecuted $query) use (&$met): void {
        if (! $met && str_contains($query->sql, 'commitment_ends_at <= current_period_end')) {
            $met = true;
            lostTxSwallowed();
        }
    });

    expect(fn () => DB::transaction(fn () => OpenRenewal::nextPeriod(1)))->toThrow(LostConnectionException::class);
    expect($met)->toBeTrue();
});

it('takes no work that runs after the commit for a part of the transaction', function (): void {
    DB::transaction(function (): void {
        lostTxRow('test.lost.kept');
        DB::afterCommit(function (): void {
            DB::beginTransaction();
            lostTxSwallowed();
            lostTxRow('test.lost.own');
        });
    });

    expect(lostTxSaved())->toBe(['test.lost.kept', 'test.lost.own']);
});

it('keeps the answer of work that says itself that nothing was saved, and still refuses its statements', function (): void {
    $answer = DB::transaction(function (): string {
        $connection = DB::connection();
        assert($connection instanceof TrackedPostgresConnection);
        $connection->answerLoss();   // nothing lost yet: this says nothing about what comes
        lostTxSwallowed();
        expect(fn () => lostTxRow('test.lost.after'))->toThrow(LostConnectionException::class);
        $connection->answerLoss();

        return 'not saved';
    });

    expect($answer)->toBe('not saved')->and(lostTxSaved())->toBe([]);
});

it('never lets a website\'s request that lost its transaction answer as if it were saved', function (int $status): void {
    $request = fn (): Response => app(Tenancy::class)->enter(1, function () use ($status): Response {
        TenantProbe::create(['value' => 'lost']);
        lostTxSwallowed();
        $answer = new Response('answer', $status);

        return $status === 500 ? $answer->withException(new RuntimeException('the fault the page is about')) : $answer;
    });

    // the page of a fault says already that nothing was done
    $status === 500 ? expect($request()->getContent())->toBe('answer') : expect($request)->toThrow(LostConnectionException::class);

    expect(DB::connection('pgsql_admin')->table('tenant_probes')->count())->toBe(0)
        ->and(app(CurrentSite::class)->hasId())->toBeFalse()
        ->and(DB::transactionLevel())->toBe(0);
})->with([200, 302, 422, 500]);

it('keeps the line of a refusal when the connection goes, on a website and on the console', function (bool $website, bool $before): void {
    $work = function () use ($before): void {
        $before || lostTxSwallowed();
        Audit::record('auth.login.failed', ['actor_label' => 'mat-ket-noi@example.test']);
        $before && lostTxSwallowed();
    };

    expect(fn () => $website ? app(Tenancy::class)->enter(1, $work) : DB::transaction($work))->toThrow(LostConnectionException::class);

    expect(AuditLog::query()->where('actor_label', 'mat-ket-noi@example.test')->pluck('site_id')->all())->toBe([$website ? 1 : null]);
})->with(['on a website' => [true], 'on the console' => [false]])->with(['written before the loss' => [true], 'written after it' => [false]]);

it('ends a sweep\'s batch at the loss instead of counting the rest of it as failed one by one', function (): void {
    Exceptions::fake();
    $products = app(Tenancy::class)->enter(1, fn (): array => array_map(
        fn (int $i): int => Product::query()->create(['status' => 'published', 'published_at' => now()->subDays(2), 'expires_at' => now()->subHour()])->id,
        range(1, 5),
    ));
    $met = connectionLostOnce('update "products"');

    expect(fn () => Artisan::call('products:unpublish-due'))->toThrow(SiteWorkFailed::class);

    // the loss itself; the next product is refused and ends the batch, and the sweep with it
    Exceptions::assertReportedCount(1);
    expect($met())->toBeTrue()
        ->and(DB::connection('pgsql_admin')->table('products')->whereIn('id', $products)->where('status', 'published')->count())->toBe(5);
});
