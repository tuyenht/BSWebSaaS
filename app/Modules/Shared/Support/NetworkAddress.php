<?php

declare(strict_types=1);

namespace App\Modules\Shared\Support;

use Symfony\Component\HttpFoundation\IpUtils;

/**
 * A network address an owner lists, and whether a visitor's address is one of a list: where the
 * admin may be opened from (Admin\Support\AdminAddressLimit) and who still sees a website under
 * maintenance (Storefront\Support\SiteMaintenance).
 *
 * An address is one IPv4 or IPv6 address, or a range in CIDR form (/8–32, /16–128), kept in one
 * written form (normalize): an IPv4 address written as IPv6 (::ffff:203.0.113.24) is kept as the
 * IPv4 address it is, a range keeps only its network part. A range of /0 (0.0.0.0/0, ::/0) would let
 * every address in and is refused; so is one wider than /8 (IPv4) or /16 (IPv6): a few of them
 * (0.0.0.0/1 + 128.0.0.0/1) would let every address in too.
 */
final class NetworkAddress
{
    /** The widest IPv4 range kept (/8 is already some 16.7 million addresses). */
    public const int MIN_PREFIX_V4 = 8;

    /** The widest IPv6 range kept. */
    public const int MIN_PREFIX_V6 = 16;

    /** The first twelve bytes of an IPv4 address written as IPv6 (::ffff:a.b.c.d). */
    private const string MAPPED = "\0\0\0\0\0\0\0\0\0\0\xFF\xFF";

    /**
     * An address as it is written and kept, or why it cannot be one: `empty`, `invalid` (not an
     * address), `prefix` (the part after / is not 1–32 or 1–128), `everywhere` (a /0 range) or `wide`
     * (a range wider than MIN_PREFIX_V4 / MIN_PREFIX_V6; an IPv4 range written as IPv6 counts as IPv4).
     *
     * @return array{ok: true, address: string}|array{ok: false, error: 'empty'|'invalid'|'prefix'|'everywhere'|'wide'}
     */
    public static function normalize(string $input): array
    {
        $text = trim($input);
        if ($text === '') {
            return ['ok' => false, 'error' => 'empty'];
        }
        $address = $text;
        $bits = null;
        if (str_contains($text, '/')) {
            [$address, $prefix] = explode('/', $text, 2);
            if (preg_match('/^(0|[1-9]\d{0,2})$/', $prefix) !== 1) {
                return ['ok' => false, 'error' => filter_var($address, FILTER_VALIDATE_IP) !== false ? 'prefix' : 'invalid'];
            }
            $bits = (int) $prefix;
        }
        $packed = filter_var($address, FILTER_VALIDATE_IP) !== false ? @inet_pton($address) : false;
        if (! is_string($packed)) {
            return ['ok' => false, 'error' => 'invalid'];
        }
        // an IPv4 host written as IPv6 is that IPv4 host (and a mapped range of /96 or more an IPv4
        // range). A visitor is always matched in IPv4 form, so a mapped range wider than IPv4 and the
        // old IPv4-compatible form (::a.b.c.d) could never match what the owner meant: refused.
        if (strlen($packed) === 16 && str_starts_with($packed, self::MAPPED)) {
            if ($bits !== null && $bits < 96) {
                return ['ok' => false, 'error' => 'prefix'];
            }
            $packed = substr($packed, 12);
            $bits = $bits === null ? null : $bits - 96;
        } elseif (strlen($packed) === 16 && str_contains($address, '.')) {
            return ['ok' => false, 'error' => 'invalid'];
        }
        $max = strlen($packed) * 8;
        if ($bits !== null && $bits > $max) {
            return ['ok' => false, 'error' => 'prefix'];
        }
        if ($bits === 0) {
            return ['ok' => false, 'error' => 'everywhere'];
        }
        if ($bits !== null && $bits < ($max === 32 ? self::MIN_PREFIX_V4 : self::MIN_PREFIX_V6)) {
            return ['ok' => false, 'error' => 'wide'];
        }
        if ($bits === null || $bits === $max) {
            return ['ok' => true, 'address' => Cast::string(inet_ntop($packed))];
        }

        // a range keeps only its network part: 203.0.113.24/24 is 203.0.113.0/24
        $network = '';
        foreach (str_split($packed) as $i => $byte) {
            $keep = max(0, min(8, $bits - 8 * $i));
            $network .= chr(ord($byte) & ((0xFF << (8 - $keep)) & 0xFF));
        }

        return ['ok' => true, 'address' => inet_ntop($network).'/'.$bits];
    }

    /** A visitor's address in the form the list is kept in (an IPv4 host written as IPv6 is that IPv4 host), or null. */
    public static function clientForm(?string $ip): ?string
    {
        if ($ip === null || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return null;
        }
        $result = self::normalize($ip);

        return $result['ok'] ? $result['address'] : null;
    }

    /**
     * Whether $ip is one of $addresses (each kept by normalize()).
     *
     * @param  list<string>  $addresses
     */
    public static function covers(array $addresses, ?string $ip): bool
    {
        $client = self::clientForm($ip);

        return $client !== null && $addresses !== [] && IpUtils::checkIp($client, $addresses);
    }
}
