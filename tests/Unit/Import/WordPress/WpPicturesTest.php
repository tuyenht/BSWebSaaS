<?php

declare(strict_types=1);

use App\Modules\Import\WordPress\SourceHost;
use App\Modules\Import\WordPress\WpItem;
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

it('keeps apart what is no full address', function (): void {
    $found = wpPicturesOf([7 => ['<img src="/wp-content/uploads/a.jpg"><img src="data:image/png;base64,'.str_repeat('A', 100_000).'"><img src="https://cu.example/'.str_repeat('a', 100_000).'.jpg">']]);

    expect($found->found)->toBe([])->and(array_column($found->unreadable, 'id'))->toBe([7, 7, 7]);
});

it('looks at no more than its bound, covers first within an item, and counts the others once', function (): void {
    $many = implode('', array_map(static fn (int $n): string => "<img src=\"https://cu.example/{$n}.jpg\">", range(1, WpPictures::MAX + 10)));
    $found = wpPicturesOf([7 => [$many.$many, 'https://cu.example/bia.jpg']]);

    expect(count($found->found))->toBe(WpPictures::MAX)->and($found->found[0]['address'])->toEndWith('bia.jpg')->and($found->more)->toBe(11);
});

it('names an item whose text cannot be looked through, and still has its cover', function (): void {
    $found = wpPicturesOf([7 => [str_repeat('<b>', 100_000), 'https://cu.example/bia.jpg']]);

    expect($found->textNotRead)->toBe([7])->and($found->found)->toHaveCount(1);
});
