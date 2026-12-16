<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Domains;

use Closure;

/**
 * DnsLookup that asks the name servers in charge of a name, never a caching resolver, so a change
 * the customer just made counts at once and a domain that moved away stops counting at once
 * (design.md §28: the anti-takeover check must read the zone as it is now).
 *
 * The walk: the servers of the zone above the registered name (`vn` for `congty.vn`, found once
 * through the system resolver, the only cached step) are asked with recursion off; their referral
 * names the domain's own servers, which are asked in turn. Referrals into deeper zones and aliases
 * (CNAME, into any zone) are followed, at most MAX_STEPS of them, never the same alias twice. Only
 * a reply with the AA flag is taken as an answer.
 *
 * Fail closed: when no authoritative answer comes back (every server dead, lame or refusing, the
 * time budget spent, too many steps, an alias loop), the answer is "nothing" — the same as a domain
 * that does not point here or carries no proof. There is no fallback to a caching resolver.
 */
final class AuthoritativeDnsLookup implements DnsLookup
{
    /** Referrals plus aliases followed for one name. */
    public const int MAX_STEPS = 8;

    /** Seconds one question may wait for its reply. */
    public const float QUERY_TIMEOUT = 2.0;

    /** Seconds one addresses()/txt() call may take in all. */
    public const float CALL_BUDGET = 8.0;

    /**
     * How deep the walk may go to find the address of a name server that came without glue (its
     * name sits in another zone, e.g. Cloudflare's servers for a `.vn` domain).
     */
    private const int MAX_SERVER_DEPTH = 2;

    /** @var Closure(): float */
    private readonly Closure $clock;

    private float $deadline = 0.0;

    /** @var array<string, list<string>> the system resolver's answer per zone, asked once per lookup object */
    private array $zoneServers = [];

    /**
     * @var array<string, list<string>> addresses of name servers that came without glue, found
     *                                  through the walk, kept for this lookup object only
     */
    private array $serverAddresses = [];

    /**
     * @param  (Closure(): float)|null  $clock  monotonic seconds; tests pass a fake one
     */
    public function __construct(private readonly DnsTransport $transport, ?Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): float => hrtime(true) / 1e9;
    }

    #[\Override]
    public function addresses(string $host): array
    {
        $this->deadline = ($this->clock)() + self::CALL_BUDGET;
        $name = self::normalize($host);

        // Both families must be answered: a lost IPv6 answer could hide an address that still
        // points at another server, and the domain would pass as pointing here.
        $v4 = $this->resolve($name, 'A', 0);
        $v6 = $v4 === null ? null : $this->resolve($name, 'AAAA', 0);

        if ($v4 === null || $v6 === null) {
            return [];
        }

        $addresses = [];

        foreach ([...$v4, ...$v6] as $address) {
            $packed = inet_pton($address);

            // Through inet_pton/ntop so one IPv6 address always compares equal to itself.
            if ($packed !== false && ($normal = inet_ntop($packed)) !== false) {
                $addresses[$normal] = true;
            }
        }

        return array_keys($addresses);
    }

    #[\Override]
    public function txt(string $host): array
    {
        $this->deadline = ($this->clock)() + self::CALL_BUDGET;

        return array_map(trim(...), $this->resolve(self::normalize($host), 'TXT', 0) ?? []);
    }

    /**
     * The $type values of $name from its authoritative servers: a list (empty when the name or the
     * type does not exist there), or null when no authoritative answer was obtained.
     *
     * @return list<string>|null
     */
    private function resolve(string $name, string $type, int $depth): ?array
    {
        $seen = [];
        $steps = 0;
        $zone = null;
        $servers = [];

        while (true) {
            if (isset($seen[$name])) {
                return null; // an alias loop
            }

            $seen[$name] = true;

            // A first name, or an alias into another zone: start again above its registered name.
            if ($zone === null || ! self::within($name, $zone)) {
                $start = $this->start($name);

                if ($start === null) {
                    return null;
                }

                [$zone, $servers] = $start;
            }

            while (true) {
                $reply = $this->askAny($servers, $name, $type, $zone, $depth);

                if ($reply === null) {
                    return null;
                }

                if ($reply->authoritative) {
                    break;
                }

                // Not authoritative, so askAny vouched for it as a referral one zone deeper.
                $referral = self::referral($reply, $name, $zone);

                if ($referral === null || ++$steps > self::MAX_STEPS) {
                    return null;
                }

                [$zone, $servers] = $referral;
            }

            if ($reply->rcode === DnsReply::NXDOMAIN) {
                return [];
            }

            $values = [];
            $alias = null;

            foreach ($reply->answers as $record) {
                if ($record->name !== $name) {
                    continue;
                }

                if ($record->type === $type) {
                    $values[] = $record->value;
                } elseif ($record->type === 'CNAME' && $alias === null) {
                    $alias = $record->value;
                }
            }

            if ($values !== [] || $alias === null) {
                return $values;
            }

            if (++$steps > self::MAX_STEPS) {
                return null;
            }

            $name = $alias;
        }
    }

    /**
     * The zone directly above $name's registered name that has servers of its own, and those
     * servers' addresses from the system resolver (`vn` for `congty.vn`; `com.vn`, else `vn`, for
     * `congty.com.vn`).
     *
     * @return array{string, list<array{host: string, ips: list<string>}>}|null
     */
    private function start(string $name): ?array
    {
        $registrable = DomainName::registrable($name);
        $dot = strpos($registrable, '.');
        $zone = $dot === false ? '' : substr($registrable, $dot + 1);

        while ($zone !== '') {
            $ips = $this->zoneServers[$zone] ??= $this->transport->zoneServers($zone);

            if ($ips !== []) {
                return [$zone, [['host' => $zone, 'ips' => $ips]]];
            }

            $dot = strpos($zone, '.');
            $zone = $dot === false ? '' : substr($zone, $dot + 1);
        }

        return null;
    }

    /**
     * The first usable reply from $servers, trying each address in turn (a dead or lame server
     * falls through to the next): an authoritative answer, or a referral to a zone below $zone on
     * the way to $name. Null when none gave one within the budget.
     *
     * @param  list<array{host: string, ips: list<string>}>  $servers
     */
    private function askAny(array $servers, string $name, string $type, string $zone, int $depth): ?DnsReply
    {
        foreach ($servers as $server) {
            $ips = $server['ips'];

            if ($ips === []) {
                if ($depth >= self::MAX_SERVER_DEPTH || $this->remaining() <= 0) {
                    continue;
                }

                $ips = $this->serverAddresses[$server['host']] ??= $this->resolve($server['host'], 'A', $depth + 1) ?? [];
            }

            foreach ($ips as $ip) {
                if ($this->remaining() <= 0) {
                    return null;
                }

                if (! self::publicIpv4($ip)) {
                    continue;
                }

                $reply = $this->exchange($ip, $name, $type);

                if ($reply === null || ! in_array($reply->rcode, [DnsReply::NOERROR, DnsReply::NXDOMAIN], true)) {
                    continue;
                }

                if ($reply->authoritative || ($reply->rcode === DnsReply::NOERROR && self::referral($reply, $name, $zone) !== null)) {
                    return $reply;
                }
            }
        }

        return null;
    }

    /** One question to one server over UDP, again over TCP when the UDP reply was cut short. */
    private function exchange(string $ip, string $name, string $type): ?DnsReply
    {
        $reply = $this->transport->ask($ip, $name, $type, false, min(self::QUERY_TIMEOUT, $this->remaining()));

        if ($reply === null || ! $reply->truncated) {
            return $reply;
        }

        $timeout = min(self::QUERY_TIMEOUT, $this->remaining());

        if ($timeout <= 0) {
            return null;
        }

        $reply = $this->transport->ask($ip, $name, $type, true, $timeout);

        return $reply !== null && ! $reply->truncated ? $reply : null;
    }

    /**
     * The zone cut a non-authoritative reply delegates to, and its servers — only when the cut is
     * below $zone (progress, never sideways or up) and holds $name. Glue addresses are taken only
     * for server names inside $zone, the part the replying server is in charge of; the rest are
     * looked up through the walk.
     *
     * @return array{string, list<array{host: string, ips: list<string>}>}|null
     */
    private static function referral(DnsReply $reply, string $name, string $zone): ?array
    {
        $cut = null;
        $hosts = [];

        foreach ($reply->authority as $record) {
            if ($record->type !== 'NS' || ! self::within($name, $record->name) || ! self::below($record->name, $zone)) {
                continue;
            }

            if ($cut !== null && $record->name !== $cut) {
                continue;
            }

            $cut = $record->name;
            $hosts[$record->value] = [];
        }

        if ($cut === null) {
            return null;
        }

        foreach ($reply->additional as $record) {
            if ($record->type === 'A' && isset($hosts[$record->name]) && self::within($record->name, $zone)) {
                $hosts[$record->name][] = $record->value;
            }
        }

        $servers = [];

        foreach ($hosts as $host => $ips) {
            $servers[] = ['host' => (string) $host, 'ips' => $ips];
        }

        return [$cut, $servers];
    }

    private function remaining(): float
    {
        return $this->deadline - ($this->clock)();
    }

    /** $name is $zone or a name under it. */
    private static function within(string $name, string $zone): bool
    {
        return $name === $zone || str_ends_with($name, '.'.$zone);
    }

    /** $name is strictly under $zone. */
    private static function below(string $name, string $zone): bool
    {
        return str_ends_with($name, '.'.$zone);
    }

    /**
     * Name servers are asked only at public IPv4 addresses: a domain owner must not be able to make
     * the platform send packets to its own network (loopback, private, reserved ranges).
     */
    private static function publicIpv4(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    private static function normalize(string $host): string
    {
        return strtolower(rtrim(trim($host), '.'));
    }
}
