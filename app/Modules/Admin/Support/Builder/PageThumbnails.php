<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Builder;

use App\Modules\Shared\Support\Cast;
use App\Modules\Theme\Theming\ReadableColor;
use App\Modules\Theme\Theming\ThemeResolver;

/**
 * What the builder's dialogs send to draw the small picture of a ready-made page or block (board 27;
 * resources/js/builder-thumbs.js): the outline of its blocks — each kind and only the settings that
 * change the drawing — and the colours, from the website's brand.
 */
final class PageThumbnails
{
    /** The brand drawn when the website's colour is not a hex one. */
    private const string FALLBACK = '#475569';

    public function __construct(private readonly ThemeResolver $theme) {}

    /**
     * @param  list<array{type: string, props: array<string, mixed>}>  $blocks
     * @return list<array{0: string, 1?: array<string, int|string>}>
     */
    public static function outline(array $blocks): array
    {
        return array_map(static function (array $block): array {
            $props = $block['props'];
            $count = static fn (string $key): int => is_array($props[$key] ?? null) ? count($props[$key]) : 0;
            $kept = array_filter([
                'heading' => Cast::string($props['heading'] ?? null) !== '' ? 1 : 0,
                'list' => in_array($props['cat_from'] ?? 'none', ['cats', 'menu'], true) ? 1 : 0,
                'ads' => $count('ads'),
                'items' => $count('items'),
                'steps' => $count('steps'),
                'map' => ($props['map_source'] ?? null) ? 1 : 0,
                'variant' => Cast::string($props['variant'] ?? null),
            ]);

            return $kept === [] ? [$block['type']] : [$block['type'], $kept];
        }, $blocks);
    }

    /**
     * The drawing's colours from the website's brand: the picture areas, the soft band, the dark band,
     * the accent and the button on the dark band.
     *
     * @return array<string, string>
     */
    public function colours(): array
    {
        $variables = $this->theme->cssVariables();
        $brand = $variables['primary'] ?? '';
        $lch = ReadableColor::oklch($brand);
        if ($lch === null) {
            $brand = self::FALLBACK;
            $lch = ReadableColor::oklch($brand) ?? [0.45, 0.04, 257.0];
        }
        $tone = static fn (float $lightness, float $most): string => ReadableColor::fromOklch($lightness, min($lch[1], $most), $lch[2]);
        $dark = $variables['sch-dark-bg'] ?? '';
        $dark = ReadableColor::oklch($dark) === null ? '#0f172a' : $dark;
        $button = (float) ReadableColor::ratio($brand, $dark) >= 2.2 ? $brand : '#ffffff';

        return [
            'brand' => $brand,
            'image' => $tone(0.76, 0.08),
            'soft' => $tone(0.955, 0.018),
            'hill' => $tone(0.64, 0.09),
            'dark' => $dark,
            'accent' => ReadableColor::on($brand, '#ffffff', 3.0) ?? $brand,
            'button' => $button,
            'play' => (float) ReadableColor::ratio('#ffffff', $button) >= (float) ReadableColor::ratio('#0f172a', $button) ? '#ffffff' : '#0f172a',
        ];
    }
}
