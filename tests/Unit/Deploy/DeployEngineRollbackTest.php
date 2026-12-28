<?php

/*
 * The rollback of the prod deploy engine and the mark that keeps a resumed step 7 from syncing the rights
 * twice. The function is taken from the engine itself and run in bash; everything it calls on the server
 * is replaced by a line in a log, so nothing leaves the temporary folder.
 */

/**
 * Runs the engine's rollback() in a state folder holding $marks, then says what it ran and what it left.
 *
 * @param  list<string>  $marks
 * @return array{ran: list<string>, left: list<string>, finished: bool}
 */
function rollbackWithMarks(array $marks, bool $permissionRelease = true, bool $syncFails = false, bool $buildFails = false): array
{
    $engine = (string) file_get_contents(dirname(__DIR__, 3).'/scripts/deploy/deploy.sh');
    expect(preg_match('/^rollback\(\) \{.*?^\}$/ms', $engine, $function))->toBe(1);

    $state = sys_get_temp_dir().'/deploy-rollback-'.bin2hex(random_bytes(6));
    mkdir($state);
    foreach ($marks as $mark) {
        file_put_contents("{$state}/{$mark}", '2026-01-01 00:00:00');
    }
    $permission = $permissionRelease ? 0 : 1;
    $sync = $syncFails ? 1 : 0;
    $build = $buildFails ? 1 : 0;
    $script = <<<BASH
        set -Eeuo pipefail
        STATE={$state} PROD=/nowhere PREFIX=test_ OLD=old TARGET=target MIXED= PENDING= MIGRATIONS=()
        git() { case "\$*" in *rev-parse*) echo target ;; esac; }
        docker() { :; }; build() { return {$build}; }; reload() { :; }; horizon_again() { :; }; wait_up() { :; }; pending() { :; }; need_state() { :; }
        hold_views() { :; }; drop_mixed_views() { :; }; drop_mixed_warn() { :; }
        expect() { :; }; code() { echo 200; }; die() { echo "\$*" >&2; exit 1; }
        has_class() { return {$permission}; }
        workers_restart() { echo workers_restart >> "\$STATE/ran"; }
        art() { echo "\$*" >> "\$STATE/ran"; [ "\$1" != rbac:sync ] || return {$sync}; }
        {$function[0]}
        rollback
        BASH;
    file_put_contents("{$state}/run.sh", $script);
    exec('bash '.escapeshellarg("{$state}/run.sh").' 2>&1', $output, $exit);

    $ran = is_file("{$state}/ran") ? (array) file("{$state}/ran", FILE_IGNORE_NEW_LINES) : [];
    $left = array_values(array_filter(['rbac-ok', 'rbac-back', 'data-ok', 'resanitize-ok', 's4-ok'], static fn (string $mark): bool => is_file("{$state}/{$mark}")));
    array_map(unlink(...), (array) glob("{$state}/*"));
    rmdir($state);

    return ['ran' => array_values(array_map(strval(...), $ran)), 'left' => $left, 'finished' => $exit === 0];
}

it('syncs the rights back and forgets the mark, so going forward again syncs the new rights', function (): void {
    expect(rollbackWithMarks(['rbac-ok']))->toBe(['ran' => ['rbac:sync', 'workers_restart'], 'left' => [], 'finished' => true]);
});

it('keeps no «synced» mark when it stops half-way, and finishes the sync back when run again', function (): void {
    expect(rollbackWithMarks(['rbac-ok'], syncFails: true))->toBe(['ran' => ['rbac:sync'], 'left' => ['rbac-back'], 'finished' => false])
        ->and(rollbackWithMarks(['rbac-back']))->toBe(['ran' => ['rbac:sync', 'workers_restart'], 'left' => [], 'finished' => true]);
});

it('takes away what step 8 and the cleaning of texts would trust, and keeps the schema\'s mark', function (): void {
    expect(rollbackWithMarks(['data-ok', 'resanitize-ok', 's4-ok'])['left'])->toBe(['s4-ok'])
        ->and(rollbackWithMarks(['data-ok', 'resanitize-ok', 's4-ok'], buildFails: true))->toBe(['ran' => [], 'left' => ['s4-ok'], 'finished' => false]);
});

it('leaves the rights alone when this release never synced them, or changes none', function (): void {
    expect(rollbackWithMarks([]))->toBe(['ran' => [], 'left' => [], 'finished' => true])
        ->and(rollbackWithMarks(['rbac-ok'], permissionRelease: false))->toBe(['ran' => [], 'left' => ['rbac-ok'], 'finished' => true]);
});
