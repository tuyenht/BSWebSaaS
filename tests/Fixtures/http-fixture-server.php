<?php

/*
 * A tiny HTTP server for the tests that need a real connection (SafeHttpConnectionTest), run as a
 * child process by LocalServer. It listens on one free port on every IPv4 address (so 127.0.0.1, 127.0.0.2… can be
 * told apart), on a TLS port, on [::1] where the machine has IPv6, and on a unix socket; prints the
 * ports as JSON on its first line; writes one JSON line per request to <dir>/requests.log and stops
 * when its parent closes its input, or after half an hour.
 *
 *   php http-fixture-server.php <dir>      <dir>/server.pem: certificate and key of the TLS port
 *
 *  - /redirect?to=<address>   302
 *  - /drip                    the headers at once, then one byte every 100 ms for 10 s
 *  - /big?bytes=N             N bytes with no announced length
 *  - /gzip?bytes=N            N bytes, sent compressed
 *  - /cut?status=N            announces 1000 bytes, sends 10
 *  - /early                   a 103 answer first, then «xin chào»
 *  - anything else            «xin chào»
 */

declare(strict_types=1);

$dir = $argv[1];
$tcp = stream_socket_server('tcp://0.0.0.0:0');
$tls = stream_socket_server('tcp://0.0.0.0:0', $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create(['ssl' => ['local_cert' => $dir.'/server.pem']]));
$unix = stream_socket_server('unix://'.$dir.'/server.sock');
$v6 = @stream_socket_server('tcp://[::1]:0');

if ($tcp === false || $tls === false || $unix === false) {
    fwrite(STDERR, "bind failed\n");
    exit(1);
}

$port = static fn ($server): int => $server === false ? 0 : (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);
fwrite(STDOUT, json_encode(['http' => $port($tcp), 'https' => $port($tls), 'ipv6' => $port($v6)])."\n");
fflush(STDOUT);
stream_set_blocking(STDIN, false);

$servers = array_values(array_filter([$tcp, $tls, $unix, $v6]));
$until = time() + 1800;

while (time() < $until && ! feof(STDIN)) {
    fread(STDIN, 1);    // feof() sees a closed input only after a read
    $read = $servers;
    $write = $except = null;
    if (@stream_select($read, $write, $except, 0, 100000) < 1) {
        continue;
    }
    foreach ($read as $server) {
        $conn = @stream_socket_accept($server, 1);
        if ($conn === false) {
            continue;
        }
        stream_set_timeout($conn, 2);
        if ($server !== $tls || @stream_socket_enable_crypto($conn, true, STREAM_CRYPTO_METHOD_TLS_SERVER) === true) {
            answer($conn, $dir);
        }
        @fclose($conn);
    }
}

/** @param resource $conn */
function answer($conn, string $dir): void
{
    $line = rtrim((string) @fgets($conn));
    $host = '';
    while (($header = rtrim((string) @fgets($conn))) !== '') {
        if (stripos($header, 'Host:') === 0) {
            $host = trim(substr($header, 5));
        }
    }
    if ($line === '') {
        return;    // connected, then left without a request
    }

    $local = (string) stream_socket_get_name($conn, false);
    $address = str_contains($local, ':') ? substr($local, 0, (int) strrpos($local, ':')) : 'unix';
    file_put_contents($dir.'/requests.log', json_encode(['to' => $address, 'line' => $line, 'host' => $host])."\n", FILE_APPEND);

    $target = explode(' ', $line)[1] ?? '/';
    parse_str((string) parse_url($target, PHP_URL_QUERY), $query);
    $send = static fn (string $bytes): bool => @fwrite($conn, $bytes) === strlen($bytes);
    $head = static fn (int $status, string ...$headers): string => 'HTTP/1.1 '.$status." Answer\r\n".implode('', array_map(static fn (string $h): string => $h."\r\n", $headers))."Connection: close\r\n\r\n";

    switch (parse_url($target, PHP_URL_PATH)) {
        case '/redirect':
            $send($head(302, 'Location: '.$query['to'], 'Content-Length: 0'));

            return;
        case '/drip':
            $send($head(200));
            for ($i = 0; $i < 100 && $send('x'); $i++) {
                usleep(100000);
            }

            return;
        case '/big':
            $send($head(200));
            for ($left = (int) $query['bytes']; $left > 0 && $send(str_repeat('x', min($left, 65536))); $left -= 65536);

            return;
        case '/gzip':
            $body = (string) gzencode(str_repeat('x', (int) $query['bytes']));
            $send($head(200, 'Content-Encoding: gzip', 'Content-Length: '.strlen($body)).$body);

            return;
        case '/cut':
            $send($head((int) $query['status'], 'Content-Length: 1000').'0123456789');

            return;
        case '/early':
            $send("HTTP/1.1 103 Early Hints\r\nLink: </a.css>; rel=preload\r\n\r\n".$head(200, 'Content-Length: 9').'xin chào');

            return;
        default:
            $send($head(200, 'Content-Length: 9').'xin chào');
    }
}
