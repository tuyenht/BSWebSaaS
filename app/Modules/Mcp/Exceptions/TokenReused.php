<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Exceptions;

use RuntimeException;

/**
 * An authentic one-time code or refresh token that was used before. Thrown out of the exchange's
 * transaction, so what follows (ending the application's tokens) runs in one of its own.
 */
final class TokenReused extends RuntimeException
{
    /**
     * @param  bool  $justRenewed  its first use was moments ago: two windows of one application renewed together
     * @param  int|null  $issuedAt  when a refresh token was given out, a Unix time; null for a code
     */
    public function __construct(public readonly string $clientId, public readonly bool $justRenewed = false, public readonly ?int $issuedAt = null)
    {
        parent::__construct('A code or refresh token was used again.');
    }
}
