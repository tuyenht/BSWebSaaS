<?php

declare(strict_types=1);

namespace App\Modules\Import\WordPress;

use App\Modules\Cms\Validation\EntryContentRules;

/**
 * The link of a WordPress item as a link here. WordPress percent-encodes letters outside ASCII and cuts at
 * 200 bytes, which may split a letter: the broken end is dropped. One our rules refuse (Japanese, Chinese,
 * accented letters) comes out empty, and the draft gets one made from its title.
 */
final readonly class WpSlug
{
    private const int MAX_LENGTH = 200;

    public static function of(string $raw): string
    {
        // half of a «%xx» at the cut
        $slug = rawurldecode((string) preg_replace('/%[0-9A-Fa-f]?\z/', '', trim($raw)));
        // the first bytes of a letter at the cut; a broken byte anywhere else is no cut, and is refused below
        $slug = (string) preg_replace('/(?:[\xC2-\xDF]|[\xE0-\xEF][\x80-\xBF]?|[\xF0-\xF4][\x80-\xBF]{0,2})\z/', '', $slug);
        $slug = trim(strtolower($slug), '-');

        return strlen($slug) <= self::MAX_LENGTH && preg_match(EntryContentRules::SLUG_PATTERN, $slug) === 1 ? $slug : '';
    }
}
