<?php

/*
 * A tiny DNS server on 127.0.0.1 for the socket tests of NetDnsTransport, run as a child process
 * (tests/Unit/Tenancy/NetDnsTransportSocketTest.php). It listens on one free port over UDP and TCP,
 * prints that port on its first line, answers the fixed questions below and exits after a minute or
 * when its parent closes its input.
 *
 *  - udp.example A (recursion off only): first a reply with the wrong id, then the real one.
 *  - big.example TXT: over UDP a cut-short reply, over TCP the whole record.
 *  - slow.example, slow.vn: never answered.
 *  - vn NS (recursion on only): two servers, glue for one; b.dns.vn A: an alias, then its address.
 *  - nozone.vn NS (recursion on only): an empty answer.
 *  - anything else: REFUSED.
 */

declare(strict_types=1);

// A free UDP port, then TCP on the same port; another process may hold that TCP port, so the pair
// is bound again on a fresh port (up to 10 tries).
$udp = false;
$tcp = false;
$port = 0;
$error = '';

for ($try = 0; $try < 10; $try++) {
    $udp = @stream_socket_server('udp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND);
    $local = $udp === false ? false : stream_socket_get_name($udp, false);

    if ($udp === false || $local === false) {
        if ($udp !== false) {
            fclose($udp);
            $udp = false;
        }

        continue;
    }

    $port = (int) substr((string) strrchr($local, ':'), 1);
    $tcp = @stream_socket_server('tcp://127.0.0.1:'.$port, $errno, $error);

    if ($tcp !== false) {
        break;
    }

    fclose($udp);
    $udp = false;
}

if ($udp === false || $tcp === false) {
    fwrite(STDERR, "bind failed: {$error}\n");
    exit(1);
}

fwrite(STDOUT, $port."\n");
fflush(STDOUT);
stream_set_blocking(STDIN, false);

$until = time() + 60;

while (time() < $until && ! feof(STDIN)) {
    $read = [$udp, $tcp];
    $write = null;
    $except = null;

    if (@stream_select($read, $write, $except, 0, 200000) < 1) {
        continue;
    }

    foreach ($read as $socket) {
        if ($socket === $udp) {
            $query = stream_socket_recvfrom($udp, 65535, 0, $peer);

            foreach (fixtureAnswer((string) $query, false) as $reply) {
                stream_socket_sendto($udp, $reply, 0, $peer);
            }

            continue;
        }

        $conn = @stream_socket_accept($tcp, 1);

        if ($conn === false) {
            continue;
        }

        $prefix = fread($conn, 2);
        $length = is_string($prefix) && strlen($prefix) === 2 ? unpack('n', $prefix)[1] : 0;
        $query = '';

        while (strlen($query) < $length && ! feof($conn)) {
            $query .= (string) fread($conn, $length - strlen($query));
        }

        foreach (fixtureAnswer($query, true) as $reply) {
            fwrite($conn, pack('n', strlen($reply)).$reply);
        }

        fclose($conn);
    }
}

/** @return list<string> the replies to send, in order */
function fixtureAnswer(string $query, bool $overTcp): array
{
    if (strlen($query) < 17) {
        return [];
    }

    $id = unpack('n', substr($query, 0, 2))[1];
    $rd = ord($query[2]) & 0x01;
    $offset = 12;
    $labels = [];

    while ($offset < strlen($query) && ($length = ord($query[$offset])) > 0) {
        $labels[] = substr($query, $offset + 1, $length);
        $offset += $length + 1;
    }

    $question = substr($query, 12, $offset + 5 - 12);
    $qname = strtolower(implode('.', $labels));
    $qtype = unpack('n', substr($query, $offset + 1, 2))[1];

    $reply = static fn (int $id, int $flags, array $answers = [], array $additional = []): string => pack('nnnnnn', $id, 0x8000 | $flags | ($rd << 8), 1, count($answers), 0, count($additional))
        .$question.implode('', $answers).implode('', $additional);

    return match (true) {
        $qname === 'udp.example' && $qtype === 1 && $rd === 0 => [
            $reply(($id + 1) % 65536, 0x0400, [fixtureRecord('udp.example', 1, (string) inet_pton('192.0.2.66'))]),
            $reply($id, 0x0400, [fixtureRecord('udp.example', 1, (string) inet_pton('192.0.2.1'))]),
        ],
        $qname === 'big.example' && $qtype === 16 && ! $overTcp => [$reply($id, 0x0400 | 0x0200)],
        $qname === 'big.example' && $qtype === 16 => [$reply($id, 0x0400, [fixtureRecord('big.example', 16, "\x0bproof-value")])],
        $qname === 'slow.example', $qname === 'slow.vn' => [],
        $qname === 'vn' && $qtype === 2 && $rd === 1 => [$reply($id, 0x0080, [
            fixtureRecord('vn', 2, fixtureName('a.dns.vn')),
            fixtureRecord('vn', 2, fixtureName('b.dns.vn')),
        ], [fixtureRecord('a.dns.vn', 1, (string) inet_pton('45.1.0.1'))])],
        $qname === 'b.dns.vn' && $qtype === 1 && $rd === 1 => [$reply($id, 0x0080, [
            fixtureRecord('b.dns.vn', 5, fixtureName('c.dns.vn')),
            fixtureRecord('c.dns.vn', 1, (string) inet_pton('45.1.0.2')),
        ])],
        $qname === 'nozone.vn' && $qtype === 2 && $rd === 1 => [$reply($id, 0x0080)],
        default => [$reply($id, 5)],
    };
}

function fixtureName(string $name): string
{
    $wire = '';

    foreach (explode('.', $name) as $label) {
        $wire .= chr(strlen($label)).$label;
    }

    return $wire."\x00";
}

function fixtureRecord(string $name, int $type, string $data): string
{
    return fixtureName($name).pack('nnNn', $type, 1, 300, strlen($data)).$data;
}
