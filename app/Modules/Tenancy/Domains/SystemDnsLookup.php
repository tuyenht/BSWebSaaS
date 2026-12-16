<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Domains;

use Throwable;

/**
 * DnsLookup over the system resolver. dns_get_record answers an empty list when a name or type
 * does not exist, and raises a warning (an exception under Laravel) or returns false when the
 * resolver failed or timed out: that is "unknown" (null), never "nothing there".
 */
final class SystemDnsLookup implements DnsLookup
{
    #[\Override]
    public function addresses(string $host): ?array
    {
        $records = $this->records($host, DNS_A | DNS_AAAA);

        if ($records === null) {
            return null;
        }

        $addresses = [];

        foreach ($records as $record) {
            $address = $record['ip'] ?? $record['ipv6'] ?? null;
            $packed = is_string($address) ? inet_pton($address) : false;

            // Through inet_pton/ntop so one IPv6 address always compares equal to itself.
            if ($packed !== false && ($normal = inet_ntop($packed)) !== false) {
                $addresses[$normal] = true;
            }
        }

        return array_keys($addresses);
    }

    #[\Override]
    public function txt(string $host): ?array
    {
        $records = $this->records($host, DNS_TXT);

        if ($records === null) {
            return null;
        }

        $values = [];

        foreach ($records as $record) {
            if (is_string($record['txt'] ?? null)) {
                $values[] = trim($record['txt']);
            }
        }

        return $values;
    }

    /**
     * @return list<array<mixed>>|null
     */
    private function records(string $host, int $type): ?array
    {
        try {
            $records = dns_get_record($host, $type);
        } catch (Throwable) {
            return null;
        }

        return is_array($records) ? array_values(array_filter($records, is_array(...))) : null;
    }
}
