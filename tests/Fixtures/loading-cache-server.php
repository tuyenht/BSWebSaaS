<?php

/*
 * A cache server that is still reading its data back after a restart, for CacheServerLoadingTest: run as a child
 * process by LocalServer. It stands in front of the real server of the tests. While <dir>/refusals holds a number
 * above 0 it answers a data command as a loading server does («-LOADING …») and counts the number down; the commands
 * a loading server does run (signing in, choosing a database, opening a transaction…) and everything after that go
 * to the real server and its answer comes back.
 *
 * It prints its port as JSON on its first line, writes one JSON line per command to <dir>/requests.log, and stops
 * when its parent closes its input, or after half an hour.
 *
 *   php loading-cache-server.php <dir>
 *
 *  - <dir>/upstream   «host:port» of the real server
 *  - <dir>/refusals   how many more data commands it refuses
 *  - <dir>/cut        while it exists, the next data command gets no answer: its connection is closed, once
 */

declare(strict_types=1);

const RUNS_WHILE_LOADING = ['AUTH', 'HELLO', 'SELECT', 'CLIENT', 'INFO', 'MULTI', 'EXEC', 'DISCARD', 'PUBLISH'];

$dir = $argv[1];
$server = stream_socket_server('tcp://127.0.0.1:0');
if ($server === false) {
    fwrite(STDERR, "bind failed\n");
    exit(1);
}
fwrite(STDOUT, json_encode(['redis' => (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1)])."\n");
fflush(STDOUT);
stream_set_blocking(STDIN, false);

/** @var array<int, array{conn: resource, up: resource, buffer: string}> $clients */
$clients = [];
$until = time() + 1800;

while (time() < $until && ! feof(STDIN)) {
    fread(STDIN, 1);    // feof() sees a closed input only after a read
    $read = [$server, ...array_column($clients, 'conn')];
    $write = $except = null;
    if (@stream_select($read, $write, $except, 0, 100000) < 1) {
        continue;
    }
    foreach ($read as $ready) {
        if ($ready === $server) {
            $conn = @stream_socket_accept($server, 1);
            $up = @stream_socket_client('tcp://'.trim((string) file_get_contents($dir.'/upstream')), $errno, $error, 2);
            if ($conn !== false && $up !== false) {
                stream_set_blocking($conn, false);
                $clients[(int) $conn] = ['conn' => $conn, 'up' => $up, 'buffer' => ''];
            }

            continue;
        }

        $client = &$clients[(int) $ready];
        $bytes = (string) fread($ready, 65536);
        $client['buffer'] .= $bytes;
        $open = $bytes !== '' || ! feof($ready);
        while ($open && ($command = nextCommand($client['buffer'])) !== null) {
            $open = loadingAnswer($client['conn'], $client['up'], $command, $dir);
        }
        unset($client);

        if (! $open) {
            fclose($clients[(int) $ready]['up']);
            unset($clients[(int) $ready]);
            fclose($ready);
        }
    }
}

/**
 * Takes the first whole command off the buffer; null when it has not arrived in full.
 *
 * @return array{words: list<string>, frame: string}|null
 */
function nextCommand(string &$buffer): ?array
{
    if (preg_match('/\A\*(\d+)\r\n/', $buffer, $head) !== 1) {
        return null;
    }
    $at = strlen($head[0]);
    $words = [];
    for ($i = 0; $i < (int) $head[1]; $i++) {
        if (preg_match('/\G\$(\d+)\r\n/', $buffer, $size, 0, $at) !== 1) {
            return null;
        }
        $at += strlen($size[0]);
        if (strlen($buffer) < $at + (int) $size[1] + 2) {
            return null;
        }
        $words[] = substr($buffer, $at, (int) $size[1]);
        $at += (int) $size[1] + 2;
    }
    $frame = substr($buffer, 0, $at);
    $buffer = substr($buffer, $at);

    return ['words' => $words, 'frame' => $frame];
}

/**
 * Answers one command; false when its connection is to be closed.
 *
 * @param  resource  $conn
 * @param  resource  $up
 * @param  array{words: list<string>, frame: string}  $command
 */
function loadingAnswer($conn, $up, array $command, string $dir): bool
{
    $name = strtoupper($command['words'][0]);
    $data = ! in_array($name, RUNS_WHILE_LOADING, true);
    $cut = $data && is_file($dir.'/cut');
    $refusals = (int) file_get_contents($dir.'/refusals');
    $refused = ! $cut && $data && $refusals > 0;

    // no words of a command that carries a password
    file_put_contents($dir.'/requests.log', json_encode(['command' => $name, 'key' => $data ? ($command['words'][1] ?? '') : '', 'refused' => $refused], JSON_INVALID_UTF8_SUBSTITUTE)."\n", FILE_APPEND);

    if ($cut) {
        unlink($dir.'/cut');

        return false;
    }
    if ($refused) {
        file_put_contents($dir.'/refusals', (string) ($refusals - 1));
        $reply = "-LOADING Valkey is loading the dataset in memory\r\n";
    } else {
        fwrite($up, $command['frame']);
        $reply = upstreamReply($up);
    }

    stream_set_blocking($conn, true);
    fwrite($conn, $reply);
    stream_set_blocking($conn, false);

    return true;
}

/**
 * One whole answer of the real server.
 *
 * @param  resource  $up
 */
function upstreamReply($up): string
{
    $line = (string) fgets($up);
    $count = (int) substr($line, 1);

    if ($line !== '' && $line[0] === '$' && $count >= 0) {
        return $line.stream_get_contents($up, $count + 2);
    }
    if ($line !== '' && $line[0] === '*') {
        for ($i = 0; $i < $count; $i++) {
            $line .= upstreamReply($up);
        }
    }

    return $line;
}
