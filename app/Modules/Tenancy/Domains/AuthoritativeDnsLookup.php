<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Domains;

use App\Modules\Shared\Http\SafeHttp;
use Closure;

/**
 * DnsLookup that asks the name servers in charge of a name, never a caching resolver, so a change
 * the customer just made counts at once and a domain that moved away stops counting at once
 * (design.md §28: the anti-takeover check must read the zone as it is now).
 *
 * The walk: the servers of the zone above the registered name (`vn` for `congty.vn`, asked of the
 * system's resolver, the only cached step) are asked with recursion off; their referral names the
 * domain's own servers, which are asked in turn. Referrals into deeper zones and aliases (CNAME,
 * into any zone) are followed, at most MAX_STEPS of them. Only a reply with the AA flag is taken as
 * an answer. Name servers are asked over IPv4 only: a domain whose servers have IPv6 addresses only
 * gets no answer.
 *
 * Three outcomes are kept apart (DnsLookup): a definite answer — a list, empty when the name has
 * nothing there or when its aliases loop or run past the step limit; for addresses(), false when
 * every server of its zone replied and none is in charge of it (lame, refusing, failing; txt() reads
 * that as an empty list) — and no answer at all (every server silent or one of them silent, the
 * time spent): null, "unknown". There is no fallback to a caching resolver.
 *
 * One lookup object may serve a whole run over many names: it keeps what it learned about name
 * servers, but only what it learned for sure — a failure is never kept, so one timeout never
 * spoils the names asked after it.
 *
 * Servers a zone names are its owner's to choose, so one step asks at most MAX_SERVERS of the name
 * servers a referral names, and at most MAX_ADDRESSES_PER_SERVER addresses of each (glue, or found
 * through the walk): a hostile zone cannot make the platform send questions to many addresses of its
 * choosing. The servers of the zone above the registered name come from the system's resolver and
 * are not the domain's to choose: they are not capped.
 *
 * Time: every addresses()/txt() call has CALL_BUDGET seconds, the system resolver's step included,
 * and never more than the DnsDeadline in force leaves (a domain check shares one between all its
 * lookups).
 */
final class AuthoritativeDnsLookup implements DnsLookup
{
    /** Referrals plus aliases followed for one name. */
    public const int MAX_STEPS = 8;

    /** Name servers asked, at most, of those one referral names. */
    public const int MAX_SERVERS = 4;

    /** Addresses asked, at most, of one name server named by a referral. */
    public const int MAX_ADDRESSES_PER_SERVER = 2;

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

    /**
     * @var array<string, list<string>> the system resolver's servers per zone, kept for this lookup
     *                                  object once found (never an empty or failed answer)
     */
    private array $zoneServers = [];

    /**
     * @var array<string, list<string>> addresses of name servers that came without glue, found
     *                                  through the walk, kept for this lookup object once found
     *                                  (never an empty or failed answer)
     */
    private array $serverAddresses = [];

    /**
     * @param  (Closure(): float)|null  $clock  monotonic seconds; tests pass a fake one
     * @param  DnsDeadline|null  $limit  the time limit shared with the caller's other lookups
     */
    public function __construct(
        private readonly DnsTransport $transport,
        ?Closure $clock = null,
        private readonly ?DnsDeadline $limit = null,
    ) {
        $this->clock = $clock ?? static fn (): float => hrtime(true) / 1e9;
    }

    #[\Override]
    public function addresses(string $host): array|false|null
    {
        if (! $this->begin()) {
            return null;
        }

        $name = self::normalize($host);

        // Both families must be answered: a lost IPv6 answer could hide an address that still
        // points at another server, and the domain would pass as pointing here. A family whose
        // servers are all lame fails the whole name — never "pointing" on the other family alone.
        $v4 = $this->resolve($name, 'A', 0);
        $v6 = is_array($v4) ? $this->resolve($name, 'AAAA', 0) : $v4;

        if ($v4 === null || $v6 === null) {
            return null;
        }

        if ($v4 === false || $v6 === false) {
            return false;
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
    public function txt(string $host): ?array
    {
        if (! $this->begin()) {
            return null;
        }

        $values = $this->resolve(self::normalize($host), 'TXT', 0);

        if ($values === false) {
            return [];
        }

        return $values === null ? null : array_map(trim(...), $values);
    }

    /**
     * Start one call's clock: CALL_BUDGET, or less when the shared limit leaves less. False when no
     * time is left at all.
     */
    private function begin(): bool
    {
        $budget = self::CALL_BUDGET;
        $left = $this->limit?->remaining();

        if ($left !== null) {
            $budget = min($budget, $left);
        }

        $this->deadline = ($this->clock)() + $budget;

        return $budget > 0;
    }

    /**
     * The $type values of $name from its authoritative servers: a list (empty when the name or the
     * type does not exist there, or when its aliases loop or run past the step limit); false when
     * every server of a zone on the way replied and none was in charge of the name (askAny); null
     * when no answer was obtained.
     *
     * @return list<string>|false|null
     */
    private function resolve(string $name, string $type, int $depth): array|false|null
    {
        $seen = [];
        $steps = 0;
        $zone = null;
        $servers = [];

        while (true) {
            if (isset($seen[$name])) {
                return []; // an alias loop: the zones answered, and the name leads nowhere
            }

            $seen[$name] = true;

            // A first name, or an alias into another zone: start again above its registered name.
            if ($zone === null || ! self::within($name, $zone)) {
                $start = $this->start($name);

                if ($start === null) {
                    return null;
                }

                if ($start === false) {
                    return [];
                }

                [$zone, $servers] = $start;
            }

            while (true) {
                $reply = $this->askAny($servers, $name, $type, $zone, $depth);

                if ($reply === null) {
                    return null;
                }

                // Every server answered, and none is in charge of the name: a definite failure.
                if ($reply === false) {
                    return false;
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
                return [];
            }

            $name = $alias;
        }
    }

    /**
     * The zone directly above $name's registered name that has servers of its own, and those
     * servers' addresses from the system resolver (`vn` for `congty.vn`; `com.vn`, else `vn`, for
     * `congty.com.vn`). False when the resolver said no zone above has servers (the name cannot
     * exist); null when it could not say within the time left.
     *
     * @return array{string, list<array{host: string, ips: list<string>}>}|false|null
     */
    private function start(string $name): array|false|null
    {
        $registrable = DomainName::registrable($name);
        $dot = strpos($registrable, '.');
        $zone = $dot === false ? '' : substr($registrable, $dot + 1);
        $unknown = false;

        while ($zone !== '') {
            $ips = $this->zoneServers[$zone] ?? null;

            if ($ips === null) {
                $left = $this->remaining();
                $ips = $left > 0 ? $this->transport->zoneServers($zone, $left) : null;

                // Only a list of servers is kept: a failure, or "none", is asked again next time.
                if ($ips !== null && $ips !== []) {
                    $this->zoneServers[$zone] = $ips;
                }
            }

            if ($ips !== null && $ips !== []) {
                return [$zone, [['host' => $zone, 'ips' => $ips]]];
            }

            $unknown = $unknown || $ips === null;
            $dot = strpos($zone, '.');
            $zone = $dot === false ? '' : substr($zone, $dot + 1);
        }

        return $unknown ? null : false;
    }

    /**
     * The first usable reply from $servers, trying each address in turn (a dead or lame server
     * falls through to the next): an authoritative answer, or a referral to a zone below $zone on
     * the way to $name.
     *
     * When none gives one, two cases are kept apart:
     *  - false, a definite answer: every server asked replied, and every reply was lame — refused,
     *    failed, not authoritative, or a referral that leads nowhere. The name has no working
     *    servers, as surely as if it did not exist;
     *  - null, unknown: no server replied, or one stayed silent (a timeout, an unreachable
     *    address, an address that could not be found in time), or the time ran out. A silent
     *    server might have answered.
     *
     * @param  list<array{host: string, ips: list<string>}>  $servers
     */
    private function askAny(array $servers, string $name, string $type, string $zone, int $depth): DnsReply|false|null
    {
        $replied = false;
        $silent = false;

        foreach ($servers as $server) {
            $ips = $server['ips'];

            if ($ips === []) {
                if ($depth >= self::MAX_SERVER_DEPTH || $this->remaining() <= 0) {
                    $silent = true;

                    continue;
                }

                $found = $this->serverAddresses[$server['host']] ?? $this->resolve($server['host'], 'A', $depth + 1);
                $silent = $silent || $found === null;
                $ips = is_array($found) ? array_slice($found, 0, self::MAX_ADDRESSES_PER_SERVER) : [];

                // Only addresses found are kept: a failure is tried again for the next name.
                if ($ips !== []) {
                    $this->serverAddresses[$server['host']] = $ips;
                }
            }

            foreach ($ips as $ip) {
                if ($this->remaining() <= 0) {
                    return null;
                }

                if (! self::globalIpv4($ip)) {
                    continue;
                }

                $reply = $this->exchange($ip, $name, $type);

                if ($reply === null) {
                    $silent = true;

                    continue;
                }

                $replied = true;

                if (! in_array($reply->rcode, [DnsReply::NOERROR, DnsReply::NXDOMAIN], true)) {
                    continue;
                }

                if ($reply->authoritative || ($reply->rcode === DnsReply::NOERROR && self::referral($reply, $name, $zone) !== null)) {
                    return $reply;
                }
            }
        }

        return $replied && ! $silent ? false : null;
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
     * looked up through the walk. At most MAX_SERVERS servers, the first named, with at most
     * MAX_ADDRESSES_PER_SERVER glue addresses each.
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

            if (($cut !== null && $record->name !== $cut) || (! isset($hosts[$record->value]) && count($hosts) >= self::MAX_SERVERS)) {
                continue;
            }

            $cut = $record->name;
            $hosts[$record->value] = [];
        }

        if ($cut === null) {
            return null;
        }

        foreach ($reply->additional as $record) {
            if ($record->type === 'A' && isset($hosts[$record->name]) && self::within($record->name, $zone)
                && count($hosts[$record->name]) < self::MAX_ADDRESSES_PER_SERVER) {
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
     * Name servers are asked only at globally routable IPv4 addresses: a domain owner must not be
     * able to make the platform send packets to its own network (loopback, private, reserved, the
     * shared CGNAT range 100.64/10, the 192.0.0.0/24 protocol block — RFC 6890 "not global") nor to a
     * multicast group. What is public is SafeHttp's rule, the same for every outbound address.
     */
    private static function globalIpv4(string $ip): bool
    {
        return ! str_contains($ip, ':') && SafeHttp::isPublicIp($ip);
    }

    private static function normalize(string $host): string
    {
        return strtolower(rtrim(trim($host), '.'));
    }
}
