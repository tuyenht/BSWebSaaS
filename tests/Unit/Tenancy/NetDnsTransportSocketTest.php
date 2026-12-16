<?php

declare(strict_types=1);

use App\Modules\Tenancy\Domains\DnsRecord;
use App\Modules\Tenancy\Domains\DnsReply;
use App\Modules\Tenancy\Domains\NetDnsTransport;

/*
 * NetDnsTransport over real sockets: a small DNS server (tests/Fixtures/dns-fixture-server.php) runs
 * as a child process on 127.0.0.1, on one free port for both UDP and TCP. The address guard that
 * keeps loopback and private servers out lives in AuthoritativeDnsLookup, which these tests do not
 * go through; the transport itself only talks to the address it is given.
 */

/** @var array{process: resource, pipes: array<int, resource>, port: int}|null */
$dnsFixture = null;

beforeAll(function () use (&$dnsFixture): void {
    $pipes = [];
    $process = proc_open([PHP_BINARY, __DIR__.'/../../Fixtures/dns-fixture-server.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

    if (! is_resource($process)) {
        throw new RuntimeException('the DNS fixture server did not start');
    }

    $read = [$pipes[1]];
    $write = null;
    $except = null;

    if (stream_select($read, $write, $except, 10) < 1) {
        throw new RuntimeException('the DNS fixture server printed no port: '.stream_get_contents($pipes[2]));
    }

    $port = (int) trim((string) fgets($pipes[1]));

    if ($port < 1) {
        throw new RuntimeException('the DNS fixture server failed: '.stream_get_contents($pipes[2]));
    }

    $dnsFixture = ['process' => $process, 'pipes' => $pipes, 'port' => $port];
});

afterAll(function () use (&$dnsFixture): void {
    if ($dnsFixture === null) {
        return;
    }

    fclose($dnsFixture['pipes'][0]);   // the server stops when its input closes
    proc_terminate($dnsFixture['process']);
    proc_close($dnsFixture['process']);
    $dnsFixture = null;
});

/** @param list<string>|null $resolvers */
function fixtureTransport(int $port, ?array $resolvers = ['127.0.0.1'], string $resolvConf = '/etc/resolv.conf'): NetDnsTransport
{
    return new NetDnsTransport($resolvers, $port, $resolvConf);
}

/**
 * @param  list<DnsRecord>  $records
 * @return list<string>
 */
function fixtureValues(array $records, string $type): array
{
    return array_values(array_map(fn (DnsRecord $r): string => $r->value, array_filter($records, fn (DnsRecord $r): bool => $r->type === $type)));
}

it('asks one server over UDP with recursion off and skips a reply that carries another id', function () use (&$dnsFixture): void {
    // The fixture answers udp.example only when recursion is off, and sends a stray reply first.
    $reply = fixtureTransport($dnsFixture['port'])->ask('127.0.0.1', 'udp.example', 'A', false, 2.0);

    expect($reply)->toBeInstanceOf(DnsReply::class)
        ->and($reply?->authoritative)->toBeTrue()
        ->and($reply?->truncated)->toBeFalse()
        ->and(fixtureValues($reply !== null ? $reply->answers : [], 'A'))->toBe(['192.0.2.1']);
});

it('reports a reply cut short over UDP, and gets the whole answer over TCP', function () use (&$dnsFixture): void {
    $transport = fixtureTransport($dnsFixture['port']);

    $udp = $transport->ask('127.0.0.1', 'big.example', 'TXT', false, 2.0);
    $tcp = $transport->ask('127.0.0.1', 'big.example', 'TXT', true, 2.0);

    expect($udp?->truncated)->toBeTrue()
        ->and($tcp?->truncated)->toBeFalse()
        ->and($tcp?->authoritative)->toBeTrue()
        ->and(fixtureValues($tcp !== null ? $tcp->answers : [], 'TXT'))->toBe(['proof-value']);
});

it('gives up on a server that never answers within the time given', function () use (&$dnsFixture): void {
    $transport = fixtureTransport($dnsFixture['port']);
    $start = hrtime(true);

    $udp = $transport->ask('127.0.0.1', 'slow.example', 'A', false, 0.5);
    $tcp = $transport->ask('127.0.0.1', 'slow.example', 'A', true, 0.5);

    expect($udp)->toBeNull()
        ->and($tcp)->toBeNull()
        ->and((hrtime(true) - $start) / 1e9)->toBeLessThan(2.0);
});

it('asks the resolver for a zone\'s servers with recursion on, using glue and following an alias', function () use (&$dnsFixture): void {
    // The fixture answers these only when recursion is on.
    $servers = fixtureTransport($dnsFixture['port'])->zoneServers('vn', 2.0);

    expect($servers)->toEqualCanonicalizing(['45.1.0.1', '45.1.0.2']);
});

it('reads the resolver from a resolv.conf file', function () use (&$dnsFixture): void {
    $conf = tempnam(sys_get_temp_dir(), 'resolv');
    file_put_contents((string) $conf, "# test\nnameserver ::1\nnameserver 127.0.0.1\noptions ndots:1\n");

    try {
        $servers = fixtureTransport($dnsFixture['port'], null, (string) $conf)->zoneServers('vn', 2.0);
    } finally {
        unlink((string) $conf);
    }

    expect($servers)->toEqualCanonicalizing(['45.1.0.1', '45.1.0.2']);
});

it('tells a zone without servers of its own from a resolver that gives no answer', function () use (&$dnsFixture): void {
    $transport = fixtureTransport($dnsFixture['port']);
    $start = hrtime(true);

    expect($transport->zoneServers('nozone.vn', 2.0))->toBe([])
        ->and($transport->zoneServers('slow.vn', 0.5))->toBeNull()
        ->and($transport->zoneServers('refused.vn', 2.0))->toBeNull()
        ->and((hrtime(true) - $start) / 1e9)->toBeLessThan(3.0);
});

it('reads a resolv.conf that named no resolver again on the next call', function () use (&$dnsFixture): void {
    $conf = tempnam(sys_get_temp_dir(), 'resolv');
    file_put_contents((string) $conf, "# no resolver yet\n");
    $transport = fixtureTransport($dnsFixture['port'], null, (string) $conf);

    try {
        $before = $transport->zoneServers('vn', 2.0);
        file_put_contents((string) $conf, "nameserver 127.0.0.1\n");
        $after = $transport->zoneServers('vn', 2.0);
    } finally {
        unlink((string) $conf);
    }

    expect($before)->toBeNull()
        ->and($after)->toEqualCanonicalizing(['45.1.0.1', '45.1.0.2']);
});
