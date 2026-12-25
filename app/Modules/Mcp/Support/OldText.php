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

    /** An e-mail address, also as an address carries it (%40); a file name such as logo@2x.png is none. */
    private const string EMAIL = '~[^\s/?&=#:,;<>"\'()]+(?:@|%40)(?!\d+x\.)[^\s/?&=#:,;<>"\'()@]+\.[^\s/?&=#:,;<>"\'()@.]{2,}~iu';

    public static function clean(?string $text, int $most): ?string
    {
        if ($text === null) {
            return null;
        }
        $line = mb_substr(mb_scrub($text, 'UTF-8'), 0, $most * 2, 'UTF-8');
        $line = (string) preg_replace('/[\p{C}\p{Z}\s]+/u', ' ', $line);
        $line = (string) preg_replace(self::EMAIL, '[…]', $line);

        return mb_substr(trim($line), 0, $most, 'UTF-8');
    }
}
