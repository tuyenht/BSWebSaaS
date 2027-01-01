<?php

use App\Modules\Theme\Components\ListDisplay;
use App\Modules\Theme\Components\SectionProps;
use App\Modules\Theme\Components\StyleProps;

/*
 * The display group of a list block: one table of what "auto" means per kind of list, every stored
 * value, a stored value that is not in its list reading as "auto", and a block saved before the group
 * (no `layout` key) being left alone.
 */

it('names no prop the look group or its editor state already owns', function (): void {
    expect(array_intersect(array_keys(SectionProps::LIST_DISPLAY), StyleProps::RESERVED))->toBe([]);
});

it('declares the eight props with "auto" first and as the default, and keeps them out of the generic form', function (): void {
    expect(array_keys(SectionProps::LIST_DISPLAY))->toBe(['layout', 'columns', 'mobile', 'autoplay', 'arrows', 'loop', 'advance', 'view_all']);
    foreach (SectionProps::LIST_DISPLAY as $spec) {
        expect($spec['type'])->toBe('enum')->and($spec['options'][0])->toBe('auto')->and($spec['default'])->toBe('auto')->and($spec['group'])->toBe('display');
    }
    expect(SectionProps::LIST_DISPLAY['layout']['options'])->toBe(['auto', 'grid', 'slider', 'slider_small'])
        ->and(SectionProps::LIST_DISPLAY['columns']['options'])->toBe(['auto', '2', '3', '4'])
        ->and(SectionProps::LIST_DISPLAY['mobile']['options'])->toBe(['auto', 'swipe', 'two', 'one'])
        ->and(SectionProps::LIST_DISPLAY['autoplay']['options'])->toBe(['auto', 'off', '3', '5', '8'])
        ->and(SectionProps::LIST_DISPLAY['arrows']['options'])->toBe(['auto', 'always', 'none'])
        ->and(SectionProps::LIST_DISPLAY['loop']['options'])->toBe(['auto', 'off'])
        ->and(SectionProps::LIST_DISPLAY['advance']['options'])->toBe(['auto', 'item', 'view'])
        ->and(SectionProps::LIST_DISPLAY['view_all']['options'])->toBe(['auto', 'show', 'hide']);
});

it('makes the group of a hand-typed list the same props without the "view all" button', function (): void {
    expect(SectionProps::LIST_LAYOUT)->toBe(array_diff_key(SectionProps::LIST_DISPLAY, ['view_all' => true]))
        ->and(array_keys(SectionProps::LIST_LAYOUT))->toBe(['layout', 'columns', 'mobile', 'autoplay', 'arrows', 'loop', 'advance']);
});

it('moves a whole view by default on a new block, one logo on a partner strip, and one card on a block saved before the choice', function (string $kind): void {
    $advance = fn (array $props): ?string => ListDisplay::plan($kind, ['layout' => 'slider'] + $props, 9, 50)['advance'] ?? null;
    $auto = $kind === 'partners' ? 'item' : 'view';

    expect($advance([]))->toBe('item')
        ->and($advance(['advance' => 'auto']))->toBe($auto)
        ->and($advance(['advance' => 'item']))->toBe('item')
        ->and($advance(['advance' => 'view']))->toBe('view')
        ->and($advance(['advance' => 'page']))->toBe('item');
})->with(array_keys(ListDisplay::AUTO));

it('makes "slider_small" a grid on a wide screen that scrolls below it, never rotating there except a phone\'s logo slider', function (): void {
    $cards = ListDisplay::plan('project', ['layout' => 'slider_small', 'autoplay' => '5'], 30, 50);
    $logos = ListDisplay::plan('partners', ['layout' => 'slider_small'], 9, 50);
    $few = ListDisplay::plan('project', ['layout' => 'slider_small', 'mobile' => 'two'], 3, 50);

    expect($cards['layout'])->toBe('slider_small')
        ->and($cards['class'])->toContain('sf-rail__list--slider_small')->and($cards['class'])->toContain('sf-rail__list--m-swipe')
        ->and($cards['scrolls'])->toBeTrue()
        // A grid on a wide screen keeps every item it read (no slider cap) and never rotates.
        ->and($cards['shown'])->toBe(30)
        ->and($cards['interval'])->toBe(0)
        ->and($cards['bar'])->toBe('')
        // The phone follows `mobile`: partner logos still rotate there (the script keeps the tablet still).
        ->and($logos['mobile'])->toBe('slider')->and($logos['interval'])->toBe(3000)->and($logos['bar'])->toBe('phone')
        ->and($few['class'])->toContain('sf-rail__list--m-two')->and($few['scrolls'])->toBeTrue();
});

it('lets every kind of list go round unless the block turns the loop off', function (string $kind): void {
    expect(ListDisplay::plan($kind, ['layout' => 'slider'], 9, 50)['loop'] ?? null)->toBeTrue()
        ->and(ListDisplay::plan($kind, ['layout' => 'slider', 'loop' => 'auto'], 9, 50)['loop'] ?? null)->toBeTrue()
        ->and(ListDisplay::plan($kind, ['layout' => 'slider', 'loop' => 'off'], 9, 50)['loop'] ?? null)->toBeFalse()
        ->and(ListDisplay::plan($kind, ['layout' => 'slider', 'loop' => 'sometimes'], 9, 50)['loop'] ?? null)->toBeTrue();
})->with(['product', 'product-overlay', 'icon', 'project', 'news', 'partners', 'testimonial', 'team', 'branches']);

it('leaves a block without a layout key alone', function (): void {
    expect(ListDisplay::plan('news', ['limit' => 3], 3, 3))->toBeNull()
        ->and(ListDisplay::plan('news', ['limit' => 3, 'columns' => '4'], 3, 3))->toBeNull()
        ->and(ListDisplay::applies(['layout' => 'auto']))->toBeTrue();
});

it('resolves "auto" per kind of list from one table', function (string $kind, int $count, array $expect): void {
    $plan = ListDisplay::plan($kind, ['layout' => 'auto'], $count, 50);

    expect($plan)->toMatchArray($expect);
})->with([
    'product overlay, six' => ['product-overlay', 6, ['layout' => 'grid', 'columns' => 3, 'mobile' => 'swipe', 'interval' => 0, 'arrows' => 'auto']],
    'product overlay, seven' => ['product-overlay', 7, ['layout' => 'slider', 'columns' => 3, 'interval' => 5000]],
    'product below the photo, eight' => ['product', 8, ['layout' => 'grid', 'columns' => 4]],
    'product below the photo, nine' => ['product', 9, ['layout' => 'slider', 'columns' => 4, 'interval' => 5000]],
    'service icons' => ['icon', 20, ['layout' => 'grid', 'columns' => 4, 'interval' => 0]],
    'project cards, four' => ['project', 4, ['layout' => 'grid', 'columns' => 4, 'arrows' => 'always']],
    'project cards, five' => ['project', 5, ['layout' => 'slider', 'columns' => 4, 'arrows' => 'always', 'interval' => 5000]],
    'news' => ['news', 3, ['layout' => 'grid', 'columns' => 3, 'interval' => 0]],
    'partners, six' => ['partners', 6, ['layout' => 'grid', 'columns' => 6]],
    'partners, seven' => ['partners', 7, ['layout' => 'slider', 'columns' => 6, 'interval' => 3000, 'arrows' => 'always']],
    'testimonials, three' => ['testimonial', 3, ['layout' => 'grid', 'columns' => 3]],
    'testimonials, four' => ['testimonial', 4, ['layout' => 'slider', 'columns' => 3, 'interval' => 8000]],
    'team' => ['team', 8, ['layout' => 'grid', 'columns' => 4, 'interval' => 0]],
]);

it('leaves no card alone in the last row of a grid whose columns are left to the page', function (string $kind, array $columns): void {
    foreach ($columns as $count => $expect) {
        expect(ListDisplay::plan($kind, ['layout' => 'grid'], $count, 50)['columns'])->toBe($expect, "{$count} cards");
    }
    // a number of columns somebody chose is theirs
    expect(ListDisplay::plan($kind, ['layout' => 'grid', 'columns' => '3'], 4, 50)['columns'])->toBe(3);
})->with([
    'news' => ['news', [1 => 3, 2 => 3, 3 => 3, 4 => 4, 5 => 3, 6 => 3, 7 => 4, 8 => 3, 10 => 4, 13 => 3]],
    'icons' => ['icon', [1 => 4, 3 => 4, 4 => 4, 5 => 3, 6 => 4, 7 => 4, 9 => 3, 13 => 4]],
    'team' => ['team', [5 => 3, 7 => 4, 9 => 3]],
    'products' => ['product', [4 => 4, 5 => 3, 8 => 4]],
    'quotes, two side by side rather than four' => ['testimonial', [3 => 3, 4 => 2, 5 => 3, 7 => 3, 10 => 2]],
]);

it('keeps the number of products that turns a grid into a slider when five of them stand three across', function (): void {
    expect(ListDisplay::plan('product', ['layout' => 'auto'], 5, 50))->toMatchArray(['layout' => 'grid', 'columns' => 3])
        ->and(ListDisplay::plan('product', ['layout' => 'auto'], 7, 50))->toMatchArray(['layout' => 'grid', 'columns' => 4])
        ->and(ListDisplay::fit('product', ['layout' => 'auto']))->toBe(8)
        ->and(ListDisplay::fit('product', ['layout' => 'auto', 'columns' => '3']))->toBe(6)
        ->and(ListDisplay::fit('partners', []))->toBe(6);
});

it('sets partner logos side by side by how many there are, and leaves a row that slides at six', function (): void {
    $across = fn (int $count): int => ListDisplay::plan('partners', ['layout' => 'grid'], $count, 50)['columns'];

    expect(array_map($across, range(1, 14)))->toBe([1, 2, 3, 4, 5, 6, 4, 4, 5, 5, 6, 6, 6, 6])
        ->and(ListDisplay::plan('partners', ['layout' => 'auto'], 8, 50))->toMatchArray(['layout' => 'slider', 'columns' => 6])
        ->and(ListDisplay::plan('partners', ['layout' => 'grid', 'columns' => '3'], 8, 50)['columns'])->toBe(3);
    // a tablet: four side by side for four or eight, else three
    foreach ([3 => false, 4 => true, 6 => false, 8 => true] as $count => $four) {
        expect(str_contains(ListDisplay::plan('partners', ['layout' => 'grid'], $count, 50)['class'], 'sf-rail__list--t4'))->toBe($four);
    }
    expect(ListDisplay::plan('news', ['layout' => 'grid'], 4, 50)['class'])->not->toContain('--t4')
        // a number chosen below four: a tablet does not show more than a computer
        ->and(ListDisplay::plan('partners', ['layout' => 'grid', 'columns' => '3'], 8, 50)['class'])->not->toContain('--t4')
        ->and(ListDisplay::plan('partners', ['layout' => 'grid', 'columns' => '4'], 8, 50)['class'])->toContain('--t4');
});

it('puts a phone on one column for one or two items and on a swipe row from three', function (): void {
    expect(ListDisplay::plan('news', ['layout' => 'auto'], 2, 3)['mobile'])->toBe('one')
        ->and(ListDisplay::plan('news', ['layout' => 'auto'], 3, 3)['mobile'])->toBe('swipe');
});

it('honours every stored value of every prop', function (): void {
    $plan = fn (array $props, int $count = 10): array => ListDisplay::plan('news', $props + ['layout' => 'auto'], $count, 50);

    expect($plan(['layout' => 'slider'])['layout'])->toBe('slider')
        ->and($plan(['layout' => 'grid'], 40)['layout'])->toBe('grid');
    foreach (['2', '3', '4'] as $columns) {
        expect($plan(['columns' => $columns])['columns'])->toBe((int) $columns)
            ->and($plan(['columns' => $columns])['class'])->toContain("sf-rail__list--c{$columns}");
    }
    foreach (['swipe', 'two', 'one'] as $mobile) {
        expect($plan(['mobile' => $mobile])['mobile'])->toBe($mobile)
            ->and($plan(['mobile' => $mobile])['class'])->toContain("sf-rail__list--m-{$mobile}");
    }
    expect($plan(['layout' => 'slider', 'autoplay' => 'off'])['interval'])->toBe(0);
    foreach (['3', '5', '8'] as $seconds) {
        expect($plan(['layout' => 'slider', 'autoplay' => $seconds])['interval'])->toBe((int) $seconds * 1000);
    }
    expect($plan(['arrows' => 'always'])['arrows'])->toBe('always')
        ->and($plan(['arrows' => 'none'])['arrows'])->toBe('none')
        ->and($plan(['arrows' => 'auto'])['arrows'])->toBe('auto');
});

it('reads a value that is not in its list as "auto"', function (): void {
    $odd = ListDisplay::plan('project', ['layout' => 'carousel', 'columns' => '9', 'mobile' => 'wide', 'autoplay' => '1', 'arrows' => 'hover', 'view_all' => 'maybe'], 5, 50);
    $auto = ListDisplay::plan('project', ['layout' => 'auto'], 5, 50);

    expect($odd)->toBe($auto);
});

it('never rotates faster than three seconds and never rotates a grid or a one-page slider', function (): void {
    expect(ListDisplay::plan('news', ['layout' => 'slider', 'autoplay' => '3'], 9, 50)['interval'])->toBe(3000)
        ->and(ListDisplay::plan('news', ['layout' => 'grid', 'autoplay' => '5'], 9, 50)['interval'])->toBe(0)
        ->and(ListDisplay::plan('news', ['layout' => 'slider', 'autoplay' => '5'], 3, 50)['interval'])->toBe(0);
});

it('shows "view all" only when a row beyond the limit exists, unless the block says show or hide', function (): void {
    $viewAll = fn (array $props, int $found, int $limit): bool => ListDisplay::plan('news', $props + ['layout' => 'auto'], $found, $limit)['view_all'];

    expect($viewAll([], 6, 6))->toBeFalse()
        ->and($viewAll([], 7, 6))->toBeTrue()
        ->and($viewAll(['view_all' => 'hide'], 7, 6))->toBeFalse()
        ->and($viewAll(['view_all' => 'show'], 3, 6))->toBeTrue();
});

it('draws at most 24 items in a slider and says there is more when it cut some', function (): void {
    $slider = ListDisplay::plan('news', ['layout' => 'slider'], 31, 50);
    $grid = ListDisplay::plan('news', ['layout' => 'grid'], 31, 50);

    expect($slider['shown'])->toBe(24)->and($slider['view_all'])->toBeTrue()
        ->and($grid['shown'])->toBe(31)->and($grid['view_all'])->toBeFalse()
        ->and(ListDisplay::LIMIT_MAX)->toBe(50);
});

it('holds two rows of the resolved columns in a product grid before it becomes a slider', function (string $kind, array $props, int $count, string $layout): void {
    expect(ListDisplay::plan($kind, ['layout' => 'auto'] + $props, $count, 50)['layout'])->toBe($layout);
})->with([
    'overlay, auto columns, six' => ['product-overlay', [], 6, 'grid'],
    'overlay, auto columns, seven' => ['product-overlay', [], 7, 'slider'],
    'overlay, two columns, four' => ['product-overlay', ['columns' => '2'], 4, 'grid'],
    'overlay, two columns, five' => ['product-overlay', ['columns' => '2'], 5, 'slider'],
    'product, three columns, six' => ['product', ['columns' => '3'], 6, 'grid'],
    'product, three columns, seven' => ['product', ['columns' => '3'], 7, 'slider'],
    'product, four columns, eight' => ['product', ['columns' => '4'], 8, 'grid'],
]);

it('makes partner logos a slider on a phone that rotates from three on, even when the wide layout is a grid', function (): void {
    $grid = ListDisplay::plan('partners', ['layout' => 'auto'], 5, PHP_INT_MAX);
    $slider = ListDisplay::plan('partners', ['layout' => 'auto'], 8, PHP_INT_MAX);
    $two = ListDisplay::plan('partners', ['layout' => 'auto'], 2, PHP_INT_MAX);
    $three = ListDisplay::plan('partners', ['layout' => 'auto'], 3, PHP_INT_MAX);
    $off = ListDisplay::plan('partners', ['layout' => 'auto', 'autoplay' => 'off'], 5, PHP_INT_MAX);
    $swipe = ListDisplay::plan('partners', ['layout' => 'auto', 'mobile' => 'swipe'], 5, PHP_INT_MAX);

    expect($grid)->toMatchArray(['layout' => 'grid', 'mobile' => 'slider', 'interval' => 3000, 'bar' => 'phone'])
        ->and($grid['class'])->toContain('sf-rail__list--m-slider')
        ->and($slider)->toMatchArray(['layout' => 'slider', 'mobile' => 'slider', 'interval' => 3000, 'bar' => '', 'scrolls' => true])
        // a phone holds two
        ->and($two)->toMatchArray(['interval' => 0, 'bar' => ''])
        ->and($three)->toMatchArray(['layout' => 'grid', 'interval' => 3000, 'bar' => 'phone'])
        ->and($off['interval'])->toBe(0)
        ->and($swipe['mobile'])->toBe('swipe')->and($swipe['interval'])->toBe(0)
        ->and(ListDisplay::plan('news', ['layout' => 'auto'], 9, 50)['mobile'])->toBe('swipe');
});

it('keeps the Pause bar only on the widths where the list rotates', function (): void {
    $wideOnly = ListDisplay::plan('news', ['layout' => 'slider'], 9, 50);
    $always = ListDisplay::plan('news', ['layout' => 'slider', 'mobile' => 'two'], 9, 50);
    $none = ListDisplay::plan('news', ['layout' => 'grid'], 9, 50);

    $fewLogos = ListDisplay::plan('partners', ['layout' => 'slider', 'columns' => '2', 'mobile' => 'swipe'], 3, PHP_INT_MAX);

    expect($fewLogos)->toMatchArray(['interval' => 3000, 'bar' => 'wide'])
        ->and($wideOnly['bar'])->toBe('wide')->and($always['bar'])->toBe('')->and($none['interval'])->toBe(0)->and($none['scrolls'])->toBeFalse();
});
