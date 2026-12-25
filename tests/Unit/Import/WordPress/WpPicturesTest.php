<?php

declare(strict_types=1);

use App\Modules\Import\WordPress\SourceHost;
use App\Modules\Import\WordPress\WpItem;
use App\Modules\Import\WordPress\WpPicture;
use App\Modules\Import\WordPress\WpPictures;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;

/*
 * Which pictures items of an old website have: each address once, as it was written, within a bound that is told.
 */

beforeEach(function (): void {
    $app = new Container;
    $app->instance('config', new Repository(['tenancy' => ['primary_base' => 'web.example']]));
    Container::setInstance($app);
});
afterEach(function (): void {
    Container::setInstance(null);
});

/** @param  array<int, array{0: string, 1?: string|null}>  $items  text and cover by id */
function wpPicturesOf(array $items): WpPictures
{
    return WpPictures::of(array_map(
        static fn (int $id, array $item): WpItem => new WpItem(id: $id, type: 'page', link: "https://cu.example/{$id}/", html: $item[0], coverUrl: $item[1] ?? null),
        array_keys($items),
        $items,
    ), SourceHost::of('cu.example', ['moi.example']));
}

it('finds the cover and the pictures of the text, each address once, a late one at its real address', function (): void {
    $found = wpPicturesOf([
        7 => ['<p><img src="https://cu.example/a.jpg" alt="Một"><img src="data:image/gif;base64,R0lGOD" data-src="https://cu.example/late.jpg" alt=" "></p>', 'https://cu.example/bia.jpg'],
        8 => ['<img src=" https://cu.example/a.jpg "><img src="">', 'https://cu.example/bia.jpg'],
    ]);

    expect(array_map(static fn (array $one): array => [$one['id'], $one['address'], $one['bare']], $found->found))->toBe([
        [7, 'https://cu.example/bia.jpg', false],
        // described in the first text, not in the second
        [7, 'https://cu.example/a.jpg', true],
        [7, 'https://cu.example/late.jpg', true],
    ])->and([$found->unreadable, $found->more, $found->textNotRead])->toBe([[], 0, []]);
});

it('keeps apart what is no address of a file', function (): void {
    $found = wpPicturesOf([7 => ['<img src="a.jpg"><img src="../a.jpg"><img src="/\evil.example/a.jpg"><img src="data:image/png;base64,'.str_repeat('A', 100_000).'"><img src="https://cu.example/'.str_repeat('a', 100_000).'.jpg"><img src="/'.str_repeat('b', 100_000).'.jpg">', '../bia.jpg']]);

    expect($found->found)->toBe([])->and(array_column($found->unreadable, 'id'))->toBe(array_fill(0, 7, 7))
        ->and(array_slice(array_column($found->unreadable, 'address'), 0, 4))->toBe(['../bia.jpg', 'a.jpg', '../a.jpg', '/\evil.example/a.jpg']);
});

it('takes a picture within the old website for the one at its full address, and keeps what was written', function (): void {
    $found = wpPicturesOf([
        7 => ['<img alt="x" src=" /f/a-300x200.jpg "><img alt="x" src="//cdn.example/b.jpg">', '/f/bia.jpg'],
        8 => ['<img src="https://cu.example/f/a-300x200.jpg"><img alt="x" src="https://cdn.example/b.jpg">', 'https://cu.example/f/bia.jpg'],
    ]);

    expect(array_map(static fn (array $one): array => [$one['address'], $one['whole'], $one['bare']], $found->found))->toBe([
        ['/f/bia.jpg', 'https://cu.example/f/bia.jpg', false],
        ['/f/a-300x200.jpg', 'https://cu.example/f/a-300x200.jpg', true],
        ['//cdn.example/b.jpg', 'https://cdn.example/b.jpg', false],
    ])->and($found->unreadable)->toBe([])
        ->and($found->found[1]['picture'])->toEqual(WpPicture::of('https://cu.example/f/a-300x200.jpg'));
});

it('makes an address whole with the scheme and host of its item', function (string $written, string $link, string $whole): void {
    expect(WpPicture::whole($written, $link, SourceHost::of('cu.example', ['moi.example'])))->toBe($whole);
})->with([
    'from the root' => [' /f/a.jpg?w=300 ', 'https://cu.example/bai/', 'https://cu.example/f/a.jpg?w=300'],
    'an item over http, with www' => ['/f/a.jpg', 'http://WWW.cu.example', 'http://www.cu.example/f/a.jpg'],
    'a link that names its port' => ['/f/a.jpg', 'https://cu.example:443/bai/', 'https://cu.example/f/a.jpg'],
    'another host' => ['//cdn.example/a.jpg', 'http://cu.example/bai/', 'http://cdn.example/a.jpg'],
    'no link' => ['/f/a.jpg', '', 'https://cu.example/f/a.jpg'],
    'a link elsewhere' => ['/f/a.jpg', 'http://khac.example/bai/', 'https://cu.example/f/a.jpg'],
    'a link with a user name' => ['/f/a.jpg', 'http://cu.example@khac.example/', 'https://cu.example/f/a.jpg'],
    'a link on another port' => ['/f/a.jpg', 'http://cu.example:8080/', 'https://cu.example/f/a.jpg'],
    'a link without a scheme' => ['//cdn.example/a.jpg', '//cu.example/bai/', 'https://cdn.example/a.jpg'],
    'a full one' => ['http://khac.example/a.jpg', 'https://cu.example/bai/', 'http://khac.example/a.jpg'],
    'from the folder of the page' => ['a.jpg', 'https://cu.example/bai/', 'a.jpg'],
    'from the folder above' => ['../a.jpg', 'https://cu.example/bai/', '../a.jpg'],
    'nothing' => [' ', 'https://cu.example/bai/', ''],
]);

it('keeps http for an item whose link has its host in letters', function (): void {
    $host = SourceHost::of('tiếngviệt.example', ['moi.example']);

    expect(WpPicture::whole('/f/a.jpg', 'http://tiếngviệt.example/bai/', $host))->toBe('http://'.$host->name.'/f/a.jpg')
        ->and($host->name)->toStartWith('xn--');
});

it('leads no address without a host of its own to another website', function (string $written, bool $taken): void {
    foreach (['https://cu.example/bai/', 'http://cu.example', '', '/\evil.example/'] as $link) {
        $picture = WpPicture::of(WpPicture::whole($written, $link, SourceHost::of('cu.example', ['moi.example'])));

        expect(array_unique(array_map(static fn (array $one): mixed => parse_url($one['url'], PHP_URL_HOST), $picture->candidates ?? [])))->toBe($taken ? ['cu.example'] : []);
    }
})->with([
    ['/\evil.example/a.jpg', false], ['\\evil.example/a.jpg', false], ['\/evil.example/a.jpg', false], ['//\evil.example/a.jpg', false],
    ['///evil.example/a.jpg', false], ['////evil.example/a.jpg', false], ["/\t/evil.example/a.jpg", false], ["/\n\\evil.example/a.jpg", false],
    ['@evil.example/a.jpg', false], ['.evil.example/a.jpg', false], [':80@evil.example/a.jpg', false],
    ['//cu.example@evil.example/a.jpg', false], ['//cu.example\@evil.example/a.jpg', false], ['//evil.example\@cu.example/a.jpg', false],
    ['/'.str_repeat('a', 100_000).'@evil.example/a.jpg', false],
    // these stay on the old website, whatever their path says
    ['/ /evil.example/a.jpg', true], ['/@evil.example/a.jpg', true], ['/..//evil.example/a.jpg', true], ['/%2F/evil.example/a.jpg', true], ['/https://evil.example/a.jpg', true],
]);

it('looks at no more than its bound, covers first within an item, and counts the others once', function (): void {
    $many = implode('', array_map(static fn (int $n): string => "<img src=\"https://cu.example/{$n}.jpg\">", range(1, WpPictures::MAX + 10)));
    $found = wpPicturesOf([7 => [$many.$many, 'https://cu.example/bia.jpg']]);

    expect(count($found->found))->toBe(WpPictures::MAX)->and($found->found[0]['address'])->toEndWith('bia.jpg')->and($found->more)->toBe(11);
});

it('names an item whose text cannot be looked through, and still has its cover', function (): void {
    $found = wpPicturesOf([7 => [str_repeat('<b>', 100_000), 'https://cu.example/bia.jpg']]);

    expect($found->textNotRead)->toBe([7])->and($found->found)->toHaveCount(1);
});
