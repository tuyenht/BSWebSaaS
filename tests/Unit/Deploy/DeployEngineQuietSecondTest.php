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

/** Horizon's stop and start: the last is one line, which deployEngineFunction does not read. */
function deployEngineHorizon(): string
{
    $engine = (string) file_get_contents(dirname(__DIR__, 3).'/scripts/deploy/deploy.sh');
    expect(preg_match('/^horizon_start\(\) \{.*\}$/m', $engine, $start))->toBe(1);

    return implode("\n", [deployEngineFunction('horizon_down'), $start[0], deployEngineFunction('horizon_again')]);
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

it('waits before each try of a migration that restarts PgBouncer, never between the two, with Horizon down all the while and the minute line stopped first', function (string $restart, array $wanted): void {
    $function = deployEngineFunction('run_migrate');
    $lines = deployEngineLines(<<<BASH
        set -Eeuo pipefail
        STATE=\$(mktemp -d) LOCK_RETRY_SLEEP=20 SCHEMA= MIGRATING=
        tries=0
        tick_start() { [ "\$MIGRATING" = 1 ] || echo "tick while nothing runs"; echo 'tick on'; }; tick_stop() { echo 'tick off'; }; sleep() { echo sleep; }
        quiet_second() { echo quiet; }; pgb_drop() { echo pgbouncer; }; horizon_down() { echo 'horizon off'; }; horizon_start() { echo 'horizon on'; }
        die() { echo "die \$*"; exit 1; }
        ops_mig() { echo x >> "\$STATE/tries"; if [ "\$(wc -l < "\$STATE/tries")" = 1 ]; then echo 'lock timeout'; return 1; fi; echo migrated; }
        {$function}
        run_migrate some_migration {$restart}
        rm -f "\$STATE/tries"; rmdir "\$STATE"
        BASH);

    expect(array_values(array_filter($lines, static fn (string $line): bool => in_array($line, ['quiet', 'pgbouncer', 'lock timeout', 'migrated', 'tick while nothing runs', 'tick on', 'tick off', 'sleep', 'horizon off', 'horizon on'], true))))
        ->toBe($wanted);
})->with([
    'with a restart' => ['1', ['horizon off', 'quiet', 'tick on', 'lock timeout', 'tick off', 'pgbouncer', 'sleep', 'quiet', 'tick on', 'migrated', 'tick off', 'pgbouncer', 'horizon on']],
    'without one' => ['0', ['tick on', 'lock timeout', 'tick off', 'sleep', 'tick on', 'migrated', 'tick off']],
]);

it('restarts PgBouncer only while Horizon and the scheduler are down, and says when a minute began meanwhile', function (string $end, array $said, bool $restart = true): void {
    $function = deployEngineHorizon()."\n".deployEngineFunction('reload');
    $needed = $restart ? 0 : 1;
    $lines = deployEngineLines(<<<BASH
        set -Eeuo pipefail
        STATE=\$(mktemp -d) PROD=\$STATE PREFIX=test_ SCHED_DOWN= HORIZON_DOWN= HORIZON_GRACE=100 ONEOFFS_PRE=()
        git() { echo target; }; serving() { echo target; }; art() { :; }; workers_restart() { :; }; wait_up() { :; }; edge_purge() { :; }
        restart_needed() { return {$needed}; }
        docker() { echo "\$*"; }; note() { echo "note \$*"; }
        date() { case "\$1" in -u) echo now ;; *) if [ -e "\$STATE/asked" ]; then echo {$end}; else : > "\$STATE/asked"; echo 13:59; fi ;; esac; }
        pgb_drop() { echo "pgbouncer, down: \${SCHED_DOWN:-no} \${HORIZON_DOWN:-no}"; }
        {$function}
        reload
        echo "left down: \${SCHED_DOWN:-no} \${HORIZON_DOWN:-no}"
        rm -rf "\$STATE"
        BASH);

    // the stop of the scheduler prints nothing: its output is thrown away
    expect(array_values(array_filter($lines, static fn (string $line): bool => ! str_starts_with($line, 'note ') && ! str_starts_with($line, 'Dừng việc nền'))))
        ->toBe($restart
            ? ['stop -t 100 test_horizon', 'pgbouncer, down: 1 1', 'start test_horizon', 'restart test_scheduler', 'left down: no no']
            : ['restart test_scheduler', 'stop -t 100 test_horizon', 'start test_horizon', 'left down: no no'])
        ->and(array_map(static fn (string $line): string => mb_substr($line, 0, 42), array_values(array_filter($lines, static fn (string $line): bool => str_starts_with($line, 'note ')))))
        ->toBe($said);
})->with([
    'within one minute' => ['13:59', []],
    'across the hour' => ['14:00', ['note Lịch chạy nền dừng từ 13:59 tới 14:00']],
    'without a restart of PgBouncer the scheduler goes first' => ['13:59', [], false],
]);

it('gives the jobs under way their time, and says when one was cut off', function (int $grace, bool $said): void {
    $function = deployEngineHorizon();
    $lines = deployEngineLines(<<<BASH
        set -Eeuo pipefail
        PREFIX=test_ HORIZON_DOWN= HORIZON_GRACE={$grace}
        docker() { echo "\$*"; }; note() { echo "note \$*"; }; pgb_drop() { echo pgbouncer; }
        {$function}
        horizon_again
        BASH);

    expect($lines[0])->toStartWith('Dừng việc nền')
        ->and($lines[1])->toBe("stop -t {$grace} test_horizon")
        ->and(end($lines))->toBe('start test_horizon')
        ->and($lines)->toHaveCount($said ? 4 : 3);
})->with([
    'they end in time' => [100, false],
    'the time is over' => [0, true],
]);

it('starts Horizon again when a run stops half-way, once, and says so when it cannot', function (string $down, bool $fails, array $wanted): void {
    $function = deployEngineFunction('start_again')."\n".deployEngineFunction('horizon_up');
    $exit = $fails ? 1 : 0;
    $lines = deployEngineLines(<<<BASH
        set -Eeuo pipefail
        PREFIX=test_ PGB_BUSY= HORIZON_GRACE=100 HORIZON_DOWN={$down} CALLS=\$(mktemp)
        docker() { echo "\$*" >> "\$CALLS"; [ "\$1" != inspect ] || echo false; [ "\$1" != start ] || return {$exit}; }
        {$function}
        horizon_up; horizon_up
        cat "\$CALLS"; rm -f "\$CALLS"
        BASH);

    expect(array_map(static fn (string $line): string => mb_substr($line, 0, 42), $lines))->toBe($wanted);
})->with([
    'it was not stopped' => ['', false, []],
    'it was' => ['1', false, ['!!!!! Bật lại test_horizon: chờ nó dừng hẳ', 'inspect -f {{.State.StartedAt}} test_horiz', 'stop -t 10 test_horizon', 'inspect -f {{.State.Running}} {{.State.Sta', 'start test_horizon']],
    'it does not start' => ['1', true, ['!!!!! Bật lại test_horizon: chờ nó dừng hẳ', '!!!!! Việc nền (test_horizon) đang dừng và', 'inspect -f {{.State.StartedAt}} test_horiz', 'stop -t 10 test_horizon', 'inspect -f {{.State.Running}} {{.State.Sta',
        'start test_horizon', 'start test_horizon', 'start test_horizon']],
]);

it('starts Horizon and the scheduler again on an exit that skips the stop, also when a signal comes meanwhile', function (): void {
    $engine = (string) file_get_contents(dirname(__DIR__, 3).'/scripts/deploy/deploy.sh');
    expect(preg_match("/^ +trap '(?=[^\n]*horizon_up)[^\n]*' EXIT$/m", $engine, $trap))->toBe(1);
    $functions = deployEngineFunction('start_again')."\n".deployEngineFunction('horizon_up')."\n".deployEngineFunction('sched_up');
    $lines = deployEngineLines(<<<BASH
        CALLS=\$(mktemp); export CALLS
        ( set -Eeuo pipefail
          PREFIX=test_ HORIZON_GRACE=100 HORIZON_DOWN=1 SCHED_DOWN=1 PGB_BUSY=1
          docker() { echo "\$*" >> "\$CALLS"; if [ "\$1" = stop ]; then kill -TERM "\$BASHPID"; fi; [ "\$1" != inspect ] || echo false; }
          tick_stop() { :; }
          sleep 0 & TEE=\$!
          trap 'exit 9' TERM
          {$functions}
          {$trap[0]}
          exit 3 )
        echo "exit \$?"
        cat "\$CALLS"; rm -f "\$CALLS"
        BASH);

    expect($lines)->toBe(['!!!!! Bật lại test_horizon: chờ nó dừng hẳn trước (thường khoảng 10 giây)...', '!!!!! Bật lại test_scheduler: chờ nó dừng hẳn trước (thường khoảng 10 giây)...',
        'exit 3', 'restart -t 2 test_pgbouncer', 'inspect -f {{.State.StartedAt}} test_horizon', 'stop -t 10 test_horizon', 'inspect -f {{.State.Running}} {{.State.StartedAt}} test_horizon', 'start test_horizon',
        'inspect -f {{.State.StartedAt}} test_scheduler', 'stop test_scheduler', 'inspect -f {{.State.Running}} {{.State.StartedAt}} test_scheduler', 'start test_scheduler']);
});

it('says once a minute that a migration runs, and that background work waits when Horizon is down', function (string $down, bool $said): void {
    $function = deployEngineFunction('tick_start');
    $lines = deployEngineLines(<<<BASH
        set -Eeuo pipefail
        HORIZON_DOWN={$down}
        q() { echo '0 phiên chờ khóa'; }
        sleep() { [ "\$n" -lt 1 ]; }
        {$function}
        tick_start; wait "\$TICK" || true
        BASH);

    expect($lines)->toHaveCount(1)
        ->and($lines[0])->toContain('migrate vẫn đang chạy (1 phút; 0 phiên chờ khóa)')
        ->and(str_contains($lines[0], 'Việc nền, kể cả thư có mã đăng nhập, chờ tới khi tệp này chạy xong.'))->toBe($said);
})->with(['Horizon runs' => ['', false], 'Horizon is down' => ['1', true]]);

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
