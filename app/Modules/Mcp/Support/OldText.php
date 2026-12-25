<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Support;

use UnexpectedValueException;

/**
 * A text that came from an old website, made ready to stand under the field `old` of an answer: valid UTF-8,
 * no control characters, no e-mail address, and nothing that reads as the tag around a long old text
 * (OldMarkup). clean() gives one line, no longer than asked; lines() keeps the line breaks and all of it.
 * A text that cannot be looked through comes out as the sign of a hidden address alone, so that its loss shows.
 *
 * Addresses are hidden as a public page ordinarily writes them: as they stand, in the page's codes, percent-coded,
 * with a full-width ＠ or ．. Known limit: one drawn with look-alike signs (ⓜ, ², ™, ․) stays.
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
     * it: their own characters, what they share (ー、「」), long dashes, full-width signs and symbols. All of that
     * stays when an address is hidden, so a name or a host written in those characters is not known as one. A
     * letter with marks of any other language is part of the address, and so are ＠, ． and the full-width letters
     * and digits. No range may hold a letter that has capitals: read without regard to them, the sign for kelvin
     * (U+212A) is a «k» too. The scripts are named by their own characters (sc:): \p{Katakana} and \p{Thai} alone
     * also take in what others share with them, in newer versions of Unicode the marks of ạ and ã.
     *
     * Known limit: the hyphen is part of an address, for names and hosts have it, so what is joined to one by a
     * hyphen (0901234567-thu@mail.example) is hidden with it.
     */
    private const string ENDS = '\s/?&=#:,;<>"\'()|\[\]{}*!\x{A1}-\x{A9}\x{AB}-\x{B4}\x{B6}-\x{B9}\x{BB}-\x{BF}\x{2012}-\x{206F}\x{20A0}-\x{20CF}\x{2190}-\x{2BFF}\x{3000}-\x{303F}\x{3099}-\x{309C}\x{30A0}\x{30FB}\x{30FC}\x{A700}-\x{A707}\x{A92E}\x{FE10}-\x{FE1F}\x{FE30}-\x{FE6F}'
        .'\x{FF01}-\x{FF0D}\x{FF0F}\x{FF1A}-\x{FF1F}\x{FF3B}-\x{FF40}\x{FF5B}-\x{FF9F}\x{FFE0}-\x{FFEE}\p{sc:Han}\p{sc:Hiragana}\p{sc:Katakana}\p{sc:Hangul}\p{sc:Thai}\p{sc:Lao}\p{sc:Khmer}\p{sc:Myanmar}\p{So}\p{No}\p{Nl}';

    /** Brackets and stars stand beside an address, but some write them around its @ or a dot: info[@]old.example, {thu}@old.example. */
    private const string AROUND = '[\[\]{}*]';

    /** The @ and the dot of an address, also as a web address writes them: %40 and %2E, encoded again too (%2540). */
    private const string AT = self::AROUND.'{0,2}+(?:[@＠]|%(?:25)*40)'.self::AROUND.'{0,2}+';

    private const string DOT = '(?:[.．]|%(?:25)*2E)';

    /**
     * Never over the next @, coded or not: each @ then looks only as far as the next one, and a long text is read
     * once. No more letters in a row than a host can have; the codes of its letters (%C3%B4) come between them.
     */
    private const string HOST = '(?:'.self::PLAIN.'{1,255}|'.self::CODE.')(?:'.self::CODE.')*';

    private const string CODE = '%(?!(?:25)*40)'.self::PLAIN.'{0,255}';

    private const string PLAIN = '[^'.self::ENDS.'@＠%]';

    /**
     * What parts a host too, though its signs are among ENDS: a dot with AROUND, and the full stops of Japanese and
     * Chinese. Not right after a dot: a row of dots and brackets has to be parted in one way only, or every way of
     * parting it is tried.
     */
    private const string APART = '(?<![.．]|%2E|%252E|%25252E|%2525252E)(?:'.self::AROUND.'{1,2}+'.self::DOT.self::AROUND.'{0,2}+|'.self::DOT.self::AROUND.'{1,2}+|[。｡])';

    /** The start of a word that has an @ or a code in it: every other word is passed over at once, however long. */
    private const string WORD = '(?<![^'.self::ENDS.'])(?=[^'.self::ENDS.'@＠%]*+'.self::AROUND.'{0,2}+[@＠%])';

    /**
     * An e-mail address. A picture made for sharp screens (logo@2x.png, logo@2x-300x200.jpg.webp) is none: only
     * a name that goes on to a picture's ending, and stops there. Neither is a number with its unit
     * (5HP@380.50V): the last part of a host begins with no digit. APART counts only in a host that has no dot
     * before it, for 。 also ends a sentence (thu@mail.example。ABC公司). A row of @ is passed over at once.
     */
    private const string EMAIL = '~'.self::WORD.'[^'.self::ENDS.']+(?![@＠]{2})'.self::AT
        .'(?!\d+(?:\.\d+)?x(?:[-_][\w-]*)?(?:'.self::DOT.'(?:png|jpe?g|gif|webp|avif|svg|bmp|ico|tiff?|heic))+(?:['.self::ENDS.']|\z))'
        .'(?:'.self::HOST.self::DOT.'|(?:'.self::HOST.self::APART.'){1,5}(?:'.self::HOST.self::DOT.')?)(?!\p{Nd})[^'.self::ENDS.'@＠.．]{2,}~iu';

    /** What may be left of an e-mail address at the end of a text that was cut short with «…»; a number like 380.50V is none. Its name may be missing («"thu"@mai…»). */
    private const string CUT_EMAIL = '~'.self::WORD.'[^'.self::ENDS.']*'.self::AT
        .'(?!\d+[.．]\d+\p{L}{0,3}…)(?:'.self::HOST.self::APART.'){0,5}(?:'.self::HOST.')?…++\z~iu';

    /** The name of TAG, with any dashes, spaces around them and signs that are not seen after them. As three plain words it is only text. */
    private const string TAG_NAME = '~(old)'.self::DASH.'(website)'.self::DASH.'(text)~iu';

    private const string DASH = '\s*+[\p{Pd}\x{2212}_][\s\p{Cf}\p{DI}\p{Pd}\x{2212}_]*+';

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

    private static function without(string $email, string $text): string
    {
        return self::sure(preg_replace([$email, self::TAG_NAME], [self::HIDDEN, '$1 $2 $3'], $text));
    }

    /**
     * What is not seen (\p{Cf}, and every other sign that is drawn as nothing: \p{DI}) goes without a trace: a
     * space in its place would part the name of an address from its @. Only what joins or parts letters (U+200C,
     * U+200D) and chooses the form of the sign before it (U+FE00 to U+FE0F) stays after a sign outside ASCII
     * (می‌روم, ❤️), where it changes what is seen; ENDS holds none of these, so an address with one is known.
     */
    private static function visible(string $text, bool $breaks): string
    {
        $text = self::sure(preg_replace('/(?<![^\s!-~])[\p{Cf}\p{DI}]+|(?![\x{200C}\x{200D}\x{FE00}-\x{FE0F}])[\p{Cf}\p{DI}]/u', '', $text));

        return self::sure($breaks
            ? preg_replace(['/\r\n?+/', '/(?:(?!\n)[\p{Cc}\p{Cn}\p{Co}\p{Z}\s])++/u', '/ ?\n[ \n]*+/'], ["\n", ' ', "\n"], $text)
            : preg_replace('/[\p{Cc}\p{Cn}\p{Co}\p{Z}\s]+/u', ' ', $text));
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

    /** What a search through a text gave, or the end of it: a very long word can pass the steps a pattern may take. */
    private static function sure(?string $found): string
    {
        return $found ?? throw new UnexpectedValueException('A text could not be looked through.');
    }
}
