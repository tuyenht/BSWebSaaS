<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Actions;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Mcp\Exceptions\OAuthRefusal;
use App\Modules\Mcp\Exceptions\TokenReused;
use App\Modules\Mcp\Models\McpGrant;
use App\Modules\Mcp\Support\ResourceAddress;
use App\Modules\Tenancy\Context\SiteDirectory;
use App\Modules\Tenancy\Context\Tenancy;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\Exception\OAuthServerException;
use Psr\Http\Message\ResponseInterface;

/**
 * An application trades its one-time code, or its refresh token, for an access token. The whole exchange is
 * one transaction in the context of the website the request names (`resource`), and gives a token only while
 * the connection is live there. A code or refresh token that comes back a second time may be in somebody
 * else's hands: the application's tokens end, and the person has to allow it again. The code of that new
 * consent ends whatever the application still held (S256AuthCodeGrant). A refresh token from before that code
 * opens nothing any more, whoever shows it: it is refused, and the tokens in use stay.
 *
 * Rows are locked in one order everywhere in this module: the person, then the application, then its code
 * and tokens. So a password change waits for a running exchange and ends what that gave, or the exchange
 * waits for the change and finds the application stopped.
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

    /**
     * How far the clocks of two servers may differ. A refresh token given out less than this before the last
     * code was traded still counts as one of the tokens in use, so a second use of it ends them.
     */
    private const int CLOCK_SECONDS = 5;

    /** The server is made only when used: building it reads the signing key. */
    public function __construct(private Tenancy $tenancy, private SiteDirectory $sites, private EndTokens $tokens, private Container $container) {}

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
            return $this->tenancy->enter($siteId, function () use ($given, $request): ResponseInterface {
                $this->holdPerson($given['client_id']);

                return $this->container->make(AuthorizationServer::class)->respondToAccessTokenRequest($request, new Response);
            });
        } catch (TokenReused $reused) {
            $this->tenancy->enter($siteId, function () use ($siteId, $reused): void {
                $reused->justRenewed ? $this->noteSecondUse($reused) : $this->endTokens($siteId, $reused);
            });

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
     * Holds the row of the person who allowed this application, as writing a token in their name would do after
     * the application is locked, which is too late: a password change takes the person first. No connection
     * here, nobody to hold; the exchange is refused further on.
     */
    private function holdPerson(string $clientId): void
    {
        if (Str::isUuid($clientId)) {
            User::query()->whereIn('id', McpGrant::query()->select('user_id')->where('oauth_client_id', $clientId))->lock('for key share')->first(['id']);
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

    /** Two windows that renewed together, most likely: this ends nothing, and one line says it happened. */
    private function noteSecondUse(TokenReused $reused): void
    {
        $grant = McpGrant::query()->where('oauth_client_id', $reused->clientId)->first(['ulid']);
        if ($grant !== null) {
            Log::warning('An MCP refresh token that was used or ended less than a minute ago was sent: refused, and this request ended nothing.', ['connection' => $grant->ulid, 'application' => $reused->clientId]);
        }
    }

    /**
     * Ends what the application holds, if it is connected to this website and what was used again is not of an
     * earlier consent; the connection itself stays.
     */
    private function endTokens(int $siteId, TokenReused $reused): void
    {
        $application = Passport::client()->newQuery()->whereKey($reused->clientId)->lockForUpdate()->first(['id']);
        $grant = McpGrant::query()->where('oauth_client_id', $reused->clientId)->first();
        if ($application === null || $grant === null || $this->ofEarlierConsent($reused, $grant)) {
            return;
        }

        if ($this->tokens->of([$reused->clientId]) === 0) {
            return;
        }

        // nobody signed in to send this, so the line names no actor: only whose connection it is
        $person = User::query()->whereKey($grant->user_id)->first(['id', 'name']);
        Audit::recordOrFail('mcp.connection.token_reused', [
            'site_id' => $siteId,
            'auditable_type' => McpGrant::class,
            'auditable_id' => $grant->id,
            'meta' => ['connection' => $grant->ulid, ...($person === null ? [] : ['member' => SupportSession::staffLabel($person)])],
        ]);
    }

    /** Not known when either was given out: one of the tokens in use, the side that ends them. */
    private function ofEarlierConsent(TokenReused $reused, McpGrant $grant): bool
    {
        return $reused->issuedAt !== null && $grant->code_traded_at !== null
            && $reused->issuedAt < $grant->code_traded_at->getTimestamp() - self::CLOCK_SECONDS;
    }
}
