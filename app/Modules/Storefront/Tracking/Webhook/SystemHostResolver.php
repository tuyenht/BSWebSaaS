<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Tracking\Webhook;

use Closure;
use Throwable;

/**
 * The server's own resolver: IPv4 through the system lookup (hosts file included); IPv6 from DNS AAAA
 * records, asked only when the IPv4 lookup gave no address (firstAnswer()).
 *
 * Its time bound is the C library's, set by /etc/resolv.conf: each lookup waits `timeout` seconds
 * for each nameserver, `attempts` times (glibc's defaults are 5 s and 2; the resolv.conf Docker writes
 * into the containers names one nameserver, 127.0.0.11, and sets neither). So one lookup takes
 * at most about 10 s, which is the whole bound in the common case (a host with an IPv4 address);
 * only an IPv6-only or unresolvable host takes the second lookup too, at most about 20 s in all. The
 * host is asked for with a dot at its end, as a full name: the resolver's search suffix (resolv.conf
 * `search`) is never tried after it, which would double that bound. A receiver's slow nameserver can
 * cost that much; the lead job's timeout covers it, and «Gửi sự kiện thử» waits that long inside the
 * admin's request.
 */
final class SystemHostResolver implements HostResolver
{
    public function resolve(string $host): array
    {
        $name = rtrim($host, '.').'.';

        return self::firstAnswer(fn (): array => self::ipv4($name), fn (): array => self::ipv6($name));
    }

    /**
     * The IPv4 answer, or the IPv6 one only when IPv4 gave no address: one lookup when IPv4 answers.
     *
     * @param  Closure(): list<string>  $ipv4
     * @param  Closure(): list<string>  $ipv6
     * @return list<string>
     */
    public static function firstAnswer(Closure $ipv4, Closure $ipv6): array
    {
        $addresses = $ipv4();

        return array_values(array_unique($addresses !== [] ? $addresses : $ipv6()));
    }

    /** @return list<string> */
    private static function ipv4(string $name): array
    {
        try {
            return gethostbynamel($name) ?: [];
        } catch (Throwable) {
            return [];    // a failed lookup is no address
        }
    }

    /** @return list<string> */
    private static function ipv6(string $name): array
    {
        $addresses = [];
        try {
            $records = dns_get_record($name, DNS_AAAA);
            foreach (is_array($records) ? $records : [] as $record) {
                if (isset($record['ipv6']) && is_string($record['ipv6'])) {
                    $addresses[] = $record['ipv6'];
                }
            }
        } catch (Throwable) {
            // a failed lookup is no address
        }

        return $addresses;
    }
}
