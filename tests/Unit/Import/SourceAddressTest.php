<?php

use App\Modules\Import\Support\SourceAddress;

/*
 * Which addresses of an old website are the same page: the key an import remembers an item by. The
 * scheme, «www.», the host's case, a trailing slash, an anchor, tracking parameters and the way letters
 * are written do not count; every other parameter does. Anything but a full http(s) address is refused.
 */

it('takes two spellings of one page as one', function (string $a, string $b): void {
    expect(SourceAddress::of($a)?->key)->toMatch('/\A[0-9a-f]{64}\z/')
        ->and(SourceAddress::of($b)?->key)->toBe(SourceAddress::of($a)?->key);
})->with([
    'http and https' => ['http://old.example/gioi-thieu', 'https://old.example/gioi-thieu'],
    'www' => ['https://www.old.example/a', 'https://old.example/a'],
    'the host in capitals, the default port' => ['HTTPS://Old.Example:443/a', 'http://old.example/a'],
    'a trailing slash' => ['https://old.example/a/', 'https://old.example/a'],
    'the home page' => ['https://old.example/', 'https://old.example'],
    'an anchor' => ['https://old.example/a#muc-2', 'https://old.example/a'],
    'tracking parameters only' => ['https://old.example/a?utm_source=zalo&fbclid=x1', 'https://old.example/a'],
    'tracking beside a real parameter' => ['https://old.example/?utm_medium=x&p=12&gclid=9', 'https://old.example/?p=12'],
    'Vietnamese typed and encoded' => ['https://old.example/giới-thiệu/', 'https://old.example/gi%E1%BB%9Bi-thi%e1%bb%87u'],
    'Vietnamese with its marks apart' => ["https://old.example/gio\u{031B}\u{0301}i", 'https://old.example/giới'],
    'Japanese typed and encoded' => ['https://old.example/会社概要', 'https://old.example/%E4%BC%9A%E7%A4%BE%E6%A6%82%E8%A6%81/'],
    'a letter that needed no encoding' => ['https://old.example/%61bc', 'https://old.example/abc'],
    'a space in a parameter' => ['https://old.example/?s=a+b', 'https://old.example/?s=a%20b'],
    'a host in letters and in its ASCII form' => ['https://bücher.example/a', 'https://xn--bcher-kva.example/a'],
    'spaces around it' => ["  https://old.example/a \n", 'https://old.example/a'],
]);

it('keeps two pages apart', function (string $a, string $b): void {
    expect(SourceAddress::of($a))->not->toBeNull()
        ->and(SourceAddress::of($b))->not->toBeNull()
        ->and(SourceAddress::of($a)?->key)->not->toBe(SourceAddress::of($b)?->key);
})->with([
    'a page number' => ['https://old.example/?p=12', 'https://old.example/?p=13'],
    'a page number and the home page' => ['https://old.example/?p=12', 'https://old.example/'],
    'another host' => ['https://old.example/a', 'https://new.example/a'],
    'a sub-domain' => ['https://en.old.example/a', 'https://old.example/a'],
    'another port' => ['https://old.example:8080/a', 'https://old.example/a'],
    'an encoded slash' => ['https://old.example/a%2Fb', 'https://old.example/a/b'],
    'an encoded &' => ['https://old.example/?a=1%26b=2', 'https://old.example/?a=1&b=2'],
    'marks that matter' => ['https://old.example/ban', 'https://old.example/bàn'],
]);

it('keeps the address as it was read beside its key', function (): void {
    expect(SourceAddress::of(' https://www.old.example/Giới-thiệu/?utm_source=a ')?->url)->toBe('https://www.old.example/Giới-thiệu/?utm_source=a');
});

it('refuses what is not a full http or https address', function (string $raw): void {
    expect(SourceAddress::of($raw))->toBeNull();
})->with([
    'nothing' => [''], 'a path' => ['/gioi-thieu'], 'no scheme' => ['old.example/a'], 'ftp' => ['ftp://old.example/a'],
    'javascript' => ['javascript:alert(1)'], 'a file' => ['file:///etc/passwd'], 'no host' => ['https:///a'], 'only www' => ['https://./a'],
    'a password in it' => ['https://user:secret@old.example/a'], 'a space in the host' => ['https://old example/a'],
    'not UTF-8' => ["https://old.example/\xC3\x28"], 'a control character' => ["https://old.example/a\0b"],
    'too long' => ['https://old.example/'.str_repeat('a', SourceAddress::MAX_LENGTH)],
]);

it('reads a host name in one form', function (): void {
    expect(SourceAddress::host('WWW.Old.Example.'))->toBe('old.example')
        ->and(SourceAddress::host('www.vn'))->toBe('www.vn')
        ->and(SourceAddress::host('https://old.example'))->toBeNull()
        ->and(SourceAddress::host('old.example/a'))->toBeNull()
        ->and(SourceAddress::host(''))->toBeNull();
});

it('says whether an address has a query that counts', function (string $url, bool $has): void {
    expect(SourceAddress::of($url)?->hasQuery)->toBe($has);
})->with([
    ['https://old.example/?p=12', true], ['https://old.example/a?utm_source=x&id=3', true], ['https://old.example/a', false],
    ['https://old.example/a?', false], ['https://old.example/a?utm_source=x&fbclid=y#b', false],
]);
