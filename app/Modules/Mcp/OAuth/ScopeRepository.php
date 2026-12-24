<?php

declare(strict_types=1);

namespace App\Modules\Mcp\OAuth;

use App\Modules\Mcp\Actions\CheckConnection;
use App\Modules\Mcp\Models\McpGrant;
use App\Modules\Shared\Support\Cast;
use Laravel\Passport\Bridge\Scope;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Repositories\ScopeRepositoryInterface;

/**
 * The scopes of a connection (McpGrant::SCOPES, never Passport's list). The library asks here before it makes
 * any token, inside the context of the website the request names: without a live connection there, no token.
 */
final readonly class ScopeRepository implements ScopeRepositoryInterface
{
    public function __construct(private CheckConnection $connections) {}

    #[\Override]
    public function getScopeEntityByIdentifier(string $identifier): ?ScopeEntityInterface
    {
        return in_array($identifier, McpGrant::SCOPES, true) ? new Scope($identifier) : null;
    }

    /**
     * What was asked for and is still allowed.
     *
     * @param  array<array-key, ScopeEntityInterface>  $scopes
     * @return list<ScopeEntityInterface>
     *
     * @throws OAuthServerException
     */
    #[\Override]
    public function finalizeScopes(array $scopes, string $grantType, ClientEntityInterface $clientEntity, ?string $userIdentifier = null, ?string $authCodeId = null): array
    {
        $connection = $this->connections->live($clientEntity->getIdentifier(), Cast::int($userIdentifier));
        $kept = array_values(array_filter($scopes, static fn (ScopeEntityInterface $scope): bool => $connection !== null && in_array($scope->getIdentifier(), $connection->scopes, true)));

        return $kept !== [] ? $kept : throw OAuthServerException::invalidGrant();
    }
}
