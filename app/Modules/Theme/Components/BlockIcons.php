<?php

declare(strict_types=1);

namespace App\Modules\Theme\Components;

/**
 * The icons a block's `icon` prop may hold, by the list the item sits in: the glyph keys the
 * storefront draws (theme::partials.icon for «Ưu điểm», theme::partials.sf-icon for link tiles) and
 * the value that means "no icon". The admin's icon dialog offers exactly these, by their plain names.
 */
final class BlockIcons
{
    public const string FEATURES = 'features';

    public const string LINKS = 'links';

    /** Every glyph of theme::partials.icon. */
    private const array FEATURE_GLYPHS = [
        'shield', 'check', 'box', 'users', 'truck', 'cog', 'lock', 'adjust', 'graduation', 'coin', 'pin', 'group',
        'wrench', 'machine', 'eye',
    ];

    /** Which list of which block type holds icons, and from which set. */
    private const array LISTS = [
        'features' => ['items' => self::FEATURES],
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
        return $set === self::LINKS
            ? array_values(array_diff(SectionProps::QUICK_LINK_ICONS, ['none']))
            : self::FEATURE_GLYPHS;
    }

    public static function allows(string $set, string $value): bool
    {
        return $value === self::none($set) || in_array($value, self::glyphs($set), true);
    }
}
