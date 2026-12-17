<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Content;

use App\Modules\Shared\Ai\SeoPair;
use App\Modules\Shared\Ai\SeoSource;
use App\Modules\Shared\Support\PlainText;
use Normalizer;

/**
 * The deterministic check of a suggested Google title and description (no AI, no cost): both say
 * enough (TITLE_MIN, DESCRIPTION_MIN), neither is longer than its limit, the language is the one asked (as far as
 * TranslationLint::wrongLanguage can tell), and no number stands in them that the text sent does not
 * hold — a price, a year or a percentage the page never gave is a false claim about the customer.
 *
 * Numbers are compared as values: «1.500», «1,500» and «1 500» are one number, «1,5» is another; a
 * percentage needs the same percentage. Numbers written in words are not read. Pure and stateless.
 */
final class SeoPairLint
{
    /** Characters, spaces and punctuation included. */
    public const int TITLE_MAX = 60;

    public const int DESCRIPTION_MAX = 160;

    /**
     * The fewest characters of a title and of a description, and the fewest words of a title. Shorter is
     * no answer: it gets the repair call, then the suggestion fails (charged nothing, counted toward the
     * pause). A page's own text can tell the AI to answer one letter; accepted, that pair would cost a full
     * call yet charge a word or two and never count toward the pause. 20 characters hold a page's name and
     * the brand («Liên hệ | Cơ khí An Vinh» has 24); 70 is the least a translated description is given
     * (TranslationRules::DESCRIPTION_RANGE). Both sit well under what the prompt asks (30 and 110), so a
     * real answer for a page with little text still passes. Japanese, Chinese and Korean say as much in
     * about half the characters: their minimums are halved, as the prompt's ranges are
     * (TranslationRules::range). The title's words are counted in Vietnamese and English only, where a
     * title of fewer than three is a fragment; every other language is held to its characters alone
     * (German joins words into one, Korean names a service in two, Japanese and Chinese use no spaces).
     */
    public const int TITLE_MIN = 20;

    public const int DESCRIPTION_MIN = 70;

    public const int TITLE_MIN_WORDS = 3;

    /** The languages whose title is held to TITLE_MIN_WORDS as well. */
    private const array WORD_COUNTED_LANGUAGES = ['vi', 'en'];

    /**
     * What is wrong with the pair, in English for the repair call; empty: accepted.
     *
     * @return list<string>
     */
    public static function problems(SeoSource $source, SeoPair $pair, string $language): array
    {
        $problems = [];
        [$titleMin, $descriptionMin] = TranslationRules::range([self::TITLE_MIN, self::DESCRIPTION_MIN], $language);
        $fields = ['title' => [$pair->title, $titleMin, self::TITLE_MAX], 'description' => [$pair->description, $descriptionMin, self::DESCRIPTION_MAX]];
        foreach ($fields as $field => [$text, $min, $max]) {
            if (! PlainText::hasVisible($text)) {
                $problems[] = "The {$field} is empty.";
            } elseif (($length = mb_strlen($text)) > $max) {
                $problems[] = "The {$field} has {$length} characters, counting every letter, space and punctuation mark: write at most {$max}.";
            } elseif ($length < $min) {
                $problems[] = "The {$field} has {$length} characters, counting every letter, space and punctuation mark: write at least {$min}.";
            }
        }
        $counted = in_array(strtolower(explode('-', str_replace('_', '-', $language))[0]), self::WORD_COUNTED_LANGUAGES, true);
        if ($counted && PlainText::hasVisible($pair->title) && ($words = self::words($pair->title)) < self::TITLE_MIN_WORDS) {
            $problems[] = "The title has {$words} words: write at least ".self::TITLE_MIN_WORDS.'.';
        }
        if ($problems === [] && TranslationLint::wrongLanguage($source->text(), [$pair->title, $pair->description], $language, $source->brand)) {
            $problems[] = 'The answer is not in the language asked for.';
        }
        $added = self::addedNumbers($source->text(), $pair->title."\n".$pair->description);
        if ($added !== []) {
            $problems[] = 'These numbers are not in the text you were given, leave them out: '.implode(', ', $added).'.';
        }

        return $problems;
    }

    /** The parts between spaces that hold a letter or a digit. */
    private static function words(string $text): int
    {
        return count(preg_grep('/[\p{L}\p{N}]/u', preg_split('/[\s\x{00A0}\x{3000}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: []) ?: []);
    }

    /**
     * The numbers of $answer (as values) that $source does not hold.
     *
     * @return list<string>
     */
    private static function addedNumbers(string $source, string $answer): array
    {
        $known = [];
        // a run such as «10 500» may be one number or two: both readings of the source count
        foreach ([...self::numbers($source, spaced: true), ...self::numbers($source, spaced: false)] as $number) {
            $known[$number] = true;
            $known[rtrim($number, '%')] = true;
        }

        return array_values(array_unique(array_filter(self::numbers($answer, spaced: true), static fn (string $number): bool => ! isset($known[$number]))));
    }

    /** @return list<string> */
    private static function numbers(string $text, bool $spaced): array
    {
        $plain = Normalizer::normalize($text, Normalizer::FORM_KC);
        $group = $spaced ? '(?<![\d.,])\d{1,3}(?: \d{3})+(?![\d])|' : '';
        preg_match_all('/('.$group.'\d+(?:[.,]\d+)*)(\s?%)?/u', is_string($plain) ? $plain : $text, $found, PREG_SET_ORDER);

        return array_map(static fn (array $m): string => self::value($m[1]).(isset($m[2]) ? '%' : ''), $found);
    }

    /** A number as its value: thousands marks dropped, a decimal part kept after a point, no idle zeros. */
    private static function value(string $token): string
    {
        $whole = $token;
        $part = '';
        if (preg_match('/\A\d{1,3}([., ])\d{3}(?:\1\d{3})*\z/', $token) !== 1 && preg_match('/\A(.*)[.,](\d+)\z/', $token, $m) === 1) {
            $whole = $m[1];
            $part = rtrim($m[2], '0');
        }
        $whole = ltrim((string) preg_replace('/\D+/', '', $whole), '0');

        return ($whole === '' ? '0' : $whole).($part !== '' ? '.'.$part : '');
    }
}
