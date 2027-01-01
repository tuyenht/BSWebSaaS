<?php

/*
 * A server that takes its time, for the tests of the time limits of calls to other services, run as a child
 * process by LocalServer. One connection at a time, on a port for each way of being slow; prints the ports as JSON
 * on its first line and stops when its parent closes its input, or after half an hour.
 *
 *   gives     HTTP: answers at once, then hands out a body of 4 000 bytes in ten pieces, 0.3 s apart
 *   takes     HTTP: takes a body of any size in, 1 MB every 0.3 s, then answers
 *   greets    SMTP: greets, then never says another word
 *   answers   SMTP: gives every answer after 0.4 s; one line to <dir>/requests.log for each mail taken
 *
 *   confirms  SMTP: answers at once, but says only after 2 s that it took the mail; logs it as above
 *   hushes    SMTP: answers the greeting at once, then never says another word
 *   refuses   SMTP: refuses the greeting after 2 s, then never says another word
 *   encrypts  SMTP: gives every answer after 0.8 s, offers STARTTLS, then never begins it
 *
 *   php slow-fixture-server.php <dir>
 */

declare(strict_types=1);

$dir = $argv[1];
$servers = $ports = [];
foreach (['gives', 'takes', 'greets', 'answers', 'confirms', 'hushes', 'refuses', 'encrypts'] as $way) {
    $server = stream_socket_server('tcp://127.0.0.1:0');
    if ($server === false) {
        fwrite(STDERR, "bind failed\n");
        exit(1);
    }
    $servers[$way] = $server;
    $ports[$way] = (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);
}
fwrite(STDOUT, json_encode($ports)."\n");
fflush(STDOUT);
stream_set_blocking(STDIN, false);

$until = time() + 1800;

while (time() < $until && ! feof(STDIN)) {
    fread(STDIN, 1);    // feof() sees a closed input only after a read
    $read = $servers;
    $write = $except = null;
    if (@stream_select($read, $write, $except, 0, 100000) < 1) {
        continue;
    }
    foreach ($read as $way => $server) {
        $conn = @stream_socket_accept($server, 1);
        if ($conn !== false) {
            stream_set_timeout($conn, 20);
            $way($conn, $dir);
            @fclose($conn);
        }
    }
}

/** @param resource $conn */
function head($conn): int
{
    $length = 0;
    while (($line = fgets($conn)) !== false && rtrim($line) !== '') {
        if (preg_match('/^content-length:\s*(\d+)/i', $line, $m) === 1) {
            $length = (int) $m[1];
        } elseif (preg_match('/^expect:/i', $line) === 1) {
            fwrite($conn, "HTTP/1.1 100 Continue\r\n\r\n");
        }
    }

    return $length;
}

/** @param resource $conn */
function gives($conn): void
{
    head($conn);
    fwrite($conn, "HTTP/1.1 200 OK\r\nContent-Length: 4000\r\nConnection: close\r\n\r\n");
    for ($i = 0; $i < 10; $i++) {
        usleep(300_000);
        @fwrite($conn, str_repeat('a', 400));
    }
}

/** @param resource $conn */
function takes($conn): void
{
    $left = head($conn);
    while ($left > 0 && ! feof($conn)) {
        usleep(300_000);
        $piece = min($left, 1024 * 1024);
        while ($piece > 0 && ($got = fread($conn, min(65536, $piece))) !== false && $got !== '') {
            $piece -= strlen($got);
            $left -= strlen($got);
        }
    }
    @fwrite($conn, "HTTP/1.1 200 OK\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
}

/** @param resource $conn */
function greets($conn): void
{
    fwrite($conn, "220 fixture\r\n");
    while (fgets($conn) !== false);
}

/** @param resource $conn */
function confirms($conn, string $dir): void
{
    answers($conn, $dir, 0, 2_000_000);
}

/** @param resource $conn */
function hushes($conn, string $dir, int $after = 0, string $answer = '250 ok'): void
{
    fwrite($conn, "220 fixture\r\n");
    fgets($conn);
    usleep($after);
    @fwrite($conn, $answer."\r\n");
    while (@fgets($conn) !== false);
}

/** @param resource $conn */
function refuses($conn, string $dir): void
{
    hushes($conn, $dir, 2_000_000, '502 no');
}

/** @param resource $conn */
function encrypts($conn): void
{
    usleep(800_000);
    @fwrite($conn, "220 fixture\r\n");
    while (($line = @fgets($conn)) !== false) {
        usleep(800_000);
        if (! str_starts_with($line, 'EHLO')) {
            @fwrite($conn, "220 go\r\n");
            while (@fgets($conn) !== false);

            return;
        }
        @fwrite($conn, "250-fixture\r\n250 STARTTLS\r\n");
    }
}

/** @param resource $conn */
function answers($conn, string $dir, int $each = 400_000, int $last = 400_000): void
{
    usleep($each);
    @fwrite($conn, "220 fixture\r\n");
    while (($line = @fgets($conn)) !== false) {
        $verb = strtoupper(substr(rtrim($line), 0, 4));
        usleep($each);
        if ($verb === 'DATA') {
            @fwrite($conn, "354 go\r\n");
            while (($text = @fgets($conn)) !== false && rtrim($text) !== '.');
            file_put_contents($dir.'/requests.log', json_encode(['mail' => true])."\n", FILE_APPEND);
            usleep($last);
        }
        @fwrite($conn, $verb === 'QUIT' ? "221 bye\r\n" : "250 ok\r\n");
    }
}
