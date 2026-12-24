<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Content;

use App\Modules\Shared\Support\PlainText;
use Normalizer;

/**
 * The checks every text of a written post passes, whatever its block: plain text only, in the language
 * asked, naming no AI service. Deterministic, no AI. Pure and stateless.
 */
final class PostText
{
    /** Texts of fewer words are too short to tell their language. */
    private const int LANGUAGE_WORDS = 6;

    /** The least share of a Vietnamese text's words that carry a Vietnamese letter (prose has well over half). */
    private const float VIETNAMESE_SHARE = 0.2;

    /** The share of Chinese, Japanese or Korean letters a text in those languages has at least, and one in another at most. */
    private const float CJK_SHARE = 0.3;

    private const string LINK = '~(?<![\p{L}\d])(?:[a-z][a-z0-9+.\-]{1,20}://|www\.|(?:mailto|javascript|vbscript|tel|data):(?=\S)|(?:[a-z0-9\-]+\.)+(?:com|vn|net|org|info|biz|io|edu|gov|shop|store)/[^\s])~iu';

    private const string HTML = '~<[a-z!/?]|&(?:#\d{2,7}|#x[0-9a-f]{2,6}|[a-z]{2,8}\d{0,2});~i';

    /** Marks a Markdown reader would act on: emphasis, code, headings, quotes, bullets, rules, tables, links. */
    private const string MARKDOWN = '~\*\*|__|\~\~|`|(?<![\p{L}\d*])\*[^\s*][^*\n]*\*(?![\p{L}\d*])|(?<![\p{L}\d_])_[^\s_][^_\n]*_(?![\p{L}\d_])|^\s{0,3}(?:#{1,6}\s|>\s|[-*+•]\s|(?:-{3,}|={3,}|\*{3,})\s*$|\|)|\|\s*:?-{3,}|\]\s?\(~mu';

    /** A blank left for someone to fill in: «{{ten}}», «[số điện thoại]». */
    private const string BLANK = '~\{\{|\}\}|\{%|\[[^\]\d]*\p{L}{2,}[^\]]*\]~u';

    private const string SERVICE = '/(?<![\p{L}\d])(?:Anthropic|Claude|OpenAI|ChatGPT)(?![\p{L}\d])/iu';

    /** The AI speaking of itself. */
    private const string SELF = '/(?<![\p{L}])(?:as an? (?:AI|(?:large )?language model)|I(?:\'m| am) an? (?:AI|(?:large )?language model)|(?:tôi )?là (?:một )?(?:mô hình ngôn ngữ|trợ lý AI|AI được)|với tư cách là (?:một )?(?:AI|trợ lý AI|mô hình))/iu';

    /** What stands in a text that plain text does not hold, in English for the repair call; null for none. */
    public static function flaw(string $text): ?string
    {
        // read as a person sees it: an invisible character never hides a mark
        $text = preg_replace('/(?![\x{200C}\x{200D}])\p{Cf}/u', '', mb_scrub($text, 'UTF-8')) ?? $text;

        return match (true) {
            preg_match(self::HTML, $text) === 1 => 'HTML',
            preg_match(self::LINK, $text) === 1 => 'a link',
            preg_match(self::MARKDOWN, $text) === 1 => 'Markdown marks',
            preg_match(self::BLANK, $text) === 1 => 'a blank to fill in',
            default => null,
        };
    }

    /** A text without a flaw as it is passed on: one line, composed letters, no control or invisible characters. */
    public static function clean(string $text): string
    {
        $text = PlainText::label(mb_scrub($text, 'UTF-8'));
        $composed = Normalizer::normalize($text, Normalizer::FORM_C);

        return is_string($composed) ? $composed : $text;
    }

    /**
     * The words of a text, as the AI word book counts them: the parts between spaces that hold a letter or
     * a digit, and every Chinese or Japanese character by itself.
     */
    public static function words(string $text): int
    {
        $spaced = preg_replace('/[\p{Han}\p{Hiragana}\p{Katakana}]/u', ' $0 ', mb_scrub($text, 'UTF-8')) ?? $text;

        return count(preg_grep('/[\p{L}\p{N}]/u', preg_split('/[\s\x{00A0}\x{3000}]+/u', $spaced, -1, PREG_SPLIT_NO_EMPTY) ?: []) ?: []);
    }

    /** Whether a text names an AI service the customer's own texts do not, or speaks as an AI. */
    public static function namesService(string $text, string $material): bool
    {
        if (preg_match(self::SELF, $text) === 1) {
            return true;
        }
        preg_match_all(self::SERVICE, $text, $found);
        foreach ($found[0] as $name) {
            if (mb_stripos($material, $name) === false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the texts are plainly not in $language, as far as letters can tell: Vietnamese without its
     * letters, Chinese, Japanese or Korean without theirs (or the other way round), Vietnamese left in any
     * other language (TranslationLint::wrongLanguage). Two languages of the same letters, such as English
     * and French, are not told apart.
     *
     * @param  list<string>  $texts
     */
    public static function wrongLanguage(array $texts, string $language, ?string $brand = null): bool
    {
        $text = Normalizer::normalize(mb_scrub(implode("\n", $texts), 'UTF-8'), Normalizer::FORM_C);
        if (! is_string($text) || self::words($text) < self::LANGUAGE_WORDS) {
            return false;
        }
        $letters = max(1, (int) preg_match_all('/\p{L}/u', $text));
        $share = preg_match_all('/[\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}]/u', $text) / $letters;
        $kana = preg_match_all('/[\p{Hiragana}\p{Katakana}]/u', $text) / $letters;
        $hangul = preg_match_all('/\p{Hangul}/u', $text) / $letters;
        if (TranslationRules::isVietnamese($language)) {
            $marked = preg_match_all('/[\p{L}\p{M}]*(?:'.TranslationRules::STRONG_LETTERS.'|'.TranslationRules::SHARED_LETTERS.')[\p{L}\p{M}]*/u', $text);

            return $marked < self::VIETNAMESE_SHARE * self::words($text);
        }

        return match (TranslationRules::base($language)) {
            'ja' => $share < self::CJK_SHARE || $kana === 0 || $hangul > 0.1,
            'zh' => $share < self::CJK_SHARE || $kana > 0.1 || $hangul > 0.1,
            'ko' => $hangul < self::CJK_SHARE,
            default => $share > self::CJK_SHARE || TranslationLint::wrongLanguage('', $texts, $language, $brand),
        };
    }
}
