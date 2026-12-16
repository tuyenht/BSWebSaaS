<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Domains;

/**
 * What the platform needs to know from public DNS about a customer's domain. An interface so
 * tests answer without the network; AuthoritativeDnsLookup asks the domain's own name servers,
 * SystemDnsLookup the server's resolver. Nothing here throws. Every method tells two outcomes apart:
 *
 *  - a list: DNS answered — empty when the name, or the type, has nothing there (for txt(), also
 *    when every server in charge replied and none of them serves the name);
 *  - false (addresses() only): every server in charge of the name replied and none of them serves
 *    it (refused, failed, answered without authority) — the name's DNS service is gone or turned
 *    off, a definite answer told apart from "nothing there";
 *  - null: DNS gave no usable answer (a server silent, the time ran out). Nothing can be
 *    concluded: a caller never verifies on it and never counts it as a failure either.
 */
interface DnsLookup
{
    /**
     * The IPv4 and IPv6 addresses the host resolves to, following aliases; false when the servers
     * in charge replied and none serves the name; null when unknown.
     *
     * @return list<string>|false|null
     */
    public function addresses(string $host): array|false|null;

    /**
     * The TXT values published at the host; null when unknown.
     *
     * @return list<string>|null
     */
    public function txt(string $host): ?array;
}
