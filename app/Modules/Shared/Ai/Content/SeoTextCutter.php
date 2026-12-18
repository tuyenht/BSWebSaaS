<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Content;

use App\Modules\Shared\Ai\TranslationContext;
use App\Modules\Shared\Ai\TranslationRole;
use IntlBreakIterator;
use Normalizer;

/**
 * Shortens a translated Google title or description that is still over its limit (TranslationRules
 * ranges, measured as TranslationLint measures them), with no AI call: a title first at its last
 * separator (" | ", " – ", " — ", " - ", ": ") when what stays reaches the shortest length; then at the
 * last sentence end (. ! ? … 。 ！ ？) when what stays reaches it; else at the last word boundary, without
 * the trailing commas, colons, dashes, spaces and linking words (TranslationRules::trailingWords) left
 * there; no ellipsis is added. In Chinese, Japanese and Korean, where words have no spaces, a cut at
 * punctuation that keeps less than the shortest length gives way to the last word end ICU finds within
 * the limit. A text with no word boundary within the limit at all (one long word) is cut at the last
 * whole character within it. The result is in
 * composed form (NFC) and trimmed; a text within its limit comes back as it was. Pure and stateless.
 */
final class SeoTextCutter
{
    /** Title separators, by preference: the part before the last one within the limit stays. */
    private const SEPARATORS = [' | ', ' – ', ' — ', ' - ', ': '];

    /** Characters a word-boundary cut must not end on. */
    private const TRAILING = '/[\s,;:、，；：\-–—|\/&+(\[{«“‘·]+$/u';

    /**
     * The answers with every Google title and description (by their roles in the context) within its
     * limit, and how many were shortened.
     *
     * @param  list<string|null>  $answers
     * @return array{answers: list<string|null>, cut: int}
     */
    public static function answers(array $answers, string $to, ?TranslationContext $context): array
    {
        $cut = 0;
        if ($context === null) {
            return ['answers' => $answers, 'cut' => 0];
        }
        foreach ($answers as $i => $answer) {
            $roles = $context->roles[$i] ?? [];
            if ($answer === null || $roles === []) {
                continue;
            }
            $fitted = $answer;
            if (in_array(TranslationRole::SeoTitle, $roles, true)) {
                $fitted = self::fit($fitted, TranslationRules::range(TranslationRules::TITLE_RANGE, $to), $to, true);
            }
            if (in_array(TranslationRole::SeoDescription, $roles, true)) {
                $fitted = self::fit($fitted, TranslationRules::range(TranslationRules::DESCRIPTION_RANGE, $to), $to, false);
            }
            if ($fitted !== $answer) {
                $answers[$i] = $fitted;
                $cut++;
            }
        }

        return ['answers' => $answers, 'cut' => $cut];
    }

    /**
     * The text within the longest length of $range, shortened as the class describes.
     *
     * @param  array{int, int}  $range  [shortest (a hint), longest (the limit)]
     */
    public static function fit(string $text, array $range, string $language, bool $title): string
    {
        [$min, $max] = $range;
        if (TranslationLint::length($text) <= $max) {
            return $text;
        }
        $text = trim(self::nfc($text));
        // one character past the limit shows whether the limit falls on a boundary
        $window = mb_substr($text, 0, $max + 1);

        if ($title) {
            $cut = self::atSeparator($text, $min, $max);
            if ($cut !== null) {
                return $cut;
            }
        }
        $cut = self::atSentenceEnd($window, $min, $max);
        if ($cut !== null) {
            return $cut;
        }
        $cut = self::atWord($window, $max, $language);
        if (TranslationRules::isCjk($language) && ($cut === null || mb_strlen($cut) < $min)) {
            $cut = self::atDictionaryWord($text, $max, $language) ?? $cut;
        }

        return $cut ?? self::atCharacter($text, $max);
    }

    /** The part before the last title separator within the limit, when it reaches the shortest length. */
    private static function atSeparator(string $text, int $min, int $max): ?string
    {
        $best = null;
        foreach (self::SEPARATORS as $separator) {
            $position = mb_strrpos(mb_substr($text, 0, $max + mb_strlen($separator)), $separator);
            if ($position === false || $position > $max) {
                continue;
            }
            $before = rtrim(mb_substr($text, 0, $position));
            if (mb_strlen($before) >= $min && ($best === null || mb_strlen($before) > mb_strlen($best))) {
                $best = $before;
            }
        }

        return $best;
    }

    /** The text up to its last sentence end within the limit, when it reaches the shortest length. */
    private static function atSentenceEnd(string $window, int $min, int $max): ?string
    {
        // a Latin full stop, ! ? or … ends a sentence only before a space (not 3.5 or a web address)
        if (preg_match_all('/[.!?…](?=\s)|[。！？]/u', $window, $matches, PREG_OFFSET_CAPTURE) === 0) {
            return null;
        }
        foreach (array_reverse($matches[0]) as [$mark, $offset]) {
            $end = mb_strlen(substr($window, 0, $offset)) + mb_strlen($mark);
            if ($end > $max) {
                continue;
            }
            $kept = rtrim(mb_substr($window, 0, $end));

            return mb_strlen($kept) >= $min ? $kept : null;
        }

        return null;
    }

    /** The whole words within the limit, without a trailing separator, punctuation or linking word; null when none. */
    private static function atWord(string $window, int $max, string $language): ?string
    {
        $boundary = '/[\s、，。！？・；：]/u';
        if (preg_match($boundary, mb_substr($window, $max, 1)) === 1) {
            $kept = mb_substr($window, 0, $max);
        } else {
            $head = mb_substr($window, 0, $max);
            if (preg_match_all($boundary, $head, $matches, PREG_OFFSET_CAPTURE) === 0) {
                return null;
            }
            $kept = substr($head, 0, $matches[0][count($matches[0]) - 1][1]);
        }

        $linking = TranslationRules::trailingWords($language);
        for ($guard = 0; $guard < 5; $guard++) {
            $kept = (string) preg_replace(self::TRAILING, '', $kept);
            $space = mb_strrpos($kept, ' ');
            if ($space === false || ! in_array(mb_strtolower(mb_substr($kept, $space + 1)), $linking, true)) {
                break;
            }
            $kept = mb_substr($kept, 0, $space);
        }

        return trim($kept) === '' ? null : $kept;
    }

    /** The text up to its last word end within the limit, by ICU's word boundaries (for scripts written without spaces). */
    private static function atDictionaryWord(string $text, int $max, string $language): ?string
    {
        $words = IntlBreakIterator::createWordInstance($language);
        if ($words === null) {
            return null;
        }
        $words->setText($text);
        // ICU reports boundaries as byte offsets into the UTF-8 text
        $limit = strlen(mb_substr($text, 0, $max));
        $end = $words->isBoundary($limit) ? $limit : $words->preceding($limit);
        if ($end <= 0) {
            return null;
        }
        $kept = (string) preg_replace(self::TRAILING, '', substr($text, 0, $end));

        return $kept === '' ? null : $kept;
    }

    /** The last whole characters (grapheme clusters) within the limit. */
    private static function atCharacter(string $text, int $max): string
    {
        preg_match_all('/\X/u', $text, $matches);
        $kept = '';
        $length = 0;
        foreach ($matches[0] as $character) {
            $length += mb_strlen($character);
            if ($length > $max) {
                break;
            }
            $kept .= $character;
        }

        return rtrim($kept);
    }

    private static function nfc(string $text): string
    {
        $normalised = Normalizer::normalize($text, Normalizer::FORM_C);

        return is_string($normalised) ? $normalised : $text;
    }
}
