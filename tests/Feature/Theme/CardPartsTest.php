<?php

use App\Modules\Theme\Components\ListDisplay;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\View;
use Illuminate\View\Compilers\BladeCompiler;

/*
 * «Hiện trên mỗi thẻ»: the ticks of a product grid and an article list. A block without the keys draws the
 * exact bytes it drew before them (the golden files were rendered by the templates of that time).
 */

/** @return array<string, array{0: string, 1: array<string, mixed>}> the block's type and the data its view gets */
function cardPartsOldCases(): array
{
    $offer = ['amount' => 990000, 'price' => '990.000 ₫', 'was' => '1.250.000 ₫', 'state' => 'in', 'stock' => 'Còn hàng'];
    $product = ['title' => 'Khuôn Ấ', 'url' => '/khuon', 'image' => 'https://f/a.webp', 'srcset' => null, 'short_outcome' => 'Mô tả Ế', 'sector' => '', 'offer' => $offer];
    $post = ['title' => 'Bài Ấ', 'url' => '/bai', 'image' => 'https://f/b.webp', 'srcset' => null, 'icon' => '', 'excerpt' => 'Tóm tắt Ế', 'date' => '01/10/2026', 'datetime' => '2026-10-01', 'label' => 'Tin Ợ'];
    $bare = ['image' => '', 'title' => 'Không ảnh'] + $post;
    $block = static fn (string $type, string $variant, array $items): array => [$type, ['props' => ['heading' => 'Khối Ấ', 'variant' => $variant], 'variant' => $variant, 'items' => $items, 'display' => null]];

    return [
        'product grid' => $block('product_grid', 'grid', [$product, ['image' => ''] + $product]),
        'product overlay' => $block('product_grid', 'overlay', [['label' => 'Đồ gá', 'icon' => '', 'excerpt' => '', 'date' => '', 'datetime' => ''] + $product]),
        'plain list' => $block('entry_grid', 'list', [['short_outcome' => 'Kết quả', 'sector' => 'Cơ khí'] + $post]),
        'icon cards' => $block('entry_grid', 'icon-cards', [['icon' => 'phone', 'image' => ''] + $post]),
        'project cards' => $block('entry_grid', 'project-cards', [$post, $bare]),
        'news cards' => $block('entry_grid', 'news-cards', [$post, $bare]),
    ];
}

it('draws a list block saved before the ticks as the exact bytes it always drew', function (string $name): void {
    app()->setLocale('vi');
    [$type, $data] = cardPartsOldCases()[$name];
    $file = __DIR__.'/golden/card-parts-'.str_replace(' ', '-', $name).'.html';

    expect(View::make('theme::sections.entry_grid', $data + ['cardParts' => ListDisplay::cardParts($type, $data['props'])])->render())
        ->toBe(file_get_contents($file));
})->with(array_keys(cardPartsOldCases()));

it('leaves out of a card exactly what is unticked', function (string $case, string $prop, string $gone): void {
    app()->setLocale('vi');
    [$type, $data] = cardPartsOldCases()[$case];
    $draw = static fn (array $props): string => View::make('theme::sections.entry_grid', ['props' => $props] + $data + ['cardParts' => ListDisplay::cardParts($type, $props)])->render();

    expect($draw($data['props']))->toContain($gone)
        ->and($draw($data['props'] + [$prop => false]))->not->toContain($gone)->toContain($data['items'][0]['title']);
})->with([
    'photo of the plain list' => ['plain list', 'show_image', '<img'],
    'category of the plain list' => ['plain list', 'show_category', 'entry-grid__sector'],
    'excerpt of the plain list' => ['plain list', 'show_excerpt', 'entry-grid__outcome'],
    'excerpt of icon cards' => ['icon cards', 'show_excerpt', 'sf-card__text'],
    'more of icon cards' => ['icon cards', 'show_more', 'sf-card__more'],
    'photo frame of project cards' => ['project cards', 'show_image', 'sf-card__frame'],
    'excerpt of project cards' => ['project cards', 'show_excerpt', 'sf-card__text'],
    'photo frame of news cards' => ['news cards', 'show_image', 'sf-card__frame'],
    'category of news cards' => ['news cards', 'show_category', 'sf-card__chip'],
    'date of news cards' => ['news cards', 'show_date', '<time'],
    'excerpt of news cards' => ['news cards', 'show_excerpt', 'sf-card__text'],
    'more of news cards' => ['news cards', 'show_more', 'sf-card__more'],
]);

it('adds "view project" to a project card of a block only when ticked, inside the one link of the card', function (): void {
    app()->setLocale('vi');
    [$type, $data] = cardPartsOldCases()['project cards'];
    $props = $data['props'] + ['show_more' => true];
    $html = View::make('theme::sections.entry_grid', ['props' => $props] + $data + ['cardParts' => ListDisplay::cardParts($type, $props)])->render();

    expect(substr_count($html, 'class="sf-card__more'))->toBe(2)
        ->and(substr_count($html, '<a class="sf-card__link"'))->toBe(2);
});

it('prints the reduction beside the price as text and mark-up, never a directive', function (): void {
    $offer = ['price' => '990.000 ₫', 'was' => '1.250.000 ₫', 'state' => null, 'stock' => ''];
    $draw = fn (array $with): string => View::make('theme::partials.sf-offer', ['base' => 'sf-card__', 'offer' => $with + $offer])->render();

    expect($draw(['off' => 21]))->toContain('<span class="sf-card__off">-21%</span></p>')->not->toContain('@')
        ->and($draw([]))->not->toContain('__off')->not->toContain('@')
        ->and($draw(['off' => 21, 'price' => '', 'was' => '']))->toContain('-21%');

    // Livewire's own compile step hides a directive glued to the text before it, so ask Blade alone
    $source = (string) file_get_contents(View::make('theme::partials.sf-offer')->getPath());
    expect((new BladeCompiler(new Filesystem, storage_path('framework/views')))->compileString($source))
        ->not->toMatch('/@(end)?(isset|if|unless|foreach)\b/');
});

it('writes a card\'s words in white over a photo and in the tone made for it on a dark band', function (): void {
    $css = (string) file_get_contents(resource_path('css/sf-cards.css'));

    expect($css)->toMatch('/\.sf-card--product-overlay \.sf-card__label \{\s+color: #fff;/')
        ->toMatch('/\.sf-band--dark \.sf-card--project \.sf-card__more \{\s+color: var\(--color-primary-on-dark,/');
});

it('offers each look the parts its cards can draw, in the order of the panel', function (): void {
    $parts = static fn (string $type, string $variant): array => array_keys(ListDisplay::cardParts($type, ['variant' => $variant]));

    expect($parts('product_grid', 'grid'))->toBe(['show_image', 'show_price', 'show_compare', 'show_badge', 'show_stock'])
        ->and($parts('product_grid', 'overlay'))->toBe(['show_price', 'show_compare', 'show_badge', 'show_stock'])
        // without the price there is no earlier price to tick; what was saved is not touched
        ->and(array_keys(ListDisplay::cardParts('product_grid', ['variant' => 'grid', 'show_price' => false, 'show_compare' => true])))->toBe(['show_image', 'show_price', 'show_badge', 'show_stock'])
        ->and($parts('entry_grid', 'news-cards'))->toBe(['show_image', 'show_category', 'show_date', 'show_excerpt', 'show_more'])
        ->and($parts('entry_grid', 'job'))->toBe([])
        ->and($parts('entry_grid', 'zigzag'))->toBe([])
        ->and($parts('team', 'grid-3'))->toBe([])
        // only the badge and the button of a project card are not drawn until ticked
        ->and(array_filter(ListDisplay::cardParts('product_grid', []), static fn (bool $on): bool => ! $on))->toBe(['show_badge' => false])
        ->and(ListDisplay::cardParts('entry_grid', ['variant' => 'project-cards'])['show_more'])->toBeFalse();
});
