<?php

declare(strict_types=1);

namespace App\Modules\Mcp\OAuth;

use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\ResponseTypes\BearerTokenResponse;

/** Also says which scopes the token has: they may be fewer than asked for (RFC 6749 §5.1). */
final class TokenResponse extends BearerTokenResponse
{
    /** @return array{scope: string} */
    #[\Override]
    protected function getExtraParams(AccessTokenEntityInterface $accessToken): array
    {
        return ['scope' => implode(' ', array_map(static fn (ScopeEntityInterface $scope): string => $scope->getIdentifier(), $accessToken->getScopes()))];
    }
}
