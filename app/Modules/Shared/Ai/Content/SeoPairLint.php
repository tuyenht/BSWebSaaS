<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Content;

use App\Modules\Shared\Ai\SeoPair;
use App\Modules\Shared\Ai\SeoSource;
use App\Modules\Shared\Support\PlainText;
use Normalizer;

/**
 * The deterministic check of a suggested Google title and description (no AI, no cost): both say
 * something, neither is longer than its limit, the language is the one asked (as far as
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
     * What is wrong with the pair, in English for the repair call; empty: accepted.
     *
     * @return list<string>
     */
    public static function problems(SeoSource $source, SeoPair $pair, string $language): array
    {
        $problems = [];
        foreach (['title' => [$pair->title, self::TITLE_MAX], 'description' => [$pair->description, self::DESCRIPTION_MAX]] as $field => [$text, $max]) {
            if (! PlainText::hasVisible($text)) {
                $problems[] = "The {$field} is empty.";
            } elseif (($length = mb_strlen($text)) > $max) {
                $problems[] = "The {$field} has {$length} characters, counting every letter, space and punctuation mark: write at most {$max}.";
            }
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
