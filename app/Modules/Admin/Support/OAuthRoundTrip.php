<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Admin\Support\Media\PictureSources;
use App\Modules\Shared\Support\Cast;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * What every provider flow shares, whoever starts it: the way out (a single-use state kept on the server,
 * PKCE, and a nonce only the browser that begins holds) and the provider's answer waiting for the host
 * the flow began on (encrypted, under the hash of a single-use token, for RETURN_TTL seconds).
 */
final readonly class OAuthRoundTrip
{
    /** How long a person may take on the provider's screens, in seconds. */
    public const int STATE_TTL = 600;

    /** The purposes that take longer there: choosing pictures is slower than signing in. */
    private const array LONGER_STATE_TTL = [PictureSources::DRIVE_PURPOSE => 1200];

    /** How long the way back from the callback to the host the flow began on may take, in seconds. */
    public const int RETURN_TTL = 120;

    public function __construct(private OAuthFlow $flow) {}

    /**
     * Sends the browser to the provider. $origin is where the flow ends: the callback takes it from the
     * state kept here, never from the request.
     *
     * The flow is bound to the browser that begins it: a random nonce goes into an HttpOnly cookie on this
     * host (OAuthNonces) and only its hash is kept on the server, so a token completes only in the browser
     * that holds its nonce. $account is how the account signs in now (User::signInFingerprint()), for a flow
     * that may end only while that has not changed. $ticket names what the flow left on the server for its
     * end (PickTickets::keyOf()), for a flow that has such a thing.
     */
    public function begin(Request $request, string $origin, string $provider, string $purpose, string $clientId, int|string|null $userId, ?string $account = null, ?string $ticket = null): RedirectResponse
    {
        $state = OAuthState::mint($origin, $purpose === PictureSources::DRIVE_PURPOSE ? $purpose : null);
        $verifier = Str::random(64);
        $nonce = Str::random(40);

        Cache::put('oauth-state:'.$state, [
            'origin' => $origin,
            'provider' => $provider,
            'purpose' => $purpose,
            'verifier' => $verifier,
            'user_id' => $userId,
            'account' => $account,
            'nonce' => hash('sha256', $nonce),
            'ticket' => $ticket,
        ], self::stateSeconds($purpose));

        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        return redirect()->away(
            $this->flow->authorizeUrl($provider, $purpose, $clientId, OAuthFlow::callbackUrl(), $state, $challenge),
        )->withCookie(OAuthNonces::add($request, $nonce, self::nonceMinutes()));
    }

    /** How long after the start the answer of a flow of this purpose can still come back to its host, in seconds. */
    public static function answerSeconds(string $purpose): int
    {
        return self::stateSeconds($purpose) + self::RETURN_TTL;
    }

    private static function stateSeconds(string $purpose): int
    {
        return self::LONGER_STATE_TTL[$purpose] ?? self::STATE_TTL;
    }

    /**
     * The nonce cookie must outlive a token minted at the very end of the state's life and living
     * RETURN_TTL beyond it, or a slow consent screen leaves a valid token with no cookie to match.
     * One minute of headroom. Every flow of a browser shares the one cookie and each writes it whole, so
     * its life is that of the slowest purpose: a sign-in in another tab must not shorten a longer flow's.
     */
    public static function nonceMinutes(): int
    {
        return intdiv(max(self::STATE_TTL, ...array_values(self::LONGER_STATE_TTL)) + self::RETURN_TTL, 60) + 1;
    }

    /**
     * Keeps the provider's answer for the host the flow began on; returns the token that fetches it.
     *
     * @param  array<string, mixed>  $data
     */
    public static function hold(array $data): string
    {
        $token = Str::random(48);
        Cache::put(self::key($token), SecretCipher::encrypt(json_encode($data, JSON_THROW_ON_ERROR)), self::RETURN_TTL);

        return $token;
    }

    /** What the cache keeps for this state value, once (once()); null when it keeps nothing. */
    public static function takeState(mixed $state): mixed
    {
        return is_string($state) ? self::once('oauth-state:'.$state) : null;
    }

    /**
     * What the cache keeps under this key, once: of two requests that ask at the same moment only the first
     * gets it (add() is an atomic set-if-absent; reading and forgetting alone are two steps). Nothing is
     * written for a key that keeps nothing. The mark stands under a name no request can ask for: a key may hold
     * what an address says.
     */
    public static function once(string $key): mixed
    {
        return Cache::has($key) && Cache::add('oauth-used:'.hash('sha256', $key), 1, self::RETURN_TTL * 2) ? Cache::pull($key) : null;
    }

    /**
     * What hold() left under this token, once (once()).
     *
     * @return array<array-key, mixed>|null
     */
    public static function take(mixed $token): ?array
    {
        if (! is_string($token) || preg_match('/\A[A-Za-z0-9]{48}\z/', $token) !== 1) {
            return null;
        }
        $held = self::once(self::key($token));
        $data = is_string($held) ? json_decode(SecretCipher::decrypt($held), true) : null;

        return is_array($data) ? $data : null;
    }

    /** The scheme and host of a web address, or null when it has none. */
    public static function originOf(string $url): ?string
    {
        $parts = parse_url($url);

        return is_array($parts) && isset($parts['scheme'], $parts['host'])
            ? $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.Cast::string($parts['port']) : '')
            : null;
    }

    private static function key(string $token): string
    {
        return 'oauth-return:'.hash('sha256', $token);
    }
}
