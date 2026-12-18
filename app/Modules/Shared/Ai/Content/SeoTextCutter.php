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
 * the limit; a text with no space to cut at, in any language (Thai), is cut the same way. Of the cuts above
 * the first that keeps every figure the source text has wins, when one exists within the limit. A text with no word boundary within the limit at all (one long word) is cut at the last
 * whole character within it. The result is in
 * composed form (NFC) and trimmed; a text within its limit comes back as it was. Pure and stateless.
 */
final class SeoTextCutter
{
    /** Title separators: the longest part before any of them that fits the limit and reaches the shortest length stays. */
    private const SEPARATORS = [' | ', ' – ', ' — ', ' - ', ': '];

    /** Characters a word-boundary cut must not end on. */
    private const TRAILING = '/[\s,;:、，；：\-–—|\/&+(\[{«“‘·]+$/u';

    /**
     * The answers with every Google title and description (by their roles in the context) within its
     * limit, and how many were shortened.
     *
     * @param  list<string|null>  $answers
     * @param  array<int, string>  $sources  the source texts by position, so a cut can keep their figures
     * @return array{answers: list<string|null>, cut: int}
     */
    public static function answers(array $answers, string $to, ?TranslationContext $context, array $sources = []): array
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
            $source = $sources[$i] ?? null;
            // a text that is both keeps the stricter (title) limit: the title cut runs first
            if (in_array(TranslationRole::SeoTitle, $roles, true)) {
                $fitted = self::fit($fitted, TranslationRules::range(TranslationRules::TITLE_RANGE, $to), $to, true, $source);
            }
            if (in_array(TranslationRole::SeoDescription, $roles, true)) {
                $fitted = self::fit($fitted, TranslationRules::range(TranslationRules::DESCRIPTION_RANGE, $to), $to, false, $source);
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
    public static function fit(string $text, array $range, string $language, bool $title, ?string $source = null): string
    {
        [$min, $max] = $range;
        if (TranslationLint::length($text) <= $max) {
            return $text;
        }
        $text = trim(self::nfc($text));
        // one character past the limit shows whether the limit falls on a boundary
        $window = mb_substr($text, 0, $max + 1);
        $figures = $source === null ? [] : array_values(array_intersect(self::figures($text), self::figures($source)));

        $first = null;
        foreach (self::candidates($text, $window, $min, $max, $language, $title) as $cut) {
            $first ??= $cut;
            if (self::keeps($cut, $figures)) {
                return $cut;
            }
        }

        return $first ?? self::atCharacter($text, $max);
    }

    /**
     * The cuts in order of preference, each computed only when the ones before it were asked past.
     *
     * @return \Generator<int, string>
     */
    private static function candidates(string $text, string $window, int $min, int $max, string $language, bool $title): \Generator
    {
        if ($title && ($cut = self::atSeparator($text, $min, $max)) !== null) {
            yield $cut;
        }
        if (($cut = self::atSentenceEnd($window, $min, $max)) !== null) {
            yield $cut;
        }
        $word = self::atWord($window, $max, $language);
        if ($word !== null && ! (self::isUnspaced($language) && mb_strlen($word) < $min)) {
            yield $word;
        }
        // scripts written without spaces (and any text with no space to cut at): ICU's dictionary words
        if (($dictionary = self::atDictionaryWord($text, $max, $language)) !== null) {
            yield $dictionary;
        }
        if ($word !== null) {
            yield $word;
        }
        yield self::atCharacter($text, $max);
    }

    private static function isUnspaced(string $language): bool
    {
        return TranslationRules::isCjk($language) || in_array(TranslationRules::base($language), ['th', 'lo', 'km', 'my'], true);
    }

    /**
     * The figures (digits only, no leading zeros) a text holds, except a lone 1.
     *
     * @return list<string>
     */
    private static function figures(string $text): array
    {
        preg_match_all('/\d+(?:[.,]\d+)*/u', $text, $matches);
        $out = [];
        foreach ($matches[0] as $token) {
            $digits = ltrim((string) preg_replace('/\D+/u', '', $token), '0');
            if ($digits !== '' && $digits !== '1') {
                $out[$digits] = $digits;
            }
        }

        return array_values($out);
    }

    /** @param  list<string>  $figures */
    private static function keeps(string $cut, array $figures): bool
    {
        return array_diff($figures, self::figures($cut)) === [];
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
        // Title Case (every word of four letters or more capitalised): its linking words are capitalised too
        $titleCase = preg_match('/(?<![\p{L}\p{M}])\p{Ll}[\p{L}\p{M}]{3,}/u', $kept) !== 1 && preg_match('/\p{Lu}[\p{L}\p{M}]{3,}/u', $kept) === 1;
        for ($guard = 0; $guard < 5; $guard++) {
            $kept = (string) preg_replace(self::TRAILING, '', $kept);
            $space = mb_strrpos($kept, ' ');
            $last = mb_substr($kept, $space === false ? 0 : $space + 1);
            if ($space === false || ! in_array(mb_strtolower($last), $linking, true)) {
                break;
            }
            // a capitalised word is a linking word only in a Title Case text, and there not as an English
            // lone capital after a word that is not one itself: that names a variant («… with Plan A» and
            // «… With Plan A» keep their «A»; «… Team In The» and «… Team And A» lose theirs)
            $before = mb_substr($kept, 0, $space);
            $gap = mb_strrpos($before, ' ');
            $previous = $gap === false ? $before : mb_substr($before, $gap + 1);
            $variant = mb_strlen($last) === 1 && TranslationRules::base($language) === 'en' && ! in_array(mb_strtolower($previous), $linking, true);
            if ($last !== mb_strtolower($last) && (! $titleCase || $variant)) {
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
