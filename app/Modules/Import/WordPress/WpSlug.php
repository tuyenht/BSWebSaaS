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
        // the first bytes of a letter at the cut (a letter is at most four)
        for ($cut = 0; $cut < 3 && ! mb_check_encoding($slug, 'UTF-8'); $cut++) {
            $slug = substr($slug, 0, -1);
        }
        $slug = trim(strtolower($slug), '-');

        return strlen($slug) <= self::MAX_LENGTH && preg_match(EntryContentRules::SLUG_PATTERN, $slug) === 1 ? $slug : '';
    }
}
