<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Context;

use App\Modules\Tenancy\Database\CountsFailedStatements;
use App\Modules\Tenancy\Database\LostConnection;
use App\Modules\Tenancy\Database\TrackedPostgresConnection;
use ArrayObject;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\LostConnectionException;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\LazyCollection;
use LogicException;
use PDO;
use PDOException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;
use WeakReference;

/**
 * The single audited entry point for entering a tenant context. Used by HTTP
 * middleware, queue jobs and console commands alike — so every entry point gets
 * identical isolation (design.md §5, 4 defense layers).
 *
 * One DB transaction per call → SET LOCAL app.current_site_id (via set_config with
 * is_local=true) survives PgBouncer transaction pooling and is cleared when the
 * connection returns to the pool. CurrentSite is always cleared in finally.
 *
 * A statement that fails inside the work aborts the whole PostgreSQL transaction, even when the code
 * caught the error and carried on; PostgreSQL then answers COMMIT with a silent ROLLBACK. So when the
 * connection counted a failed statement during the work, enter() asks the database once (`select 1`)
 * whether the transaction is still alive and, if it is not, rolls back the Laravel way: after-rollback
 * callbacks run, after-commit work (mail, jobs, file deletes) is dropped, one warning is logged and
 * the work's own result (the response) is returned unchanged. With no failed statement nothing extra
 * is sent.
 *
 * A request that faults in PHP reaches enter() as a result, not as an exception: the router has already
 * turned the fault into an error page. So a response that carries an exception and a 5xx status is rolled
 * back the same way, with one info line, and still answered unchanged. So is a plain 419: Livewire aborts
 * with it on a TypeError inside a screen, which it reports, and on a property sent a value of the wrong
 * type, which it does not. No code of ours aborts with it (an expired page and an ended sign-in carry
 * their own exceptions). A refusal (validation, 403, 404,
 * 429…) and a 5xx the code answers itself, with no exception, commit: what they wrote first (an audit
 * row, a count of tries) is meant to stay. This costs no query.
 */
final readonly class Tenancy
{
    /** How many failed websites a sweep reports one by one; the rest share one line. */
    public const int REPORTED_FAULTS = 20;

    /** How many of the rest that line names. */
    private const int NAMED_IN_LOG = 500;

    public function __construct(
        private DatabaseManager $db,
        private CurrentSite $current,
    ) {}

    /**
     * @template TReturn
     *
     * @param  Closure():TReturn  $callback
     * @return TReturn
     */
    public function enter(int $siteId, Closure $callback): mixed
    {
        $connection = $this->db->connection();

        try {
            return $connection->transaction(function () use ($connection, $siteId, $callback) {
                $connection->select('select set_config(?, ?, true)', ['app.current_site_id', (string) $siteId]);
                $this->current->setId($siteId);

                $this->assertContext($siteId);

                $failedBefore = $this->failedStatements($connection);

                try {
                    $result = $callback();
                } finally {
                    $this->current->clear();
                }

                if ($failedBefore === null || $this->failedStatements($connection) !== $failedBefore) {
                    $this->throwIfAborted($connection, $result);
                }

                $this->throwIfFaulted($result);

                return $result;
            });
        } catch (TenantTransactionAborted $aborted) {
            Log::warning('A failed statement aborted the site transaction; it was rolled back and its after-commit work dropped.', [
                'site_id' => $siteId,
                'sqlstate' => $aborted->failureState,
            ]);

            /** @var TReturn $result */
            $result = $aborted->result;

            return $result;
        } catch (TenantRequestFaulted $faulted) {
            // info: the fault itself is in the log as an error, unless Livewire refused a property's value (see the class comment)
            Log::info('The request ended in a fault; the site transaction was rolled back and its after-commit work dropped.', [
                'site_id' => $siteId,
                'fault' => $faulted->fault,
            ]);

            /** @var TReturn $result */
            $result = $faulted->result;

            return $result;
        }
    }

    /**
     * Laravel's router leaves the exception on the response it renders for it, whatever the kind of
     * response; the status tells our fault (5xx, or Livewire's bare 419) from a refusal of the request.
     */
    private function throwIfFaulted(mixed $result): void
    {
        if (! $result instanceof Response && ! $result instanceof JsonResponse && ! $result instanceof RedirectResponse) {
            return;
        }

        $fault = $result->exception;
        if ($fault === null) {
            return;
        }

        if ($result->getStatusCode() >= 500 || ($fault::class === HttpException::class && $fault->getStatusCode() === 419)) {
            throw new TenantRequestFaulted($result, $fault::class);
        }
    }

    /**
     * The connection's failed-statement count, or null when it cannot count (then enter() always
     * asks the database: slower, never wrong).
     */
    private function failedStatements(Connection $connection): ?int
    {
        return $connection instanceof CountsFailedStatements ? $connection->failedStatements() : null;
    }

    /**
     * One round trip, inside the same transaction (so on the same pooled server connection): a
     * transaction PostgreSQL aborted refuses even `select 1`. A failure the work recovered through a
     * savepoint answers normally, and the transaction commits as usual. Runs after CurrentSite is
     * cleared, so the outside-a-transaction guard has nothing to check; it reads no table.
     *
     * Only PostgreSQL's "transaction is aborted" answer (SQLSTATE 25P02) means that; any other failure
     * (a lost connection, say) is rethrown, so it stays as loud as an ordinary failed COMMIT.
     * QueryException always carries the driver's code, and pdo_pgsql's code is the SQLSTATE string.
     */
    private function throwIfAborted(Connection $connection, mixed $result): void
    {
        try {
            $connection->select('select 1');
        } catch (QueryException $e) {
            if ((string) $e->getCode() !== CountsFailedStatements::IN_FAILED_TRANSACTION) {
                throw $e;
            }

            throw new TenantTransactionAborted(
                $result,
                $connection instanceof CountsFailedStatements ? $connection->lastFailureState() : null,
            );
        }
    }

    /**
     * Every site id, in id order, read $chunk at a time by keyset — lazily, so 10,000+ sites never
     * load at once. No tenant context is entered: for a sweep that can tell from outside whether a
     * site has anything to do, so only those sites pay for a transaction. eachSite() is the common
     * case built on it.
     *
     * @return LazyCollection<int, int>
     */
    public function siteIds(int $chunk = 200): LazyCollection
    {
        return LazyCollection::make(function () use ($chunk) {
            $after = 0;

            do {
                $ids = $this->db->connection()->table('sites')->where('id', '>', $after)->orderBy('id')->limit($chunk)->pluck('id');

                foreach ($ids as $id) {
                    if (is_numeric($id)) {
                        $after = (int) $id;

                        yield $after;
                    }
                }
            } while ($ids->count() === $chunk);
        });
    }

    /**
     * Run $callback inside each site's context in turn — the entry point for background work that
     * sweeps every site (retention, cleanup…), so feature modules never walk the site registry
     * themselves. Every call gets its own transaction, exactly like enter(); hence never call this
     * inside a transaction. Returns how many sites went by without a failure (one left for later is among them).
     *
     * A fault in one site's work rolls that site back, is reported once with the site id
     * (SiteWorkFailed), and the sweep goes on; after the last site it throws SitesFailed. Three more
     * things count as a fault: work the database undid because it swallowed a failed statement, a
     * transaction the work left open or ended itself (what is left open is rolled back), and a step after
     * the commit that faults, though the work itself was kept. Only the first REPORTED_FAULTS sites are
     * reported one by one, the rest in one log line.
     *
     * Three faults stop the sweep at once: the isolation assertion, thrown as it is, and, as
     * SiteWorkFailed, a lost database connection (also one the work caught and went on from) and a
     * transaction that cannot be rolled back. A failure that only reads like a lost connection is that site's fault: the connection is
     * asked first. A fault in $kept or $putOff ends the sweep too.
     *
     * Count what was done in $kept, not in $callback: it runs only once the site's work is committed.
     *
     * @template TReturn
     *
     * @param  Closure(int):TReturn  $callback  receives the site id
     * @param  (Closure(TReturn, int):mixed)|null  $kept  receives $callback's result and the site id; true
     *                                                    runs $callback for this site again, in a new
     *                                                    transaction, before the next site: long work in
     *                                                    short steps
     * @param  iterable<int>|null  $siteIds  the sites to visit; null for every one (siteIds())
     * @param  (Closure(Throwable, int):bool)|null  $putOff  asked about a fault that rolled a site back; true
     *                                                       leaves the site for a later run, not as a failed
     *                                                       one: nothing is reported here
     *
     * @throws SitesFailed
     */
    public function eachSite(Closure $callback, int $chunk = 200, ?Closure $kept = null, ?iterable $siteIds = null, ?Closure $putOff = null): int
    {
        if ($this->db->connection()->transactionLevel() > 0) {
            throw new LogicException('A sweep gives each website a transaction of its own: call it outside any transaction.');
        }

        $done = 0;
        $failed = [];
        $first = null;

        try {
            foreach ($siteIds ?? $this->siteIds($chunk) as $siteId) {
                do {
                    $turn = $this->visit($siteId, $callback, $kept, $putOff);
                } while ($turn === true);

                if ($turn === false) {
                    $done++;

                    continue;
                }

                $first ??= $turn;
                $failed[] = $siteId;
                if (count($failed) <= self::REPORTED_FAULTS) {
                    report($turn);
                }
            }
        } finally {
            if (count($failed) > self::REPORTED_FAULTS) {
                Log::error('A sweep failed on more websites than it reports one by one.', [
                    'failed' => count($failed),
                    'not_reported' => count($failed) - self::REPORTED_FAULTS,
                    'site_ids' => array_slice($failed, self::REPORTED_FAULTS, self::NAMED_IN_LOG),
                ]);
            }
        }

        if ($first !== null && $failed !== []) {
            throw new SitesFailed($failed, $done, $first);
        }

        return $done;
    }

    /**
     * One turn of one site in a sweep: its fault, else whether $kept wants another turn for it. Throws
     * a fault that ends the sweep. No transaction is open afterwards.
     *
     * @template TReturn
     *
     * @param  Closure(int):TReturn  $callback
     * @param  (Closure(TReturn, int):mixed)|null  $kept
     * @param  (Closure(Throwable, int):bool)|null  $putOff
     */
    private function visit(int $siteId, Closure $callback, ?Closure $kept, ?Closure $putOff): SiteWorkFailed|bool
    {
        $connection = $this->db->connection();
        /** @var ArrayObject<int, TReturn> $committed the work's result, once its transaction has committed */
        $committed = new ArrayObject;
        /** @var ArrayObject<int, TReturn> $held the same, before that */
        $held = new ArrayObject;
        /** @var ArrayObject<int, WeakReference<object>|null> $sessions the database session the work began on */
        $sessions = new ArrayObject;
        $fault = null;

        try {
            $this->enter($siteId, function () use ($connection, $siteId, $callback, $committed, $held, $sessions): void {
                $session = $this->session($connection);
                $sessions[] = $session;
                $level = $connection->transactionLevel();

                // In a savepoint of its own, before the work: Laravel runs the after-commit callbacks of
                // the savepoints first, in the order they ended, and the outer transaction's last. So this
                // one comes before any of the work's, and a fault in one of those does not hide that the
                // work was kept.
                $connection->transaction(static function () use ($connection, $held, $committed): void {
                    $connection->afterCommit(static function () use ($held, $committed): void {
                        foreach ($held as $result) {
                            $committed[] = $result;
                        }
                    });
                });

                $result = $callback($siteId);

                // Laravel answers a loss with a new session, outside any transaction: what the work did
                // after it caught that is not this site's transaction any more
                if ($this->session($connection) !== $session) {
                    throw new LostConnectionException('The database connection was lost and the work went on.');
                }
                if ($connection->transactionLevel() !== $level) {
                    throw new LogicException('The work left a transaction open, or ended the one it was given.');
                }

                $held[] = $result;
            });
        } catch (Throwable $fault) {
            // a fault before the work began leaves the site set
            $this->current->clear();
        }

        if ($connection->transactionLevel() > 0) {
            $fault ??= new LogicException('A step after the commit left a transaction open.');

            try {
                $connection->rollBack(0);
            } catch (Throwable) {
                // still open, or the connection gone with it: both stop the sweep below
            }
        }

        // a listener that faults just before a COMMIT, seen by nobody when the step caught it: Laravel
        // counts the transaction as ended and sends no ROLLBACK, so the database itself is asked
        $open = false;
        $left = $this->uncounted($connection);
        if ($left !== null) {
            $fault ??= new LogicException('A step after the commit left a transaction open.');

            try {
                $open = ! $left->rollBack();
            } catch (PDOException) {
                $open = true;
            }
        }

        if ($fault !== null) {
            for ($cause = $fault; $cause !== null; $cause = $cause->getPrevious()) {
                if ($cause instanceof TenantContextMismatch) {
                    throw $cause;
                }
            }

            // the next site would run inside a transaction that is still open
            if ($open || $connection->transactionLevel() > 0 || $this->connectionLost($connection, $sessions[0] ?? null, $fault)) {
                throw new SiteWorkFailed($siteId, $fault);
            }
        }

        if (count($committed) === 0) {
            if ($fault !== null && $putOff !== null && $putOff($fault, $siteId)) {
                return false;
            }

            return new SiteWorkFailed($siteId, $fault);
        }

        $again = false;
        if ($kept !== null) {
            foreach ($committed as $result) {
                $again = $kept($result, $siteId) === true;
            }
        }

        return $fault === null ? $again : new SiteWorkFailed($siteId, $fault);
    }

    /**
     * The database session in use, to compare with a later one; null when the connection cannot tell.
     *
     * @return WeakReference<object>|null
     */
    private function session(Connection $connection): ?WeakReference
    {
        return $connection instanceof TrackedPostgresConnection ? $connection->session() : null;
    }

    /** The handle that still holds a transaction though Laravel counts none, or null. */
    private function uncounted(Connection $connection): ?PDO
    {
        $pdo = $connection->getRawPdo();

        return $connection->transactionLevel() === 0 && $pdo instanceof PDO && $pdo->inTransaction() ? $pdo : null;
    }

    /**
     * Whether the connection was lost, asked after a turn that faulted, its transaction ended. Laravel
     * opens a new session by itself once it finds the old one gone, for this very question too, so only
     * an answer from the session the work began on counts. A fault before the work has no session to
     * compare: then the fault's own word is taken.
     *
     * @param  WeakReference<object>|null  $session  the one the work began on
     */
    private function connectionLost(Connection $connection, ?WeakReference $session, Throwable $fault): bool
    {
        if ($session === null) {
            return LostConnection::is($fault);
        }
        if ($this->session($connection) !== $session) {
            return true;
        }
        if (! LostConnection::is($fault)) {
            return false;
        }

        try {
            $connection->select('select 1');
        } catch (QueryException) {
            return true;
        }

        return $this->session($connection) !== $session;
    }

    /**
     * Assert the DB actually sees the site we resolved (turns a silent cross-tenant
     * bug into a loud failure). strict = always; sample = 1/N; off = skip.
     */
    private function assertContext(int $siteId): void
    {
        $mode = config('tenancy.assert', 'strict');

        if ($mode === 'off') {
            return;
        }

        if ($mode === 'sample') {
            $rateConfig = config('tenancy.sample_rate', 100);
            $rate = is_numeric($rateConfig) ? (int) $rateConfig : 100;
            if ($rate > 1 && mt_rand(1, $rate) !== 1) {
                return;
            }
        }

        $guc = $this->db->connection()->scalar("select current_setting('app.current_site_id', true)");

        if ($guc !== (string) $siteId) {
            $shown = is_scalar($guc) ? (string) $guc : 'null';

            throw new TenantContextMismatch($shown, $siteId);
        }
    }
}
