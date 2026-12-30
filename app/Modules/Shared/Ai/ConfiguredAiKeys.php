<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai;

use App\Modules\Shared\Contracts\AiKeySource;
use App\Modules\Shared\Support\Cast;

/** The key of the server configuration (`ai.providers.<provider>.key`), and nothing else. */
final readonly class ConfiguredAiKeys implements AiKeySource
{
    public function mayCall(string $provider): bool
    {
        return trim(Cast::string(config("ai.providers.{$provider}.key"))) !== '';
    }

    public function keyFor(string $provider): ?AiStoredKey
    {
        return null;
    }

    public function refused(string $provider): bool
    {
        return false;
    }
}
