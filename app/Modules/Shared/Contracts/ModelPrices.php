<?php

declare(strict_types=1);

namespace App\Modules\Shared\Contracts;

use App\Modules\Shared\Ai\ModelPrice;
use Carbon\CarbonInterface;

/**
 * The platform's catalog of the AI models and their dated list prices, asked by Shared\Ai\AiGateway for the cost of
 * a call and for the channel it went through. Admin binds the platform console's tables; with nothing bound, or no
 * price, the gateway uses the server configuration (`bs-ai.prices`), and names no channel.
 */
interface ModelPrices
{
    /**
     * The price in force at $at of $model called through $provider (a name of `ai.providers`), or null when it is
     * not known for certain. Never throws and leaves an open database transaction usable: a price that cannot be
     * read is reported and answered with null, for a cost must not undo the call it belongs to.
     */
    public function inForce(string $provider, string $model, CarbonInterface $at): ?ModelPrice;

    /**
     * The one catalog channel of $model through $provider (a name of `ai.providers`), or null when there is none,
     * or more than one: a call does not say which was its own. $owner: the entered provider the call's stored key
     * belongs to (null: no stored key); a channel of another one is not the call's. Never throws, as inForce().
     */
    public function channel(string $provider, string $model, ?int $owner): ?int;
}
