<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Domains;

use App\Modules\Shared\Support\Cast;

/**
 * Does a customer's domain point at the platform (design.md §28)? It does when it resolves, and
 * every address it resolves to is an address of the target host — so an old record still pointing
 * somewhere else (a forgotten IPv6 address, a second A record) counts as not pointing here: some
 * visitors would still land on the other server.
 *
 * When DNS gives no answer for the domain or for the target (DnsLookup's "unknown"), nothing can be
 * said either way: `dns_unknown`, which callers never take as pointing, nor as failing.
 */
final readonly class Pointing
{
    public function __construct(private DnsLookup $dns) {}

    /** Can the host customers point at be resolved right now? If not, no verdict can be trusted. */
    public function targetResolves(): bool
    {
        $target = $this->dns->addresses(Cast::string(config('tenancy.custom_domains.target')));

        return $target !== null && $target !== [];
    }

    /**
     * Null when the domain points at the platform, else why not.
     *
     * @return 'not_pointing'|'points_elsewhere'|'dns_unknown'|null
     */
    public function problem(string $host): ?string
    {
        $addresses = $this->dns->addresses($host);

        if ($addresses === null) {
            return 'dns_unknown';
        }

        if ($addresses === []) {
            return 'not_pointing';
        }

        $target = $this->dns->addresses(Cast::string(config('tenancy.custom_domains.target')));

        // Without the target's own addresses every domain would look as if it pointed elsewhere.
        if ($target === null || $target === []) {
            return 'dns_unknown';
        }

        return array_diff($addresses, $target) === [] ? null : 'points_elsewhere';
    }
}
