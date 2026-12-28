<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Support;

use App\Modules\Tenancy\Context\SiteResolver;
use Illuminate\Http\Request;

/**
 * The public host where new customers sign up (config tenancy.signup_host). Like the console host it
 * carries no tenant context. One page on it looks a website up, the one that reports a free-trial website
 * (in the Signup module), and enters that website only for the look. Null when none is set, and then nothing of
 * sign-up is served anywhere.
 */
final class SignupHost
{
    /** The session cookie on the sign-up host: host-only, Secure, path "/" (the __Host- rules). */
    public const string SESSION_COOKIE = '__Host-signup_session';

    /** The XSRF cookie on the sign-up host, under the same rules. */
    public const string XSRF_COOKIE = '__Host-XSRF-TOKEN';

    public static function host(): ?string
    {
        $host = config('tenancy.signup_host');

        return is_string($host) ? SiteResolver::normalize($host) : null;
    }

    public static function is(string $host): bool
    {
        $signup = self::host();

        return $signup !== null && SiteResolver::normalize($host) === $signup;
    }

    public static function matches(Request $request): bool
    {
        return self::is($request->getHost());
    }
}
