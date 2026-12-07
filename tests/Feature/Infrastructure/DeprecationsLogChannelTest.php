<?php

use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Log\LogManager;
use Illuminate\Support\Env;
use Monolog\Handler\NullHandler;
use Monolog\Logger;

/*
 * Laravel adds the "deprecations" log channel to the base application's config when the first
 * deprecation is raised. An Octane worker hands each request a copy of that config made before, so
 * the request's logger would not find the channel and would fall back to the emergency logger.
 */

/** @return list<class-string> */
function deprecationsHandlers(LogManager $log): array
{
    $logger = $log->channel('deprecations')->getLogger();

    return $logger instanceof Logger ? array_map(get_class(...), $logger->getHandlers()) : [];
}

it('knows the deprecations channel before any deprecation was raised', function (): void {
    expect(config('logging.channels.deprecations'))->toBeArray()
        ->and(deprecationsHandlers(new LogManager(app())))->toBe([NullHandler::class]);
});

it('writes nothing for the first deprecation of a worker, raised while a request runs', function (): void {
    $file = tempnam(sys_get_temp_dir(), 'log');
    config(['logging.channels.emergency.path' => $file]);
    $base = app();
    $sandbox = clone $base;
    $sandbox->instance('config', clone $base['config']);
    $base->instance('log', $log = new LogManager($sandbox));
    Env::getRepository()->set('LOG_DEPRECATIONS_WHILE_TESTING', 'true');

    try {
        $handler = new HandleExceptions;
        (new ReflectionProperty(HandleExceptions::class, 'app'))->setValue(null, $base);
        $handler->handleDeprecationError('old call', __FILE__, __LINE__);

        expect(file_get_contents($file))->toBe('')
            ->and(deprecationsHandlers($log))->toBe([NullHandler::class]);
    } finally {
        Env::getRepository()->clear('LOG_DEPRECATIONS_WHILE_TESTING');
        unlink($file);
    }
});
