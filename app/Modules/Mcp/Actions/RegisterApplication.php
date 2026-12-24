<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Actions;

use App\Modules\Mcp\Exceptions\OAuthRefusal;
use App\Modules\Mcp\OAuth\LoopbackRedirect;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Laravel\Passport\Client;
use Laravel\Passport\Passport;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

/**
 * An application registers itself (RFC 7591) before anybody signs in. Anyone may call this, so it gives
 * nothing but a client id: a public application (no secret), that can receive a code only on the person's
 * own computer, and that opens no website until a staff member allows it. The name is a claim nobody can
 * check, so only Claude Code's is taken, and it is stored without what follows it.
 */
final readonly class RegisterApplication
{
    public const string NAME = 'Claude Code';

    /** @var list<string> */
    public const array GRANT_TYPES = ['authorization_code', 'refresh_token'];

    /** New applications a day over all addresses. */
    public const int PER_DAY = 200;

    public const string DAY_KEY = 'mcp-register-day';

    /**
     * @param  array<array-key, mixed>  $metadata  what the application says about itself
     *
     * @throws OAuthRefusal
     * @throws TooManyRequestsHttpException
     */
    public function handle(array $metadata): Client
    {
        $redirects = $this->redirects($metadata['redirect_uris'] ?? null);
        $this->checkMetadata($metadata);
        $this->countToday();

        $client = Passport::client()->forceFill([
            'id' => (string) Str::uuid7(),
            'name' => self::NAME,
            'secret' => null,
            'provider' => null,
            'redirect_uris' => $redirects,
            'grant_types' => self::GRANT_TYPES,
            'revoked' => false,
        ]);
        $client->saveOrFail();

        return $client;
    }

    /** @return list<string> */
    private function redirects(mixed $given): array
    {
        if (! is_array($given) || ! array_is_list($given) || $given === [] || count($given) > 5) {
            throw new OAuthRefusal('invalid_redirect_uri', 'One to five redirect addresses are needed.');
        }

        $redirects = [];
        foreach ($given as $address) {
            if (! is_string($address) || ! LoopbackRedirect::accepts($address)) {
                throw new OAuthRefusal('invalid_redirect_uri', 'A redirect address must be http on 127.0.0.1, [::1] or localhost.');
            }
            $redirects[] = $address;
        }

        return $redirects;
    }

    /** @param  array<array-key, mixed>  $metadata */
    private function checkMetadata(array $metadata): void
    {
        if (($metadata['token_endpoint_auth_method'] ?? 'none') !== 'none') {
            throw new OAuthRefusal('invalid_client_metadata', 'Only public applications are accepted: token_endpoint_auth_method must be none.');
        }
        if (! self::within($metadata['grant_types'] ?? self::GRANT_TYPES, self::GRANT_TYPES)) {
            throw new OAuthRefusal('invalid_client_metadata', 'The grant types are authorization_code and refresh_token.');
        }
        if (! self::within($metadata['response_types'] ?? ['code'], ['code'])) {
            throw new OAuthRefusal('invalid_client_metadata', 'The only response type is code.');
        }

        $name = $metadata['client_name'] ?? null;
        if (! is_string($name) || mb_strlen($name) > 80 || preg_match('/\AClaude Code(?: \([^\p{C}\p{Zl}\p{Zp}]+\))?\z/u', $name) !== 1) {
            throw new OAuthRefusal('invalid_client_metadata', 'This server accepts Claude Code only.');
        }
    }

    /** @param  list<string>  $allowed */
    private static function within(mixed $given, array $allowed): bool
    {
        if (! is_array($given) || $given === []) {
            return false;
        }
        foreach ($given as $one) {
            if (! in_array($one, $allowed, true)) {
                return false;
            }
        }

        return true;
    }

    /** Counted before the write, so requests at the same moment cannot pass the cap together. */
    private function countToday(): void
    {
        if (RateLimiter::hit(self::DAY_KEY, 86400) <= self::PER_DAY) {
            return;
        }

        if (Cache::add('mcp:register-cap-reported', true, 3600)) {
            Log::warning('The daily cap of new MCP applications is reached: no new one can register until it lapses. Connections in use go on.', ['cap' => self::PER_DAY]);
        }

        throw new TooManyRequestsHttpException(max(1, RateLimiter::availableIn(self::DAY_KEY)), 'Too many new applications today.');
    }
}
