<?php

declare(strict_types=1);

namespace App\Modules\Mcp\OAuth;

use App\Modules\Mcp\Actions\EndTokens;
use App\Modules\Mcp\Models\McpGrant;
use DateInterval;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Grant\AuthCodeGrant;
use League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface;
use League\OAuth2\Server\ResponseTypes\ResponseTypeInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * One-time codes only for an application that proves, with S256, that it is the one that asked. The library
 * also takes "plain", where the proof is readable in the address, and takes it when no method is named. The
 * consent screen reads and checks the request itself, so the library's own reading of it is closed.
 * A code stands for a new consent: what the application held before ends when the code is traded, and the time
 * is kept, so that a refresh token from before is known as one later on (ExchangeToken).
 */
final class S256AuthCodeGrant extends AuthCodeGrant
{
    public function __construct(AuthCodeRepository $codes, RefreshTokenRepository $renewals, DateInterval $codeLife, private readonly EndTokens $older)
    {
        parent::__construct($codes, $renewals, $codeLife);
    }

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

    /** Reached once the code, its proof and the connection are checked, with the application's row held. */
    #[\Override]
    protected function issueAccessToken(DateInterval $accessTokenTTL, ClientEntityInterface $client, ?string $userIdentifier, array $scopes = []): AccessTokenEntityInterface
    {
        $this->older->of([$client->getIdentifier()]);
        McpGrant::query()->where('oauth_client_id', $client->getIdentifier())->update(['code_traded_at' => now()]);

        return parent::issueAccessToken($accessTokenTTL, $client, $userIdentifier, $scopes);
    }
}
