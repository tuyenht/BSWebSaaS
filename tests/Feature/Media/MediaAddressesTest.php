<?php

use App\Modules\Media\Models\Media;
use App\Modules\Media\Services\MediaUrlResolver;
use App\Modules\Media\Support\MediaAddresses;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Support\Facades\DB;

/*
 * Which of a website's files the pictures of a stored formatted text are: every form the platform gives
 * a file's address is read, exactly, and looked up among the website's own rows alone. Any other address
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
        $named = MediaAddresses::in(['<p><img src="'.e($address).'" alt=""></p>']);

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
    'a query string' => 'https://files.test/aaaaaa/may-tien-ab12.png?v=2',
    'a size and more' => 'https://files.test/aaaaaa/may-tien-ab12.png?w=640&v=2',
    'a size that is no number' => 'https://files.test/aaaaaa/may-tien-ab12.png?w=64a',
    'a size with a line break' => "https://files.test/aaaaaa/may-tien-ab12.png?w=640\n",
    'an empty query' => 'https://files.test/aaaaaa/may-tien-ab12.png?',
    'a parent folder' => 'https://files.test/aaaaaa/../aaaaaa/may-tien-ab12.png',
    'a current folder' => 'https://files.test/./aaaaaa/may-tien-ab12.png',
    'two slashes' => 'https://files.test//aaaaaa/may-tien-ab12.png',
    'an escaped slash' => 'https://files.test/aaaaaa%2Fmay-tien-ab12.png',
    'an escaped letter' => 'https://files.test/aaaaaa/m%61y-tien-ab12.png',
    'an escaped parent folder' => 'https://files.test/%2e%2e/aaaaaa/may-tien-ab12.png',
    'a backslash' => 'https://files.test/aaaaaa\\may-tien-ab12.png',
    'another letter case' => 'https://files.test/aaaaaa/May-Tien-ab12.png',
    'a folder before it' => 'https://files.test/x/aaaaaa/may-tien-ab12.png',
    'only its end' => 'https://files.test/may-tien-ab12.png',
    'the media folder of an unknown domain' => 'https://c.test/media/aaaaaa/may-tien-ab12.png',
    'the files host of an unknown domain' => 'https://files.c.test/aaaaaa/may-tien-ab12.png',
    'another folder of its own domain' => 'https://a.test/img/aaaaaa/may-tien-ab12.png',
    'its own domain without the folder' => 'https://a.test/aaaaaa/may-tien-ab12.png',
    'a folder without a host that is not the media one' => '/img/aaaaaa/may-tien-ab12.png',
    'the media folder, no host, a query string' => '/media/aaaaaa/may-tien-ab12.png?v=2',
    'a letter outside ASCII' => 'https://files.test/aaaaaa/máy-tien-ab12.png',
    'a space' => 'https://files.test/aaaaaa/may tien-ab12.png',
    'a relative path' => 'media/aaaaaa/may-tien-ab12.png',
    'the bare key' => 'aaaaaa/may-tien-ab12.png',
    'the signed form of another bucket' => 'https://img.test/p/'.str_repeat('a', 43).'/rs:fit:640:0/plain/s3://other/aaaaaa/may-tien-ab12.png@webp',
    'the signed form without a signature' => 'https://img.test/p/rs:fit:640:0/plain/s3://bucket/aaaaaa/may-tien-ab12.png@webp',
    'the signed form with a query' => 'https://img.test/p/'.str_repeat('a', 43).'/rs:fit:640:0/plain/s3://bucket/aaaaaa/may-tien-ab12.png@webp?w=640',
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

    expect(MediaAddresses::in([$html, null, '', '<p>không có ảnh</p>', '<p><img src="https://files.test/aaaaaa/h-ab12.png"></p>']))->toBe([
        'https://files.test/aaaaaa/a-ab12.png',
        'https://files.test/aaaaaa/c-ab12.png?w=640',
        'https://files.test/aaaaaa/g-ab12.png',
        'https://files.test/aaaaaa/h-ab12.png',
    ])
        ->and(MediaAddresses::mayShowPictures('<p>img</p>'))->toBeFalse()
        ->and(MediaAddresses::mayShowPictures(null))->toBeFalse()
        ->and(MediaAddresses::mayShowPictures('<p><IMG src=x>'))->toBeTrue();
});

it('asks once for all the addresses, however many, and for a bounded number of them', function (): void {
    $a = adrFile('aaaaaa/a-ab12.png');
    $moved = adrFile('aaaaaa/b-ab12.png', ['meta' => ['moved_from' => 'an-vinh/library/b.png']]);
    $html = implode('', array_map(fn (int $i): string => "<img src=\"https://files.test/aaaaaa/khong-co-{$i}.png\">", range(1, 300)))
        .'<img src="https://files.test/aaaaaa/a-ab12.png"><img src="https://files.test/an-vinh/library/b.png"><img src="https://b.test/media/x/y.png">';

    app(Tenancy::class)->enter(1, function () use ($html, $a, $moved): void {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $named = MediaAddresses::find(1, MediaAddresses::in([$html]));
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

    $many = implode('', array_map(fn (int $i): string => "<img src=\"https://files.test/aaaaaa/{$i}.png\">", range(1, MediaAddresses::MAX + 5)));
    expect(MediaAddresses::in([$many, '<img src="https://files.test/aaaaaa/a-ab12.png">']))->toHaveCount(MediaAddresses::MAX);
});

it('takes no address or key longer than a stored one can be', function (): void {
    $key = fn (int $length): string => 'aaaaaa/'.str_repeat('a', $length - 7);
    $in = fn (string $address): int => count(MediaAddresses::in(['<img src="'.$address.'">']));

    expect($in('https://files.test/'.$key(255)))->toBe(1)
        ->and($in('https://files.test/'.$key(256)))->toBe(0)
        ->and($in('https://files.test/'.$key(20).'#'.str_repeat('x', 1024 - 40)))->toBe(1)
        ->and($in('https://files.test/'.$key(20).'#'.str_repeat('x', 1024)))->toBe(0);
});

it('asks for the website’s own rows itself, without the database’s row rule', function (): void {
    adrFile('bbbbbb/cua-b-ab12.png', site: 2);
    adrFile('bbbbbb/moi-ab12.png', ['meta' => ['moved_from' => 'an-vinh/library/cu.png']], site: 2);
    $addresses = ['https://files.test/bbbbbb/cua-b-ab12.png', 'https://files.test/an-vinh/library/cu.png'];

    // this connection reads every website's rows
    $find = fn (int $site): array => DB::usingConnection('pgsql_admin', fn (): array => MediaAddresses::find($site, $addresses));
    expect($find(2)['found'])->toHaveCount(2)->and($find(1)['found'])->toBe([]);
});

it('never asks for moved files when every key is found or is the website’s own', function (): void {
    // a moved file whose old key is under the website's own code: no road writes one, so it is not looked for
    adrFile('aaaaaa/moi-ab12.png', ['meta' => ['moved_from' => 'aaaaaa/cu-ab12.png']]);

    expect(adrId('https://files.test/aaaaaa/cu-ab12.png'))->toBeNull();
});
