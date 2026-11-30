<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

/*
 * Loading the application turns off the two PHP settings a fatal error needs to read a call's arguments
 * from memory it may have freed (bootstrap/app.php). A PHP of its own with both settings on, as PHP has
 * them without a php.ini: the PHP that runs the tests may have them off already.
 */

it('turns off call arguments in traces and traces for fatal errors, for web workers and commands alike', function (): void {
    $code = <<<'PHP'
        require $argv[1].'/vendor/autoload.php';
        $before = ini_get('zend.exception_ignore_args').ini_get('fatal_error_backtraces');
        require $argv[1].'/bootstrap/app.php';
        $thrown = (fn (string $value): Throwable => new RuntimeException('x'))('a visitor wrote this');
        echo json_encode([
            'before' => $before,
            'after' => ini_get('zend.exception_ignore_args').ini_get('fatal_error_backtraces'),
            'args' => isset($thrown->getTrace()[0]['args']),
        ]);
        PHP;
    $process = new Process([PHP_BINARY, '-d', 'zend.exception_ignore_args=0', '-d', 'fatal_error_backtraces=1', '-r', $code, '--', base_path()]);
    $process->mustRun();

    expect(json_decode($process->getOutput(), true))->toBe(['before' => '01', 'after' => '10', 'args' => false]);
});

it('keeps both off in the running application', function (): void {
    expect(ini_get('zend.exception_ignore_args').ini_get('fatal_error_backtraces'))->toBe('10');
});
