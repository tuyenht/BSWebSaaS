<?php

declare(strict_types=1);

namespace App\Modules\Mcp\OAuth;

use App\Modules\Mcp\Exceptions\TokenReused;
use App\Modules\Shared\Support\Cast;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Grant\RefreshTokenGrant;
use LogicException;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Renews a connection: each refresh token works once and is replaced by a new one. Reads the token itself,
 * because the library trusts whatever it can decrypt, and a one-time code sent in the token's place decrypts too.
 */
final class RotatingRefreshTokenGrant extends RefreshTokenGrant
{
    public function __construct(private readonly RefreshTokenRepository $tokens)
    {
        parent::__construct($tokens);
    }

    /**
     * @return array{client_id: string, refresh_token_id: string, access_token_id: string, scopes: list<string>, user_id: string, expire_time: int}
     *
     * @throws OAuthServerException
     * @throws TokenReused
     */
    #[\Override]
    protected function validateOldRefreshToken(ServerRequestInterface $request, string $clientId): array
    {
        try {
            $sent = json_decode($this->decrypt((string) $this->getRequestParameter('refresh_token', $request)), true);
        } catch (LogicException) {
            throw OAuthServerException::invalidRefreshToken();
        }

        $tokenId = is_array($sent) ? Cast::string($sent['refresh_token_id'] ?? null) : '';
        if (! is_array($sent) || $tokenId === '' || Cast::string($sent['client_id'] ?? null) !== $clientId || Cast::int($sent['expire_time'] ?? 0) < time()) {
            throw OAuthServerException::invalidRefreshToken();
        }
        if ($this->tokens->isRefreshTokenRevoked($tokenId)) {
            throw new TokenReused($clientId, $this->tokens->justRenewed($tokenId));
        }

        return [
            'client_id' => $clientId,
            'refresh_token_id' => $tokenId,
            'access_token_id' => Cast::string($sent['access_token_id'] ?? null),
            'scopes' => Cast::strings($sent['scopes'] ?? null),
            'user_id' => Cast::string($sent['user_id'] ?? null),
            'expire_time' => Cast::int($sent['expire_time'] ?? 0),
        ];
    }
}
