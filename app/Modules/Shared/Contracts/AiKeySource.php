<?php

declare(strict_types=1);

namespace App\Modules\Shared\Contracts;

use App\Modules\Shared\Ai\AiKeyUnavailable;
use App\Modules\Shared\Ai\AiStoredKey;

/**
 * Where the key of an AI call comes from. $provider is a name of `ai.providers` (what `bs-ai.<job>.provider`
 * holds). Shared's own answer is the server configuration (Shared\Ai\ConfiguredAiKeys); Admin binds the
 * keys stored on the platform console over it.
 */
interface AiKeySource
{
    /** Whether calls to $provider may be made. Asked on many pages: may be some seconds old, never holds a key. */
    public function mayCall(string $provider): bool;

    /**
     * The key for ONE call made now, to be dropped with it; null: call with the server configuration.
     *
     * @throws AiKeyUnavailable no call may be made to $provider
     */
    public function keyFor(string $provider): ?AiStoredKey;

    /**
     * Whether keyFor() last answered this request or job with AiKeyUnavailable: no call was made, so its
     * failure says nothing of the AI and does not count toward a website's pause (AiGateway::failed()).
     */
    public function refused(string $provider): bool;
}
