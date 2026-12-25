<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Support;

/**
 * A text that came from an old website, made ready to stand under the field `old` of an answer: valid UTF-8 on
 * one line, no control or invisible characters, no e-mail address, and no longer than asked.
 */
final readonly class OldText
{
    /** The most characters given of an address, and of the sentence that says why an item was not taken. */
    public const int ADDRESS = 2000;

    public const int PROBLEM = 500;

    /**
     * An e-mail address, its @ and dots also as an address writes them (%40 and %2E, encoded again too: %2540)
     * or as a page does (&#64; &commat; &#46; &period;). A picture made for sharp screens (logo@2x.png, logo@2x-300x200.jpg.webp)
     * is none: only a name that goes on to a picture's ending, and stops there.
     */
    private const string EMAIL = '~[^\s/?&=#:,;<>"\'()]+(?:@|%(?:25)*40|&#0*64;|&#x0*40;|&commat;)'
        .'(?!\d+(?:\.\d+)?x(?:[-_][\w-]*)?(?:(?:\.|%(?:25)*2E)(?:png|jpe?g|gif|webp|avif|svg|bmp|ico|tiff?|heic))+(?:[\s/?&=#:,;<>"\'()]|\z))'
        .'[^\s/?&=#:,;<>"\'()@]+(?:\.|%(?:25)*2E|&#0*46;|&#x0*2e;|&period;)[^\s/?&=#:,;<>"\'()@.]{2,}~iu';

    public static function clean(?string $text, int $most): ?string
    {
        if ($text === null) {
            return null;
        }
        $line = mb_substr(mb_scrub($text, 'UTF-8'), 0, $most * 2, 'UTF-8');
        // what has no width goes without a trace: a space in its place would part the name of an address from its @
        $line = (string) preg_replace(['/\p{Cf}+/u', '/[\p{C}\p{Z}\s]+/u'], ['', ' '], $line);
        $line = (string) preg_replace(self::EMAIL, '[…]', $line);

        return mb_substr(trim($line), 0, $most, 'UTF-8');
    }
}
