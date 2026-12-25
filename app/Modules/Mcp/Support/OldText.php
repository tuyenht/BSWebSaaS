<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Support;

use Normalizer;
use UnexpectedValueException;

/**
 * A text that came from an old website, made ready to stand under the field `old` of an answer: valid UTF-8,
 * no control or invisible characters, no e-mail address, and nothing that reads as the tag around a long old
 * text (OldMarkup). clean() gives one line, no longer than asked; lines() keeps the line breaks and all of it.
 * A text that cannot be looked through comes out as the sign of a hidden address alone, so that its loss shows.
 */
final readonly class OldText
{
    /** The most characters given of an address, and of the sentence that says why an item was not taken. */
    public const int ADDRESS = 2000;

    public const int PROBLEM = 500;

    /** The most characters given of a title, of a description for search results and of a summary. */
    public const int TITLE = 200;

    public const int DESCRIPTION = 500;

    public const int EXCERPT = 1000;

    /** The tag a long old text stands in. */
    public const string TAG = 'old-website-text';

    /** Stands where an e-mail address was. */
    public const string HIDDEN = '[…]';

    /**
     * What stands beside an e-mail address and is no part of it: spaces, the signs of a web address, brackets,
     * * and !, Thai, Lao, Khmer and Myanmar, and what Japanese, Chinese and Korean write without a space around
     * it: their own characters with every mark of theirs (\p{Katakana} and its like also take in what they share,
     * such as ー、「」), long dashes, full-width signs and symbols. All of that stays when an address is hidden, so
     * a name or a host written in those characters is not known as one. A letter with marks of any other language
     * is part of the address, and so are ＠, ． and the full-width letters and digits. No range may hold a letter: read without regard to
     * capitals, the sign for kelvin (U+212A) is a «k» too.
     *
     * Known limit: the hyphen is part of an address, for names and hosts have it, so what is joined to one by a
     * hyphen (0901234567-thu@mail.example) is hidden with it.
     */
    private const string ENDS = '\s/?&=#:,;<>"\'()|\[\]{}*!\x{A1}-\x{A9}\x{AB}-\x{B4}\x{B6}-\x{B9}\x{BB}-\x{BF}\x{2012}-\x{206F}\x{20A0}-\x{20CF}\x{2190}-\x{2BFF}\x{FE10}-\x{FE1F}\x{FE30}-\x{FE6F}'
        .'\x{FF01}-\x{FF0D}\x{FF0F}\x{FF1A}-\x{FF1F}\x{FF3B}-\x{FF40}\x{FF5B}-\x{FF9F}\x{FFE0}-\x{FFEE}\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}\p{So}\p{No}\p{Nl}';

    /** The @ and the dot of an address, also as a web address writes them: %40 and %2E, encoded again too (%2540). */
    private const string AT = '(?:[@＠]|%(?:25)*40)';

    private const string DOT = '(?:[.．]|%(?:25)*2E)';

    /** The start of a word that has an @ or a code in it: every other word is passed over at once, however long. */
    private const string WORD = '(?<![^'.self::ENDS.'])(?=[^'.self::ENDS.'@＠%]*+[@＠%])';

    /**
     * An e-mail address. A picture made for sharp screens (logo@2x.png, logo@2x-300x200.jpg.webp) is none: only
     * a name that goes on to a picture's ending, and stops there. Neither is a number with its unit
     * (5HP@380.50V): the last part of a host begins with no digit. The host is looked at no further than a host can
     * be long, so that a long text is read once.
     */
    private const string EMAIL = '~'.self::WORD.'[^'.self::ENDS.']+'.self::AT
        .'(?!\d+(?:\.\d+)?x(?:[-_][\w-]*)?(?:'.self::DOT.'(?:png|jpe?g|gif|webp|avif|svg|bmp|ico|tiff?|heic))+(?:['.self::ENDS.']|\z))'
        .'[^'.self::ENDS.'@＠]{1,255}'.self::DOT.'(?!\p{Nd})[^'.self::ENDS.'@＠.．]{2,}~iu';

    /** What may be left of an e-mail address at the end of a text that was cut short with «…»; a number like 380.50V is none. Its name may be missing («"thu"@mai…»), but not where a sign like a letter stands: that is its name. */
    private const string CUT_EMAIL = '~'.self::WORD.'(?:[^'.self::ENDS.']+|(?<!['.self::LIKE_LETTERS.']))'.self::AT
        .'(?!\d+[.．]\d+\p{L}{0,3}…)[^'.self::ENDS.'@＠]{0,255}…++\z~iu';

    /** Signs among ENDS that a browser may take for letters, digits, a dot or an @: ⓜ, ², ™, ․, ﹫. */
    private const string LIKE_LETTERS = '\p{So}\p{No}\p{Nl}\x{20A8}\x{2024}\x{FE52}\x{FE6B}';

    /** The full stops of Japanese and Chinese. A browser takes them for the dot of a host; in a sentence they end it. */
    private const string FULL_STOPS = '\x{3002}\x{FE12}\x{FF61}';

    private const string SIGN = '~['.self::LIKE_LETTERS.self::FULL_STOPS.']~u';

    /** A word with such signs in it, a full stop only between two letters or digits, and the «…» it was cut short with. */
    private const string SIGNED_WORD = '~((?:[^'.self::ENDS.']++|['.self::LIKE_LETTERS.']++|(?<=[A-Za-z0-9'.self::LIKE_LETTERS.'])['.self::FULL_STOPS.'](?=[A-Za-z0-9'.self::LIKE_LETTERS.']))++)(…*+)~u';

    /** The name of TAG, with any dashes and with spaces around them. As three plain words it is only text. */
    private const string TAG_NAME = '~(old)\s*+[\p{Pd}\x{2212}_]++\s*+(website)\s*+[\p{Pd}\x{2212}_]++\s*+(text)~iu';

    /** The codes a browser also reads without their semicolon, besides the numbered ones. */
    private const string SHORT_CODES = 'AElig|AMP|Aacute|Acirc|Agrave|Aring|Atilde|Auml|COPY|Ccedil|ETH|Eacute|Ecirc|Egrave|Euml|GT|Iacute|Icirc|Igrave|Iuml|LT|Ntilde'
        .'|Oacute|Ocirc|Ograve|Oslash|Otilde|Ouml|QUOT|REG|THORN|Uacute|Ucirc|Ugrave|Uuml|Yacute|aacute|acirc|acute|aelig|agrave|amp|aring|atilde|auml|brvbar|ccedil|cedil'
        .'|cent|copy|curren|deg|divide|eacute|ecirc|egrave|eth|euml|frac12|frac14|frac34|gt|iacute|icirc|iexcl|igrave|iquest|iuml|laquo|lt|macr|micro|middot|nbsp|not|ntilde'
        .'|oacute|ocirc|ograve|ordf|ordm|oslash|otilde|ouml|para|plusmn|pound|quot|raquo|reg|sect|shy|sup1|sup2|sup3|szlig|thorn|times|uacute|ucirc|ugrave|uml|uuml|yacute|yen|yuml';

    public static function clean(?string $text, int $most): ?string
    {
        // cut last: an address cut in two would no longer be known as one
        return $text === null ? null : mb_substr(trim(self::safe($text, false)), 0, $most, 'UTF-8');
    }

    /** One that was cut short before it came here: what is left of an e-mail address at its end goes too. */
    public static function cleanCut(string $text, int $most): string
    {
        return mb_substr(self::safe($text, false, true), 0, $most, 'UTF-8');
    }

    /**
     * The whole text with its line breaks, not cut. It is plain text, what stands between two tags: hidden
     * addresses have to be gone before a text is put into markup or cut into parts.
     */
    public static function lines(string $text): string
    {
        return self::safe($text, true);
    }

    private static function safe(string $text, bool $breaks, bool $cut = false): string
    {
        try {
            $text = self::visible(mb_scrub($text, 'UTF-8'), $breaks);
            // first as an address writes its codes, where `&copy=2` is a parameter, then as a text does
            foreach ([false, true] as $inText) {
                $text = self::hide(self::EMAIL, $text, self::asRead($text, $breaks, $inText));
            }

            return $cut ? self::hide(self::CUT_EMAIL, trim($text), trim(self::asRead($text, false, true))) : $text;
        } catch (UnexpectedValueException) {
            return self::HIDDEN;
        }
    }

    /** $text without the addresses $email knows. One hidden in the page's own code (&#64;, &commat;): given as a reader sees it, $read. */
    private static function hide(string $email, string $text, string $read): string
    {
        $safe = self::without($email, $read);

        return $safe !== $read || $read === $text ? $safe : self::without($email, $text);
    }

    /**
     * Looked through as it is written, so that a sign beside an address stays (①thu@mail.example②). Then each
     * word that still has an @ and a sign a browser takes for a letter, a digit or a dot, with those in their
     * plain form: only a word with an address in it comes back in that form.
     */
    private static function without(string $email, string $text): string
    {
        $text = self::sure(preg_replace([$email, self::TAG_NAME], [self::HIDDEN, '$1 $2 $3'], $text));
        if (self::sure(preg_match(self::SIGN, $text)) === 0) {
            return $text;
        }

        return self::sure(preg_replace_callback(self::SIGNED_WORD, static function (array $word) use ($email): string {
            if (strpbrk($word[0], "@%\xEF") === false) { // \xEF begins ＠ and ﹫
                return $word[0];
            }
            $plain = Normalizer::normalize($word[1], Normalizer::NFKC);
            if (! is_string($plain)) {
                throw new UnexpectedValueException('A text could not be looked through.');
            }
            $plain = str_replace('。', '.', $plain).$word[2];
            $safe = self::sure(preg_replace($email, self::HIDDEN, $plain));

            // the plain form can also be the first to spell the name of the tag
            return $safe === $plain ? $word[0] : self::sure(preg_replace(self::TAG_NAME, '$1 $2 $3', $safe));
        }, $text));
    }

    /**
     * What has no width goes without a trace: a space in its place would part the name of an address from its @.
     * Those are the format characters and every other one that is drawn as nothing (\p{DI}): what chooses the form
     * of the sign before it, the empty letters of Korean.
     */
    private static function visible(string $text, bool $breaks): string
    {
        return self::sure($breaks
            ? preg_replace(['/[\p{Cf}\p{DI}]+/u', '/\r\n?+/', '/(?:(?!\n)[\p{C}\p{Z}\s])++/u', '/ ?\n[ \n]*+/'], ['', "\n", ' ', "\n"], $text)
            : preg_replace(['/[\p{Cf}\p{DI}]+/u', '/[\p{C}\p{Z}\s]+/u'], ['', ' '], $text));
    }

    /**
     * $text with the codes of a page (&amp;, &#64;) as the characters they stand for, coded twice or three times
     * too, and as a browser reads them when their semicolon is missing: a numbered one always, a named one
     * before a letter, a digit or «=» only $inText.
     */
    private static function asRead(string $text, bool $breaks, bool $inText): string
    {
        for ($times = 0; $times < 3; $times++) {
            // whole codes first: `&notin;` is one sign, not `&not` and «in;»
            $read = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $read = html_entity_decode(self::sure(preg_replace(
                ['/&#(?:x[0-9a-f]++|\d++)(?!;)/i', '/&(?:'.self::SHORT_CODES.')(?!;)'.($inText ? '(?!=)' : '(?![=A-Za-z0-9])').'/'],
                '$0;',
                $read,
            )), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($read === $text) {
                break;
            }
            $text = $read;
        }

        return self::visible($text, $breaks);
    }

    /**
     * What a search through a text gave, or the end of it: a very long word can pass the steps a pattern may take.
     *
     * @template TFound of string|int
     *
     * @param  TFound|false|null  $found
     * @return TFound
     */
    private static function sure(string|int|false|null $found): string|int
    {
        return $found === null || $found === false ? throw new UnexpectedValueException('A text could not be looked through.') : $found;
    }
}
