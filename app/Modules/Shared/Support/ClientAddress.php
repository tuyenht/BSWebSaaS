<?php

declare(strict_types=1);

namespace App\Modules\Shared\Support;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * The source address a limiter counts tries against (the sign-in pages, the storefront lead form).
 * An IPv6 address counts by its /64 network (one line holds a whole /64 and can pick any address in
 * it); an IPv4 address written in IPv6 form (::ffff:a.b.c.d) counts as that IPv4 address; anything
 * else counts as written.
 */
final class ClientAddress
{
    public static function bucket(string $ip): string
    {
        $packed = str_contains($ip, ':') ? @inet_pton($ip) : false;
        if (! is_string($packed) || strlen($packed) !== 16) {
            return $ip;
        }

        if (str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
            return (string) inet_ntop(substr($packed, 12));
        }

        return bin2hex(substr($packed, 0, 8)).'::/64';
    }

    public static function current(): string
    {
        return self::bucket((string) request()->ip());
    }

    /**
     * The visitor's own address, or null when it is unknown: on a host that does not pass through the
     * platform's Cloudflare, a request from a Cloudflare edge address comes through the customer's own
     * Cloudflare, so the address belongs to no visitor in particular.
     */
    public static function known(Request $request): ?string
    {
        $ip = (string) $request->ip();

        return ! TurnstileHosts::covers($request->getHost()) && self::isCloudflareEdge($ip) ? null : $ip;
    }

    /**
     * Whether $ip is one of Cloudflare's edge addresses (`services.cloudflare.edge_ranges`). On a host
     * that does not pass through the platform's Cloudflare, such a peer is the customer's own
     * Cloudflare in front of their domain: the visitor's real address is unknown, and a bucket by the
     * edge address would put every visitor of that domain in one.
     */
    public static function isCloudflareEdge(string $ip): bool
    {
        return $ip !== '' && IpUtils::checkIp($ip, Cast::strings(config('services.cloudflare.edge_ranges')));
    }

    /** Whether all of an address or range (as NetworkAddress keeps it) lies in one of Cloudflare's edge ranges. */
    public static function insideCloudflareEdge(string $range): bool
    {
        $parts = explode('/', $range);
        $first = $parts[0];
        $bits = $parts[1] ?? null;
        foreach (Cast::strings(config('services.cloudflare.edge_ranges')) as $edge) {
            if ($first !== '' && IpUtils::checkIp($first, $edge) && ($bits === null || (int) $bits >= (int) (explode('/', $edge)[1] ?? PHP_INT_MAX))) {
                return true;
            }
        }

        return false;
    }

    /** Whether a range (as NetworkAddress keeps it) takes in some of Cloudflare's edge addresses beside others. */
    public static function takesInCloudflareEdge(string $range): bool
    {
        foreach (Cast::strings(config('services.cloudflare.edge_ranges')) as $edge) {
            if (NetworkAddress::covers([$range], explode('/', $edge)[0])) {
                return true;
            }
        }

        return false;
    }
}
