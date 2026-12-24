<?php

use App\Modules\Import\WordPress\PageOrder;
use App\Modules\Import\WordPress\TranslationGroups;
use App\Modules\Import\WordPress\WpItem;
use App\Modules\Import\WordPress\WpPicture;
use App\Modules\Import\WordPress\WpSlug;

/*
 * The link, the order, the languages and the picture addresses of old WordPress items.
 */

/** @param array<string, int> $translations */
function wpShapesItem(int $id, int $parent = 0, ?string $language = null, array $translations = []): WpItem
{
    return new WpItem($id, 'page', 'https://cu.example/?p='.$id, parentId: $parent, language: $language, translations: $translations);
}

it('decodes a link and drops the end cut inside a letter', function (string $raw, string $slug): void {
    expect(WpSlug::of($raw))->toBe($slug);
})->with([
    'plain' => ['gioi-thieu', 'gioi-thieu'],
    'capitals' => ['About-Us', 'about-us'],
    'percent form' => ['gioi%2Dthieu', 'gioi-thieu'],
    'cut after a byte of a letter' => ['abc-%e4', 'abc'],
    'cut after two bytes' => ['abc-%e4%bc', 'abc'],
    'cut inside a «%xx»' => ['abc-%e4%bc%9', 'abc'],
    'Japanese is refused' => ['%e4%bc%9a%e7%a4%be', ''],
    'accented letters are refused' => ['giới-thiệu', ''],
    'underscore is refused' => ['a_b', ''],
    'at the length limit' => [str_repeat('a', 200), str_repeat('a', 200)],
    'over it' => [str_repeat('a', 201), ''],
    'broken bytes' => ["a\xFF\xFF\xFF\xFFb", ''],
]);

it('puts parents before children, whatever order they came in', function (): void {
    $order = PageOrder::of([wpShapesItem(3, 2), wpShapesItem(4), wpShapesItem(2, 1), wpShapesItem(1), wpShapesItem(5, 99)]);

    expect(array_column($order->ordered, 'id'))->toBe([1, 2, 3, 4, 5])
        ->and($order->loops)->toBe([])
        ->and($order->outsideParents)->toBe([99]);
});

it('refuses the pages of a loop and keeps those below it', function (): void {
    $order = PageOrder::of([wpShapesItem(3, 1), wpShapesItem(1, 2), wpShapesItem(2, 1), wpShapesItem(7, 7)]);

    expect($order->loops)->toBe([1, 2, 7])->and(array_column($order->ordered, 'id'))->toBe([3]);
});

it('orders a long chain', function (): void {
    $pages = array_map(static fn (int $id): WpItem => wpShapesItem($id, $id === 20000 ? 0 : $id + 1), range(1, 20000));

    expect(PageOrder::of($pages)->ordered[0]->id)->toBe(20000);
});

it('pairs one text in four languages, though one list leaves a language out', function (): void {
    $three = ['vi' => 1, 'ja' => 2, 'en' => 3];

    $groups = TranslationGroups::of([
        wpShapesItem(3, language: 'en', translations: $three),
        wpShapesItem(4, language: 'zh', translations: $three + ['zh' => 4]),
        wpShapesItem(8, language: 'vi', translations: ['vi' => 8]),
        wpShapesItem(9),
    ]);

    expect($groups->groups)->toEqualCanonicalizing([['vi' => 1, 'ja' => 2, 'en' => 3, 'zh' => 4], ['vi' => 8]])
        ->and($groups->mismatched)->toBe([]);
});

it('leaves lists that contradict each other to a person', function (array $items): void {
    $groups = TranslationGroups::of($items);

    expect($groups->groups)->toBe([])->and($groups->mismatched)->toHaveCount(1);
})->with([
    'two items claim one translation' => [[
        wpShapesItem(1, language: 'vi', translations: ['vi' => 1, 'en' => 2]),
        wpShapesItem(3, language: 'vi', translations: ['vi' => 3, 'en' => 2]),
    ]],
    'one item in two languages' => [[
        wpShapesItem(1, language: 'vi', translations: ['vi' => 1, 'en' => 2]),
        wpShapesItem(2, language: 'ja'),
    ]],
]);

it('fetches the original of a sized picture first, one key for every size', function (): void {
    $sized = WpPicture::of('https://cu.example/wp-content/uploads/may-bom-300x200.jpg');
    $scaled = WpPicture::of('//cu.example/wp-content/uploads/may-bom-scaled.jpg');
    $plain = WpPicture::of('https://www.cu.example/wp-content/uploads/may-bom.jpg?ver=2');

    expect($sized?->candidates)->toBe(['https://cu.example/wp-content/uploads/may-bom.jpg', 'https://cu.example/wp-content/uploads/may-bom-300x200.jpg'])
        ->and($scaled?->candidates)->toBe(['https://cu.example/wp-content/uploads/may-bom-scaled.jpg'])
        ->and($scaled?->key)->toBe($sized?->key)
        ->and($plain?->key)->toBe($sized?->key);
});

it('leaves a name that only looks like a size', function (): void {
    $url = 'https://cu.example/photo-1024x768-plan.jpg';

    expect(WpPicture::of($url)?->candidates)->toBe([$url]);
});

it('takes no address it could not fetch', function (string $address): void {
    expect(WpPicture::of($address))->toBeNull();
})->with(['data:image/gif;base64,R0', '/wp-content/a.jpg', 'ftp://cu.example/a.jpg', '']);
