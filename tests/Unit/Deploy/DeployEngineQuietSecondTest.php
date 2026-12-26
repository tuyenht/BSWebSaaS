<?php

/*
 * A restart of PgBouncer and the scheduler of the prod server: the commands that start at the first second of a minute
 * must find their database, and what fails before the reload is counted apart. The functions are taken from the deploy engine itself and run in bash; the clock, the
 * waiting and every call to the server are replaced, so nothing leaves the temporary folder.
 */

function deployEngineFunction(string $name): string
{
    $engine = (string) file_get_contents(dirname(__DIR__, 3).'/scripts/deploy/deploy.sh');
    expect(preg_match('/^'.$name.'\(\) \{.*?^\}$/ms', $engine, $function))->toBe(1);

    return $function[0];
}

/**
 * Runs a bash script and returns the lines it printed.
 *
 * @return list<string>
 */
function deployEngineLines(string $script): array
{
    $file = (string) tempnam(sys_get_temp_dir(), 'deploy-quiet-');
    file_put_contents($file, $script);
    exec('bash '.escapeshellarg($file).' 2>&1', $output, $exit);
    unlink($file);
    expect($exit)->toBe(0, implode("\n", $output));

    return array_values($output);
}

it('starts a migration only while the scheduled commands of the minute are done and the next minute is far enough', function (string $second, ?int $wait): void {
    $function = deployEngineFunction('quiet_second');
    $lines = deployEngineLines(<<<BASH
        set -Eeuo pipefail
        QUIET_FROM=8 QUIET_TO=40
        date() { echo {$second}; }
        sleep() { echo "sleep \$1"; }
        {$function}
        quiet_second
        echo end
        BASH);

    expect(array_values(array_filter($lines, static fn (string $line): bool => str_starts_with($line, 'sleep'))))
        ->toBe($wait === null ? [] : ["sleep {$wait}"])
        ->and(end($lines))->toBe('end');
})->with([
    'the first second' => ['00', 8],
    'a second with a leading zero that is no octal number' => ['07', 1],
    'the first quiet second' => ['08', null],
    'the ninth' => ['09', null],
    'the last quiet second' => ['40', null],
    'one later' => ['41', 27],
    'the last second' => ['59', 9],
]);

it('waits before each try of a migration that restarts PgBouncer, and never between the two', function (string $restart, array $wanted): void {
    $function = deployEngineFunction('run_migrate');
    $lines = deployEngineLines(<<<BASH
        set -Eeuo pipefail
        STATE=\$(mktemp -d) LOCK_RETRY_SLEEP=20 SCHEMA= MIGRATING=
        tries=0
        tick_start() { [ "\$MIGRATING" = 1 ] || echo "tick while nothing runs"; }; tick_stop() { :; }; sleep() { :; }
        quiet_second() { echo quiet; }; pgb_drop() { echo pgbouncer; }
        die() { echo "die \$*"; exit 1; }
        ops_mig() { echo x >> "\$STATE/tries"; if [ "\$(wc -l < "\$STATE/tries")" = 1 ]; then echo 'lock timeout'; return 1; fi; echo migrated; }
        {$function}
        run_migrate some_migration {$restart}
        rm -f "\$STATE/tries"; rmdir "\$STATE"
        BASH);

    expect(array_values(array_filter($lines, static fn (string $line): bool => in_array($line, ['quiet', 'pgbouncer', 'lock timeout', 'migrated', 'tick while nothing runs'], true))))
        ->toBe($wanted);
})->with([
    'with a restart' => ['1', ['quiet', 'lock timeout', 'pgbouncer', 'quiet', 'migrated', 'pgbouncer']],
    'without one' => ['0', ['lock timeout', 'migrated']],
]);

it('starts the scheduler again only after PgBouncer, and says when a minute began meanwhile', function (string $end, array $said): void {
    $function = deployEngineFunction('reload');
    $lines = deployEngineLines(<<<BASH
        set -Eeuo pipefail
        STATE=\$(mktemp -d) PROD=\$STATE PREFIX=test_ SCHED_DOWN= ONEOFFS_PRE=()
        git() { echo target; }; serving() { echo target; }; art() { :; }; wait_up() { :; }; edge_purge() { :; }
        restart_needed() { return 0; }
        docker() { echo "\$1 \$2"; }; note() { echo "note \$*"; }
        date() { case "\$1" in -u) echo now ;; *) if [ -e "\$STATE/asked" ]; then echo {$end}; else : > "\$STATE/asked"; echo 13:59; fi ;; esac; }
        pgb_drop() { echo "pgbouncer, scheduler down: \${SCHED_DOWN:-no}"; }
        {$function}
        reload
        echo "left down: \${SCHED_DOWN:-no}"
        rm -rf "\$STATE"
        BASH);

    // the first stop prints nothing: its output is thrown away
    expect(array_values(array_filter($lines, static fn (string $line): bool => ! str_starts_with($line, 'note '))))
        ->toBe(['restart test_horizon', 'pgbouncer, scheduler down: 1', 'restart test_scheduler', 'left down: no'])
        ->and(array_map(static fn (string $line): string => mb_substr($line, 0, 42), array_values(array_filter($lines, static fn (string $line): bool => str_starts_with($line, 'note ')))))
        ->toBe($said);
})->with([
    'within one minute' => ['13:59', []],
    'across the hour' => ['14:00', ['note Lịch chạy nền dừng từ 13:59 tới 14:00']],
]);

it('counts the errors of the app log before the reload apart from those after it, without a word of the messages', function (int $start, int $wantedBefore): void {
    $functions = implode("\n", array_map(deployEngineFunction(...), ['log_since', 'log_before', 'log_errors']));
    $lines = deployEngineLines(<<<BASH
        set -Eeuo pipefail
        STATE=\$(mktemp -d) PROD=\$STATE
        mkdir -p "\$PROD/storage/logs"; f=\$PROD/storage/logs/laravel.log
        {$functions}
        echo '[2026-01-01 00:00:00] production.ERROR: long before' > "\$f"
        stat -c %s "\$f" > "\$STATE/log-start"
        [ {$start} = 0 ] || echo {$start} > "\$STATE/log-start"
        printf '%s\n' '[2026-01-01 00:01:00] production.ERROR: a@example.com lost' 'a line of its trace' '[2026-01-01 00:01:01] production.WARNING: no error' >> "\$f"
        stat -c %s "\$f" > "\$STATE/log-from"
        printf '%s\n' '[2026-01-01 00:02:00] production.CRITICAL: after' '[2026-01-01 00:02:01] production.ERROR: after' >> "\$f"
        echo "before: \$(log_before | log_errors | grep -c . || true)"
        echo "after: \$(log_since | log_errors | grep -c . || true)"
        log_before | log_errors
        rm -rf "\$STATE"
        BASH);

    expect(array_slice($lines, 0, 2))->toBe(["before: {$wantedBefore}", 'after: 2'])
        ->and(end($lines))->toBe('[2026-01-01 00:01:00] production.ERROR');
})->with([
    'from the size noted at the start' => [0, 1],
    'a log emptied between the start and the reload is read from its beginning' => [999999, 2],
]);
