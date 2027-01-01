<?php

use App\Modules\Cms\Exceptions\CategoryMoveUnderWayException;
use App\Modules\Shared\Support\ConcurrencyError;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\LostConnectionException;
use Illuminate\Database\QueryException;

/*
 * ConcurrencyError::is — the one test of "this is for whoever owns the transaction" shared by the
 * audit trail, the scheduler and the bulk actions: a deadlock, a serialization failure, or a
 * statement refused because the transaction is already aborted. Anything else stays an ordinary
 * failure that best-effort code may report and carry on from.
 */

/** A driver error carrying $sqlstate as its code, the way pdo_pgsql raises one. */
function pdoErrorWithState(string $sqlstate, string $message = 'SQLSTATE error'): PDOException
{
    $e = new PDOException($message);
    (new ReflectionProperty(Exception::class, 'code'))->setValue($e, $sqlstate);

    return $e;
}

function queryErrorWithState(string $sqlstate, string $message = 'SQLSTATE error'): QueryException
{
    return new QueryException('pgsql', 'insert into audit_logs …', [], pdoErrorWithState($sqlstate, $message));
}

it('recognises the DeadlockException Laravel throws out of a savepoint, though it carries code 0', function (): void {
    // ManagesTransactions builds it from the message only: the SQLSTATE is gone.
    $e = new DeadlockException('SQLSTATE[40001]: Serialization failure: 7 ERROR: could not serialize access', 0, queryErrorWithState('40001'));

    expect($e->getCode())->toBe(0)
        ->and(ConcurrencyError::is($e))->toBeTrue();
});

it('recognises a query refused for a concurrency reason by its SQLSTATE', function (string $sqlstate): void {
    // Messages that name no known conflict, so only the SQLSTATE can tell.
    expect(ConcurrencyError::is(queryErrorWithState($sqlstate, 'ERROR: raised by a trigger')))->toBeTrue();
})->with([
    'serialization failure' => '40001',
    'deadlock' => '40P01',
    'transaction already aborted' => '25P02',
]);

it('recognises a raw driver error by its SQLSTATE too', function (): void {
    expect(ConcurrencyError::is(pdoErrorWithState('40P01')))->toBeTrue();
});

it('recognises a concurrency error wrapped in another exception', function (): void {
    expect(ConcurrencyError::is(new RuntimeException('publishing failed', 0, queryErrorWithState('40P01'))))->toBeTrue();
});

it('recognises the conflict messages Laravel itself retries on', function (): void {
    expect(ConcurrencyError::is(new RuntimeException('ERROR: deadlock detected')))->toBeTrue();
});

it('leaves every other failure to the best-effort code', function (Throwable $e): void {
    expect(ConcurrencyError::is($e))->toBeFalse();
})->with([
    'a value too long' => fn (): Throwable => queryErrorWithState('22001', 'ERROR: value too long for type character varying(255)'),
    'a unique violation' => fn (): Throwable => queryErrorWithState('23505', 'ERROR: duplicate key value violates unique constraint'),
    'not a database error' => fn (): Throwable => new RuntimeException('mail transport failed'),
]);

it('recognises the refusal of a transaction that went with its connection', function (): void {
    expect(ConcurrencyError::is(new LostConnectionException('The database connection was lost inside this transaction.')))->toBeTrue();
});

/** A statement given up after the caller's lock_timeout, the way pdo_pgsql raises one. */
function lockNotFreeError(string $sqlstate = '55P03'): QueryException
{
    $driver = pdoErrorWithState($sqlstate, 'ERROR: canceling statement due to lock timeout');
    $driver->errorInfo = [$sqlstate, 7, 'ERROR: canceling statement due to lock timeout'];

    return new QueryException('pgsql', 'select pg_advisory_xact_lock(1)', [], $driver);
}

it('recognises a lock that was not free in time, also inside another exception', function (Throwable $e): void {
    expect(ConcurrencyError::lockNotFree($e))->toBeTrue();
})->with([
    'the refused query' => fn (): Throwable => lockNotFreeError(),
    'the driver error alone' => fn (): Throwable => lockNotFreeError()->getPrevious(),
    'wrapped once' => fn (): Throwable => new RuntimeException('publishing failed', 0, lockNotFreeError()),
    'wrapped twice' => fn (): Throwable => new LogicException('the run stopped', 0, new RuntimeException('publishing failed', 0, lockNotFreeError())),
]);

it('takes no other failure for a lock that was not free', function (Throwable $e): void {
    expect(ConcurrencyError::lockNotFree($e))->toBeFalse();
})->with([
    'a deadlock' => fn (): Throwable => lockNotFreeError('40P01'),
    'a unique violation, wrapped' => fn (): Throwable => new RuntimeException('saving failed', 0, lockNotFreeError('23505')),
    'not a database error' => fn (): Throwable => new RuntimeException('canceling statement due to lock timeout'),
]);

it('keeps a lock that was not free apart from a conflict: only who set the limit knows what giving up means', function (): void {
    expect(ConcurrencyError::is(lockNotFreeError()))->toBeFalse();
});

it('takes a change of the categories that was still under way for a lock conflict, wrapped or not', function (): void {
    $e = new CategoryMoveUnderWayException(lockNotFreeError());

    expect(ConcurrencyError::is($e))->toBeTrue()
        ->and(ConcurrencyError::lockNotFree($e))->toBeTrue()
        ->and(ConcurrencyError::is(new RuntimeException('the save failed', 0, $e)))->toBeTrue();
});
