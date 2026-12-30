<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai;

/** A stored key and the address it was stored for (null: the provider's own), for one call. */
final readonly class AiStoredKey
{
    public function __construct(public AiKeySecret $secret, public ?string $baseUrl = null) {}
}
