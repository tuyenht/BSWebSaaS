<?php

declare(strict_types=1);

/*
 * The session cookie's name in config/session.php. Browsers accept a cookie whose name starts with
 * `__Host-` only when it is Secure, has the path "/" and no Domain, and then keep it to the host that
 * set it. So the name has that prefix exactly when the cookie is sent that way: with the prefix and
 * without those three, the browser would drop the cookie and nobody could stay signed in.
 */

/**
 * config/session.php under exactly these variables (every other one unset), restoring the process
 * environment afterwards.
 *
 * @param  array<string, string>  $vars
 * @return array{cookie: string, secure: mixed, path: mixed, domain: mixed}
 */
function sessionConfigUnder(array $vars): array
{
    $saved = [];
    foreach (['APP_NAME', 'SESSION_COOKIE', 'SESSION_SECURE_COOKIE', 'SESSION_PATH', 'SESSION_DOMAIN'] as $key) {
        $saved[$key] = [$_SERVER[$key] ?? null, $_ENV[$key] ?? null, getenv($key)];
        unset($_SERVER[$key], $_ENV[$key]);
        putenv($key);
        if (array_key_exists($key, $vars)) {
            $_SERVER[$key] = $vars[$key];
            $_ENV[$key] = $vars[$key];
            putenv($key.'='.$vars[$key]);
        }
    }

    try {
        return require dirname(__DIR__, 3).'/config/session.php';
    } finally {
        foreach ($saved as $key => [$server, $env, $put]) {
            unset($_SERVER[$key], $_ENV[$key]);
            if ($server !== null) {
                $_SERVER[$key] = $server;
            }
            if ($env !== null) {
                $_ENV[$key] = $env;
            }
            putenv($put === false ? $key : $key.'='.$put);
        }
    }
}

it('keeps the session cookie to its host where it is sent over HTTPS only', function (array $vars): void {
    $config = sessionConfigUnder(['APP_NAME' => 'BSWebSaaS', ...$vars]);

    expect($config['cookie'])->toBe('__Host-bswebsaas-session')
        // and the cookie is sent as the prefix asks
        ->and((bool) $config['secure'])->toBeTrue()
        ->and($config['path'])->toBe('/')
        ->and((string) $config['domain'])->toBe('');
})->with([
    'secure' => [['SESSION_SECURE_COOKIE' => 'true']],
    'secure, written as 1' => [['SESSION_SECURE_COOKIE' => '1']],
    'secure, path and domain written out' => [['SESSION_SECURE_COOKIE' => 'true', 'SESSION_PATH' => '/', 'SESSION_DOMAIN' => 'null']],
    'secure, an empty domain' => [['SESSION_SECURE_COOKIE' => 'true', 'SESSION_DOMAIN' => '']],
]);

it('keeps the plain name where a browser would drop the prefixed cookie', function (array $vars): void {
    expect(sessionConfigUnder(['APP_NAME' => 'BSWebSaaS', ...$vars])['cookie'])->toBe('bswebsaas-session');
})->with([
    'secure not set' => [[]],
    'not secure' => [['SESSION_SECURE_COOKIE' => 'false']],
    'a path of its own' => [['SESSION_SECURE_COOKIE' => 'true', 'SESSION_PATH' => '/admin']],
    'a domain of its own' => [['SESSION_SECURE_COOKIE' => 'true', 'SESSION_DOMAIN' => '.example.test']],
]);

it('uses the name the environment gives, as it is', function (): void {
    expect(sessionConfigUnder(['SESSION_COOKIE' => 'my-session', 'SESSION_SECURE_COOKIE' => 'true'])['cookie'])->toBe('my-session');
});
