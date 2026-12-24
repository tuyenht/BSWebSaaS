<?php

declare(strict_types=1);

namespace App\Modules\Mcp\OAuth;

use Laravel\Passport\Bridge\AccessTokenRepository as PassportAccessTokenRepository;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use LogicException;

/** Access tokens, whose text does not name the person (AccessToken). */
final class AccessTokenRepository extends PassportAccessTokenRepository
{
    #[\Override]
    public function getNewToken(ClientEntityInterface $clientEntity, array $scopes, ?string $userIdentifier = null): AccessTokenEntityInterface
    {
        if ($userIdentifier === null || $userIdentifier === '') {
            throw new LogicException('Every token stands for a person.');
        }

        $token = new AccessToken;
        $token->setClient($clientEntity);
        $token->setUserIdentifier($userIdentifier);
        foreach ($scopes as $scope) {
            $token->addScope($scope);
        }

        return $token;
    }
}
