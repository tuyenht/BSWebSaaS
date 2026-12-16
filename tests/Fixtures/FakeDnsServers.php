<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use App\Modules\Tenancy\Domains\DnsRecord;
use App\Modules\Tenancy\Domains\DnsReply;
use App\Modules\Tenancy\Domains\DnsTransport;

/**
 * Name servers for tests of the authoritative lookup: each server answers only what a test put in,
 * on a fake clock, so referrals, aliases, dead servers and the time budget run without the network.
 */
final class FakeDnsServers implements DnsTransport
{
    /** Seconds the fake clock moves for a reply that comes back. */
    public const float ROUND_TRIP = 0.05;

    public float $now = 1000.0;

    /** @var list<array{server: string, name: string, type: string, tcp: bool}> every question asked */
    public array $asked = [];

    /** @var array<string, list<string>> zone => its servers, as the system resolver would answer */
    public array $zones = [];

    /** @var list<string> zones the system resolver gives no answer for (unknown) */
    public array $failingZones = [];

    /** Seconds the system resolver takes per zone asked; past the time given it answers nothing. */
    public float $zoneDelay = 0.0;

    /** @var array<string, float> the same, for one zone */
    public array $zoneDelays = [];

    /** @var list<array{zone: string, timeout: float}> every zone asked of the system resolver */
    public array $zonesAsked = [];

    /** @var list<string> servers that never reply: each question costs its whole timeout */
    public array $dead = [];

    /** @var list<string> questions ("name TYPE") no server replies to, the same way */
    public array $deadQuestions = [];

    /** @var array<string, array<string, DnsReply>> server => "name TYPE" (or "tcp name TYPE") => reply */
    private array $replies = [];

    /** @var array<string, list<array{string, DnsReply}>> server => [zone cut, referral] for any name under the cut */
    private array $referrals = [];

    public function clock(): float
    {
        return $this->now;
    }

    public function zone(string $zone, string ...$servers): self
    {
        $this->zones[$zone] = array_values($servers);

        return $this;
    }

    public function answer(string $server, string $name, string $type, DnsReply $reply, bool $tcp = false): self
    {
        $this->replies[$server][($tcp ? 'tcp ' : '').$name.' '.$type] = $reply;

        return $this;
    }

    /**
     * $server refers every name under $cut to the name servers $ns (name => glue addresses).
     *
     * @param  array<string, list<string>>  $ns
     */
    public function delegate(string $server, string $cut, array $ns): self
    {
        $this->referrals[$server][] = [$cut, self::referral($cut, $ns)];

        return $this;
    }

    /**
     * An authoritative reply with these answers.
     *
     * @param  list<array{string, string, string}>  $answers  [name, type, value]
     */
    public static function aa(array $answers = [], int $rcode = DnsReply::NOERROR): DnsReply
    {
        return new DnsReply(true, rcode: $rcode, answers: self::records($answers));
    }

    /**
     * A referral to $cut's servers.
     *
     * @param  array<string, list<string>>  $ns  server name => glue addresses
     */
    public static function referral(string $cut, array $ns): DnsReply
    {
        $authority = [];
        $additional = [];

        foreach ($ns as $host => $glue) {
            $authority[] = [$cut, 'NS', $host];

            foreach ($glue as $ip) {
                $additional[] = [$host, 'A', $ip];
            }
        }

        return new DnsReply(false, authority: self::records($authority), additional: self::records($additional));
    }

    #[\Override]
    public function ask(string $server, string $name, string $type, bool $overTcp, float $timeout): ?DnsReply
    {
        $this->asked[] = ['server' => $server, 'name' => $name, 'type' => $type, 'tcp' => $overTcp];

        if (in_array($server, $this->dead, true) || in_array($name.' '.$type, $this->deadQuestions, true)) {
            $this->now += $timeout;

            return null;
        }

        $this->now += self::ROUND_TRIP;

        if ($overTcp && isset($this->replies[$server]['tcp '.$name.' '.$type])) {
            return $this->replies[$server]['tcp '.$name.' '.$type];
        }

        if (isset($this->replies[$server][$name.' '.$type])) {
            return $this->replies[$server][$name.' '.$type];
        }

        foreach ($this->referrals[$server] ?? [] as [$cut, $reply]) {
            if ($name === $cut || str_ends_with($name, '.'.$cut)) {
                return $reply;
            }
        }

        // The server is in charge but has nothing of this type: an empty authoritative reply.
        return isset($this->replies[$server]) ? self::aa() : null;
    }

    #[\Override]
    public function zoneServers(string $zone, float $timeout): ?array
    {
        $this->zonesAsked[] = ['zone' => $zone, 'timeout' => $timeout];

        $delay = $this->zoneDelays[$zone] ?? $this->zoneDelay;

        if ($delay >= $timeout) {
            $this->now += $timeout;

            return null;
        }

        $this->now += $delay;

        if (in_array($zone, $this->failingZones, true)) {
            return null;
        }

        return $this->zones[$zone] ?? [];
    }

    /**
     * @param  list<array{string, string, string}>  $records
     * @return list<DnsRecord>
     */
    private static function records(array $records): array
    {
        return array_map(static fn (array $r): DnsRecord => new DnsRecord($r[0], $r[1], $r[2]), $records);
    }
}
