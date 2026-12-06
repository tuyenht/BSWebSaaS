<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai;

/**
 * One running part's hold on its job's book (Shared\Contracts\AiUsageBook): `ulid` names it (also the
 * request of its attempts), `units` held against the subscription's `limit` for the quota `period`
 * (Y-m-d, the month's first day), for at most `seconds` from when it is taken.
 */
final readonly class AiHold
{
    public function __construct(
        public string $ulid,
        public AiTask $task,
        public int $units,
        public int $limit,
        public string $period,
        public int $seconds,
    ) {}

    /** The book the units are counted in: words or images. */
    public function book(): string
    {
        return $this->task->book();
    }
}
