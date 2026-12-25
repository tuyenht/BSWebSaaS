<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Shared\Support\Cast;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie as Cookies;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * The nonces of the provider flows (OAuthController) running in this browser: one per flow, together in
 * one HttpOnly cookie on the host the flows began on. A flow that ends on a website completes only with
 * its own nonce, which is spent then; the others stay, so flows in two tabs each end on their own. At most
 * MAX, the oldest goes. A link on the console ends in the operator's own session on the console's host
 * (OAuthController::callback) and asks for no nonce: the one it began with is not spent, it ages out here.
 *
 * Each answer writes the whole cookie from what its request carried: when two answers cross, the later
 * cookie wins, and a flow whose nonce is not in it ends on the failed screen.
 *
 * How long a flow may take is set by what the server keeps of it (its state, then its token): a nonce
 * left in the cookie after that matches nothing.
 */
final class OAuthNonces
{
    /** The cookie's plain name; name() is the one in use. */
    public const string COOKIE = 'oauth_login_nonce';

    public const int MAX = 4;

    private const string SEPARATOR = '.';

    /** Minutes, a year: a cookie that ended so long ago is dropped by the browser whatever its clock says. */
    private const int LONG_AGO = 525_600;

    /**
     * Where cookies go out over HTTPS only, for the whole host and with no Domain (the session cookie's
     * settings, which this cookie follows), the name starts with "__Host-": browsers then accept the
     * cookie only from the host it belongs to.
     */
    public static function name(): string
    {
        $hostOnly = filter_var(config('session.secure'), FILTER_VALIDATE_BOOL)
            && config('session.path') === '/'
            && in_array(config('session.domain'), [null, ''], true);

        return ($hostOnly ? '__Host-' : '').self::COOKIE;
    }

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

        return self::cookie(array_values($others), $minutes);
    }

    /** @return list<string> oldest first */
    private static function held(Request $request): array
    {
        $value = Cast::string($request->cookie(self::name()));

        return array_values(array_filter(explode(self::SEPARATOR, $value), static fn (string $nonce): bool => $nonce !== ''));
    }

    /**
     * The cookie with these nonces, or the one that clears it when there are none. Under "__Host-" it is sent
     * as that name asks (secure, for the whole host, with no Domain), whatever the other cookies are sent with.
     *
     * @param  list<string>  $nonces
     */
    private static function cookie(array $nonces, int $minutes): Cookie
    {
        $name = self::name();
        $value = implode(self::SEPARATOR, array_slice($nonces, -self::MAX));
        $minutes = $nonces === [] ? -self::LONG_AGO : $minutes;

        return str_starts_with($name, '__Host-')
            ? new Cookie($name, $value, now()->addMinutes($minutes), '/', null, true, true, false, Cookie::SAMESITE_LAX)
            : Cookies::make($name, $value, $minutes, null, null, null, true, false, Cookie::SAMESITE_LAX);
    }
}
