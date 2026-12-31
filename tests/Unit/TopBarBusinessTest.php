<?php

declare(strict_types=1);

use App\Modules\Theme\Chrome\StorefrontChrome;

function topBar(array $items, ?array $business): array
{
    $header = StorefrontChrome::header(['top_bar' => ['items' => $items]], 'vi', 'vi');

    return array_map(
        fn (array $item): array => [$item['text'], $item['href']],
        StorefrontChrome::withBusiness($header ?? [], $business)['top_bar'],
    );
}

$stored = [
    ['kind' => 'address', 'text' => 'Trụ sở: Đường cũ'],
    ['kind' => 'phone', 'text' => 'Hotline: 0900 000 000', 'value' => '0900000000'],
    ['kind' => 'email', 'text' => 'cu@example.test', 'value' => 'cu@example.test'],
    ['kind' => 'phone', 'text' => 'Bán hàng: 0911 111 111', 'value' => '0911111111'],
];

it('shows the company information in place of the stored contacts, keeping each label', function () use ($stored): void {
    $business = ['address' => 'Đường mới, Hà Nội', 'phone' => '0988 888 888', 'email' => 'moi@example.test'];

    expect(topBar($stored, $business))->toBe([
        ['Trụ sở: Đường mới, Hà Nội', null],
        ['Hotline: 0988 888 888', 'tel:0988888888'],
        ['moi@example.test', 'mailto:moi@example.test'],
        ['Bán hàng: 0911 111 111', 'tel:0911111111'],
    ]);
});

it('keeps the stored contacts while the company information is empty', function () use ($stored): void {
    $kept = topBar($stored, null);

    expect(topBar($stored, ['address' => '', 'phone' => null]))->toBe($kept)
        ->and($kept[1])->toBe(['Hotline: 0900 000 000', 'tel:0900000000']);
});

it('keeps words that hold no number and prefers the hotline the footer shows', function (): void {
    $items = [['kind' => 'phone', 'text' => 'Gọi tư vấn', 'value' => '0900000000']];

    expect(topBar($items, ['hotline' => '1900 1234', 'phone' => '0988 888 888']))
        ->toBe([['Gọi tư vấn', 'tel:19001234']]);
});

it('follows the choice stored on an item', function (): void {
    $items = [
        ['kind' => 'phone', 'text' => 'Đặt hàng: 0900 000 000', 'value' => '0900000000', 'sync' => false],
        ['kind' => 'phone', 'sync' => true],
    ];

    expect(topBar($items, ['phone' => '0988 888 888']))->toBe([
        ['Đặt hàng: 0900 000 000', 'tel:0900000000'],
        ['0988 888 888', 'tel:0988888888'],
    ])->and(topBar($items, null))->toBe([['Đặt hàng: 0900 000 000', 'tel:0900000000']]);
});

it('replaces the whole number and keeps a label that holds a time', function (string $stored, string $shown): void {
    $items = [['kind' => 'phone', 'text' => $stored, 'value' => '0900000000']];

    expect(topBar($items, ['phone' => '0988 888 888']))->toBe([[$shown, 'tel:0988888888']]);
})->with([
    'hours in the label' => ['Hotline (8:00 - 17:00): 0900 000 000', 'Hotline (8:00 - 17:00): 0988 888 888'],
    'hours and no label' => ['Gọi 8:00-17:00 - 0900 000 000', '0988 888 888'],
    'digits in pairs' => ['Hotline: 09 00 00 00 00', 'Hotline: 0988 888 888'],
    'full-width colon' => ['电话：0900000000', '电话：0988 888 888'],
    'no number of its own' => ['Hỗ trợ 24/7', 'Hỗ trợ 24/7'],
    'label ending in a digit' => ['CS1:0900000000', 'CS1:0988 888 888'],
    'dotted hours only' => ['Hỗ trợ 08.00 - 17.30', 'Hỗ trợ 08.00 - 17.30'],
    'short code' => ['Tổng đài 1022', '0988 888 888'],
]);

it('gives the footer the main menu’s links in one column when its own area has no menu', function (): void {
    $main = [
        ['label' => 'Giới thiệu', 'url' => '/gioi-thieu', 'children' => [['label' => 'Con', 'url' => '/con']]],
        ['label' => 'Nhóm', 'url' => '#', 'children' => []],
    ];
    $own = [['label' => 'Cột', 'url' => '#', 'children' => []]];

    expect(StorefrontChrome::footerColumns([], $main, 'Điều hướng'))->toEqual([['label' => 'Điều hướng', 'url' => '#', 'active' => false, 'children' => [['label' => 'Giới thiệu', 'url' => '/gioi-thieu', 'children' => []]]]])
        ->and(StorefrontChrome::footerColumns($own, $main, 'Điều hướng'))->toBe($own)
        ->and(StorefrontChrome::footerColumns([], [], 'Điều hướng'))->toBe([]);
});
