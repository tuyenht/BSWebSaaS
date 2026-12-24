<?php

declare(strict_types=1);

namespace App\Modules\Mcp\OAuth;

use App\Modules\Shared\Support\Cast;
use GuzzleHttp\Psr7\ServerRequest;
use Illuminate\Contracts\Container\Container;
use Laravel\Passport\Passport;
use Laravel\Passport\Token;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\ResourceServer;

/** Finds the access token a call carries: its text says which one, its row says whose. */
final readonly class IssuedTokens
{
    /** The reader is made only when used: building it reads the public key. */
    public function __construct(private Container $container) {}

    /**
     * The token's row, or null unless we signed it, it has not ended or been ended, and its application was not
     * stopped. A text that is no signed token is refused before anything is asked of the database.
     */
    public function find(?string $text): ?Token
    {
        if ($text === null || preg_match('/\A[\w-]+\.[\w-]+\.[\w-]+\z/', $text) !== 1) {
            return null;
        }

        try {
            $read = $this->container->make(ResourceServer::class)
                ->validateAuthenticatedRequest(new ServerRequest('POST', '/', ['Authorization' => 'Bearer '.$text]));
        } catch (OAuthServerException) {
            return null;
        }

        return Passport::token()->newQuery()
            ->whereKey(Cast::string($read->getAttribute('oauth_access_token_id')))
            ->whereIn('client_id', Passport::client()->newQuery()->select('id')->where('revoked', false))
            ->first(['id', 'client_id', 'user_id', 'scopes']);
    }
}
