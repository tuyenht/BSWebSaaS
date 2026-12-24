<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use App\Modules\Shared\Ai\Content\TranslationRules;
use Normalizer;

/**
 * Whether the AI's answer for an automatic mail is still in the source language. Read on the texts it was
 * sent as a whole, without what both languages rightly share: the tags, the variables, the web and e-mail
 * addresses and the website's own names. Such an answer
 *
 *  - is written in the wrong letters: no Han character or kana where the language is written with them,
 *    or mostly those where it is not; or
 *  - says the source's words again, nearly all of them in the same order, also in its longest
 *    text alone; from Vietnamese, also one with many words only Vietnamese writes.
 *
 * A message too short to tell is never refused, nor is one field left as it was in a translated message:
 * a short text may be a name or a word both languages use, and the member reads the copy. The only thing
 * read field by field is a field that lost all its words. Pure functions; no state.
 */
final class MailAnswerLanguage
{
    /** The languages written with Han characters (and kana), by base code. */
    private const array HAN_LANGUAGES = ['ja', 'zh'];

    /** A Han character or a kana (a letter: PCRE counts some punctuation as Han too). */
    private const string HAN = '/(?=\p{L})[\p{Han}\p{Hiragana}\p{Katakana}\x{30FC}]/u';

    private const string WORD = '/[\p{L}\p{M}]+/u';

    /** The least a text holds before its letters are judged. */
    private const int SCRIPT_WORDS = 3;

    private const int SCRIPT_LETTERS = 12;

    /** The least a text holds before its words are compared: words, or characters where words have no spaces. */
    private const int SAME_WORDS = 8;

    private const int SAME_CHARACTERS = 16;

    /** Percent of the source's words still there, in order, that make an answer the source again. */
    private const int SAME_PERCENT = 80;

    /** Percent of an answer's words with a Vietnamese-only letter that is more than names and addresses. */
    private const int VIETNAMESE_PERCENT = 30;

    /**
     * @param  array<string, string>  $source  the texts sent, by field
     * @param  array<string, string>  $answer  their translations, by the same fields
     * @param  list<string>  $names  the website's names, in both languages
     */
    public static function untranslated(array $source, array $answer, string $from, string $to, array $names = []): bool
    {
        $was = '';
        $is = '';
        $main = ['', ''];
        foreach ($source as $field => $text) {
            $text = self::visible($text);
            $given = self::visible($answer[$field] ?? '');
            // the names still count here: a field that is only the website's name has its words
            if (preg_match('/\p{L}/u', $text) === 1 && preg_match('/\p{L}/u', $given) !== 1) {
                return true;
            }
            $text = self::without($names, $text);
            $given = self::without($names, $given);
            $was .= $text."\n";
            $is .= $given."\n";
            if (mb_strlen($text) > mb_strlen($main[0])) {
                $main = [$text, $given];
            }
        }

        return self::wrongLetters($is, self::han($to))
            || self::sameWords($was, $is, $from, $to)
            // the main text on its own: a translated subject does not make up for a body left as it was
            || self::sameWords($main[0], $main[1], $from, $to);
    }

    private static function wrongLetters(string $is, bool $han): bool
    {
        $letters = (int) preg_match_all('/\p{L}/u', $is);
        if ($letters < self::SCRIPT_LETTERS) {
            return false;
        }
        $characters = (int) preg_match_all(self::HAN, $is);

        return $han
            ? $characters === 0 && count(self::words($is)) >= self::SCRIPT_WORDS
            : $characters * 2 > $letters;
    }

    private static function sameWords(string $was, string $is, string $from, string $to): bool
    {
        if (self::han($from)) {
            $pairs = self::pairs($was);

            return count($pairs) >= self::SAME_CHARACTERS - 1 && self::says($pairs, self::pairs($is));
        }
        $source = self::words($was);
        $answer = self::words($is);
        if (count($source) >= self::SAME_WORDS && self::says($source, $answer)) {
            return true;
        }
        if (! TranslationRules::isVietnamese($from) || TranslationRules::isVietnamese($to) || self::han($to) || count($answer) < self::SAME_WORDS) {
            return false;
        }
        $vietnamese = preg_grep('/'.TranslationRules::STRONG_LETTERS.'/u', $answer) ?: [];

        return count($vietnamese) * 100 > self::VIETNAMESE_PERCENT * count($answer);
    }

    /**
     * Whether SAME_PERCENT of the source's words are in the answer in the same order, whatever is between
     * them (their longest common subsequence).
     *
     * @param  list<string>  $source
     * @param  list<string>  $answer
     */
    private static function says(array $source, array $answer): bool
    {
        $enough = count($source) * self::SAME_PERCENT;
        // a word the other text lacks is in no common order: a real translation ends here
        $shared = array_values(array_intersect($source, $answer));
        if (count($shared) * 100 < $enough) {
            return false;
        }
        $answer = array_values(array_intersect($answer, $source));
        if ($shared === $answer) {
            return true;
        }
        $row = array_fill(0, count($answer) + 1, 0);
        foreach ($shared as $word) {
            $corner = 0;
            foreach ($answer as $i => $other) {
                $above = $row[$i + 1];
                $row[$i + 1] = $word === $other ? $corner + 1 : ($above > $row[$i] ? $above : $row[$i]);
                $corner = $above;
            }
        }

        return $enough <= $row[count($answer)] * 100;
    }

    /** A text as its reader sees it, without its variables and addresses. */
    private static function visible(string $text): string
    {
        $text = (string) preg_replace(['/<\/?[a-z][^>]*>/i', '/\{[a-z][a-z0-9_]*\}/i'], ' ', $text);
        $text = self::composed(html_entity_decode($text, ENT_QUOTES | ENT_HTML5));

        // ASCII only: a Japanese or Chinese sentence goes on right after an address, with no space
        return (string) preg_replace('/https?:\/\/[!-~]+|[!-~]+@[!-~]+|(?<![\p{Latin}\p{N}])(?:[a-z0-9-]+\.)+[a-z]{2,}(?:\/[!-~]*)?/u', ' ', $text);
    }

    /**
     * The text without these names, the longest first (a company's legal name often holds its brand).
     *
     * @param  list<string>  $names
     */
    private static function without(array $names, string $text): string
    {
        $names = array_map(static fn (string $name): string => trim(self::composed($name)), $names);
        usort($names, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        foreach ($names as $name) {
            if ($name === '') {
                continue;
            }
            $parts = array_map(static fn (string $part): string => preg_quote($part, '/'), preg_split('/\s+/u', $name) ?: [$name]);
            // whole words, but a name right beside a Japanese or Chinese sentence has no space
            $text = (string) preg_replace('/(?<![\p{Latin}\p{N}])'.implode('\s+', $parts).'(?![\p{Latin}\p{N}])/iu', ' ', $text);
        }

        return $text;
    }

    /** The text with each letter and its marks as one character, as names and words are compared. */
    private static function composed(string $text): string
    {
        $composed = Normalizer::normalize($text, Normalizer::FORM_C);

        return is_string($composed) ? $composed : $text;
    }

    /** @return list<string> */
    private static function words(string $text): array
    {
        preg_match_all(self::WORD, mb_strtolower($text), $words);

        return $words[0];
    }

    /**
     * Each Han character or kana with the one after it, whatever is between them.
     *
     * @return list<string>
     */
    private static function pairs(string $text): array
    {
        preg_match_all(self::HAN, $text, $found);
        $characters = $found[0];
        $pairs = [];
        for ($i = 1, $count = count($characters); $i < $count; $i++) {
            $pairs[] = $characters[$i - 1].$characters[$i];
        }

        return $pairs;
    }

    private static function han(string $language): bool
    {
        return in_array(TranslationRules::base($language), self::HAN_LANGUAGES, true);
    }
}
