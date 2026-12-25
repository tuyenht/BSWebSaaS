<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use App\Modules\Shared\Ai\Content\TranslationRules;
use App\Modules\Shared\Support\ScriptSigns;
use Normalizer;

/**
 * Whether the AI's answer for an automatic mail is still in the source language. Read on the texts it was
 * sent, without what both languages rightly share: the tags, the variables, the web and e-mail addresses
 * and the website's own names, slogan and address. Such an answer
 *
 *  - has a field that lost all its words; or
 *  - is written in the wrong letters: no Han character or kana where the language is written with them,
 *    or mostly those where it is not; or
 *  - from Vietnamese, still holds SENTENCE_LEAST or more of the words Vietnamese sentences are made with
 *    (SENTENCE_WORDS), and more than SENTENCE_PERCENT of its length: about half of the mail was left; or
 *  - says the source's words again, SAME_PERCENT of them in the same order. Only the words written in small
 *    letters are compared, and only where they are most of the text: «CNC Vertical Machining Center VMC
 *    850 Pro» is the same in every language. From Vietnamese this is not asked of an answer without any of
 *    SENTENCE_WORDS where the source had some: it is taken as translated.
 *
 * The letters are judged on the whole message. The last two are judged on the longest text alone when it is
 * long enough to compare, so that a translated subject does not make up for a body left as it was; and on
 * the whole message when it is not, or when another text is long enough too. So a short subject left as it
 * was is kept beside one long body, and counts with a short one.
 *
 * Nobody reads the copy before it is used: the run keeps it, and the next mail in that language goes out
 * with it; the member can read and reword it in the editor afterwards. Still, most doubtful answers are kept
 * rather than refused, because asking again gives the same answer and refusals pause the website's AI. Kept
 * though not translated, if its letters are right: a message with too few words to compare and fewer than
 * SENTENCE_LEAST of SENTENCE_WORDS; one that is mostly names, with as few; a part of the sentences left,
 * when it holds few of those words or the source is not Vietnamese. Refused though translated: a short mail that rightly keeps
 * SENTENCE_LEAST of those words, in two quoted buttons or in names that hold them; one that is mostly a list
 * in small letters both languages share. Pure functions; no state.
 */
final class MailAnswerLanguage
{
    /** The languages written with Han characters (and kana), by base code. */
    private const array HAN_LANGUAGES = ['ja', 'zh'];

    /** A Han character or a kana (a letter: PCRE counts some punctuation as Han too). */
    private const string HAN = '/(?=\p{L})['.ScriptSigns::HAN.'\p{sc:Hiragana}'.ScriptSigns::KATAKANA.'\x{30FC}]/u';

    private const string WORD = '/[\p{L}\p{M}]+/u';

    /** The least a text holds before its letters are judged. */
    private const int SCRIPT_WORDS = 3;

    private const int SCRIPT_LETTERS = 12;

    /** The least a text holds before its words are compared: words in small letters, or characters where words have no spaces. */
    private const int SAME_WORDS = 8;

    private const int SAME_CHARACTERS = 16;

    /** Percent of the source's words still there, in order, that make an answer the source again. */
    private const int SAME_PERCENT = 80;

    /** Percent of a text's words in small letters, under which it is mostly names (the mails in code have 78 or more, a street address about 50). */
    private const int SMALL_PERCENT = 60;

    /**
     * Words a Vietnamese sentence is made with and names seldom hold. Left out because names of companies
     * and products do: và, các, quý, cần, không («thép không gỉ»), cảm («cảm biến»), trong («sơn trong nhà»). The last
     * three are those of a formal mail, which may have no other after its greeting.
     */
    private const array SENTENCE_WORDS = [
        'chúng', 'tôi', 'bạn', 'đã', 'được', 'sẽ', 'đang', 'vừa', 'của', 'cho', 'với', 'là', 'này', 'để', 'khi',
        'nếu', 'hãy', 'xin', 'vui', 'lòng', 'ơn', 'những', 'mời', 'theo', 'giúp',
    ];

    /** The least of them that is more than one quoted button, and the percent of an answer's words they pass when about half of the mail was left. */
    private const int SENTENCE_LEAST = 4;

    private const int SENTENCE_PERCENT = 10;

    /**
     * @param  array<string, string>  $source  the texts sent, by field
     * @param  array<string, string>  $answer  their translations, by the same fields
     * @param  list<string>  $names  the website's names, its slogan and the parts of its address, in both languages
     */
    public static function untranslated(array $source, array $answer, string $from, string $to, array $names = []): bool
    {
        $whole = ['', ''];
        $main = ['', ''];
        $long = 0;
        foreach ($source as $field => $text) {
            $text = self::visible($text);
            $given = self::visible($answer[$field] ?? '');
            // the names still count here: a field that is only the website's name has its words
            if (preg_match('/\p{L}/u', $text) === 1 && preg_match('/\p{L}/u', $given) !== 1) {
                return true;
            }
            $text = self::without($names, $text);
            $given = self::without($names, $given);
            $whole = [$whole[0].$text."\n", $whole[1].$given."\n"];
            $long += self::compared($text, $from) === [] ? 0 : 1;
            if (mb_strlen($text) > mb_strlen($main[0])) {
                $main = [$text, $given];
            }
        }
        if (self::wrongLetters($whole[1], self::han($to))) {
            return true;
        }
        $alone = self::compared($main[0], $from) !== [];

        // the one text long enough speaks for the message: comparing the whole too would read it twice
        return ($alone && self::left($main[0], $main[1], $from, $to))
            || (! ($alone && $long === 1) && self::left($whole[0], $whole[1], $from, $to));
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

    /** Whether the answer still holds about half of its Vietnamese sentences, or says the source again. */
    private static function left(string $was, string $is, string $from, string $to): bool
    {
        if (TranslationRules::isVietnamese($from) && ! TranslationRules::isVietnamese($to)) {
            $sentence = self::sentenceWords($is);
            if ($sentence >= self::SENTENCE_LEAST && $sentence * 100 > self::SENTENCE_PERCENT * self::size($is)) {
                return true;
            }
            if ($sentence === 0 && self::sentenceWords($was) > 0) {
                return false;
            }
        }
        $source = self::compared($was, $from);

        return $source !== [] && self::says($source, self::han($from) ? self::pairs($is) : self::words($is));
    }

    /**
     * What of a source is looked for in its answer: its words in small letters, or its characters two by
     * two; nothing when the text is too short, or too much of it names, to tell.
     *
     * @return list<string>
     */
    private static function compared(string $text, string $language): array
    {
        if (self::han($language)) {
            $pairs = self::pairs($text);

            return count($pairs) >= self::SAME_CHARACTERS - 1 ? $pairs : [];
        }
        preg_match_all(self::WORD, $text, $words);
        $small = array_values(array_filter($words[0], static fn (string $word): bool => $word === mb_strtolower($word)));

        return count($small) >= self::SAME_WORDS && count($small) * 100 >= self::SMALL_PERCENT * count($words[0]) ? $small : [];
    }

    /** How many of a text's words are those of Vietnamese sentences, in any case. */
    private static function sentenceWords(string $text): int
    {
        return count(array_intersect(self::words($text), self::SENTENCE_WORDS));
    }

    /** A text's length in words; three Han characters or kana say about as much as two words. */
    private static function size(string $text): int
    {
        return count(self::words((string) preg_replace(self::HAN, ' ', $text))) + intdiv(2 * (int) preg_match_all(self::HAN, $text), 3);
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
        return (string) preg_replace('/https?:\/\/[!-~]+|[!-~]+@[!-~]+|(?<![\p{sc:Latin}\p{N}])(?:[a-z0-9-]+\.)+[a-z]{2,}(?:\/[!-~]*)?/u', ' ', $text);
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
            $text = (string) preg_replace('/(?<![\p{sc:Latin}\p{N}])'.implode('\s+', $parts).'(?![\p{sc:Latin}\p{N}])/iu', ' ', $text);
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
