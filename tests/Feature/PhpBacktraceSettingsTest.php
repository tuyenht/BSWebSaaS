<?php

declare(strict_types=1);

/*
 * The app turns off the two PHP settings a fatal error needs to read a call's arguments from memory it
 * may have freed (bootstrap/app.php): a backtrace holds no arguments, and a fatal error builds none.
 */

it('collects no call arguments in a backtrace and builds none for a fatal error', function (): void {
    expect(ini_get('zend.exception_ignore_args'))->toBe('1')
        ->and(ini_get('fatal_error_backtraces'))->toBe('0');

    $secret = fn (string $value): Throwable => new RuntimeException('no arguments kept');
    $frame = $secret('a visitor wrote this')->getTrace()[0];

    expect($frame)->not->toHaveKey('args');
});

it('sets both before the application is built, so every worker and command starts with them', function (): void {
    $code = (string) file_get_contents(base_path('bootstrap/app.php'));
    $built = strpos($code, 'return Application::configure(');

    foreach (["ini_set('zend.exception_ignore_args', '1');", "ini_set('fatal_error_backtraces', '0');"] as $line) {
        expect(strpos($code, $line))->toBeInt()->toBeLessThan($built);
    }
});
