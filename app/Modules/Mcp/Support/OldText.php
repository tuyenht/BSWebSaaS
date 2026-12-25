<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Support;

/**
 * A text that came from an old website, made ready to stand under the field `old` of an answer: valid UTF-8,
 * no control or invisible characters, no e-mail address, and nothing that reads as the tag around a long old
 * text (OldMarkup). clean() gives one line, no longer than asked; lines() keeps the line breaks and all of it.
 * A text that cannot be looked through comes out empty.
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
     * and what Japanese, Chinese and Korean write without a space around it: their own characters with every
     * mark of theirs (\p{Katakana} and its like also take in what they share, such as ー、「」), long dashes,
     * full-width signs and symbols. All of that stays when an address is hidden, so a name or a host written in
     * those characters is not known as one. A letter with marks of any other language is part of the address,
     * and so are ＠, ． and the full-width letters and digits. No range may hold a letter: read without regard to
     * capitals, the sign for kelvin (U+212A) is a «k» too.
     */
    private const string ENDS = '\s/?&=#:,;<>"\'()|\x{A1}-\x{A9}\x{AB}-\x{B4}\x{B6}-\x{B9}\x{BB}-\x{BF}\x{2012}-\x{206F}\x{20A0}-\x{20CF}\x{2190}-\x{2BFF}\x{FE00}-\x{FE1F}\x{FE30}-\x{FE6F}'
        .'\x{FF01}-\x{FF0D}\x{FF0F}\x{FF1A}-\x{FF1F}\x{FF3B}-\x{FF40}\x{FF5B}-\x{FF9F}\x{FFE0}-\x{FFEE}\x{E0100}-\x{E01EF}\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}\p{So}\p{No}\p{Nl}';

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

    /** What may be left of an e-mail address at the end of a text that was cut short with «…»; a number like 380.50V is none. */
    private const string CUT_EMAIL = '~'.self::WORD.'[^'.self::ENDS.']*'.self::AT
        .'(?!\d+[.．]\d+\p{L}{0,3}…)[^'.self::ENDS.'@＠]{0,255}…++\z~iu';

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
        $text = trim(self::safe($text, false));
        $read = self::asRead($text, false, true);
        $text = preg_match(self::CUT_EMAIL, $read) !== 0 ? $read : $text;

        return mb_substr((string) preg_replace(self::CUT_EMAIL, self::HIDDEN, $text), 0, $most, 'UTF-8');
    }

    /**
     * The whole text with its line breaks, not cut. It is plain text, what stands between two tags: hidden
     * addresses have to be gone before a text is put into markup or cut into parts.
     */
    public static function lines(string $text): string
    {
        return self::safe($text, true);
    }

    private static function safe(string $text, bool $breaks): string
    {
        $text = self::visible(mb_scrub($text, 'UTF-8'), $breaks);
        // first as an address writes its codes, where `&copy=2` is a parameter, then as a text does
        foreach ([false, true] as $inText) {
            $read = self::asRead($text, $breaks, $inText);
            if ($read !== $text && (preg_match(self::EMAIL, $read) !== 0 || preg_match(self::TAG_NAME, $read) !== 0)) {
                $text = $read; // hidden in the page's own code (&#64;, &commat;): given as a reader sees it, without it
            }
            $text = (string) preg_replace([self::EMAIL, self::TAG_NAME], [self::HIDDEN, '$1 $2 $3'], $text);
        }

        return $text;
    }

    /** What has no width goes without a trace: a space in its place would part the name of an address from its @. */
    private static function visible(string $text, bool $breaks): string
    {
        return (string) ($breaks
            ? preg_replace(['/\p{Cf}+/u', '/\r\n?+/', '/(?:(?!\n)[\p{C}\p{Z}\s])++/u', '/ ?\n[ \n]*+/'], ['', "\n", ' ', "\n"], $text)
            : preg_replace(['/\p{Cf}+/u', '/[\p{C}\p{Z}\s]+/u'], ['', ' '], $text));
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
            $read = html_entity_decode((string) preg_replace(
                ['/&#(?:x[0-9a-f]++|\d++)(?!;)/i', '/&(?:'.self::SHORT_CODES.')(?!;)'.($inText ? '(?!=)' : '(?![=A-Za-z0-9])').'/'],
                '$0;',
                $read,
            ), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($read === $text) {
                break;
            }
            $text = $read;
        }

        return self::visible($text, $breaks);
    }
}
