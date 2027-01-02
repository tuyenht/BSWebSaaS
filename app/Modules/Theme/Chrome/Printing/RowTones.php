<?php

declare(strict_types=1);

namespace App\Modules\Theme\Chrome\Printing;

use App\Modules\Theme\Theming\ReadableColor;

/**
 * The colours of a header or footer row, worked out from the website's own colours (the roles
 * ThemeResolver::cssVariables() prints): the row's background, the text and icons on it, and a button
 * on it. Whatever brand colour a site has — near white, near black, yellow, grey — text and icons read
 * at 4.5:1 on the row, the words of a button at 4.5:1 on the button, and a button's shape at 3:1 on the
 * row (by its fill, or by an outline when the fill is close to the row's colour).
 *
 * A colour that is not hex cannot be measured: the row then uses the site's own roles as they are.
 */
final class RowTones
{
    /** The backgrounds a row can have; anything else is `light`. */
    public const array TONES = ['light', 'soft', 'brand', 'second', 'dark', 'hot'];

    /** The highlight row ("Nổi bật") is the same on every website: an amber that looks like a notice. */
    private const array HOT = ['#fff0c2', '#4a3500'];

    /**
     * `over`: a header row over the page's first picture. A dark veil, the same on every website: white reads at
     * 4.5:1 on it over a white picture, which is the worst one (PICTURE_WORST is the veil's palest point there).
     */
    private const string VEIL = 'linear-gradient(180deg,rgb(13 21 38/.84),rgb(34 49 79/.74))';

    private const string PICTURE_WORST = '#5c677d';

    /** `soft`: the surface with this share of itself, the rest the site's dark colour. */
    private const float SOFT_SURFACE_SHARE = 0.94;

    /** WCAG 2.2 non-text contrast: a button's shape against the row. */
    private const float SHAPE = 3.0;

    /** Below this contrast a brand button would vanish into the row: the row's text colour fills it instead. */
    private const float SAME_COLOUR = 1.2;

    /**
     * The colours of one row; `dark` = light text on a dark row, where the logo for dark backgrounds belongs.
     *
     * @param  array<string, string>  $roles  ThemeResolver::cssVariables()
     * @return array{bg: string, ink: string, dark: bool, button: string, buttonInk: string, outline: string|null}
     */
    public static function for(string $tone, array $roles): array
    {
        $surface = $roles['color-surface'] ?? '#ffffff';
        $strong = $roles['color-dark'] ?? '#111111';
        $brand = $roles['color-primary'] ?? $strong;
        $onBrand = $roles['color-on-primary'] ?? '#ffffff';

        [$bg, $ink] = match ($tone) {
            'soft' => [$roles['color-surface-tint'] ?? ReadableColor::mix($surface, $strong, self::SOFT_SURFACE_SHARE) ?? $surface, $strong],
            // no site has a second colour of its own yet: the row takes the brand's
            'brand', 'second' => [$brand, $onBrand],
            'dark' => [$strong, '#ffffff'],
            'hot' => self::HOT,
            'over' => [self::PICTURE_WORST, '#ffffff'],
            default => [$surface, $strong],
        };
        $ink = ReadableColor::on($ink, $bg) ?? $ink;
        $dark = self::lighter($ink, $bg) ?? $tone === 'dark';

        return ['bg' => $bg, 'ink' => $ink, 'dark' => $dark] + self::button($bg, $ink, $dark, $brand, $onBrand, $strong);
    }

    /**
     * The same as inline custom properties for the row's `style`, read by sf-rows.css.
     *
     * @param  array<string, string>  $roles
     */
    public static function style(string $tone, array $roles): string
    {
        $colours = self::for($tone, $roles);

        $ground = $tone === 'over' ? self::VEIL : $colours['bg'];

        return "--rw-bg:{$ground};--rw-ink:{$colours['ink']};--rw-btn:{$colours['button']};--rw-btn-ink:{$colours['buttonInk']};--rw-btn-line:".($colours['outline'] ?? 'transparent');
    }

    /**
     * White on a dark row; on a light one the brand, outlined when it is pale there, and the row's text
     * colour when the brand is the row's own colour.
     *
     * @return array{button: string, buttonInk: string, outline: string|null}
     */
    private static function button(string $bg, string $ink, bool $dark, string $brand, string $onBrand, string $strong): array
    {
        if ($dark) {
            return ['button' => '#ffffff', 'buttonInk' => ReadableColor::on($strong, '#ffffff') ?? $strong, 'outline' => self::outline('#ffffff', $bg, $ink)];
        }
        if ((ReadableColor::ratio($brand, $bg) ?? self::SHAPE) < self::SAME_COLOUR) {
            return ['button' => $ink, 'buttonInk' => ReadableColor::on($bg, $ink) ?? $bg, 'outline' => null];
        }

        return ['button' => $brand, 'buttonInk' => $onBrand, 'outline' => self::outline($brand, $bg, $ink)];
    }

    /** The outline a button needs on the row: none when its fill shows, else the fill's own hue made visible there. */
    private static function outline(string $fill, string $bg, string $ink): ?string
    {
        return (ReadableColor::ratio($fill, $bg) ?? self::SHAPE) >= self::SHAPE ? null : (ReadableColor::on($fill, $bg, self::SHAPE) ?? $ink);
    }

    /** Whether $a is the lighter of two colours (contrast with black is a luminance order); null when one is not hex. */
    private static function lighter(string $a, string $b): ?bool
    {
        $first = ReadableColor::ratio($a, '#000000');
        $second = ReadableColor::ratio($b, '#000000');

        return $first === null || $second === null ? null : $first > $second;
    }
}
