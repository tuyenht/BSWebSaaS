<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

/**
 * What AiUsageLedger::settle() did: `settled`, or `duplicate` when the attempt was settled before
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
}
