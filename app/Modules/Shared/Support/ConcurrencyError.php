<?php

declare(strict_types=1);

namespace App\Modules\Shared\Support;

use Illuminate\Container\Container;
use Illuminate\Contracts\Database\ConcurrencyErrorDetector as ConcurrencyErrorDetectorContract;
use Illuminate\Database\ConcurrencyErrorDetector;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\LostConnectionException;
use PDOException;
use Throwable;

/**
 * Tells whether a failure is for whoever owns the transaction, so that best-effort code and per-row
 * loops hand it on instead of counting it as one failed item: a lock conflict, which is momentary and
 * no fault of the item, or a statement refused because an earlier failure of any kind aborted the
 * transaction or the connection took it away (Tenancy\Database\TrackedPostgresConnection), in which
 * nothing more can run.
 *
 * Every tenant request and per-site sweep runs in one transaction (Tenancy::enter), and work inside
 * it runs in savepoints (DB::transaction at level > 1). On a deadlock or serialization failure
 * Laravel rolls back to the savepoint and then throws DeadlockException, so the outer transaction can
 * still be used; what the savepoint wrote and locked is gone. Carrying on after it is possible, and
 * rethrowing it is the caller's choice. A statement refused with no savepoint around it is different:
 * PostgreSQL has aborted the whole transaction, and a catch that carries on leaves every later
 * statement failing and nothing to commit.
 */
final class ConcurrencyError
{
    /**
     * 40001 serialization failure, 40P01 deadlock, and 25P02 "current transaction is aborted":
     * the last is not a conflict itself but the sign that an earlier failure aborted the transaction:
     * nothing more runs in it until it is rolled back, to a savepoint taken before that failure or whole.
     */
    private const array SQLSTATES = ['40001', '40P01', '25P02'];

    public static function is(Throwable $e): bool
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            // Laravel builds DeadlockException with code 0, dropping the SQLSTATE: matched by class.
            // LostConnectionException is no PDOException either.
            if ($current instanceof DeadlockException || $current instanceof LostConnectionException) {
                return true;
            }

            // QueryException is a PDOException carrying the SQLSTATE as its code.
            if ($current instanceof PDOException && in_array((string) $current->getCode(), self::SQLSTATES, true)) {
                return true;
            }
        }

        return self::detector()->causedByConcurrencyError($e);
    }

    /**
     * A lock was not free within the lock_timeout the caller had set (55P03 lock_not_available), also when another
     * exception wraps the refused statement. Not part of is(): only who set the limit knows what giving up means there. The transaction, or its savepoint, is rolled back.
     */
    public static function lockNotFree(Throwable $e): bool
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            // QueryException is a PDOException and carries its errorInfo.
            if ($current instanceof PDOException && ($current->errorInfo[0] ?? null) === '55P03') {
                return true;
            }
        }

        return false;
    }

    /** The detector Laravel's own retry logic uses (DetectsConcurrencyErrors), so messages match too. */
    private static function detector(): ConcurrencyErrorDetectorContract
    {
        $container = Container::getInstance();

        return $container->bound(ConcurrencyErrorDetectorContract::class)
            ? $container->make(ConcurrencyErrorDetectorContract::class)
            : new ConcurrencyErrorDetector;
    }
}
