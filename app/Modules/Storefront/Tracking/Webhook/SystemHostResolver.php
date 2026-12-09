<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Tracking\Webhook;

use Throwable;

/** The server's own resolver: IPv4 through the system lookup (hosts file included), IPv6 from DNS AAAA records. */
final class SystemHostResolver implements HostResolver
{
    public function resolve(string $host): array
    {
        $addresses = [];
        try {
            foreach (gethostbynamel($host) ?: [] as $ip) {
                $addresses[] = $ip;
            }
        } catch (Throwable) {
            // a failed lookup is no address
        }
        try {
            $records = dns_get_record($host, DNS_AAAA);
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
