<?php

declare(strict_types=1);

namespace App\Modules\Shared\Contracts;

/**
 * A CounterReconciler whose metrics are kept per subject instead of for the whole website: a
 * day-bucketed total (subject = the day number), of which only a recent window is kept.
 * `counters:reconcile` recounts each of subjects() (count() and recount() are given the subject) and
 * then removes the rows of metrics() whose subject is below the lowest of them: a bucket that left
 * the window is no longer read, so it is no longer kept.
 */
interface SubjectCounterReconciler extends CounterReconciler
{
    /**
     * The subjects recounted now, read inside the current website's tenant context (its time zone
     * decides which days are recent). Never empty.
     *
     * @return non-empty-list<int>
     */
    public function subjects(): array;
}
