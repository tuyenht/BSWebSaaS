<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Domains;

/**
 * The network side of AuthoritativeDnsLookup: one question to one name server, and the servers of
 * the zone above a registered name. An interface so the lookup's walk (referrals, aliases,
 * fallbacks, time budget) is tested without the network.
 */
interface DnsTransport
{
    /**
     * Ask $server (an IPv4 address) for the $type records of $name without recursion (RD=0), over
     * TCP when $overTcp, waiting at most $timeout seconds. Null when no well-formed reply to this
     * exact question came back in time.
     */
    public function ask(string $server, string $name, string $type, bool $overTcp, float $timeout): ?DnsReply;

    /**
     * The IPv4 addresses of $zone's name servers, asked of the system's resolver (the one cached
     * step: only ever a zone above a registered name — `vn`, `com`, `com.vn`… — whose delegation is
     * long-lived), within $timeout seconds in all. An empty list when $zone has no name servers of
     * its own; null when no answer came in time (unknown, never "none").
     *
     * @return list<string>|null
     */
    public function zoneServers(string $zone, float $timeout): ?array;
}
