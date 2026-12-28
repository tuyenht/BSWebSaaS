<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use Carbon\CarbonInterface;

/** A website's newest pause on record (PauseReason): when, and after how many days without a visit (null: paused for another reason). */
final readonly class PauseRecord
{
    public function __construct(public CarbonInterface $at, public ?int $idleDays) {}
}
