<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Services;

use Illuminate\Database\DatabaseManager;

/**
 * Holds back the running-total changes (SiteCounters) made inside a transaction and writes them when
 * the outermost transaction commits, as its last writes: TenancyServiceProvider calls committing() on
 * the connection's `committing` event, which fires before the database commit, in the same
 * transaction. So the website's counter rows are taken only for the moment of the commit, after every
 * other row the work locked (taxonomies, translations…): a save never holds them while it does the
 * rest of its work, two writers take them in the same order, and a model observer may record a
 * change, since nothing is written in the middle of the work.
 *
 * The changes follow the default connection's transactions, by level:
 *  - a change is recorded at the current level, under the website it belongs to (site id → subject →
 *    metric), never under whichever website happens to be entered when it is written;
 *  - a savepoint released hands its changes to the level below; one rolled back drops them, so a row
 *    of a bulk action that failed and was caught adds nothing;
 *  - at the commit every website's changes are written in one SiteCounters::addAtCommit call each,
 *    which checks that the transaction's tenant context is that website. If it throws, the provider
 *    rolls the whole transaction back: the work is never committed without its totals;
 *  - outside any transaction a change is written at once, in a transaction of its own.
 *
 * A write that skips the model events (a bulk query) records its own change; the nightly
 * `counters:reconcile` corrects one that is missed.
 *
 * Holds the changes of one request or job: bound scoped, so nothing outlives an Octane operation.
 */
final class SiteCounterBatch
{
    /** @var array<int, array<int, array<int, array<string, int>>>> transaction level → site id → subject → metric → change */
    private array $pending = [];

    public function __construct(
        private readonly SiteCounters $counters,
        private readonly DatabaseManager $db,
    ) {}

    /**
     * Add these changes to website $siteId's totals when the transaction commits (at once outside one).
     *
     * @param  array<string, int>  $deltas  metric => change
     */
    public function add(int $siteId, array $deltas, int $subject = 0): void
    {
        $deltas = array_filter($deltas, static fn (int $delta): bool => $delta !== 0);
        if ($deltas === []) {
            return;
        }

        $connection = $this->db->connection();
        $level = $connection->transactionLevel();
        if ($level === 0) {
            $connection->transaction(fn () => $this->counters->addAtCommit($siteId, [$subject => $deltas]));

            return;
        }

        foreach ($deltas as $metric => $delta) {
            $this->pending[$level][$siteId][$subject][$metric] = ($this->pending[$level][$siteId][$subject][$metric] ?? 0) + $delta;
        }
    }

    public function hasPending(): bool
    {
        return $this->pending !== [];
    }

    /**
     * A transaction began at $level: anything still held at that level or above belongs to one that
     * ended without telling (a savepoint Laravel rolled back on a deadlock fires no event), so it goes.
     */
    public function began(int $level): void
    {
        $this->dropFrom($level);
    }

    /** A savepoint was released, leaving $level: its changes now belong to $level. */
    public function committed(int $level): void
    {
        if ($level >= 1 && isset($this->pending[$level + 1])) {
            $this->pending[$level] = self::merge($this->pending[$level] ?? [], $this->pending[$level + 1]);
        }
        $this->dropFrom($level + 1);
    }

    /** The transaction was rolled back to $level: what the levels above it held goes with them. */
    public function rolledBack(int $level): void
    {
        $this->dropFrom($level + 1);
    }

    /**
     * The outermost transaction is about to commit: write what it holds, website by website. Every
     * savepoint has ended by then, so anything above level 1 is left over from one that rolled back.
     */
    public function committing(): void
    {
        $changes = $this->pending[1] ?? [];
        $this->pending = [];
        ksort($changes);
        foreach ($changes as $siteId => $bySubject) {
            $this->counters->addAtCommit($siteId, $bySubject);
        }
    }

    private function dropFrom(int $level): void
    {
        foreach (array_keys($this->pending) as $held) {
            if ($held >= $level) {
                unset($this->pending[$held]);
            }
        }
    }

    /**
     * @param  array<int, array<int, array<string, int>>>  $into
     * @param  array<int, array<int, array<string, int>>>  $from
     * @return array<int, array<int, array<string, int>>>
     */
    private static function merge(array $into, array $from): array
    {
        foreach ($from as $siteId => $bySubject) {
            foreach ($bySubject as $subject => $deltas) {
                foreach ($deltas as $metric => $delta) {
                    $into[$siteId][$subject][$metric] = ($into[$siteId][$subject][$metric] ?? 0) + $delta;
                }
            }
        }

        return $into;
    }
}
