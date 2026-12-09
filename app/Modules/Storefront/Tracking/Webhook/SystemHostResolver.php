<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Tracking\Webhook;

use Throwable;

/**
 * The server's own resolver: IPv4 through the system lookup (hosts file included), IPv6 from DNS AAAA records.
 *
 * Its time bound is the C library's, set by /etc/resolv.conf: each lookup waits `timeout` seconds
 * for each nameserver, `attempts` times (glibc's defaults are 5 s and 2; the resolv.conf Docker writes
 * into the containers names one nameserver, 127.0.0.11, and sets neither). So one lookup takes
 * at most about 10 s and the two here (A, then AAAA) at most about 20 s. The host is asked for with
 * a dot at its end, as a full name: the resolver's search suffix (resolv.conf `search`) is never
 * tried after it, which would double that bound. A receiver's slow nameserver can cost that much;
 * the lead job's timeout covers it, and «Gửi sự kiện thử» waits that long inside the admin's request.
 */
final class SystemHostResolver implements HostResolver
{
    public function resolve(string $host): array
    {
        $name = rtrim($host, '.').'.';
        $addresses = [];
        try {
            foreach (gethostbynamel($name) ?: [] as $ip) {
                $addresses[] = $ip;
            }
        } catch (Throwable) {
            // a failed lookup is no address
        }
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

        return array_values(array_unique($addresses));
    }
}
