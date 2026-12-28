<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Support;

use App\Modules\Mcp\Models\McpGrant;
use App\Modules\Mcp\OAuth\LoopbackRedirect;
use App\Modules\Shared\Support\Cast;

/**
 * What an application asks a person to allow, read from the address it opened in their browser. One exists
 * only when every part is there and well formed; whether the application, the address to answer at, the
 * website and the person fit each other is for ConsentRules.
 */
final readonly class ConsentRequest
{
    /**
     * @param  non-empty-string  $clientId
     * @param  list<non-empty-string>  $scopes  one or more of McpGrant::SCOPES, in that order
     */
    public function __construct(
        public string $clientId,
        public string $redirectUri,
        public string $state,
        public array $scopes,
        public string $challenge,
        public string $websiteUlid,
    ) {}

    /** Null for anything missing, repeated or malformed, and for any proof of possession but S256. */
    public static function fromQuery(string $query): ?self
    {
        $given = OAuthParameters::parse($query);
        if ($given === null || ($given['response_type'] ?? '') !== 'code' || ($given['code_challenge_method'] ?? '') !== 'S256') {
            return null;
        }

        $clientId = $given['client_id'] ?? '';
        $redirectUri = $given['redirect_uri'] ?? '';
        $state = $given['state'] ?? '';
        $challenge = $given['code_challenge'] ?? '';
        $ulid = ResourceAddress::ulidIn($given['resource'] ?? null);
        $scopes = self::scopes($given['scope'] ?? '');

        return $ulid !== null && $scopes !== null && $clientId !== ''
            && preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $clientId) === 1
            && LoopbackRedirect::accepts($redirectUri)
            && preg_match('/\A[\x20-\x7E]{1,512}\z/', $state) === 1
            && preg_match('/\A[A-Za-z0-9_-]{43}\z/', $challenge) === 1
                ? new self($clientId, $redirectUri, $state, $scopes, $challenge, $ulid)
                : null;
    }

    /** @param  array<array-key, mixed>  $stored  toArray(), read back from the session; null when it is something else */
    public static function fromArray(array $stored): ?self
    {
        $clientId = Cast::string($stored['client'] ?? null);

        return $clientId === '' ? null : new self(
            $clientId,
            Cast::string($stored['redirect'] ?? null),
            Cast::string($stored['state'] ?? null),
            array_values(array_intersect(McpGrant::SCOPES, Cast::strings($stored['scopes'] ?? null))),
            Cast::string($stored['challenge'] ?? null),
            Cast::string($stored['website'] ?? null),
        );
    }

    /** @return array{client: non-empty-string, redirect: string, state: string, scopes: list<non-empty-string>, challenge: string, website: string} */
    public function toArray(): array
    {
        return [
            'client' => $this->clientId,
            'redirect' => $this->redirectUri,
            'state' => $this->state,
            'scopes' => $this->scopes,
            'challenge' => $this->challenge,
            'website' => $this->websiteUlid,
        ];
    }

    /** The same request as an address carries it, for fromQuery(). */
    public function toQuery(): string
    {
        return http_build_query([
            'response_type' => 'code',
            'client_id' => $this->clientId,
            'redirect_uri' => $this->redirectUri,
            'code_challenge' => $this->challenge,
            'code_challenge_method' => 'S256',
            'state' => $this->state,
            'scope' => implode(' ', $this->scopes),
            'resource' => ResourceAddress::of($this->websiteUlid),
        ]);
    }

    /** @return list<non-empty-string>|null every scope when none is named; null when one is unknown */
    private static function scopes(string $given): ?array
    {
        $asked = array_filter(explode(' ', $given), static fn (string $scope): bool => $scope !== '');
        if ($asked === []) {
            return McpGrant::SCOPES;
        }

        return array_diff($asked, McpGrant::SCOPES) === [] ? array_values(array_intersect(McpGrant::SCOPES, $asked)) : null;
    }
}
