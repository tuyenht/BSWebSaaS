<?php

/*
 * A tiny SMTP server for the tests that need a real connection (SiteSmtpTransportTest), run as a
 * child process by LocalServer. It listens on every IPv4 address (so 127.0.0.1, 127.0.0.2… can be
 * told apart), on one port that offers STARTTLS and one that is TLS from the start; prints the ports
 * as JSON on its first line; writes one JSON line per mail taken to <dir>/requests.log and stops
 * when its parent closes its input, or after half an hour.
 *
 *   php smtp-fixture-server.php <dir>      <dir>/server.pem: its certificate and key
 */

declare(strict_types=1);

$dir = $argv[1];
$listen = static fn () => stream_socket_server('tcp://0.0.0.0:0', $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create(['ssl' => ['local_cert' => $dir.'/server.pem']]));
$smtp = $listen();
$smtps = $listen();

if ($smtp === false || $smtps === false) {
    fwrite(STDERR, "bind failed\n");
    exit(1);
}

$port = static fn ($server): int => (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);
fwrite(STDOUT, json_encode(['smtp' => $port($smtp), 'smtps' => $port($smtps)])."\n");
fflush(STDOUT);
stream_set_blocking(STDIN, false);

$until = time() + 1800;

while (time() < $until && ! feof(STDIN)) {
    fread(STDIN, 1);    // feof() sees a closed input only after a read
    $read = [$smtp, $smtps];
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
        if ($server !== $smtps || startTls($conn)) {
            talk($conn, $dir, $server === $smtps);
        }
        @fclose($conn);
    }
}

/** @param resource $conn */
function startTls($conn): bool
{
    return @stream_socket_enable_crypto($conn, true, STREAM_CRYPTO_METHOD_TLS_SERVER) === true;
}

/** @param resource $conn */
function talk($conn, string $dir, bool $tls): void
{
    @fwrite($conn, "220 fixture\r\n");
    while (($line = @fgets($conn)) !== false) {
        $verb = strtoupper(substr(rtrim($line), 0, 4));
        if ($verb === 'STAR') {
            @fwrite($conn, "220 go\r\n");
            if (! startTls($conn)) {
                return;
            }
            $tls = true;

            continue;
        }
        if ($verb === 'DATA') {
            @fwrite($conn, "354 go\r\n");
            while (($text = @fgets($conn)) !== false && rtrim($text) !== '.');
            $local = (string) stream_socket_get_name($conn, false);
            file_put_contents($dir.'/requests.log', json_encode(['to' => substr($local, 0, (int) strrpos($local, ':')), 'tls' => $tls])."\n", FILE_APPEND);
        }
        @fwrite($conn, match (true) {
            $verb === 'EHLO' && ! $tls => "250-fixture\r\n250 STARTTLS\r\n",
            $verb === 'QUIT' => "221 bye\r\n",
            default => "250 ok\r\n",
        });
    }
}
