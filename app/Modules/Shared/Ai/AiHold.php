<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai;

/**
 * One running part's hold on its job's book (Shared\Contracts\AiUsageBook): `ulid` names it (also the
 * request of its attempts), `units` held against the subscription's `limit` for the quota `period`
 * (Y-m-d, the month's first day), for at most `seconds` from when it is taken, by website `siteId`
 * (so the hold can be let go after the request's tenant context ended, e.g. after a rollback). `userId` is
 * the person the part runs for when no one is signed in (a queued job). A hold of 0 units is a part that
 * costs the customer nothing: no row stands behind it, and its attempt is recorded all the same.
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
        public ?int $siteId = null,
        public ?int $userId = null,
    ) {}

    /** The book the units are counted in: words or images. */
    public function book(): string
    {
        return $this->task->book();
    }
}
