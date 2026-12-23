<?php

declare(strict_types=1);

/*
 * The session cookie's name in config/session.php. Browsers accept a cookie whose name starts with
 * `__Host-` only when it is Secure, has the path "/" and no Domain, and then keep it to the host that
 * set it. So the name has that prefix exactly when the cookie is sent that way: with the prefix and
 * without those three, the browser would drop the cookie and nobody could stay signed in.
 */

/**
 * The cookie's name under exactly these variables (every other one unset), restoring the process
 * environment afterwards.
 *
 * @param  array<string, string>  $vars
 */
function sessionCookieUnder(array $vars): string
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
        /** @var array{cookie: string} $config */
        $config = require dirname(__DIR__, 3).'/config/session.php';

        return $config['cookie'];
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
    expect(sessionCookieUnder(['APP_NAME' => 'BSWebSaaS', ...$vars]))->toBe('__Host-bswebsaas-session');
})->with([
    'secure' => [['SESSION_SECURE_COOKIE' => 'true']],
    'secure, written as 1' => [['SESSION_SECURE_COOKIE' => '1']],
    'secure, path and domain written out' => [['SESSION_SECURE_COOKIE' => 'true', 'SESSION_PATH' => '/', 'SESSION_DOMAIN' => 'null']],
]);

it('keeps the plain name where a browser would drop the prefixed cookie', function (array $vars): void {
    expect(sessionCookieUnder(['APP_NAME' => 'BSWebSaaS', ...$vars]))->toBe('bswebsaas-session');
})->with([
    'secure not set' => [[]],
    'not secure' => [['SESSION_SECURE_COOKIE' => 'false']],
    'a path of its own' => [['SESSION_SECURE_COOKIE' => 'true', 'SESSION_PATH' => '/admin']],
    'a domain of its own' => [['SESSION_SECURE_COOKIE' => 'true', 'SESSION_DOMAIN' => '.example.test']],
]);

it('uses the name the environment gives, as it is', function (): void {
    expect(sessionCookieUnder(['SESSION_COOKIE' => 'my-session', 'SESSION_SECURE_COOKIE' => 'true']))->toBe('my-session');
});
