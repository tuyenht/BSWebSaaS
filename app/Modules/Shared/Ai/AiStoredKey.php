<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai;

/**
 * A stored key and the address it was stored for (null: the provider's own), for one call. $keyId and
 * $providerId are its own number and that of the provider it was stored under: the AI ledger names a call by them.
 */
final readonly class AiStoredKey
{
    public function __construct(
        public AiKeySecret $secret,
        public int $keyId,
        public int $providerId,
        public ?string $baseUrl = null,
    ) {}
}
