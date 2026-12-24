<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Context;

use App\Modules\Tenancy\Database\CountsFailedStatements;
use App\Modules\Tenancy\Database\LostConnection;
use ArrayObject;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\LazyCollection;
use LogicException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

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
     * inside a transaction. Returns how many sites were done.
     *
     * A fault in one site's work rolls that site back, is reported once with the site id
     * (SiteWorkFailed), and the sweep goes on; after the last site it throws SitesFailed. Work the
     * database undid because it swallowed a failed statement counts as a fault too. Only the first
     * REPORTED_FAULTS sites are reported one by one, the rest in one log line. Two faults stop the
     * sweep at once: the isolation assertion and a lost database connection.
     *
     * Count what was done in $kept, not in $callback: it runs only once the site's work is committed.
     *
     * @template TReturn
     *
     * @param  Closure(int):TReturn  $callback  receives the site id
     * @param  (Closure(TReturn, int):mixed)|null  $kept  receives $callback's result and the site id
     * @param  iterable<int>|null  $siteIds  the sites to visit; null for every one (siteIds())
     *
     * @throws SitesFailed
     */
    public function eachSite(Closure $callback, int $chunk = 200, ?Closure $kept = null, ?iterable $siteIds = null): int
    {
        if ($this->db->connection()->transactionLevel() > 0) {
            throw new LogicException('A sweep gives each website a transaction of its own: call it outside any transaction.');
        }

        $done = 0;
        $failed = [];
        $first = null;

        try {
            foreach ($siteIds ?? $this->siteIds($chunk) as $siteId) {
                $fault = $this->visit($siteId, $callback, $kept);
                if ($fault === null) {
                    $done++;

                    continue;
                }

                $first ??= $fault;
                $failed[] = $siteId;
                if (count($failed) <= self::REPORTED_FAULTS) {
                    report($fault);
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
     * One site of a sweep: null when its work was kept, else its fault; throws a fault that ends the
     * sweep.
     *
     * @template TReturn
     *
     * @param  Closure(int):TReturn  $callback
     * @param  (Closure(TReturn, int):mixed)|null  $kept
     */
    private function visit(int $siteId, Closure $callback, ?Closure $kept): ?SiteWorkFailed
    {
        /** @var ArrayObject<int, TReturn> $committed the work's result, once its transaction has committed */
        $committed = new ArrayObject;
        /** @var ArrayObject<int, TReturn> $held the same, before that */
        $held = new ArrayObject;
        $fault = null;

        try {
            $this->enter($siteId, function () use ($siteId, $callback, $committed, $held): void {
                // registered before the work's own after-commit callbacks, so a fault in one of those
                // does not hide that the work was kept
                $this->db->connection()->afterCommit(static function () use ($held, $committed): void {
                    foreach ($held as $result) {
                        $committed[] = $result;
                    }
                });

                $held[] = $callback($siteId);
            });
        } catch (Throwable $e) {
            // a fault before the work began leaves the site set
            $this->current->clear();

            for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
                if ($cause instanceof TenantContextMismatch) {
                    throw $cause;
                }
            }

            $fault = new SiteWorkFailed($siteId, $e);
            if (LostConnection::is($e)) {
                throw $fault;
            }
        }

        if (count($committed) === 0) {
            return $fault ?? new SiteWorkFailed($siteId);
        }

        if ($kept !== null) {
            foreach ($committed as $result) {
                $kept($result, $siteId);
            }
        }

        return $fault;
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
