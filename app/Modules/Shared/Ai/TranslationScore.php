<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai;

use App\Modules\Shared\Support\PlainText;

/**
 * How close a machine translation is to a reference, 0–100, for `ai:eval translate`: chrF (character
 * n-grams of 1 to 6, recall weighted twice as much as precision, white space ignored) over the text
 * without its markup, so it scores Japanese and Chinese, written without spaces, as fairly as English.
 * A translation that changed the markup of its source (a tag added, lost or reordered) or lost one of
 * its numbers scores 0: a page would break or say something else, however fluent the words.
 * Pure functions; no state.
 */
final class TranslationScore
{
    private const int MAX_N = 6;

    private const float BETA = 2.0;

    /** The score of $translation against $reference, given the $source it was made from. */
    public static function of(string $source, ?string $translation, string $reference): float
    {
        if ($translation === null || trim($translation) === '') {
            return 0.0;
        }
        if (self::tags($source) !== self::tags($translation) || ! self::numbersKept($source, $translation)) {
            return 0.0;
        }

        return round(self::chrf(self::plain($translation), self::plain($reference)) * 100, 1);
    }

    /** chrF of two plain texts, 0–1. */
    public static function chrf(string $hypothesis, string $reference): float
    {
        $hyp = self::chars($hypothesis);
        $ref = self::chars($reference);
        $precision = 0.0;
        $recall = 0.0;
        $orders = 0;
        for ($n = 1; $n <= self::MAX_N; $n++) {
            $h = self::grams($hyp, $n);
            $r = self::grams($ref, $n);
            $hTotal = array_sum($h);
            $rTotal = array_sum($r);
            if ($hTotal === 0 || $rTotal === 0) {
                continue;
            }
            $match = 0;
            foreach ($h as $gram => $count) {
                $match += min($count, $r[$gram] ?? 0);
            }
            $precision += $match / $hTotal;
            $recall += $match / $rTotal;
            $orders++;
        }
        if ($orders === 0) {
            return $hyp === $ref ? 1.0 : 0.0;
        }
        $precision /= $orders;
        $recall /= $orders;
        if ($precision + $recall <= 0.0) {
            return 0.0;
        }
        $b2 = self::BETA ** 2;

        return (1 + $b2) * $precision * $recall / ($b2 * $precision + $recall);
    }

    /** The text without markup or entities, white space dropped (chrF ignores it). */
    private static function plain(string $text): string
    {
        $text = html_entity_decode(PlainText::withoutTags(str_replace('<', ' <', $text)), ENT_QUOTES | ENT_HTML5);

        return (string) preg_replace('/\s+/u', '', mb_strtolower($text));
    }

    /** @return list<string> */
    private static function chars(string $text): array
    {
        return mb_str_split($text);
    }

    /**
     * @param  list<string>  $chars
     * @return array<string, int>
     */
    private static function grams(array $chars, int $n): array
    {
        $grams = [];
        for ($i = 0, $last = count($chars) - $n; $i <= $last; $i++) {
            $gram = implode('', array_slice($chars, $i, $n));
            $grams[$gram] = ($grams[$gram] ?? 0) + 1;
        }

        return $grams;
    }

    /** The tag names of a text, in order (`p`, `/p`, `strong`…). */
    private static function tags(string $text): string
    {
        preg_match_all('#<\s*(/?)\s*([a-z0-9]+)#i', $text, $m);

        return implode(' ', array_map(static fn (string $slash, string $name): string => $slash.strtolower($name), $m[1], $m[2]));
    }

    /** Whether every number of the source is still in the translation (decimal comma or point alike). */
    private static function numbersKept(string $source, string $translation): bool
    {
        $numbers = static function (string $text): array {
            preg_match_all('/\d+(?:[.,]\d+)*/u', PlainText::withoutTags($text), $m);

            return array_map(static fn (string $n): string => str_replace(',', '.', $n), $m[0]);
        };
        $kept = $numbers($translation);
        foreach ($numbers($source) as $number) {
            $at = array_search($number, $kept, true);
            if ($at === false) {
                return false;
            }
            unset($kept[$at]);
        }

        return true;
    }
}
