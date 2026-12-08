<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

/**
 * What AiUsageLedger::settle() did: `settled`; `clamped` when a charge without a hold was cut to what
 * the limit left (recorded with its full cost); or `duplicate` when the attempt was settled before
 * (nothing changed); and the subscription's month of the attempt's book after it: used and held.
 */
final readonly class AiSettlement
{
    public function __construct(
        public string $outcome,
        public int $used,
        public int $held,
    ) {}

    public function isDuplicate(): bool
    {
        return $this->outcome === 'duplicate';
    }

    /** A charge without a hold that would have passed the limit: charged only what was left, flagged over_limit. */
    public function isClamped(): bool
    {
        return $this->outcome === 'clamped';
    }
}
