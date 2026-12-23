<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Support;

use App\Modules\Shared\Support\ClientAddress;
use App\Modules\Shared\Support\TurnstileHosts;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * One visitor's requests a minute on a public address of a website, counted in the cache store. A visitor is
 * their address as ClientAddress::bucket() counts it. On a customer's domain behind the customer's own
 * Cloudflare that address is unknown: every visitor of the domain shares one count, UNKNOWN_SHARE times as high.
 */
final class VisitorLimit
{
    /** How many visitors' worth of requests a website takes a minute from visitors whose address is unknown. */
    public const int UNKNOWN_SHARE = 10;

    /** The visitor's address as a limiter counts it; null when it is unknown. */
    public static function address(Request $request): ?string
    {
        $ip = (string) $request->ip();

        return ! TurnstileHosts::covers($request->getHost()) && ClientAddress::isCloudflareEdge($ip) ? null : ClientAddress::bucket($ip);
    }

    /**
     * Counts this request under $key (which names the website) and gives the seconds to wait: 0 while the visitor
     * is within $max a minute. Counted before it is compared, so requests landing together cannot share a place.
     */
    public static function wait(Request $request, string $key, int $max): int
    {
        $address = self::address($request);

        return self::count($key.($address ?? 'unknown'), $address === null ? $max * self::UNKNOWN_SHARE : $max);
    }

    /**
     * The same across every website, for an endpoint any host header reaches: 0 for an unknown address, which
     * would put the visitors of many websites in one count.
     */
    public static function waitEverywhere(Request $request, string $key, int $max): int
    {
        $address = self::address($request);

        return $address === null ? 0 : self::count($key.$address, $max);
    }

    private static function count(string $key, int $max): int
    {
        return RateLimiter::hit($key, 60) > $max ? max(1, RateLimiter::availableIn($key)) : 0;
    }
}
