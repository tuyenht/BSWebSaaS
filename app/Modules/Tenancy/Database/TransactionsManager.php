<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Database;

use Illuminate\Database\DatabaseTransactionRecord;
use Illuminate\Database\DatabaseTransactionsManager;

/**
 * Laravel's own keeper of after-commit and rollback work, with two differences.
 *
 * It forgets a transaction that ends before it runs that transaction's rollback callbacks, not after them.
 * A callback may ask the database something: when that connects again, Laravel ends the transaction a second
 * time, and would run every callback twice. When it opens a transaction, that one's commit would run the
 * after-commit work of the one rolled back.
 *
 * A rollback callback that throws is reported, of a savepoint too: the callbacks after it still run, the
 * caller hears why the work failed and not how its cleanup did, and nothing of the transaction is left
 * standing in the worker for the next request.
 */
final class TransactionsManager extends DatabaseTransactionsManager
{
    /** @param  callable  $callback */
    #[\Override]
    public function addCallbackForRollback($callback): void
    {
        parent::addCallbackForRollback(static fn (): mixed => rescue(static fn (): mixed => $callback()));
    }

    /** @param  string  $connection */
    #[\Override]
    protected function removeAllTransactionsForConnection($connection): void
    {
        $ofIt = static fn (DatabaseTransactionRecord $transaction): bool => $transaction->connection === $connection;

        $ended = $this->committedTransactions->filter($ofIt);
        $transaction = $this->currentTransaction[$connection] ?? null;
        while ($transaction instanceof DatabaseTransactionRecord) {
            $ended->push($transaction);
            $transaction = $transaction->parent;
        }

        $this->currentTransaction[$connection] = null;
        $this->pendingTransactions = $this->pendingTransactions->reject($ofIt)->values();
        $this->committedTransactions = $this->committedTransactions->reject($ofIt)->values();

        foreach ($ended->sortByDesc(static fn (DatabaseTransactionRecord $transaction): int => $transaction->level) as $transaction) {
            $transaction->executeCallbacksForRollback();
        }
    }
}
