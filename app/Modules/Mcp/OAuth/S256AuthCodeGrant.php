<?php

declare(strict_types=1);

namespace App\Modules\Mcp\OAuth;

use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Grant\AuthCodeGrant;
use League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface;
use League\OAuth2\Server\ResponseTypes\ResponseTypeInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * One-time codes only for an application that proves, with S256, that it is the one that asked. The library
 * also takes "plain", where the proof is readable in the address, and takes it when no method is named. The
 * consent screen reads and checks the request itself, so the library's own reading of it is closed.
 */
final class S256AuthCodeGrant extends AuthCodeGrant
{
    #[\Override]
    public function canRespondToAuthorizationRequest(ServerRequestInterface $request): bool
    {
        return false;
    }

    #[\Override]
    public function completeAuthorizationRequest(AuthorizationRequestInterface $authorizationRequest): ResponseTypeInterface
    {
        if ($authorizationRequest->getCodeChallengeMethod() !== 'S256' || (string) $authorizationRequest->getCodeChallenge() === '') {
            throw OAuthServerException::invalidRequest('code_challenge_method', 'Only S256 is accepted.');
        }

        return parent::completeAuthorizationRequest($authorizationRequest);
    }
}
