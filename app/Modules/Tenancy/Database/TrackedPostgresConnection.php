<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Database;

use Closure;
use Illuminate\Database\LostConnectionException;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\QueryException;
use PDO;
use PDOException;
use Throwable;
use WeakReference;

/**
 * The PostgreSQL connection every `pgsql` connection resolves to (TenancyServiceProvider): Laravel's
 * own, plus a count of failed statements. PostgreSQL aborts the whole transaction on the first
 * failed statement, and answers a later COMMIT with a silent ROLLBACK, so a failure the code caught
 * and swallowed would otherwise look like a commit to Laravel (its after-commit work would run).
 *
 * Every statement Laravel sends passes runQueryCallback (select, insert, update, delete, statement,
 * affectingStatement, unprepared, cursor), so every refused one is counted, inside a transaction or
 * not. Savepoints, commits and rollbacks go straight to PDO and are never counted. The count lives on
 * the connection for its whole life in a worker and is never reset: it is only ever compared as a
 * difference within one Tenancy::enter call, so no request reads another request's value.
 *
 * It also ends a transaction() whose database transaction was lost. A connection that breaks inside a
 * savepoint makes Laravel count no transaction at all, connect again at the next statement, save that one
 * on its own, and answer the outermost transaction() as if everything were saved. So from that moment until
 * the outermost transaction() ends, every statement, savepoint and commit is refused, whoever caught the
 * failure, and that call throws. Work left for after the commit is dropped with it, and work left for a
 * rollback runs. A transaction begun by hand (beginTransaction() with no transaction() around it) is not
 * watched: nothing says where its work ends.
 */
final class TrackedPostgresConnection extends PostgresConnection implements CountsFailedStatements
{
    private int $failedStatements = 0;

    private ?string $lastFailureState = null;

    /** The work of an outermost transaction() is running: not its commit, nor what runs after that. */
    private bool $running = false;

    /** What told that the running transaction() lost its database transaction. */
    private ?Throwable $lost = null;

    private bool $lossAnswered = false;

    /** The rollback callbacks of a lost transaction are running. */
    private bool $endingLost = false;

    public function failedStatements(): int
    {
        return $this->failedStatements;
    }

    public function lastFailureState(): ?string
    {
        return $this->lastFailureState;
    }

    /**
     * The database session in use, only to compare with a later one (===): when Laravel finds the
     * connection lost it drops the handle, and the next statement quietly opens a new one. Null while none
     * is open. A weak reference, so it neither keeps a session open nor matches a later one.
     *
     * @return WeakReference<object>|null
     */
    public function session(): ?WeakReference
    {
        $handle = $this->getRawPdo();

        return $handle instanceof PDO ? WeakReference::create($handle) : null;
    }

    /**
     * Rolls back a transaction the database still holds though Laravel counts none: a listener that faults
     * just before a COMMIT makes Laravel count it as ended and send no ROLLBACK. Null when there was none,
     * else whether it is gone.
     */
    public function endUncounted(): ?bool
    {
        $handle = $this->getRawPdo();
        if ($this->transactionLevel() > 0 || ! $handle instanceof PDO || ! $handle->inTransaction()) {
            return null;
        }

        try {
            return $handle->rollBack();
        } catch (PDOException) {
            return false;
        }
    }

    /** Whether the running transaction() has lost its database transaction: nothing it did is saved. */
    public function transactionLost(): bool
    {
        return $this->lost !== null;
    }

    /**
     * For work that tells the person itself that nothing was saved: transaction() then returns its result
     * instead of throwing. Statements stay refused until it ends.
     */
    public function answerLoss(): void
    {
        $this->lossAnswered = $this->lost !== null;
    }

    /**
     * @template TReturn
     *
     * @param  Closure(static): TReturn  $callback
     * @param  int<1, max>  $attempts
     * @return TReturn
     */
    #[\Override]
    public function transaction(Closure $callback, $attempts = 1): mixed
    {
        if ($this->transactionLevel() > 0 || $this->lost !== null) {
            return parent::transaction($callback, $attempts);
        }

        return parent::transaction(function () use ($callback): mixed {
            $before = $this->running;
            $this->running = true;
            try {
                $result = $callback($this);
                if (! $this->lossAnswered) {
                    $this->refuseOnceLost();
                }

                return $result;
            } finally {
                $this->running = $before;
                $lost = $this->lost !== null;
                $this->lost = null;
                $this->lossAnswered = false;
                if ($lost) {
                    $this->endLost(fn () => $this->transactionsManager?->rollback((string) $this->getName(), 0));
                }
            }
        }, $attempts);
    }

    #[\Override]
    public function beginTransaction(): void
    {
        $this->refuseOnceLost();
        parent::beginTransaction();
    }

    #[\Override]
    public function commit(): void
    {
        $this->refuseOnceLost();
        parent::commit();
    }

    #[\Override]
    protected function handleRollBackException(Throwable $e): void
    {
        try {
            // always throws; counts no transaction once the connection is gone
            $this->endLost(fn () => parent::handleRollBackException($e));
        } finally {
            if ($this->running && $this->lost === null && $this->transactionLevel() === 0) {
                $this->lost = $e;
                // Laravel runs after-commit work at once when it knows of no transaction. This one gathers
                // what is still registered, and is rolled back when transaction() ends.
                $this->transactionsManager?->begin((string) $this->getName(), 1);
            }
        }
    }

    private function endLost(Closure $end): void
    {
        $before = $this->endingLost;
        $this->endingLost = true;
        try {
            $end();
        } finally {
            $this->endingLost = $before;
        }
    }

    /**
     * A rollback callback of a lost transaction that asks the database something connects again, and
     * disconnecting first would run all those callbacks a second time.
     */
    #[\Override]
    public function disconnect(): void
    {
        if (! $this->endingLost) {
            parent::disconnect();

            return;
        }

        $this->setPdo(null)->setReadPdo(null)->setDirectPdo(null);
    }

    /**
     * @param  string  $query
     * @param  array<array-key, mixed>  $bindings
     */
    #[\Override]
    protected function run($query, $bindings, Closure $callback): mixed
    {
        $this->refuseOnceLost();

        return parent::run($query, $bindings, $callback);
    }

    private function refuseOnceLost(): void
    {
        if ($this->lost !== null) {
            throw new LostConnectionException('The database connection was lost inside this transaction: nothing of it is saved, and nothing more can be.', previous: $this->lost);
        }
    }

    /**
     * @param  string  $query
     * @param  array<array-key, mixed>  $bindings
     */
    #[\Override]
    protected function runQueryCallback($query, $bindings, Closure $callback): mixed
    {
        try {
            return parent::runQueryCallback($query, $bindings, $callback);
        } catch (QueryException $e) {
            $this->failedStatements++;

            // PDO's code is the SQLSTATE string, whatever the parent class declares. 25P02 is the
            // echo of an earlier failure, never its cause.
            $state = (string) $e->getCode();
            if ($state !== self::IN_FAILED_TRANSACTION) {
                $this->lastFailureState = $state;
            }

            throw $e;
        }
    }
}
