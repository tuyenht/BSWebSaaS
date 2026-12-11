<?php

use App\Modules\Billing\Exceptions\BillingRolledBack;
use App\Modules\Billing\Support\BillingLocks;
use App\Modules\Billing\Support\BillingRefusal;
use App\Modules\Tenancy\Context\Tenancy;
use Database\Seeders\BillingCatalogSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;

/*
 * The one way billing writes take their locks: a transaction of its own at READ COMMITTED (opened as a
 * website's tenancy when the write asks, and counted done only once it committed), the locks in one fixed
 * order (items ascending → subscription → checkout → bank reference → the custom plan's sets → the
 * websites ascending → invoice), one bank reference per transaction, and the whole transaction tried again
 * when PostgreSQL picks it as a deadlock victim.
 */

beforeEach(function (): void {
    deleteAllPlans();
    (new BillingCatalogSeeder)->run();
});

afterEach(function (): void {
    deleteAllPlans();
});

/** @return list<int> */
function blItems(int $n): array
{
    return array_map(intval(...), DB::table('billing_items')->orderBy('id')->limit($n)->pluck('id')->all());
}

it('runs in a transaction of its own, never inside another one', function (): void {
    $levels = BillingLocks::run(fn (): int => DB::transactionLevel());

    expect($levels)->toBe(1)
        ->and(fn () => DB::transaction(fn () => BillingLocks::run(fn (): null => null)))
        ->toThrow(LogicException::class, 'outside any database transaction');
});

it('refuses to work at an isolation level other than READ COMMITTED', function (): void {
    DB::beginTransaction();
    try {
        DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        expect(fn () => BillingLocks::assertReadCommitted())->toThrow(LogicException::class, 'READ COMMITTED');
    } finally {
        DB::rollBack();
    }

    DB::transaction(fn () => BillingLocks::assertReadCommitted());
    expect(true)->toBeTrue();
});

it('takes the locks in one order only: items ascending, then the subscription, the checkout and the bank reference', function (): void {
    [$a, $b, $c] = blItems(3);

    BillingLocks::run(function (BillingLocks $locks) use ($a, $b, $c): void {
        $locks->items([$c, $a]);
        expect(fn () => $locks->items([$b]))->toThrow(LogicException::class, 'ascending');
    });

    BillingLocks::run(function (BillingLocks $locks) use ($a): void {
        $locks->subscription('01JZZZZZZZZZZZZZZZZZZZZZZZ');
        expect(fn () => $locks->items([$a]))->toThrow(LogicException::class, 'came too late');
    });

    BillingLocks::run(function (BillingLocks $locks): void {
        $locks->checkout('01JZZZZZZZZZZZZZZZZZZZZZZZ');
        expect(fn () => $locks->subscription('01JZZZZZZZZZZZZZZZZZZZZZZZ'))->toThrow(LogicException::class, 'came too late');
        $locks->reference('self', 'FT26345C');
        expect(fn () => $locks->reference('self', 'FT26345D'))->toThrow(LogicException::class, 'one bank reference');
    });

    // the custom plan's sets are written after their subscription and checkout are locked, never before
    BillingLocks::run(function (BillingLocks $locks): void {
        $locks->sets();
        $locks->sets();
        expect(fn () => $locks->checkout('01JZZZZZZZZZZZZZZZZZZZZZZZ'))->toThrow(LogicException::class, 'came too late')
            ->and(fn () => $locks->reference('self', 'FT26345E'))->toThrow(LogicException::class, 'came too late');
    });

    BillingLocks::run(function (BillingLocks $locks): void {
        expect(fn () => $locks->items([2_000_000_000]))->toThrow(LogicException::class, 'does not exist');
    });
});

it('takes the same bank reference lock the database guards take', function (): void {
    $held = BillingLocks::run(function (BillingLocks $locks): int {
        $locks->reference('self', 'FT26345E');

        return (int) DB::scalar(
            "select count(*) from pg_locks where locktype = 'advisory' and pid = pg_backend_pid()
               and (classid::bigint << 32 | objid::bigint) = (hashtextextended('billing_reference:self:FT26345E', 0) & x'FFFFFFFFFFFFFFFF'::bigint)",
        );
    });

    expect($held)->toBe(1);
});

it('tries the whole transaction again when PostgreSQL picks it as a deadlock victim, and gives up after three tries', function (): void {
    $tries = 0;
    $result = BillingLocks::run(function () use (&$tries): string {
        $tries++;
        DB::table('platform_settings')->insert(['group_name' => 'billing', 'key' => 'lock_probe_'.$tries, 'value' => '1', 'created_at' => now(), 'updated_at' => now()]);
        if ($tries === 1) {
            DB::statement("DO \$\$ BEGIN RAISE EXCEPTION 'deadlock detected' USING ERRCODE = '40P01'; END \$\$");
        }

        return 'done';
    });

    expect([$result, $tries])->toBe(['done', 2])
        ->and(DB::table('platform_settings')->where('key', 'like', 'lock_probe_%')->pluck('key')->all())->toBe(['lock_probe_2']);   // the first try rolled back
    DB::connection('pgsql_admin')->table('platform_settings')->where('key', 'like', 'lock_probe_%')->delete();

    $tries = 0;
    $caught = null;
    try {
        BillingLocks::run(function () use (&$tries): void {
            $tries++;
            DB::statement("DO \$\$ BEGIN RAISE EXCEPTION 'deadlock detected' USING ERRCODE = '40P01'; END \$\$");
        });
    } catch (QueryException $e) {
        $caught = $e;
    }

    expect($tries)->toBe(BillingLocks::ATTEMPTS)
        ->and($caught !== null && BillingRefusal::deadlock($caught))->toBeTrue();

    $tries = 0;
    expect(function () use (&$tries): void {
        BillingLocks::run(function () use (&$tries): void {
            $tries++;
            DB::statement("DO \$\$ BEGIN RAISE EXCEPTION 'other' USING ERRCODE = '23514'; END \$\$");
        });
    })->toThrow(QueryException::class)
        ->and($tries)->toBe(1);                                                                 // any other error is not tried again
});

it('takes websites in ascending id order after the counters, and the invoice last', function (): void {
    seedTenancy();

    BillingLocks::run(function (BillingLocks $locks): void {
        $locks->site(1);
        $locks->site(2);
        expect(fn () => $locks->site(1))->toThrow(LogicException::class, 'ascending');
        $locks->invoice();
        expect(fn () => $locks->site(2))->toThrow(LogicException::class, 'site');
    });
});

it('opens its transaction as a website\'s tenancy when told to, and counts the work done only once it committed', function (): void {
    seedTenancy();
    $tenancy = app(Tenancy::class);
    $open = fn (Closure $body): mixed => $tenancy->enter(1, $body);

    $seen = BillingLocks::run(fn (): string => (string) DB::scalar("select current_setting('app.current_site_id')"), open: $open);
    expect($seen)->toBe('1');

    // a failed statement swallowed inside the work: the tenancy rolls the transaction back without a word
    $runs = 0;
    expect(function () use (&$runs, $open): void {
        BillingLocks::run(function () use (&$runs): string {
            $runs++;
            DB::table('billing_items')->insert(['code' => 'bl.rolled', 'kind' => 'service', 'recurrence' => 'once', 'scope' => 'site']);
            try {
                DB::select('select 1/0');
            } catch (QueryException) {
            }

            return 'done';
        }, open: $open);
    })->toThrow(BillingRolledBack::class)
        ->and($runs)->toBe(1)
        ->and(DB::table('billing_items')->where('code', 'bl.rolled')->exists())->toBeFalse();

    expect(fn () => BillingLocks::run(fn (): null => null, open: fn (Closure $body): mixed => DB::transaction(fn () => DB::transaction($body))))
        ->toThrow(LogicException::class, 'the one transaction its opener opened');
});

it('counts work whose transaction committed as done when what runs after the commit fails, and reports that failure', function (bool $inSavepoint): void {
    Exceptions::fake();
    $runs = 0;

    $result = BillingLocks::run(function () use (&$runs, $inSavepoint): string {
        $runs++;
        DB::table('billing_items')->insert(['code' => 'bl.kept', 'kind' => 'service', 'recurrence' => 'once', 'scope' => 'site']);
        $fail = static fn (): never => throw new RuntimeException('the queue is down');
        // a savepoint's after-commit work runs before the transaction's own, before run()'s commit flag
        $inSavepoint ? DB::transaction(fn () => DB::afterCommit($fail)) : DB::afterCommit($fail);

        return 'done';
    });

    expect($result)->toBe('done')
        ->and($runs)->toBe(1)
        ->and(DB::table('billing_items')->where('code', 'bl.kept')->exists())->toBeTrue();
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'the queue is down');
})->with(['in the transaction' => false, 'in a savepoint' => true]);

it('still throws what failed before the commit, the work rolled back', function (): void {
    expect(fn () => BillingLocks::run(function (): void {
        DB::table('billing_items')->insert(['code' => 'bl.gone', 'kind' => 'service', 'recurrence' => 'once', 'scope' => 'site']);
        DB::afterCommit(static fn (): never => throw new LogicException('never runs'));

        throw new RuntimeException('the work failed');
    }))->toThrow(RuntimeException::class, 'the work failed')
        ->and(DB::table('billing_items')->where('code', 'bl.gone')->exists())->toBeFalse();
});
