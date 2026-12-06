<?php

use App\Modules\Media\Models\Media;
use App\Modules\Media\Services\MediaUrlResolver;
use App\Modules\Media\Support\MediaAddresses;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Support\Facades\DB;

/*
 * Which of a website's files the pictures of a stored formatted text are: every form the platform gives
 * a file's address is read, as the file server reads it, and looked up among the website's own rows alone. Any other address
 * names nothing.
 */

beforeEach(function (): void {
    seedTenancy();
    config([
        'media.driver' => 'cloudflare',
        'media.cloudflare.base' => 'https://files.test',
        'media.imgproxy.base' => 'https://img.test/p',
        'media.imgproxy.key' => str_repeat('ab', 16),
        'media.imgproxy.salt' => str_repeat('cd', 16),
        'media.imgproxy.source_bucket' => 's3://bucket',
        'media.widths' => [320, 640, 1280],
    ]);
});

/** @param  array<string, mixed>  $attrs */
function adrFile(string $key, array $attrs = [], int $site = 1): Media
{
    return app(Tenancy::class)->enter($site, fn (): Media => Media::query()->create(array_merge([
        'collection' => 'library', 'slug' => 'anh', 'hash' => hash('sha256', $site.$key), 'storage_key' => $key,
        'disk' => 'r2', 'mime' => 'image/png', 'size' => 1024,
    ], $attrs)));
}

/** The id of the site's file an address names, as a stored text shows it; null when it names none. */
function adrId(string $address, int $site = 1): ?int
{
    return app(Tenancy::class)->enter($site, function () use ($address, $site): ?int {
        $named = MediaAddresses::in(['<p><img src="'.e($address).'" alt=""></p>'])['addresses'];

        return array_values(MediaAddresses::find($site, $named)['found'])[0] ?? null;
    });
}

it('reads every form the platform gives the address of a file', function (string $address): void {
    $file = adrFile('aaaaaa/may-tien-ab12.png');

    expect(adrId($address))->toBe($file->id);
})->with([
    'the media host' => 'https://files.test/aaaaaa/may-tien-ab12.png',
    'resized' => 'https://files.test/aaaaaa/may-tien-ab12.png?w=640',
    'http' => 'http://files.test/aaaaaa/may-tien-ab12.png',
    'no scheme' => '//files.test/aaaaaa/may-tien-ab12.png',
    'host in capitals' => 'https://FILES.Test/aaaaaa/may-tien-ab12.png',
    'a fragment, never sent to the server' => 'https://files.test/aaaaaa/may-tien-ab12.png#x',
    'the files host of its own domain' => 'https://files.a.test/aaaaaa/may-tien-ab12.png',
    'the media folder of its own domain' => 'https://a.test/media/aaaaaa/may-tien-ab12.png?w=1280',
    'the media folder, no host' => '/media/aaaaaa/may-tien-ab12.png',
    'a size with a line break, which a browser drops' => "https://files.test/aaaaaa/may-tien-ab12.png?w=640\n",
    'a tab in the fragment, which a browser drops' => "https://files.test/aaaaaa/may-tien-ab12.png#\tx",
    // the file server reads the path alone, decoded once
    'a query string' => 'https://files.test/aaaaaa/may-tien-ab12.png?v=2',
    'a size and more' => 'https://files.test/aaaaaa/may-tien-ab12.png?w=640&v=2',
    'a size that is no number' => 'https://files.test/aaaaaa/may-tien-ab12.png?w=64a',
    'an empty query' => 'https://files.test/aaaaaa/may-tien-ab12.png?',
    'a query longer than an address' => 'https://files.test/aaaaaa/may-tien-ab12.png?'.str_repeat('x', 1200),
    'a query of an own domain' => 'https://a.test/media/aaaaaa/may-tien-ab12.png?v=2#x',
    'the media folder, no host, a query string' => '/media/aaaaaa/may-tien-ab12.png?v=2',
    'an escaped slash' => 'https://files.test/aaaaaa%2Fmay-tien-ab12.png',
    'an escaped letter' => 'https://files.test/aaaaaa/m%61y-tien-ab12.png',
    'an escaped letter on the files host' => 'https://files.a.test/aaaaaa/m%61y-tien-ab12.png',
    'an escaped letter in its media folder' => 'https://a.test/media/aaaaaa/m%61y-tien-ab12.png',
    'an escaped letter in the media folder, no host' => '/media/aaaaaa/m%61y-tien-ab12.png',
    'the signed form, a question mark in the fragment' => 'https://img.test/p/'.str_repeat('a', 43).'/rs:fit:640:0/plain/s3://bucket/aaaaaa/may-tien-ab12.png@webp#a?b',
]);

it('reads the addresses the resolver gives under every driver', function (string $driver, ?int $width): void {
    $file = adrFile('aaaaaa/may-tien-ab12.png');
    config(['media.driver' => $driver]);
    $address = app(MediaUrlResolver::class)->url($file->storage_key, $width);

    expect(adrId($address))->toBe($file->id);
})->with(['cloudflare', 'static', 'imgproxy'])->with([null, 800]);

it('reads a media base with a port and a folder, and nothing beside it', function (): void {
    $file = adrFile('aaaaaa/may-tien-ab12.png');
    config(['media.cloudflare.base' => 'http://localhost:8080/cdn/']);

    expect(adrId('http://localhost:8080/cdn/aaaaaa/may-tien-ab12.png'))->toBe($file->id)
        ->and(adrId('http://localhost:8080/aaaaaa/may-tien-ab12.png'))->toBeNull()
        ->and(adrId('http://localhost:8080/cdnx/aaaaaa/may-tien-ab12.png'))->toBeNull()
        ->and(adrId('http://localhost/cdn/aaaaaa/may-tien-ab12.png'))->toBeNull()
        ->and(adrId('https://files.test/aaaaaa/may-tien-ab12.png'))->toBeNull();
});

it('names no file for an address in no form of the platform', function (string $address): void {
    adrFile('aaaaaa/may-tien-ab12.png');

    expect(adrId($address))->toBeNull();
})->with([
    'another host' => 'https://cdn.example.test/aaaaaa/may-tien-ab12.png',
    'a host that starts alike' => 'https://files.test.example.test/aaaaaa/may-tien-ab12.png',
    'a host that ends alike' => 'https://xfiles.test/aaaaaa/may-tien-ab12.png',
    'a host under it' => 'https://a.files.test/aaaaaa/may-tien-ab12.png',
    'a dot after the host' => 'https://files.test./aaaaaa/may-tien-ab12.png',
    'a port' => 'https://files.test:8443/aaaaaa/may-tien-ab12.png',
    'a user' => 'https://files.test@example.test/aaaaaa/may-tien-ab12.png',
    'a user before it' => 'https://x@files.test/aaaaaa/may-tien-ab12.png',
    'another scheme' => 'ftp://files.test/aaaaaa/may-tien-ab12.png',
    'the key in a query' => 'https://example.test/?u=https://files.test/aaaaaa/may-tien-ab12.png',
    'a path that is only in the query' => 'https://files.test?/aaaaaa/may-tien-ab12.png',
    'an escaped question mark' => 'https://files.test/aaaaaa/may-tien-ab12.png%3Fw=640',
    'a parent folder' => 'https://files.test/aaaaaa/../aaaaaa/may-tien-ab12.png',
    'a current folder' => 'https://files.test/./aaaaaa/may-tien-ab12.png',
    'two slashes' => 'https://files.test//aaaaaa/may-tien-ab12.png',
    'a letter escaped twice' => 'https://files.test/aaaaaa/m%2561y-tien-ab12.png',
    'a slash escaped twice' => 'https://files.test/aaaaaa%252Fmay-tien-ab12.png',
    'a letter escaped twice on the files host' => 'https://files.a.test/aaaaaa/m%2561y-tien-ab12.png',
    'a letter escaped twice in its media folder' => 'https://a.test/media/aaaaaa/m%2561y-tien-ab12.png',
    'a letter escaped twice in the media folder, no host' => '/media/aaaaaa/m%2561y-tien-ab12.png',
    'an escaped parent folder' => 'https://files.test/%2e%2e/aaaaaa/may-tien-ab12.png',
    'an escaped parent folder in the middle' => 'https://files.test/aaaaaa/%2e%2e/aaaaaa/may-tien-ab12.png',
    'a parent folder escaped twice' => 'https://files.test/%252e%252e/aaaaaa/may-tien-ab12.png',
    'an escaped backslash' => 'https://files.test/aaaaaa%5Cmay-tien-ab12.png',
    'an escaped NUL' => 'https://files.test/aaaaaa/may-tien-ab12.png%00',
    'an escaped line break' => 'https://files.test/aaaaaa/may-tien-ab12.png%0A',
    'an escaped byte that is not UTF-8' => 'https://files.test/aaaaaa/may-tien-ab12.png%FF',
    'an escaped quote, comma and brace' => 'https://files.test/aaaaaa/%22,%7D%7Bmay-tien-ab12.png',
    'a half escape' => 'https://files.test/aaaaaa/may-tien-ab12.png%6',
    'an escaped host' => 'https://files%2Etest/aaaaaa/may-tien-ab12.png',
    'a backslash' => 'https://files.test/aaaaaa\\may-tien-ab12.png',
    'another letter case' => 'https://files.test/aaaaaa/May-Tien-ab12.png',
    'a folder before it' => 'https://files.test/x/aaaaaa/may-tien-ab12.png',
    'only its end' => 'https://files.test/may-tien-ab12.png',
    'the media folder of an unknown domain' => 'https://c.test/media/aaaaaa/may-tien-ab12.png',
    'the files host of an unknown domain' => 'https://files.c.test/aaaaaa/may-tien-ab12.png',
    'another folder of its own domain' => 'https://a.test/img/aaaaaa/may-tien-ab12.png',
    'its own domain without the folder' => 'https://a.test/aaaaaa/may-tien-ab12.png',
    'a folder without a host that is not the media one' => '/img/aaaaaa/may-tien-ab12.png',
    'a letter outside ASCII' => 'https://files.test/aaaaaa/máy-tien-ab12.png',
    'a space' => 'https://files.test/aaaaaa/may tien-ab12.png',
    'a relative path' => 'media/aaaaaa/may-tien-ab12.png',
    'the bare key' => 'aaaaaa/may-tien-ab12.png',
    'the signed form of another bucket' => 'https://img.test/p/'.str_repeat('a', 43).'/rs:fit:640:0/plain/s3://other/aaaaaa/may-tien-ab12.png@webp',
    'the signed form without a signature' => 'https://img.test/p/rs:fit:640:0/plain/s3://bucket/aaaaaa/may-tien-ab12.png@webp',
    'the signed form with a query' => 'https://img.test/p/'.str_repeat('a', 43).'/rs:fit:640:0/plain/s3://bucket/aaaaaa/may-tien-ab12.png@webp?w=640',
    'the signed form, escaped' => 'https://img.test/p/'.str_repeat('a', 43).'/rs:fit:640:0/plain/s3://bucket/aaaaaa/m%61y-tien-ab12.png@webp',
    'the signed form with an empty query' => 'https://img.test/p/'.str_repeat('a', 43).'/rs:fit:640:0/plain/s3://bucket/aaaaaa/may-tien-ab12.png@webp?',
    'data' => 'data:image/png;base64,aaaaaa/may-tien-ab12.png',
    'a quote in the path' => 'https://files.test/aaaaaa/"}{/may-tien-ab12.png',
    'too long' => 'https://files.test/aaaaaa/'.str_repeat('a', 1200).'/may-tien-ab12.png',
]);

it('keeps to the website’s own rows and verified domains', function (): void {
    $theirs = adrFile('bbbbbb/cua-site-b-ab12.png', site: 2);
    $mine = adrFile('aaaaaa/cua-site-a-ab12.png');

    expect(adrId('https://files.test/bbbbbb/cua-site-b-ab12.png'))->toBeNull()
        ->and(adrId('https://files.test/bbbbbb/cua-site-b-ab12.png', 2))->toBe($theirs->id)
        // its own key on another website's domain: that website does not serve it
        ->and(adrId('https://files.b.test/aaaaaa/cua-site-a-ab12.png'))->toBeNull()
        ->and(adrId('https://b.test/media/aaaaaa/cua-site-a-ab12.png'))->toBeNull()
        ->and(adrId('https://a.test/media/aaaaaa/cua-site-a-ab12.png'))->toBe($mine->id);

    DB::connection('pgsql_admin')->table('domains')->insert(['site_id' => 1, 'hostname' => 'cho.test', 'kind' => 'custom', 'is_primary' => false, 'verified_at' => null, 'created_at' => now(), 'updated_at' => now()]);
    expect(adrId('https://cho.test/media/aaaaaa/cua-site-a-ab12.png'))->toBeNull();
    DB::connection('pgsql_admin')->table('domains')->where('hostname', 'cho.test')->update(['verified_at' => now()]);
    expect(adrId('https://cho.test/media/aaaaaa/cua-site-a-ab12.png'))->toBe($mine->id);
});

it('finds a moved file by the key it had, the row that holds a key first, the one outside the Trash next', function (): void {
    $moved = adrFile('aaaaaa/cu-ab12.png', ['meta' => ['moved_from' => 'an-vinh/library/cu.png']]);
    $trashedFirst = adrFile('aaaaaa/hai-1-ab12.png', ['meta' => ['moved_from' => 'an-vinh/library/hai.png']]);
    $live = adrFile('aaaaaa/hai-2-ab12.png', ['meta' => ['moved_from' => 'an-vinh/library/hai.png']]);
    adrFile('aaaaaa/hai-3-ab12.png', ['meta' => ['moved_from' => 'an-vinh/library/hai.png']]);
    $holder = adrFile('s1/library/ba.png');
    adrFile('aaaaaa/ba-ab12.png', ['meta' => ['moved_from' => 's1/library/ba.png']]);
    adrFile('bbbbbb/bon-ab12.png', ['meta' => ['moved_from' => 'an-vinh/library/bon.png']], site: 2);
    app(Tenancy::class)->enter(1, fn () => $trashedFirst->delete());

    expect(adrId('https://files.test/an-vinh/library/cu.png?w=640'))->toBe($moved->id)
        ->and(adrId('https://files.test/aaaaaa/cu-ab12.png'))->toBe($moved->id)
        ->and(adrId('https://files.test/an-vinh/library/hai.png'))->toBe($live->id)
        ->and(adrId('https://files.test/s1/library/ba.png'))->toBe($holder->id)
        ->and(adrId('https://files.test/an-vinh/library/bon.png'))->toBeNull();
});

it('finds a file in the Trash too', function (): void {
    $file = adrFile('aaaaaa/thung-rac-ab12.png');
    app(Tenancy::class)->enter(1, fn () => $file->delete());

    expect(adrId('https://files.test/aaaaaa/thung-rac-ab12.png'))->toBe($file->id);
});

it('reads only the src of pictures, each once, as a browser reads the text', function (): void {
    $html = '<p><IMG SRC="https://files.test/aaaaaa/a-ab12.png"><img src=\'https://files.test/aaaaaa/a-ab12.png\'>'
        .'<img alt="https://files.test/aaaaaa/b-ab12.png" data-src="https://files.test/aaaaaa/b-ab12.png" src="https://files.test/aaaaaa/c-ab12.png?w=640">'
        .'<a href="https://files.test/aaaaaa/d-ab12.png">https://files.test/aaaaaa/d-ab12.png</a>'
        .'&lt;img src="https://files.test/aaaaaa/e-ab12.png"&gt;<!-- <img src="https://files.test/aaaaaa/f-ab12.png"> -->'
        .'<video src="https://files.test/aaaaaa/i-ab12.png"></video><audio src="https://files.test/aaaaaa/k-ab12.png"></audio>'
        .'<img src="https:&#47;&#47;files.test/aaaaaa/g-ab12.png"></p>';

    expect(MediaAddresses::in([$html, null, '', '<p>không có ảnh</p>', '<p><img src="https://files.test/aaaaaa/h-ab12.png"></p>']))->toBe(['addresses' => [
        'https://files.test/aaaaaa/a-ab12.png',
        'https://files.test/aaaaaa/c-ab12.png',
        'https://files.test/aaaaaa/g-ab12.png',
        'https://files.test/aaaaaa/h-ab12.png',
    ], 'cut' => false])
        ->and(MediaAddresses::mayShowPictures('<p>img</p>'))->toBeFalse()
        ->and(MediaAddresses::mayShowPictures(null))->toBeFalse()
        ->and(MediaAddresses::mayShowPictures('<p><IMG src=x>'))->toBeTrue();
});

it('asks once for all the addresses, however many', function (): void {
    $a = adrFile('aaaaaa/a-ab12.png');
    $moved = adrFile('aaaaaa/b-ab12.png', ['meta' => ['moved_from' => 'an-vinh/library/b.png']]);
    $html = implode('', array_map(fn (int $i): string => "<img src=\"https://files.test/aaaaaa/khong-co-{$i}.png\">", range(1, 300)))
        .'<img src="https://files.test/aaaaaa/a-ab12.png"><img src="https://files.test/an-vinh/library/b.png"><img src="https://b.test/media/x/y.png">';

    app(Tenancy::class)->enter(1, function () use ($html, $a, $moved): void {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $named = MediaAddresses::find(1, MediaAddresses::in([$html])['addresses']);
        $none = MediaAddresses::find(1, []);
        $log = DB::getQueryLog();
        DB::disableQueryLog();

        expect($log)->toHaveCount(1)
            ->and($named['found'])->toBe(['https://files.test/aaaaaa/a-ab12.png' => $a->id, 'https://files.test/an-vinh/library/b.png' => $moved->id])
            ->and($named['missing'])->toHaveCount(300)
            ->and($named['missing']['https://files.test/aaaaaa/khong-co-7.png'])->toBe('aaaaaa/khong-co-7.png')
            ->and($named['elsewhere'])->toBe(['https://b.test/media/x/y.png'])
            ->and($none)->toBe(['found' => [], 'missing' => [], 'elsewhere' => []]);
    });
});

it('takes a bounded number of pictures, each once, and says when it left some out', function (): void {
    $shown = fn (string $before, int $n, string $after = ''): string => implode('', array_map(fn (int $i): string => "<img src=\"{$before}{$i}.png{$after}\">", range(1, $n)));
    $max = MediaAddresses::MAX;
    $ours = $shown('https://files.test/aaaaaa/', $max);
    $first = 'https://files.test/aaaaaa/1.png';

    expect(MediaAddresses::in([$ours])['cut'])->toBeFalse()
        // sizes and spellings of one picture are one picture
        ->and(MediaAddresses::in([$ours, $shown('https://files.test/aaaaaa/', $max, '?w=640'), $shown('//files.test/aaaaaa%2F', $max)]))
        ->toBe(['addresses' => array_map(fn (int $i): string => "https://files.test/aaaaaa/{$i}.png", range(1, $max)), 'cut' => false])
        ->and(MediaAddresses::in([$ours, '<img src="https://files.test/aaaaaa/them.png">']))->toMatchArray(['cut' => true])
        ->and(MediaAddresses::in([$ours, '<img src="https://files.test/aaaaaa/them.png">'])['addresses'])->toHaveCount($max)
        // an address in no form is no picture, however many there are
        ->and(MediaAddresses::in([$shown('https://cdn.example.test/', $max + 1), $shown('https://files.test/../', $max + 1), "<img src=\"{$first}\">"]))->toBe(['addresses' => [$first], 'cut' => false]);

    // pictures on domains that may be anyone's never take the place of those that are certainly the platform's
    $foreign = MediaAddresses::in([$shown('https://c.test/media/x/', $max + 5), "<img src=\"{$first}\">", '<img src="/media/aaaaaa/2.png">']);
    expect($foreign['cut'])->toBeTrue()->and($foreign['addresses'])->toHaveCount($max + 2)->toContain($first, '/media/aaaaaa/2.png');
});

it('refuses an address that is not UTF-8, or holds a control character other than a tab or a line break, wherever it stands', function (): void {
    adrFile('aaaaaa/a-ab12.png');
    $named = fn (string $address): array => app(Tenancy::class)->enter(1, fn (): array => MediaAddresses::find(1, [$address])['found']);

    expect($named('https://files.test/aaaaaa/a-ab12.png?v=1'))->toHaveCount(1)
        ->and($named("https://files.test/aaaaaa/a-ab12.png?v=\xff"))->toBe([])
        ->and($named("https://files.test/aaaaaa/a-ab12.png?v=\0"))->toBe([])
        ->and($named("https://files.test/aaaaaa/a-\0ab12.png"))->toBe([])
        ->and($named("https://files.test/aaaaaa/a-\x0bab12.png"))->toBe([])
        ->and($named("https://files.test/aaaaaa/a-\x0cab12.png"))->toBe([])
        ->and($named("https://files.test/aaaaaa/a-ab12.png#\x7f"))->toBe([]);
});

it('drops a tab, a line feed or a carriage return wherever it stands, as a browser does', function (string $address): void {
    $file = adrFile('aaaaaa/may-tien-ab12.png');
    $found = app(Tenancy::class)->enter(1, fn (): array => MediaAddresses::find(1, [$address])['found']);

    expect($found)->toBe([$address => $file->id])
        ->and(MediaAddresses::in(['<p><img src="'.e($address).'" alt=""></p>'])['addresses'])->toBe(['https://files.test/aaaaaa/may-tien-ab12.png']);
})->with([
    'a tab in the path' => "https://files.test/aaaaaa/may-\ttien-ab12.png",
    'a line feed in the host' => "https://files.\ntest/aaaaaa/may-tien-ab12.png",
    'a carriage return in the scheme' => "ht\rtps://files.test/aaaaaa/may-tien-ab12.png",
]);

it('takes no address or key longer than a stored one can be', function (): void {
    $key = fn (int $length): string => 'aaaaaa/'.str_repeat('a', $length - 7);
    $in = fn (string $address): int => count(MediaAddresses::in(['<img src="'.$address.'">'])['addresses']);

    expect($in('https://files.test/'.$key(255)))->toBe(1)
        ->and($in('https://files.test/'.$key(256)))->toBe(0)
        ->and($in('https://files.test/'.$key(20).'#'.str_repeat('x', 1024)))->toBe(1)
        // the limit is on the part that names the file: an escaped letter takes three bytes of it
        ->and($in('https://files.test/aaaaaa/'.str_repeat('%61', 248)))->toBe(1)
        ->and(strlen('https://files.test/aaaaaa/'.str_repeat('%61', 248)))->toBeLessThan(1024);
    config(['media.cloudflare.base' => 'https://files.test/'.str_repeat('x', 1000)]);
    expect($in('https://files.test/'.str_repeat('x', 1000).'/'.$key(20)))->toBe(0);
});

it('asks for the website’s own rows itself, without the database’s row rule', function (): void {
    adrFile('bbbbbb/cua-b-ab12.png', site: 2);
    adrFile('bbbbbb/moi-ab12.png', ['meta' => ['moved_from' => 'an-vinh/library/cu.png']], site: 2);
    $addresses = ['https://files.test/bbbbbb/cua-b-ab12.png', 'https://files.test/an-vinh/library/cu.png'];

    // this connection reads every website's rows
    $find = fn (int $site): array => DB::usingConnection('pgsql_admin', fn (): array => MediaAddresses::find($site, $addresses));
    expect($find(2)['found'])->toHaveCount(2)->and($find(1)['found'])->toBe([]);
});

it('never looks for a file moved away from a website code: nothing can have been', function (): void {
    foreach (['aaaaaa', 'bbbbbb', 'cccccc', 'dddddd'] as $i => $code) {
        adrFile("aaaaaa/moi-{$i}-ab12.png", ['meta' => ['moved_from' => "{$code}/cu-ab12.png"]]);
    }
    // the code of a removed website is a name kept for ever too
    DB::connection('pgsql_admin')->table('reserved_site_codes')->insert(['code' => 'dddddd', 'reason' => 'deleted_site']);

    foreach (['aaaaaa', 'bbbbbb', 'cccccc', 'dddddd'] as $code) {
        expect(adrId("https://files.test/{$code}/cu-ab12.png"))->toBeNull();
    }
    expect(app(Tenancy::class)->enter(1, fn (): array => MediaAddresses::movedKeys(1)))->toBe([]);
    DB::connection('pgsql_admin')->table('reserved_site_codes')->where('code', 'dddddd')->delete();
});

it('looks for a file moved away from an old folder that only looks like a code, its owner removed or not', function (?int $owner): void {
    DB::connection('pgsql_admin')->table('reserved_site_codes')->insert(['code' => 'nhanam', 'reason' => 'legacy_key', 'site_id' => $owner]);
    $file = adrFile('aaaaaa/moi-ab12.png', ['meta' => ['moved_from' => 'nhanam/library/cu.png']]);

    expect(adrId('https://files.test/nhanam/library/cu.png'))->toBe($file->id)
        ->and(app(Tenancy::class)->enter(1, fn (): array => MediaAddresses::movedKeys(1)))->toBe(['nhanam/library/cu.png' => $file->id]);
    DB::connection('pgsql_admin')->table('reserved_site_codes')->where('code', 'nhanam')->delete();
})->with(['owned' => 1, 'its owner removed' => null]);

it('looks for a file moved away from a folder that is no code', function (): void {
    $file = adrFile('aaaaaa/moi-ab12.png', ['meta' => ['moved_from' => 'thu-muc-cu/library/cu.png']]);

    expect(DB::connection('pgsql_admin')->table('reserved_site_codes')->where('code', 'thu-muc-cu')->exists())->toBeFalse()
        ->and(adrId('https://files.test/thu-muc-cu/library/cu.png'))->toBe($file->id)
        ->and(app(Tenancy::class)->enter(1, fn (): array => MediaAddresses::movedKeys(1)))->toBe(['thu-muc-cu/library/cu.png' => $file->id]);
});

it('finds the same files by the list of old keys as by asking for them, and asks for none then', function (): void {
    $moved = adrFile('aaaaaa/cu-ab12.png', ['meta' => ['moved_from' => 'an-vinh/library/cu.png']]);
    $trashed = adrFile('aaaaaa/hai-1-ab12.png', ['meta' => ['moved_from' => 'an-vinh/library/hai.png']]);
    $live = adrFile('aaaaaa/hai-2-ab12.png', ['meta' => ['moved_from' => 'an-vinh/library/hai.png']]);
    adrFile('aaaaaa/hai-3-ab12.png', ['meta' => ['moved_from' => 'an-vinh/library/hai.png']]);
    $holder = adrFile('s1/library/ba.png');
    adrFile('aaaaaa/ba-ab12.png', ['meta' => ['moved_from' => 's1/library/ba.png']]);
    adrFile('bbbbbb/bon-ab12.png', ['meta' => ['moved_from' => 'an-vinh/library/bon.png']], site: 2);
    app(Tenancy::class)->enter(1, fn () => $trashed->delete());
    $addresses = array_map(fn (string $path): string => "https://files.test/{$path}", ['an-vinh/library/cu.png', 'an-vinh/library/hai.png', 's1/library/ba.png', 'an-vinh/library/bon.png']);
    $addresses[] = 'https://b.test/media/an-vinh/library/cu.png';

    $keys = app(Tenancy::class)->enter(1, fn (): array => MediaAddresses::movedKeys(1));
    // this connection reads every website's rows
    expect(DB::usingConnection('pgsql_admin', fn (): array => MediaAddresses::movedKeys(1)))->toBe($keys)
        ->and($keys)->toBe(['an-vinh/library/cu.png' => $moved->id, 'an-vinh/library/hai.png' => $live->id, 's1/library/ba.png' => $keys['s1/library/ba.png']]);
    [$asked, $listed, $empty] = app(Tenancy::class)->enter(1, fn (): array => [MediaAddresses::find(1, $addresses), MediaAddresses::find(1, $addresses, $keys), MediaAddresses::find(1, $addresses, [])]);
    expect($listed)->toBe($asked)
        ->and($asked['found'])->toBe([$addresses[0] => $moved->id, $addresses[1] => $live->id, $addresses[2] => $holder->id])
        ->and($asked['missing'])->toBe([$addresses[3] => 'an-vinh/library/bon.png'])->and($asked['elsewhere'])->toBe([$addresses[4]])
        ->and($empty['found'])->toBe([$addresses[2] => $holder->id]);
});

it('knows another website’s domain only once it is verified', function (): void {
    DB::connection('pgsql_admin')->table('domains')->insert(['site_id' => 2, 'hostname' => 'cho.test', 'kind' => 'custom', 'is_primary' => false, 'verified_at' => null, 'created_at' => now(), 'updated_at' => now()]);
    $elsewhere = fn (): array => app(Tenancy::class)->enter(1, fn (): array => MediaAddresses::find(1, ['https://cho.test/media/x/y.png']))['elsewhere'];

    expect($elsewhere())->toBe([]);
    DB::connection('pgsql_admin')->table('domains')->where('hostname', 'cho.test')->update(['verified_at' => now()]);
    expect($elsewhere())->toBe(['https://cho.test/media/x/y.png']);
});

it('gives the old key to the older of two files whichever the database reads first', function (): void {
    $older = adrFile('aaaaaa/z-ab12.png', ['meta' => ['moved_from' => 'an-vinh/library/hai.png']]);
    adrFile('aaaaaa/a-ab12.png', ['meta' => ['moved_from' => 'an-vinh/library/hai.png']]);
    // rewritten, the older row lies behind the newer one in the table
    DB::connection('pgsql_admin')->table('media')->where('id', $older->id)->update(['size' => 2048]);

    expect(adrId('https://files.test/an-vinh/library/hai.png'))->toBe($older->id)
        ->and(app(Tenancy::class)->enter(1, fn (): array => MediaAddresses::movedKeys(1)))->toBe(['an-vinh/library/hai.png' => $older->id]);
});
