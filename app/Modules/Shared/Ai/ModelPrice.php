<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai;

/**
 * A text model's list price, each in whole micro-USD per million tokens. A prompt cache price of null is not
 * known: AiGateway decides what stands in for it.
 */
final readonly class ModelPrice
{
    public function __construct(public int $input, public int $output, public ?int $cacheWrite = null, public ?int $cacheRead = null) {}

    public function equals(self $other): bool
    {
        return $this->input === $other->input && $this->output === $other->output
            && $this->cacheWrite === $other->cacheWrite && $this->cacheRead === $other->cacheRead;
    }
}
