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
     * read is reported and answered with null, for a cost must not undo the call it belongs to. The channels the call
     * can have gone through must agree. $among: those (candidates()), none of them: no price; null: every channel.
     *
     * @param  list<int>|null  $among
     */
    public function inForce(string $provider, string $model, CarbonInterface $at, ?array $among = null): ?ModelPrice;

    /**
     * The catalog channels a call of $model through $provider can have gone through: those of $owner, as for
     * channel(), or, with the server configuration's key, those of every provider without an address of its own.
     * Never throws, as inForce().
     *
     * @return list<int>
     */
    public function candidates(string $provider, string $model, ?int $owner): array;

    /**
     * The one catalog channel that a call of $model through $provider (a name of `ai.providers`) can have gone through,
     * or null when there is none, or more than one. $owner: the entered provider the call's stored key belongs to;
     * only a channel of that one is the call's. Null: the server configuration's key, which says of no entered
     * provider that it is its own, so there is a channel only while no more than one is entered, and that one has no
     * address of its own: the server's key goes to the server configuration's. Never throws, as inForce().
     */
    public function channel(string $provider, string $model, ?int $owner): ?int;
}
