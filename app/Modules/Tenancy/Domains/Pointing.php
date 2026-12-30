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
 * said either way: `dns_unknown`, which callers never take as pointing, nor as failing. When the
 * domain's name servers reply and none of them serves the name (DnsLookup's false), its DNS service
 * is gone or turned off: `dns_lame`, a definite answer like `not_pointing`, kept apart so the owner
 * is told to look at the DNS service rather than at the records.
 */
final readonly class Pointing
{
    public function __construct(private DnsLookup $dns) {}

    /** Can the host customers point at be resolved right now? If not, no verdict can be trusted. */
    public function targetResolves(): bool
    {
        $host = Cast::string(config('tenancy.custom_domains.target'));

        // No answer at all (a packet lost on the way) is asked once more before a whole run is given up;
        // a definite answer, "nothing there" included, is taken as it is.
        $target = $this->dns->addresses($host) ?? $this->dns->addresses($host);

        return is_array($target) && $target !== [];
    }

    /**
     * Null when the domain points at the platform, else why not.
     *
     * @return 'not_pointing'|'points_elsewhere'|'dns_lame'|'dns_unknown'|null
     */
    public function problem(string $host): ?string
    {
        $addresses = $this->dns->addresses($host);

        if ($addresses === null) {
            return 'dns_unknown';
        }

        if ($addresses === false) {
            return 'dns_lame';
        }

        if ($addresses === []) {
            return 'not_pointing';
        }

        $target = $this->dns->addresses(Cast::string(config('tenancy.custom_domains.target')));

        // Without the target's own addresses every domain would look as if it pointed elsewhere.
        if (! is_array($target) || $target === []) {
            return 'dns_unknown';
        }

        return array_diff($addresses, $target) === [] ? null : 'points_elsewhere';
    }
}
