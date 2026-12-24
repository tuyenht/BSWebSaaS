<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Actions;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Mcp\Exceptions\OAuthRefusal;
use App\Modules\Mcp\Exceptions\TokenReused;
use App\Modules\Mcp\Models\McpGrant;
use App\Modules\Mcp\Support\ResourceAddress;
use App\Modules\Tenancy\Context\SiteDirectory;
use App\Modules\Tenancy\Context\Tenancy;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use Illuminate\Contracts\Container\Container;
use Laravel\Passport\Passport;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\Exception\OAuthServerException;
use Psr\Http\Message\ResponseInterface;

/**
 * An application trades its one-time code, or its refresh token, for an access token. The whole exchange is
 * one transaction in the context of the website the request names (`resource`), and gives a token only while
 * the connection is live there. A code or refresh token that comes back a second time may be in somebody
 * else's hands: the application's tokens end, and the person has to allow it again.
 */
final readonly class ExchangeToken
{
    /** What each kind of request has to carry. */
    private const array REQUIRED = [
        'authorization_code' => ['client_id', 'code', 'redirect_uri', 'code_verifier'],
        'refresh_token' => ['client_id', 'refresh_token'],
    ];

    /** Holds no connection: a website that does not exist is answered like one that has none of this application. */
    private const int NO_WEBSITE = 0;

    /** The server is made only when used: building it reads the signing key. */
    public function __construct(private Tenancy $tenancy, private SiteDirectory $sites, private Container $container) {}

    /**
     * @param  array<string, string>  $given
     *
     * @throws OAuthRefusal
     */
    public function handle(array $given): ResponseInterface
    {
        $this->checkWhole($given);
        $ulid = ResourceAddress::ulidIn($given['resource'] ?? null)
            ?? throw new OAuthRefusal('invalid_target', 'The resource must be the address of the website this application connects to.');
        $site = $this->sites->connectable($ulid);
        $siteId = $site === null ? self::NO_WEBSITE : $site['id'];

        $request = (new ServerRequest('POST', ResourceAddress::server().'/mcp/oauth/token'))->withParsedBody($given);
        try {
            return $this->tenancy->enter($siteId, fn (): ResponseInterface => $this->container->make(AuthorizationServer::class)
                ->respondToAccessTokenRequest($request, new Response));
        } catch (TokenReused $reused) {
            if (! $reused->justRenewed) {
                $this->tenancy->enter($siteId, fn () => $this->endTokens($siteId, $reused->clientId));
            }

            throw $this->refusal('invalid_grant');
        } catch (OAuthServerException $refused) {
            throw $this->refusal($refused->getErrorType(), $refused);
        }
    }

    /**
     * @param  array<string, string>  $given
     *
     * @throws OAuthRefusal
     */
    private function checkWhole(array $given): void
    {
        $required = self::REQUIRED[$given['grant_type'] ?? ''] ?? null;
        if ($required === null) {
            throw new OAuthRefusal('unsupported_grant_type', 'The grant types are authorization_code and refresh_token.');
        }

        foreach ($required as $name) {
            if (trim($given[$name] ?? '') === '') {
                throw new OAuthRefusal('invalid_request', 'The request needs '.implode(', ', $required).' and resource.');
            }
        }
    }

    /**
     * The library's refusal in our words. Everything required is there by now, so its "invalid request" means
     * a code, address or proof that does not fit. What is no refusal but a fault goes on as one.
     *
     * @throws OAuthServerException
     */
    private function refusal(string $type, ?OAuthServerException $from = null): OAuthRefusal
    {
        return match ($type) {
            'invalid_client' => new OAuthRefusal('invalid_client', 'This application is not registered, or was stopped. Register again.', 401),
            'invalid_scope' => new OAuthRefusal('invalid_scope', 'A scope is unknown or was not allowed.'),
            'invalid_grant', 'invalid_request' => new OAuthRefusal('invalid_grant', 'The code or refresh token is not valid here, was used, or has ended. Connect again.'),
            default => $from === null ? new OAuthRefusal('invalid_request', 'The request cannot be answered.') : throw $from,
        };
    }

    /** Ends what the application holds, if it is connected to this website; the connection itself stays. */
    private function endTokens(int $siteId, string $clientId): void
    {
        $application = Passport::client()->newQuery()->whereKey($clientId)->lockForUpdate()->first(['id']);
        $grant = McpGrant::query()->where('oauth_client_id', $clientId)->first();
        if ($application === null || $grant === null) {
            return;
        }

        $tokens = Passport::token()->newQuery()->where('client_id', $clientId);
        $ended = Passport::refreshToken()->newQuery()->whereIn('access_token_id', (clone $tokens)->select('id'))->where('revoked', false)->update(['revoked' => true])
            + (clone $tokens)->where('revoked', false)->update(['revoked' => true]);
        if ($ended === 0) {
            return;
        }

        Audit::recordOrFail('mcp.connection.token_reused', [
            'site_id' => $siteId,
            'actor_id' => $grant->user_id,
            'actor_label' => User::query()->whereKey($grant->user_id)->value('email'),
            'auditable_type' => McpGrant::class,
            'auditable_id' => $grant->id,
            'meta' => ['connection' => $grant->ulid],
        ]);
    }
}
