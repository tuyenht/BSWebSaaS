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
