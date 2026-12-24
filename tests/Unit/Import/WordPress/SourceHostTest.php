<?php

use App\Modules\Import\Exceptions\WpReadRefused;
use App\Modules\Import\WordPress\SourceHost;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;

/*
 * The host of an old website: a bare public name, never the platform's own and never this website's.
 */

beforeEach(function (): void {
    $app = new Container;
    $app->instance('config', new Repository([
        'tenancy' => ['platform_host' => 'console.nen-tang.example', 'primary_base' => 'web.example', 'base_domains' => ['web.example']],
        'media' => ['cloudflare' => ['base' => 'https://anh.example/kho']],
    ]));
    Container::setInstance($app);
});
afterEach(fn () => Container::setInstance(null));

/** @param list<string> $own */
function sourceHostProblem(string $raw, array $own = []): string
{
    try {
        return 'taken: '.SourceHost::of($raw, $own)->name;
    } catch (WpReadRefused $e) {
        return $e->getMessage();
    }
}

it('takes a bare public host name, in lower-case ASCII', function (string $raw, string $name): void {
    expect(SourceHost::of($raw, ['moi.example'])->name)->toBe($name);
})->with([
    'bare' => ['cu.example', 'cu.example'],
    'www is kept' => ['www.cu.example', 'www.cu.example'],
    'capitals, spaces and the closing dot' => [' WWW.Cu.Example. ', 'www.cu.example'],
    'letters outside ASCII' => ['Công-Ty.vn', 'xn--cng-ty-ixa.vn'],
    'its xn-- form' => ['xn--cng-ty-ixa.vn', 'xn--cng-ty-ixa.vn'],
    'another host under a parent of this website' => ['cu.moi.example', 'cu.moi.example'],
]);

it('refuses what is not a bare public host name', function (string $raw): void {
    expect(sourceHostProblem($raw))->toBe('source_host_invalid');
})->with([
    'nothing' => [''],
    'an address' => ['https://cu.example'],
    'a path' => ['cu.example/wp-json'],
    'a query' => ['cu.example?x=1'],
    'an anchor' => ['cu.example#x'],
    'a port' => ['cu.example:8080'],
    'the usual port' => ['cu.example:443'],
    'a user name' => ['ai@cu.example'],
    'a backslash' => ['cu.example\\x'],
    'two hosts' => ['cu.example, khac.example'],
    'a line break' => ["cu.example\r\nX: 1"],
    'a zero byte' => ["cu.example\0.vn"],
    'broken letters' => ["cu\xFF.example"],
    'one label' => ['localhost'],
    'one label and a dot' => ['postgres.'],
    'an IPv4' => ['93.184.216.34'],
    'an IPv4 with the closing dot' => ['127.0.0.1.'],
    'an IPv4 in one number' => ['2130706433'],
    'an IPv4 in hexadecimal' => ['0x7f000001'],
    'an IPv4 in hexadecimal parts' => ['0x7f.0.0.0x1'],
    'an IPv4 in octal' => ['0177.0.0.01'],
    'a short IPv4' => ['127.1'],
    'an IPv4 in wide digits' => ['１２７.０.０.１'],
    'an IPv4 with other dots' => ['127。0。0。1'],
    'an IPv6' => ['::1'],
    'an IPv6 in brackets' => ['[::1]'],
    'a sign that becomes a slash' => ['cu.example℀.vn'],
    'a percent form' => ['cu%2Eexample'],
    'too long' => [str_repeat('a.', 130).'example'],
    'far too long' => [str_repeat('ệ', 200000).'.example'],
]);

it('refuses the platform’s own hosts and every name under them', function (string $raw): void {
    expect(sourceHostProblem($raw))->toBe('source_is_this_website');
})->with(['console.nen-tang.example', 'a.console.nen-tang.example', 'web.example', 'khach.web.example', 'www.khach.WEB.example', 'anh.example']);

it('refuses the hosts of this website, with and without www, however they are written', function (string $raw, string $own): void {
    expect(sourceHostProblem($raw, ['khac.example', $own]))->toBe('source_is_this_website');
})->with([
    ['moi.example', 'moi.example'],
    ['www.moi.example', 'moi.example'],
    ['MOI.example.', 'www.moi.example'],
    ['công-ty.vn', 'xn--cng-ty-ixa.vn'],
    ['xn--cng-ty-ixa.vn', 'Công-Ty.vn'],
]);

it('names another host only when it could be read in place of this one', function (string $raw, ?string $name): void {
    expect(SourceHost::of('cu.example', ['moi.example'])->other($raw))->toBe($name);
})->with([
    'www' => ['www.cu.example', 'www.cu.example'],
    'another name' => ['khac.example', 'khac.example'],
    'itself' => ['cu.example', null],
    'this website' => ['moi.example', null],
    'the platform' => ['a.web.example', null],
    'an IP' => ['10.0.0.5', null],
    'a scheme and a port' => ['https://cu.example:8443', null],
]);
