<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Content;

/**
 * The translation rulebook, in one place: the rules the translator's prompt states (read by
 * TextTranslationAgent) and the data the deterministic check of its answers uses (TranslationLint).
 * Source: the Bảo Sơn Content Engine v1.8.2 (§8 numbers, names and claims kept exactly; §9 length of
 * the Google title and description) and the platform's own translation rules. The longest Google title
 * and description are hard limits (an answer over them fails the check and is repaired once, and one
 * still over them is shortened by SeoTextCutter); the shortest are hints.
 * Rules hold no website, brand or customer name: a website's own names arrive through TranslationContext.
 * Change a rule or a limit -> raise VERSION (it is logged with every check and printed by `ai:eval`).
 */
final class TranslationRules
{
    public const VERSION = '5';

    /** What the prompt says must stay exactly as written (one bullet each). */
    public const KEEP = [
        "every HTML tag and attribute, in the same order: translate only the text between tags and the values of\n  the alt, title and aria-label attributes",
        'placeholders such as :name, {name}, {{ name }}, %s and %d',
        'web addresses, email addresses and phone numbers',
        'every number, price, unit and model code, digit for digit',
        'brand, company, product and personal names, as given',
    ];

    /** Style rules the prompt states after the keep list; {to} is the target language's name. */
    public const STYLE = [
        'Write natural {to} for a website visitor, keeping the meaning, tone and length of the source.',
        'Add no claim the source lacks: no "best", "leading", "number one" or "100%" of your own.',
        'Never add explanations, notes or quotation marks around a translation.',
    ];

    /** Letters only Vietnamese uses among Latin scripts (ă đ ơ ư, ĩ ũ and the tone-marked vowels of U+1EA0–U+1EF9). */
    public const STRONG_LETTERS = '[ăđơưĩũĂĐƠƯĨŨ\x{1EA0}-\x{1EF9}]';

    /** Vietnamese letters other languages (French, Portuguese…) share: â ê ô and á à ã é è í ì ó ò ú ù ý. */
    public const SHARED_LETTERS = '[âêôÂÊÔáàãÁÀÃéèÉÈíìÍÌóòÓÒúùÚÙýÝ]';

    /** Target languages that use SHARED_LETTERS themselves: only STRONG_LETTERS count as a leftover there. */
    public const SHARED_LETTER_LANGUAGES = ['fr', 'pt', 'es', 'it', 'ca', 'ro', 'gl', 'oc', 'tr', 'cy', 'wa'];

    /** A number difference is a Block only when a differing number has this many digits (prices, years, phones). */
    public const FIGURE_DIGITS = 3;

    /**
     * Leftover Vietnamese words (lower-case, with a Vietnamese letter, not a brand word) needed in one answer
     * before it is blocked; and, outside ja/zh/ko, the share of the answer's words they must make up.
     */
    public const LEFTOVER_WORDS = 3;

    public const LEFTOVER_RATIO = 0.2;

    /** Targets where any 3 leftover words block (a Vietnamese word in a CJK sentence is never a name). */
    public const CJK_LANGUAGES = ['ja', 'zh', 'ko'];

    /** Words an untranslated answer (identical to its source) needs before it is blocked. */
    public const UNTRANSLATED_WORDS = 3;

    /** Longest quote of an offending token in an issue's detail. */
    public const DETAIL_CHARS = 40;

    /**
     * Google title and description length, in characters, for Latin scripts: [shortest (a hint), longest (a
     * hard limit: every character counted, spaces and punctuation included)].
     */
    public const TITLE_RANGE = [30, 60];

    public const DESCRIPTION_RANGE = [70, 160];

    /** Languages measured by half those limits (a character carries more). */
    public const HALF_LIMIT_LANGUAGES = ['ja', 'zh', 'ko'];

    /**
     * Short linking words a Google title or description shortened at a word boundary must not end on
     * (lower-case, by language; a language not listed drops none).
     */
    public const TRAILING_WORDS = [
        'en' => ['a', 'an', 'and', 'as', 'at', 'but', 'by', 'for', 'from', 'in', 'into', 'nor', 'of', 'on', 'or', 'the', 'to', 'via', 'with'],
        'vi' => ['các', 'cho', 'của', 'để', 'hoặc', 'là', 'những', 'tại', 'từ', 'và', 'với'],
        'fr' => ['à', 'au', 'aux', 'avec', 'de', 'des', 'du', 'en', 'et', 'la', 'le', 'les', 'ou', 'par', 'pour', 'un', 'une'],
        'de' => ['das', 'dem', 'den', 'der', 'des', 'die', 'ein', 'eine', 'für', 'im', 'mit', 'oder', 'und', 'von', 'zu'],
        'es' => ['con', 'de', 'del', 'el', 'en', 'la', 'las', 'los', 'o', 'para', 'por', 'un', 'una', 'y'],
    ];

    /**
     * The most fixed terms (a name the website shows in both languages: the item's categories, then
     * the website's categories, navigation pages and products its texts hold) one call is given.
     */
    public const FIXED_TERMS = 40;

    /** The most characters of the website's tagline or short description one call is given. */
    public const BRIEF_CHARS = 300;

    /** The prompt's keep list, one bullet per line. */
    public static function keepLines(): string
    {
        return implode("\n", array_map(static fn (string $rule): string => '- '.$rule.';', self::KEEP));
    }

    /**
     * A length range for the language: the Latin-script limits, halved for ja/zh/ko.
     *
     * @param  array{int, int}  $range
     * @return array{int, int}
     */
    public static function range(array $range, string $language): array
    {
        return in_array(self::base($language), self::HALF_LIMIT_LANGUAGES, true) ? [intdiv($range[0], 2), intdiv($range[1], 2)] : $range;
    }

    /** Whether the language is Vietnamese (any region). */
    public static function isVietnamese(string $language): bool
    {
        return self::base($language) === 'vi';
    }

    /** Whether the language uses the letters Vietnamese shares with it (â ê ô á à…). */
    public static function sharesLetters(string $language): bool
    {
        return in_array(self::base($language), self::SHARED_LETTER_LANGUAGES, true);
    }

    /** Whether the language is Japanese, Chinese (any region) or Korean. */
    public static function isCjk(string $language): bool
    {
        return in_array(self::base($language), self::CJK_LANGUAGES, true);
    }

    /**
     * The linking words a shortened Google text must not end on, in the language (none when not listed).
     *
     * @return list<string>
     */
    public static function trailingWords(string $language): array
    {
        return self::TRAILING_WORDS[self::base($language)] ?? [];
    }

    /** The language code without its region (`en-GB` → `en`). */
    private static function base(string $language): string
    {
        return strtolower(explode('-', str_replace('_', '-', $language))[0]);
    }
}
