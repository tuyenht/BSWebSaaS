<?php

declare(strict_types=1);

namespace App\Modules\Shared\Support;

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
}
