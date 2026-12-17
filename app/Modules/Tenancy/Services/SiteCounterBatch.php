<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Services;

use Closure;
use Throwable;

/**
 * Holds back the running-total changes (SiteCounters) of a bulk action until it is done, then writes
 * ONE change per total: a bulk action that moves many rows takes the website's counter rows once, at
 * its end, instead of with its first row, so a save running beside it never waits behind the whole
 * action for them (SiteCounters::LOCK_WAIT), and every total is still written in the action's
 * transaction. Outside a batch a change is written at once.
 *
 * A nested batch around each row of a bulk action drops that row's changes when it throws (its
 * savepoint rolled back) and hands them to the enclosing batch otherwise, as CategoryItemCounts does.
 *
 * Holds the open batches of one request or job: bound scoped, so nothing outlives an Octane operation.
 */
final class SiteCounterBatch
{
    /** @var list<array<int, array<string, int>>> the open batches, innermost last: subject → metric → change */
    private array $open = [];

    public function __construct(private readonly SiteCounters $counters) {}

    /**
     * Add these changes to the current website's totals: now, or at the end of the open batch.
     *
     * @param  array<string, int>  $deltas  metric => change
     */
    public function add(array $deltas, int $subject = 0): void
    {
        $deltas = array_filter($deltas, static fn (int $delta): bool => $delta !== 0);
        if ($deltas === []) {
            return;
        }

        $top = array_key_last($this->open);
        if ($top !== null) {
            foreach ($deltas as $metric => $delta) {
                $this->open[$top][$subject][$metric] = ($this->open[$top][$subject][$metric] ?? 0) + $delta;
            }

            return;
        }

        $this->counters->addMany($deltas, $subject);
    }

    /**
     * Run $work, holding back every change it makes until it is done; then they are written (one
     * change per total, subjects in order) or handed to the enclosing batch. If $work throws, its
     * changes are dropped with it.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $work
     * @return TResult
     */
    public function batch(Closure $work): mixed
    {
        $this->open[] = [];
        try {
            $result = $work();
        } catch (Throwable $e) {
            array_pop($this->open);

            throw $e;
        }

        $changes = array_pop($this->open) ?? [];
        ksort($changes);
        foreach ($changes as $subject => $deltas) {
            $this->add($deltas, $subject);
        }

        return $result;
    }
}
