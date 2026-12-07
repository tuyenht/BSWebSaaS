<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Content;

use App\Modules\Shared\Ai\TranslationContext;
use App\Modules\Shared\Ai\TranslationRole;
use App\Modules\Shared\Support\Cast;
use Normalizer;

/**
 * The deterministic check of a translation (no AI, no cost): compares each answer with its source and
 * reports LintIssues. Block: an empty answer, source-language leftovers (two distinct Vietnamese function
 * words), figures of three or more digits that differ, placeholders the source lacks, an untranslated
 * sentence. Warn: other Vietnamese words left, small numbers that differ (weekday, month, hour), the Google
 * title / description length (hints only). Values of alt/title/aria-label attributes are not read. Rule data and limits: TranslationRules. Pure and stateless (safe under Octane).
 *
 * Leftover words: words carrying Vietnamese-specific letters, minus the website's brand words (source
 * and target brand from the context) and minus capitalized words inside a sentence (names of people
 * and places stay as they are). Tags, web addresses and e-mail addresses are not read as words.
 */
final class TranslationLint
{
    /**
     * @param  array<int, string>  $sources  the source texts, by position
     * @param  array<int, string|null>  $answers  the answers by the same positions (null: none)
     * @return list<LintIssue>
     */
    public static function check(array $sources, array $answers, string $from, string $to, ?TranslationContext $context = null): array
    {
        $issues = [];
        foreach ($sources as $i => $source) {
            $answer = $answers[$i] ?? null;
            if (trim($source) === '') {
                continue;
            }
            if ($answer === null || trim($answer) === '') {
                $issues[] = new LintIssue($i, 'empty_answer', LintSeverity::Block, 'The text has no translation.');

                continue;
            }
            foreach (self::blocks($i, $source, $answer, $from, $to, $context) as $issue) {
                $issues[] = $issue;
            }
            foreach (self::warnings($i, $answer, $from, $to, $context) as $issue) {
                $issues[] = $issue;
            }
        }

        return $issues;
    }

    /**
     * The positions with at least one Block issue, and how many each has.
     *
     * @param  list<LintIssue>  $issues
     * @return array<int, int>
     */
    public static function blockCounts(array $issues): array
    {
        $counts = [];
        foreach ($issues as $issue) {
            if ($issue->isBlock()) {
                $counts[$issue->index] = ($counts[$issue->index] ?? 0) + 1;
            }
        }

        return $counts;
    }

    /** @return list<LintIssue> */
    private static function blocks(int $i, string $source, string $answer, string $from, string $to, ?TranslationContext $context): array
    {
        $issues = [];
        $brandWords = self::brandWords($context);

        if ($from === 'vi' && $to !== 'vi') {
            $function = self::functionWords($answer, $to, $brandWords);
            if (count($function) >= TranslationRules::LEFTOVER_WORDS) {
                $issues[] = new LintIssue($i, 'source_language_left', LintSeverity::Block, 'Words of the source language remain: '.self::quote(implode(' ', $function)));
            }
        }

        [$missing, $extra] = self::numberDifference($source, $answer);
        if ($missing !== [] || $extra !== []) {
            $figure = array_filter([...$missing, ...$extra], static fn (string $n): bool => strlen($n) >= TranslationRules::FIGURE_DIGITS) !== [];
            $issues[] = new LintIssue($i, $figure ? 'numbers_differ' : 'small_numbers_differ', $figure ? LintSeverity::Block : LintSeverity::Warn, self::quote('missing: '.implode(' ', $missing).'; extra: '.implode(' ', $extra)));
        }

        $placeholder = self::newPlaceholder($source, $answer);
        if ($placeholder !== null) {
            $issues[] = new LintIssue($i, 'placeholder_left', LintSeverity::Block, 'A placeholder the source lacks: '.self::quote($placeholder));
        }

        // a title, excerpt or Google text left as it was is what a visitor sees first, so it is blocked at any
        // length («Giới thiệu» kept on an English page); elsewhere a sentence (it holds a function word) is
        // blocked and a bare name or label (a legal name kept in the body) is only a hint
        $headline = $context !== null && ($context->roles[$i] ?? []) !== [];
        if ($answer === $source && ($headline || self::wordCount($source) >= TranslationRules::UNTRANSLATED_WORDS)
            && self::hasVietnamese($source, $from === 'vi' ? 'vi' : $to) && ! self::isBrand($source, $context)) {
            $sentence = $headline || $from !== 'vi' || self::functionWords($source, 'en', []) !== [];
            $issues[] = new LintIssue($i, 'untranslated', $sentence ? LintSeverity::Block : LintSeverity::Warn, 'The answer is the source text unchanged.');
        }

        return $issues;
    }

    /** @return list<LintIssue> */
    private static function warnings(int $i, string $answer, string $from, string $to, ?TranslationContext $context): array
    {
        $issues = [];
        if ($from === 'vi' && $to !== 'vi') {
            $brandWords = self::brandWords($context);
            $left = self::leftovers($answer, $to, $brandWords);
            if ($left !== [] && count(self::functionWords($answer, $to, $brandWords)) < TranslationRules::LEFTOVER_WORDS) {
                $issues[] = new LintIssue($i, 'source_language_words', LintSeverity::Warn, 'Words with Vietnamese letters remain (names and kept terms are fine): '.self::quote(implode(' ', $left)));
            }
        }
        if ($context === null) {
            return $issues;
        }
        $roles = $context->roles[$i] ?? [];
        $length = mb_strlen(trim(self::plain($answer)));
        foreach ([[TranslationRole::SeoTitle, 'seo_title_length', TranslationRules::TITLE_RANGE], [TranslationRole::SeoDescription, 'seo_description_length', TranslationRules::DESCRIPTION_RANGE]] as [$role, $code, $base]) {
            if (! in_array($role, $roles, true)) {
                continue;
            }
            [$min, $max] = TranslationRules::range($base, $to);
            if ($length < $min || $length > $max) {
                $issues[] = new LintIssue($i, $code, LintSeverity::Warn, "Length {$length} is outside {$min}–{$max} characters.");
            }
        }

        return $issues;
    }

    /**
     * Leftover Vietnamese words of an answer, in order.
     *
     * @param  array<string, true>  $brandWords
     * @return list<string>
     */
    private static function leftovers(string $answer, string $to, array $brandWords): array
    {
        $text = self::plain($answer);
        $strong = '/'.TranslationRules::STRONG_LETTERS.'/u';
        $shared = '/'.TranslationRules::SHARED_LETTERS.'/u';
        $useShared = ! TranslationRules::sharesLetters($to);
        $found = [];
        foreach (preg_split('/(?<=[.!?:;])\s+|\n+/u', $text) ?: [] as $sentence) {
            preg_match_all('/[\p{L}\p{M}]+/u', $sentence, $words);
            foreach ($words[0] as $position => $word) {
                $lower = mb_strtolower($word);
                if (isset($brandWords[$lower])) {
                    continue;
                }
                // a capitalized word inside a sentence is a name (person, place): kept as it is
                if ($position > 0 && $lower !== $word) {
                    continue;
                }
                if (preg_match($strong, $word) === 1 || ($useShared && preg_match($shared, $word) === 1)) {
                    $found[] = $word;
                }
            }
        }

        return $found;
    }

    /**
     * The distinct Vietnamese function words (TranslationRules::FUNCTION_WORDS) an answer still holds, as
     * whole words, brand words excluded. In a language that shares Vietnamese's tone-marked letters only the
     * function words with Vietnamese-only letters count.
     *
     * @param  array<string, true>  $brandWords
     * @return list<string>
     */
    private static function functionWords(string $answer, string $to, array $brandWords): array
    {
        $strong = '/'.TranslationRules::STRONG_LETTERS.'/u';
        $shares = TranslationRules::sharesLetters($to);
        $found = [];
        preg_match_all('/[\p{L}\p{M}]+/u', self::plain($answer), $words);
        foreach ($words[0] as $word) {
            $lower = mb_strtolower($word);
            if (isset($brandWords[$lower]) || ! in_array($lower, TranslationRules::FUNCTION_WORDS, true)) {
                continue;
            }
            if ($shares && preg_match($strong, $lower) !== 1) {
                continue;
            }
            $found[$lower] = $lower;
        }

        return array_values($found);
    }

    /** @return array<string, true> */
    private static function brandWords(?TranslationContext $context): array
    {
        $words = [];
        if ($context === null) {
            return $words;
        }
        foreach ([$context->brand, $context->targetBrand] as $brand) {
            if ($brand === null) {
                continue;
            }
            preg_match_all('/[\p{L}\p{M}]+/u', self::nfc($brand), $m);
            foreach ($m[0] as $word) {
                $words[mb_strtolower($word)] = true;
            }
        }

        return $words;
    }

    private static function isBrand(string $source, ?TranslationContext $context): bool
    {
        if ($context === null) {
            return false;
        }
        foreach ([$context->brand, $context->targetBrand] as $brand) {
            if ($brand !== null && mb_strtolower(trim(self::nfc($brand))) === mb_strtolower(trim(self::nfc($source)))) {
                return true;
            }
        }

        return false;
    }

    private static function hasVietnamese(string $text, string $language): bool
    {
        $text = self::nfc(self::plain($text));
        if (preg_match('/'.TranslationRules::STRONG_LETTERS.'/u', $text) === 1) {
            return true;
        }

        return $language === 'vi' && preg_match('/'.TranslationRules::SHARED_LETTERS.'/u', $text) === 1;
    }

    private static function wordCount(string $text): int
    {
        return preg_match_all('/[\p{L}\p{N}]+/u', self::plain($text)) ?: 0;
    }

    /**
     * Numbers of the source the answer lacks and numbers the answer adds (multiset difference, numbers
     * normalised). A date-shaped token is not compared; the numbers of the source's dates are tolerated in
     * the answer, which may write the date in words («December 7, 2026»), and an added «1» is tolerated
     * (Japanese counters: 製品1個).
     *
     * @return array{list<string>, list<string>}
     */
    private static function numberDifference(string $source, string $answer): array
    {
        $tolerated = [];
        $sourceNumbers = self::numbers(self::stripDates(self::plain($source), $tolerated));
        $ignore = [];
        $answerNumbers = self::numbers(self::stripDates(self::plain($answer), $ignore));
        $extra = $answerNumbers;
        $missing = [];
        foreach ($sourceNumbers as $n) {
            $at = array_search($n, $extra, true);
            if ($at === false) {
                $missing[] = $n;
            } else {
                unset($extra[$at]);
            }
        }
        // the answer may carry the date's own numbers in words
        foreach ($tolerated as $n) {
            $at = array_search($n, $extra, true);
            if ($at !== false) {
                unset($extra[$at]);
            }
        }

        // a lone «1» the answer adds is a counter or article («1個», «1 piece»), not a figure
        $extra = array_filter($extra, static fn (string $n): bool => $n !== '1');

        return [$missing, array_values($extra)];
    }

    /**
     * The text without date-shaped tokens; the normalised numbers of the removed dates go to $parts.
     *
     * @param  list<string>  $parts
     */
    private static function stripDates(string $text, array &$parts): string
    {
        $callback = static function (array $m) use (&$parts): string {
            preg_match_all('/\d+/', Cast::string($m[0]), $n);
            foreach ($n[0] as $number) {
                $parts[] = self::normalise($number);
            }

            return ' ';
        };

        $text = (string) preg_replace_callback('/(?<!\d)\d{4}-\d{1,2}-\d{1,2}(?!\d)/', $callback, $text);

        return (string) preg_replace_callback('/(?<!\d)\d{1,2}[\/-]\d{1,2}[\/-]\d{4}(?!\d)/', $callback, $text);
    }

    /** @return list<string> */
    private static function numbers(string $text): array
    {
        // «1 000 000» (a space between thousands) is one number
        preg_match_all('/(?<![\d.,])\d{1,3}(?:[ \x{00A0}\x{202F}]\d{3})+(?!\d)|\d+(?:[.,]\d+)*/u', $text, $m);
        $out = [];
        foreach ($m[0] as $token) {
            $out[] = self::normalise($token);
        }
        sort($out);

        return $out;
    }

    /** Digits only (thousands separators, decimal marks and spaces dropped), no leading zeros. */
    private static function normalise(string $token): string
    {
        $digits = (string) preg_replace('/\D+/u', '', $token);
        $trimmed = ltrim($digits, '0');

        return $trimmed === '' ? '0' : $trimmed;
    }

    /** A `[…]`, `{{` or `}}` the answer holds more often than the source does, or null. */
    private static function newPlaceholder(string $source, string $answer): ?string
    {
        preg_match_all('/\[[^\[\]]*\]/u', $source, $s);
        preg_match_all('/\[[^\[\]]*\]/u', $answer, $a);
        $have = array_count_values($s[0]);
        foreach ($a[0] as $token) {
            if (($have[$token] ?? 0) === 0) {
                return $token;
            }
            $have[$token]--;
        }
        foreach (['{{', '}}'] as $mark) {
            if (substr_count($answer, $mark) > substr_count($source, $mark)) {
                return $mark;
            }
        }

        return null;
    }

    /** The visible text: tags, web addresses and e-mail addresses removed, in composed form. */
    private static function plain(string $text): string
    {
        $text = (string) preg_replace('/<[^>]*>/u', ' ', $text);
        $text = (string) preg_replace('/\b(?:https?:\/\/|www\.)\S+|\S+@\S+\.\S+/u', ' ', $text);

        return self::nfc($text);
    }

    private static function nfc(string $text): string
    {
        $normalised = Normalizer::normalize($text, Normalizer::FORM_C);

        return is_string($normalised) ? $normalised : $text;
    }

    /** At most DETAIL_CHARS characters of a token. */
    private static function quote(string $token): string
    {
        return '"'.mb_substr($token, 0, TranslationRules::DETAIL_CHARS).'"';
    }
}
