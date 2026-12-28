<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Http\Middleware;

use App\Modules\Mcp\Actions\CheckConnection;
use App\Modules\Mcp\Exceptions\OAuthRefusal;
use App\Modules\Mcp\Models\McpGrant;
use App\Modules\Mcp\OAuth\IssuedTokens;
use App\Modules\Mcp\Server\WebsiteServer;
use App\Modules\Mcp\Support\Connection;
use App\Modules\Mcp\Support\ConsentRules;
use App\Modules\Mcp\Support\ResourceAddress;
use App\Modules\Shared\Contracts\AdminAddressRule;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteDirectory;
use App\Modules\Tenancy\Context\Tenancy;
use Closure;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Passport\Token;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

/**
 * Lets a call through only for a live connection of the website its address names. Whatever is wrong before
 * that is proved (no token, a wrong or ended one, another website, a website that does not exist, a person who
 * left) gets one and the same answer, so a caller learns nothing about websites from it. The website's context
 * is open for the check alone; the call itself finds its Connection on the request.
 */
final readonly class AuthenticateConnection
{
    /** Calls a minute of one connection, whatever addresses they come from. */
    public const int PER_MINUTE = 60;

    /** "Last used" is written at most this often. */
    private const int USED_MINUTES = 5;

    /** Holds no connection: a website that does not exist is checked like one the caller has none in. */
    private const int NO_WEBSITE = 0;

    public function __construct(private IssuedTokens $tokens, private SiteDirectory $sites, private Tenancy $tenancy, private CheckConnection $connections, private AdminAddressRule $addresses) {}

    /**
     * @param  Closure(Request): Response  $next
     *
     * @throws TooManyRequestsHttpException
     */
    public function handle(Request $request, Closure $next): Response
    {
        $ulid = Cast::string($request->route('ulid'));

        try {
            $connection = $this->connection($this->tokens->find($request->bearerToken()) ?? throw $this->unproved(), $ulid, $request);
        } catch (OAuthRefusal $refused) {
            return $this->answer($refused, $ulid);
        }

        $key = 'mcp-connection:'.$connection->grant->id;
        if (RateLimiter::hit($key) > self::PER_MINUTE) {
            throw new TooManyRequestsHttpException(max(1, RateLimiter::availableIn($key)), 'Too many calls. Wait a moment.');
        }

        $needed = $this->scopeOf($request);
        if ($needed !== null && ! in_array($needed, $connection->scopes, true)) {
            return $this->answer(new OAuthRefusal('insufficient_scope', 'This connection was not allowed to do this. Connect again and allow it.', 403), $ulid, [...$connection->scopes, $needed]);
        }

        $connection->putOn($request);

        return $next($request);
    }

    /**
     * The scope of the tool or prompt this call names, read from the same bytes in the same way as the server
     * does after this. Null for every other call: a body the server does not take, or a name it does not have.
     */
    private function scopeOf(Request $request): ?string
    {
        $call = json_decode($request->getContent(), true);
        if (! is_array($call) || ! is_array($call['params'] ?? null)) {
            return null;
        }
        $name = $call['params']['name'] ?? null;
        $scopes = match ($call['method'] ?? null) {
            'tools/call' => WebsiteServer::SCOPES,
            'prompts/get' => WebsiteServer::PROMPTS,
            default => [],
        };

        return is_string($name) ? $scopes[$name] ?? null : null;
    }

    /** @throws OAuthRefusal */
    private function connection(Token $token, string $ulid, Request $request): Connection
    {
        $site = $this->sites->connectable($ulid);

        return $this->tenancy->enter($site === null ? self::NO_WEBSITE : $site['id'], function () use ($token, $site, $request): Connection {
            $connection = $this->connections->live(Cast::string($token->getAttribute('client_id')), Cast::int($token->getAttribute('user_id')));
            if ($connection === null || $site === null) {
                throw $this->unproved();
            }
            if (! in_array($site['status'], ConsentRules::OPEN, true)) {
                throw new OAuthRefusal('website_closed', 'This website is suspended or archived. The connection works again once it is open.', 403);
            }
            if (! $this->addresses->admits($request)) {
                throw new OAuthRefusal('address_not_allowed', 'This website limits the network addresses it may be worked in from, and this address is not one of them. Nothing was ended or revoked: the connection works again from an allowed address.', 403);
            }

            $connection = $connection->within(Cast::strings($token->getAttribute('scopes')));
            if ($connection->scopes === []) {
                throw new OAuthRefusal('insufficient_scope', 'Nothing this token was given for is still allowed. Connect again.', 403);
            }
            $this->noteUse($connection->grant);

            return $connection;
        });
    }

    private function noteUse(McpGrant $grant): void
    {
        $due = now()->subMinutes(self::USED_MINUTES);
        if ($grant->last_used_at !== null && $grant->last_used_at->isAfter($due)) {
            return;
        }

        McpGrant::query()->whereKey($grant->id)
            ->where(static fn (Builder $used): Builder => $used->whereNull('last_used_at')->orWhere('last_used_at', '<=', $due))
            ->update(['last_used_at' => now()]);
    }

    private function unproved(): OAuthRefusal
    {
        return new OAuthRefusal('invalid_token', 'The access token is missing, has ended, or is not for this address. Connect again.', 401);
    }

    /**
     * The header (RFC 6750, 9728) tells the application where to connect again, when that would help, and for
     * which scopes when the call itself says so.
     *
     * @param  list<string>  $scopes
     */
    private function answer(OAuthRefusal $refused, string $ulid, array $scopes = []): Response
    {
        $response = $refused->response();
        if (in_array($refused->error, ['invalid_token', 'insufficient_scope'], true)) {
            $response->headers->set('WWW-Authenticate', sprintf('Bearer error="%s", resource_metadata="%s"', $refused->error, ResourceAddress::metadataOf($ulid))
                .($scopes === [] ? '' : sprintf(', scope="%s"', implode(' ', $scopes))));
        }

        return $response;
    }
}
