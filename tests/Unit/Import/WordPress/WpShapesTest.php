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
    'cut after three bytes' => ['abc-%f0%9f%98', 'abc'],
    'a broken byte in the middle is no cut' => ["x\xFFy", ''],
    'a broken byte in the middle, encoded' => ['abc%FFde', ''],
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

it('leaves out a translation that names no item', function (): void {
    $groups = TranslationGroups::of([
        wpShapesItem(1, language: 'vi', translations: ['vi' => 1, 'en' => 0]),
        wpShapesItem(2, language: 'vi', translations: ['vi' => 2, 'en' => 0, 'ja' => -1]),
    ]);

    expect($groups->groups)->toBe([['vi' => 1], ['vi' => 2]])->and($groups->mismatched)->toBe([]);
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

/** @return array<string, string> address to fetch => its key */
function wpShapesCandidates(string $address): array
{
    return array_column(WpPicture::of($address)->candidates ?? [], 'key', 'url');
}

it('fetches the original of a sized picture first, each candidate with its own key', function (): void {
    $folder = 'https://cu.example/wp-content/uploads/';
    $sized = wpShapesCandidates($folder.'may-bom-300x200.jpg');
    $plain = wpShapesCandidates('//www.cu.example/wp-content/uploads/may-bom.jpg?ver=2');

    expect(array_keys($sized))->toBe([$folder.'may-bom.jpg', $folder.'may-bom-300x200.jpg'])
        ->and($sized[$folder.'may-bom.jpg'])->not->toBe($sized[$folder.'may-bom-300x200.jpg'])
        ->and($plain)->toBe(array_fill_keys(['https://www.cu.example/wp-content/uploads/may-bom.jpg', 'https://www.cu.example/wp-content/uploads/may-bom.jpg?ver=2'], $sized[$folder.'may-bom.jpg']))
        ->and(array_keys(wpShapesCandidates($folder.'may-bom-scaled.jpg')))->toBe([$folder.'may-bom-scaled.jpg']);
});

it('fetches the original before a size that a parameter asks for', function (string $written, array $fetched): void {
    $folder = 'https://cu.example/';

    expect(array_keys(wpShapesCandidates($folder.$written)))->toBe(array_map(static fn (string $name): string => $folder.$name, $fetched));
})->with([
    'a parameter' => ['may.jpg?resize=300%2C200&ssl=1', ['may.jpg', 'may.jpg?resize=300%2C200&ssl=1']],
    'a name and a parameter' => ['may-300x200.jpg?w=300', ['may.jpg', 'may-300x200.jpg', 'may-300x200.jpg?w=300']],
    'beside one that says which picture' => ['may.jpg?id=7&w=300', ['may.jpg?id=7', 'may.jpg?id=7&w=300']],
    'an anchor' => ['may.jpg#anh', ['may.jpg']],
    'a script, whose parameters nobody knows' => ['anh.php?w=300', ['anh.php?w=300']],
]);

it('says whether the address as written has parameters the others were asked without', function (string $written, bool $cut): void {
    expect(WpPicture::of('https://cu.example/'.$written)?->cut)->toBe($cut);
})->with([
    ['may.jpg?w=300', true], ['may-300x200.jpg?w=300&s=abc', true], ['may-300x200.jpg', false], ['may.jpg?s=abc', false], ['may.jpg#anh', false], ['anh.php?w=300', false],
]);

it('keeps two pictures whose names end like sizes apart', function (): void {
    $small = array_values(wpShapesCandidates('https://cu.example/plate-600x1200.jpg'));
    $large = array_values(wpShapesCandidates('https://cu.example/plate-1200x2400.jpg'));

    // the original is one address for both; what is fetched as written is not
    expect($small[0])->toBe($large[0])->and($small[1])->not->toBe($large[1]);
});

it('counts every parameter of a picture address but those of its size', function (): void {
    $key = static fn (string $address): string => array_values(wpShapesCandidates('https://cu.example/'.$address))[0];

    expect($key('t.jpg?src=a'))->not->toBe($key('t.jpg?src=b'))
        ->and($key('t.jpg?src=a&w=300&h=200'))->toBe($key('t.jpg?src=a'))
        ->and($key('t.jpg?resize=300%2C200&ssl=1'))->toBe($key('t.jpg'))
        ->and($key('hinh.php?w=300'))->not->toBe($key('hinh.php'));
});

it('leaves a name that only looks like a size', function (): void {
    $url = 'https://cu.example/photo-1024x768-plan.jpg';

    expect(array_keys(wpShapesCandidates($url)))->toBe([$url]);
});

it('takes no address it could not fetch', function (string $address): void {
    expect(WpPicture::of($address))->toBeNull();
})->with(['data:image/gif;base64,R0', '/wp-content/a.jpg', 'ftp://cu.example/a.jpg', '']);
