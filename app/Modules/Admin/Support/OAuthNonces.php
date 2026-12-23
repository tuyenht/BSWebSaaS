<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Shared\Support\Cast;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie as Cookies;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * The nonces of the provider flows (OAuthController) running in this browser: one per flow, together in
 * one HttpOnly cookie on the host the flows began on. A flow completes only with its own nonce, which is
 * spent then; the others stay, so flows in two tabs each end on their own. At most MAX, the oldest goes.
 *
 * How long a flow may take is set by what the server keeps of it (its state, then its token): a nonce
 * left in the cookie after that matches nothing.
 */
final class OAuthNonces
{
    public const string COOKIE = 'oauth_login_nonce';

    public const int MAX = 4;

    private const string SEPARATOR = '.';

    /** The cookie with the nonce of a flow that starts now. */
    public static function add(Request $request, string $nonce, int $minutes): Cookie
    {
        return self::cookie([...self::held($request), $nonce], $minutes);
    }

    /**
     * Spends the nonce with this hash: the cookie to answer with, holding the other flows' nonces. Null
     * when this browser holds no such nonce; its cookie then stays as it is.
     */
    public static function spend(Request $request, string $hash, int $minutes): ?Cookie
    {
        $held = self::held($request);
        $others = array_filter($held, static fn (string $nonce): bool => ! hash_equals($hash, hash('sha256', $nonce)));
        if (count($others) === count($held)) {
            return null;
        }

        return $others === [] ? Cookies::forget(self::COOKIE) : self::cookie(array_values($others), $minutes);
    }

    /** @return list<string> oldest first */
    private static function held(Request $request): array
    {
        $value = Cast::string($request->cookie(self::COOKIE));

        return array_values(array_filter(explode(self::SEPARATOR, $value), static fn (string $nonce): bool => $nonce !== ''));
    }

    /** @param  list<string>  $nonces */
    private static function cookie(array $nonces, int $minutes): Cookie
    {
        return Cookies::make(self::COOKIE, implode(self::SEPARATOR, array_slice($nonces, -self::MAX)), $minutes, null, null, null, true, false, 'lax');
    }
}
