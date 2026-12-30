<?php

declare(strict_types=1);

namespace App\Modules\Monitoring\Support;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\EventMutex;
use Throwable;

/**
 * The overlap lock of a scheduled task that must run even while the lock cannot be written (a full
 * cache server refuses the write): no lock is then taken and the task runs. A lock another run
 * holds is still honoured.
 */
final readonly class LockOptionalEventMutex implements EventMutex
{
    public function __construct(private EventMutex $mutex) {}

    /** @param  Event  $event */
    #[\Override]
    public function create($event): bool
    {
        try {
            // refused and yet nobody holds it: the write itself was turned down
            return $this->mutex->create($event) || ! $this->mutex->exists($event);
        } catch (Throwable) {
            return true;
        }
    }

    /** @param  Event  $event */
    #[\Override]
    public function exists($event): bool
    {
        return $this->mutex->exists($event);
    }

    /** @param  Event  $event */
    #[\Override]
    public function forget($event): void
    {
        $this->mutex->forget($event);
    }
}
