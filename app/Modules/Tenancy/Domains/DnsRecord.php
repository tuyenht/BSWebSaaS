<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Domains;

/**
 * One resource record from a DNS reply, reduced to what the authoritative lookup reads. Names are
 * lower-case ASCII without the trailing dot; the value is an address (A/AAAA), a host name
 * (CNAME/NS) or the joined character strings of a TXT record.
 */
final readonly class DnsRecord
{
    public function __construct(
        public string $name,
        public string $type,
        public string $value,
    ) {}
}
