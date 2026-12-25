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
     * An e-mail address, its @ and dots also as an address writes them (%40 and %2E, encoded again too: %2540).
     * A picture made for sharp screens (logo@2x.png, logo@2x-300x200.jpg.webp) is none: only a name that goes on
     * to a picture's ending, and stops there. Looked for from the start of a word only, so that a long word
     * without one is read once.
     */
    private const string EMAIL = '~(?<![^\s/?&=#:,;<>"\'()])[^\s/?&=#:,;<>"\'()]+(?:@|%(?:25)*40)'
        .'(?!\d+(?:\.\d+)?x(?:[-_][\w-]*)?(?:(?:\.|%(?:25)*2E)(?:png|jpe?g|gif|webp|avif|svg|bmp|ico|tiff?|heic))+(?:[\s/?&=#:,;<>"\'()]|\z))'
        .'[^\s/?&=#:,;<>"\'()@]+(?:\.|%(?:25)*2E)[^\s/?&=#:,;<>"\'()@.]{2,}~iu';

    public static function clean(?string $text, int $most): ?string
    {
        if ($text === null) {
            return null;
        }
        $line = self::line(mb_scrub($text, 'UTF-8'));
        $read = self::asRead($line);
        if ($read !== $line && preg_match(self::EMAIL, $read) !== 0) {
            $line = $read; // an address hidden in the page's own code (&#64;, &commat;): given as a reader sees it, without it
        }

        // cut last: an address cut in two would no longer be known as one
        return mb_substr(trim((string) preg_replace(self::EMAIL, '[…]', $line)), 0, $most, 'UTF-8');
    }

    /** What has no width goes without a trace: a space in its place would part the name of an address from its @. */
    private static function line(string $text): string
    {
        return (string) preg_replace(['/\p{Cf}+/u', '/[\p{C}\p{Z}\s]+/u'], ['', ' '], $text);
    }

    /** $line with the codes of a page (&amp;, &#64;) as the characters they stand for, coded twice or three times too. */
    private static function asRead(string $line): string
    {
        for ($times = 0; $times < 3; $times++) {
            $read = html_entity_decode($line, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($read === $line) {
                break;
            }
            $line = $read;
        }

        return self::line($line);
    }
}
