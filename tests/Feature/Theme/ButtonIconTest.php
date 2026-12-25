<?php

use App\Modules\Cms\Validation\ValidPageJson;
use App\Modules\Theme\Components\BlockIcons;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\View;

/*
 * A block button may carry an icon before or after its words (`<button>_icon`, `<button>_icon_pos`). The
 * storefront draws it as one decorative SVG inside the link; a button without one is drawn exactly as a
 * block that never had the keys, and a value outside the set is not drawn and not saved.
 */

/**
 * Every view that draws a block button, with what goes into each of its buttons.
 *
 * @return array<string, array{0: string, 1: Closure(array<string, string>): array<string, mixed>}>
 */
function buttonIconViews(): array
{
    $pair = static fn (string $first, string $second, array $keys): array => [
        $first.'_label' => 'Liên hệ', $first.'_url' => '/lien-he',
        $second.'_label' => 'Gọi ngay', $second.'_url' => 'tel:0915668383',
    ] + array_merge(...array_map(
        static fn (string $button): array => array_combine(array_map(static fn (string $k): string => $button.$k, array_keys($keys)), array_values($keys)),
        [$first, $second],
    ));
    $cases = [
        'hero' => ['hero', static fn (array $keys): array => ['heading' => 'Xin chào'] + $pair('cta', 'cta2', $keys)],
        'hero_slider' => ['hero_slider', static fn (array $keys): array => ['slides' => [['heading' => 'Một'] + $pair('cta', 'cta2', $keys)]]],
        'about' => ['about', static fn (array $keys): array => ['heading' => 'Về chúng tôi', 'text' => 'Chữ'] + $pair('cta', 'cta2', $keys)],
        'consult' => ['consult', static fn (array $keys): array => ['heading' => 'Tư vấn'] + $pair('button', 'button2', $keys)],
        'pricing' => ['pricing', static fn (array $keys): array => ['plans' => array_fill(0, 2, ['name' => 'Gói', 'price' => '1'] + $pair('cta', 'cta2', $keys))]],
    ];
    foreach (['card', 'rounded', 'split', 'side', ''] as $variant) {
        $cases['cta '.$variant] = ['cta', static fn (array $keys): array => ['heading' => 'Cần báo giá?', 'variant' => $variant] + $pair('button', 'button2', $keys)];
    }

    return $cases;
}

/** @param  array<string, mixed>  $props */
function buttonIconHtml(string $view, array $props): string
{
    app()->setLocale('vi');

    return View::make('theme::sections.'.$view, ['props' => $props, 'srcsets' => []])->render();
}

const BUTTON_ICON_SVG = '#<svg class="sf-icon sf-bicon sf-bicon--(?:before|after)"[^>]*>.*?</svg>#s';

it('adds one decorative icon inside the button, before or after its words, and nothing else', function (string $case): void {
    [$view, $props] = buttonIconViews()[$case];
    $plain = buttonIconHtml($view, $props([]));

    expect($plain)->toContain('Liên hệ')->not->toContain('sf-bicon')
        ->and(buttonIconHtml($view, $props(['_icon' => '', '_icon_pos' => 'before'])))->toBe($plain)
        ->and(buttonIconHtml($view, $props(['_icon' => 'ri-khong-co'])))->toBe($plain);

    foreach (['before' => '#</svg>Liên hệ#', 'after' => '#Liên hệ<svg class="sf-icon sf-bicon sf-bicon--after"#'] as $at => $beside) {
        $html = buttonIconHtml($view, $props(['_icon' => 'phone', '_icon_pos' => $at]));

        expect($html)->toMatch($beside)->toContain('aria-hidden="true" focusable="false"')
            ->and(preg_replace(BUTTON_ICON_SVG, '', $html))->toBe($plain);
    }
    // no place stored: after the words
    expect(buttonIconHtml($view, $props(['_icon' => 'phone'])))->toContain('sf-bicon--after')->not->toContain('sf-bicon--before');
})->with(array_keys(buttonIconViews()));

it('saves a button\'s icon only from the set, at any depth', function (string $type, array $props, bool $passes): void {
    $blocks = [['type' => $type, 'props' => $props]];

    expect(Validator::make(['blocks' => $blocks], ['blocks' => [app(ValidPageJson::class)]])->passes())->toBe($passes);
})->with([
    'a glyph and a place' => ['cta', ['button_label' => 'A', 'button_url' => '/a', 'button_icon' => 'phone', 'button_icon_pos' => 'before'], true],
    'none' => ['cta', ['button_label' => 'A', 'button_url' => '/a', 'button_icon' => ''], true],
    'an unknown glyph' => ['cta', ['button_label' => 'A', 'button_url' => '/a', 'button_icon' => 'ri-khong-co'], false],
    'an unknown place' => ['cta', ['button_label' => 'A', 'button_url' => '/a', 'button2_icon_pos' => 'above'], false],
    'a slide\'s second button' => ['hero_slider', ['slides' => [['heading' => 'Một', 'cta2_icon' => ['phone']]]], false],
    'a slide with a glyph' => ['hero_slider', ['slides' => [['heading' => 'Một', 'cta2_icon' => 'arrow-right']]], true],
]);

it('offers only glyphs the storefront draws', function (): void {
    expect(BlockIcons::glyphs(BlockIcons::BUTTONS))->toContain('arrow-right', 'check', 'upload', 'phone', 'zalo');
});
