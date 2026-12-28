<?php

declare(strict_types=1);

use App\Http\Middleware\OmitEntryFile;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/*
 * A page's address without the name of the PHP file the server runs. The framework reads that name from
 * SCRIPT_NAME, which a server sets and a plain test request does not: without it every case here would pass by
 * doing nothing.
 */

function oefAnswer(string $address, string $method = 'GET', string $script = '/index.php'): Symfony\Component\HttpFoundation\Response
{
    // the address as the server hands it over: Request::create() refuses or rewrites some of these
    $request = Request::create('http://a.test/', $method, server: ['SCRIPT_NAME' => $script, 'SCRIPT_FILENAME' => '/app/public'.$script]);
    $request->server->set('REQUEST_URI', $address);

    return (new OmitEntryFile)->handle($request, static fn (): Response => new Response('page'));
}

/** Where $address is sent, or null when it is answered as it is. */
function oefSentTo(string $address, string $script = '/index.php'): ?string
{
    return oefAnswer($address, 'GET', $script)->headers->get('Location');
}

it('sends an address behind the running file to the one without it', function (string $address, string $to, string $script): void {
    $answer = oefAnswer($address, 'GET', $script);

    expect($answer->getStatusCode())->toBe(301)
        ->and($answer->headers->get('Location'))->toBe($to)
        ->and($answer->headers->hasCacheControlDirective('private'))->toBeTrue()
        ->and($answer->headers->getCacheControlDirective('max-age'))->toBe('3600');
})->with([
    'the file alone' => ['/index.php', '/'],
    'with a slash' => ['/index.php/', '/'],
    'the front page with a query' => ['/index.php?x=1', '/?x=1'],
    'a page, its query letter for letter' => ['/index.php/do-ga?utm_source=z&a=%C4%90&b', '/do-ga?utm_source=z&a=%C4%90&b'],
    'an encoded dot' => ['/index%2Ephp/do-ga', '/do-ga'],
    'an encoded letter' => ['/%69ndex.php/do-ga', '/do-ga'],
    'an encoded page' => ['/index.php/%C4%91o-ga', '/%C4%91o-ga'],
    'the end slash stays' => ['/index.php/do-ga/', '/do-ga/'],
    'never another host' => ['/index.php//evil.example/x', '/evil.example/x'],
    'nor behind more slashes' => ['/index.php///evil.example', '/evil.example'],
    'nor behind a backslash' => ['/index.php/\\evil.example/x', '/evil.example/x'],
    'nor behind a tab or a line break' => ["/index.php/\t/\nevil.example", '/evil.example'],
    'twice: one step at a time' => ['/index.php/index.php/do-ga', '/index.php/do-ga'],
])->with(['/index.php']);

it('does the same for the application server’s own file', function (string $address, string $to): void {
    expect(oefSentTo($address, '/frankenphp-worker.php'))->toBe($to);
})->with([
    ['/frankenphp-worker.php', '/'],
    ['/frankenphp-worker.php/do-ga?page=2', '/do-ga?page=2'],
    ['/frankenphp%2Dworker.php/do-ga', '/do-ga'],
    ['/frankenphp-worker%2Ephp/do-ga', '/do-ga'],
]);

it('leaves every other address as it is', function (string $address, string $script): void {
    expect(oefSentTo($address, $script))->toBeNull()
        ->and(oefAnswer($address, 'GET', $script)->getContent())->toBe('page');
})->with([
    ['/', '/index.php'], ['/do-ga', '/index.php'], ['/do-ga?x=/index.php', '/index.php'], ['/index.phpx', '/index.php'], ['/index.php.bak', '/index.php'],
    // another file's name than the running one is a path like any other
    ['/index.php/do-ga', '/frankenphp-worker.php'], ['/do-ga', '/frankenphp-worker.php'],
    // the framework reads no base from an address that starts with a host
    ['//index.php/evil.example', '/index.php'],
]);

it('keeps the folder of an installation that lives in one', function (): void {
    expect(oefSentTo('/shop/index.php/do-ga', '/shop/index.php'))->toBe('/shop/do-ga')
        ->and(oefSentTo('/shop/do-ga', '/shop/index.php'))->toBeNull();
});

it('comes to rest: no address leads back to one already seen', function (string $address): void {
    $seen = [];
    while ($address !== null) {
        expect($seen)->not->toContain($address);
        $seen[] = $address;
        $address = oefSentTo($address);
    }
    expect(end($seen))->toBe('/do-ga');
})->with(['/index.php/do-ga', '/index%2Ephp/do-ga', '/index.php/index%2Ephp/%69ndex.php/do-ga']);

it('redirects reading only: what a form sends is never lost', function (): void {
    expect(oefAnswer('/index.php/do-ga', 'HEAD')->getStatusCode())->toBe(301);
    foreach (['POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'] as $method) {
        expect(oefAnswer('/index.php/do-ga', $method)->getContent())->toBe('page');
    }
});
