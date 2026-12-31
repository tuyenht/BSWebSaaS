<?php

declare(strict_types=1);

namespace App\Modules\Theme\Components;

use App\Modules\Theme\Chrome\StorefrontIcons;

/**
 * The icons a block's `icon` prop may hold, by the list the item sits in: the glyph keys the
 * storefront draws (theme::partials.icon for «Ưu điểm», theme::partials.sf-icon for link tiles) and
 * the value that means "no icon". The admin's icon dialog offers exactly these, by their plain names.
 *
 * A block button (a url prop `cta…_url` / `button…_url` the schema marks as a button link) may carry an
 * icon too: `<cta…|button…>_icon` (a glyph of theme::partials.sf-icon; absent or '' = none) and
 * `…_icon_pos` (`before` or `after` the words; absent = after). Neither is a schema prop: no form draws
 * them and no word count or search reads them; ValidPageJson checks them with buttonsValid().
 */
final class BlockIcons
{
    public const string FEATURES = 'features';

    public const string LINKS = 'links';

    public const string BUTTONS = 'buttons';

    /** Where a button's icon stands, beside its words. */
    public const array POSITIONS = ['before', 'after'];

    /** What a button offers besides the glyphs of the menus (StorefrontIcons::MENU_GROUPS). */
    private const array BUTTON_EXTRAS = ['arrow-right', 'check', 'upload'];

    /** Every glyph of theme::partials.icon. */
    private const array FEATURE_GLYPHS = [
        'shield', 'check', 'box', 'users', 'truck', 'cog', 'lock', 'adjust', 'graduation', 'coin', 'pin', 'group',
        'wrench', 'machine', 'eye',
    ];

    /** Which list of which block type holds icons, and from which set. */
    private const array LISTS = [
        'features' => ['items' => self::FEATURES],
        'columns' => ['items' => self::FEATURES],
        'quick_links' => ['items' => self::LINKS],
        'about' => ['links' => self::LINKS],
    ];

    /** The set the items of this block's list take their icon from, null when they have none. */
    public static function setFor(string $type, string $prop): ?string
    {
        return self::LISTS[$type][$prop] ?? null;
    }

    /** The stored value of "no icon". */
    public static function none(string $set): string
    {
        return $set === self::LINKS ? 'none' : '';
    }

    /** @return list<string> the glyphs of a set, without "no icon" */
    public static function glyphs(string $set): array
    {
        if ($set === self::BUTTONS) {
            return array_values(array_unique(array_merge(self::BUTTON_EXTRAS, ...array_values(StorefrontIcons::MENU_GROUPS))));
        }

        return $set === self::LINKS
            ? array_values(array_diff(SectionProps::QUICK_LINK_ICONS, ['none']))
            : self::FEATURE_GLYPHS;
    }

    public static function allows(string $set, string $value): bool
    {
        return $value === self::none($set) || in_array($value, self::glyphs($set), true);
    }

    /** The name a button's keys start with (`cta2` for `cta2_url`), null when the url prop is no button's. */
    public static function buttonBase(string $urlProp): ?string
    {
        return preg_match('/\A((?:cta|button)\d*)_url\z/', $urlProp, $m) === 1 ? $m[1] : null;
    }

    /**
     * The icon to draw on a button, from the props that hold the button (the block's, or a list item's);
     * null when it has none or the stored value is no glyph of the set.
     *
     * @param  array<array-key, mixed>  $props
     * @return array{glyph: string, at: 'before'|'after'}|null
     */
    public static function onButton(array $props, string $button): ?array
    {
        $glyph = $props[$button.'_icon'] ?? null;
        if (! is_string($glyph) || $glyph === '' || ! in_array($glyph, self::glyphs(self::BUTTONS), true)) {
            return null;
        }

        return ['glyph' => $glyph, 'at' => ($props[$button.'_icon_pos'] ?? null) === 'before' ? 'before' : 'after'];
    }

    /** Whether every button, at any depth of the schema, holds a known icon and place, or none. */
    public static function buttonsValid(mixed $data, mixed $schema): bool
    {
        if (! is_array($data) || ! is_array($schema)) {
            return true;
        }
        foreach ($schema as $prop => $spec) {
            if (! is_array($spec)) {
                continue;
            }
            $base = ButtonLink::labelProp($spec) !== null ? self::buttonBase((string) $prop) : null;
            if ($base !== null) {
                $glyph = $data[$base.'_icon'] ?? null;
                $at = $data[$base.'_icon_pos'] ?? null;
                if (($glyph !== null && ! (is_string($glyph) && self::allows(self::BUTTONS, $glyph)))
                    || ($at !== null && ! in_array($at, self::POSITIONS, true))) {
                    return false;
                }

                continue;
            }
            $of = $spec['of'] ?? null;
            if (($spec['type'] ?? null) === 'list' && is_array($of) && ! isset($of['type']) && is_array($data[$prop] ?? null)
                && ! array_all($data[$prop], static fn (mixed $item): bool => self::buttonsValid($item, $of))) {
                return false;
            }
        }

        return true;
    }
}
