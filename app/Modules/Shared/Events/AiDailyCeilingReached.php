<?php

declare(strict_types=1);

namespace App\Modules\Shared\Events;

/**
 * What an AI provider cost today came near its daily ceiling (`near`, 80%) or reached it (`reached`: no new AI call
 * uses the provider until the UTC day ends), each at most once per provider, UTC day and ceiling, after the commit of the
 * cost, or of the request that found the provider stopped. Lives in Shared so the module that tells the operator (Monitoring) needs no part of the Admin module
 * that adds up the cost.
 */
final readonly class AiDailyCeilingReached
{
    /**
     * @param  'near'|'reached'  $threshold
     * @param  string  $provider  its name on the console
     * @param  string  $day  the UTC day, Y-m-d
     */
    public function __construct(
        public string $threshold,
        public string $provider,
        public string $day,
        public int $spentMicroUsd,
        public int $ceilingMicroUsd,
    ) {}
}
