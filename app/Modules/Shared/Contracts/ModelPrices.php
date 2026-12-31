<?php

declare(strict_types=1);

namespace App\Modules\Shared\Contracts;

use App\Modules\Shared\Ai\ModelPrice;
use Carbon\CarbonInterface;

/**
 * The dated list prices of the AI models, asked by Shared\Ai\AiGateway for the cost of a call. Admin binds the
 * platform console's price table; with nothing bound, or no answer, the gateway uses the server configuration
 * (`bs-ai.prices`).
 */
interface ModelPrices
{
    /**
     * The price in force at $at of $model called through $provider (a name of `ai.providers`), or null when it is
     * not known for certain. Never throws and leaves an open database transaction usable: a price that cannot be
     * read is reported and answered with null, for a cost must not undo the call it belongs to.
     */
    public function inForce(string $provider, string $model, CarbonInterface $at): ?ModelPrice;
}
