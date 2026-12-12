<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Content;

use App\Modules\Shared\Ai\TranslationContext;
use App\Modules\Shared\Ai\TranslationRole;
use App\Modules\Shared\Support\Cast;
use Normalizer;

/**
 * The deterministic check of a translation (no AI, no cost): compares each answer with its source and
 * reports LintIssues. Block: an empty answer, source-language leftovers (three or more lower-case Vietnamese
 * words, in ja/zh/ko, else at least a fifth of the answer), any other Vietnamese letter in a text whose
 * language is not Vietnamese, times, figures of three or more digits, percentages or substituted small numbers
 * that differ, placeholders the source lacks, an untranslated headline or sentence, a Google title or
 * description longer than its limit, and a Google title holding a brand the website has no name for in that
 * language. Warn: small numbers only lost or only added (weekday, month, ordinal), a Google title / description
 * shorter than its hint, and leftover-looking words that block nothing. Values of alt/title/aria-label
 * attributes are not read. Rule data and limits: TranslationRules. Pure and stateless (safe under Octane).
 *
 * Leftover words: lower-case words carrying Vietnamese-specific letters, minus the website's brand words
 * (source and target brand from the context); capitalized words are names of people and places and stay. Tags, web addresses and e-mail addresses are not read as words.
 *
 * Vietnamese letters (TranslationRules::vietnameseLetters() lists them, per target language): in a text
 * whose language is not Vietnamese they block wherever they stand, names and addresses included, so the
 * one repair call writes them in the target language or without diacritics. Only the brand is spared: the
 * target-language brand anywhere, the source brand everywhere but the Google title and description (where
 * the prompt tells the AI to leave a brand with no name of its own in that language out).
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
            $blocks = self::blocks($i, $source, $answer, $from, $to, $context);
            foreach ($blocks as $issue) {
                $issues[] = $issue;
            }
            foreach (self::warnings($i, $answer, $from, $to, $context, $blocks) as $issue) {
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

        $roles = $context?->roles[$i] ?? [];
        $seo = in_array(TranslationRole::SeoTitle, $roles, true) || in_array(TranslationRole::SeoDescription, $roles, true);

        $leftover = false;
        if ($from === 'vi' && $to !== 'vi') {
            $left = self::lowerLeftovers($answer, $to, $brandWords);
            if (self::leftoverBlocks($answer, $left, $to)) {
                $leftover = true;
                $issues[] = new LintIssue($i, 'source_language_left', LintSeverity::Block, 'Words of the source language remain: '.self::quote(implode(' ', $left)));
            }
        }
        if (! $leftover && ! TranslationRules::isVietnamese($to)) {
            $letters = self::vietnameseWords($source, $answer, $to, $context, $seo);
            if ($letters !== []) {
                $issues[] = new LintIssue($i, 'vietnamese_letters', LintSeverity::Block, 'Vietnamese letters remain: '.self::quote(implode(' ', $letters)).'. Translate these words, or write a name without its diacritics.');
            }
        }

        foreach ([[TranslationRole::SeoTitle, 'seo_title_too_long', 'Google title', TranslationRules::TITLE_RANGE], [TranslationRole::SeoDescription, 'seo_description_too_long', 'Google description', TranslationRules::DESCRIPTION_RANGE]] as [$role, $code, $what, $base]) {
            $max = TranslationRules::range($base, $to)[1];
            $length = self::length($answer);
            if (in_array($role, $roles, true) && $length > $max) {
                $issues[] = new LintIssue($i, $code, LintSeverity::Block, "The {$what} has {$length} characters, counting every letter, space and punctuation mark: write at most {$max}.");
            }
        }

        $brand = self::brandWithoutOwnName($context, $to);
        if ($brand !== null && in_array(TranslationRole::SeoTitle, $roles, true) && mb_stripos(self::nfc($answer), $brand) !== false) {
            $issues[] = new LintIssue($i, 'brand_in_seo_title', LintSeverity::Block, 'The website has no name for its brand in this language: leave '.self::quote($brand).' out of the Google title.');
        }

        foreach (self::numberIssues($i, $source, $answer) as $issue) {
            $issues[] = $issue;
        }

        $placeholder = self::newPlaceholder($source, $answer);
        if ($placeholder !== null) {
            $issues[] = new LintIssue($i, 'placeholder_left', LintSeverity::Block, 'A placeholder the source lacks: '.self::quote($placeholder));
        }

        // a title, excerpt or Google text left as it was is what a visitor sees first, so it is blocked at any
        // length («Giới thiệu» kept on an English page) unless it is a proper name (every word capitalized);
        // elsewhere a sentence (enough leftover words) is blocked and a bare name or label is only a hint
        $headline = $context !== null && ($context->roles[$i] ?? []) !== [];
        if ($answer === $source && ($headline || self::wordCount($source) >= TranslationRules::UNTRANSLATED_WORDS)
            && self::hasVietnamese($source, $from === 'vi' ? 'vi' : $to) && ! self::isBrand($source, $context)) {
            $sentence = ! self::allCapitalized($source) && ($headline || $from !== 'vi' || self::leftoverBlocks($source, self::lowerLeftovers($source, 'en', $brandWords), 'en'));
            $issues[] = new LintIssue($i, 'untranslated', $sentence ? LintSeverity::Block : LintSeverity::Warn, 'The answer is the source text unchanged.');
        }

        return $issues;
    }

    /**
     * @param  list<LintIssue>  $blocks  the Block issues of the same text
     * @return list<LintIssue>
     */
    private static function warnings(int $i, string $answer, string $from, string $to, ?TranslationContext $context, array $blocks): array
    {
        $issues = [];
        $lettersBlocked = array_filter($blocks, static fn (LintIssue $issue): bool => in_array($issue->code, ['source_language_left', 'vietnamese_letters'], true)) !== [];
        if ($from === 'vi' && $to !== 'vi' && ! $lettersBlocked) {
            $left = self::leftovers($answer, $to, self::brandWords($context));
            if ($left !== []) {
                $issues[] = new LintIssue($i, 'source_language_words', LintSeverity::Warn, 'Words with Vietnamese letters remain (names and kept terms are fine): '.self::quote(implode(' ', $left)));
            }
        }
        if ($context === null) {
            return $issues;
        }
        $roles = $context->roles[$i] ?? [];
        $length = self::length($answer);
        foreach ([[TranslationRole::SeoTitle, 'seo_title_length', TranslationRules::TITLE_RANGE], [TranslationRole::SeoDescription, 'seo_description_length', TranslationRules::DESCRIPTION_RANGE]] as [$role, $code, $base]) {
            [$min, $max] = TranslationRules::range($base, $to);
            if (in_array($role, $roles, true) && $length < $min) {
                $issues[] = new LintIssue($i, $code, LintSeverity::Warn, "Length {$length} is under {$min}–{$max} characters.");
            }
        }

        return $issues;
    }

    /** A Google title's or description's length: every character, spaces and punctuation included, in composed form. */
    private static function length(string $answer): int
    {
        return mb_strlen(trim(self::nfc($answer)));
    }

    /**
     * The words of an answer that hold a Vietnamese letter the target language must not hold
     * (TranslationRules::vietnameseLetters(): the `shared` tier only in a word the source holds too), in
     * order, after taking out the target-language brand and, outside a Google title and description
     * ($seo), the source brand.
     *
     * @return list<string>
     */
    private static function vietnameseWords(string $source, string $answer, string $to, ?TranslationContext $context, bool $seo): array
    {
        $letters = TranslationRules::vietnameseLetters($to);
        $text = self::plain($answer);
        foreach ([$seo ? null : $context?->brand, $context?->targetBrand] as $brand) {
            if ($brand !== null && trim($brand) !== '') {
                $text = (string) preg_replace('/'.preg_quote(trim(self::nfc($brand)), '/').'/iu', ' ', $text);
            }
        }
        $sourceWords = [];
        if ($letters['shared'] !== null) {
            preg_match_all('/[\p{L}\p{M}]+/u', mb_strtolower(self::plain($source)), $m);
            $sourceWords = array_fill_keys($m[0], true);
        }
        preg_match_all('/[\p{L}\p{M}]+/u', $text, $words);
        $found = [];
        foreach ($words[0] as $word) {
            if (preg_match('/'.$letters['only'].'/u', $word) === 1
                || ($letters['shared'] !== null && isset($sourceWords[mb_strtolower($word)]) && preg_match('/'.$letters['shared'].'/u', $word) === 1)) {
                $found[] = $word;
            }
        }

        return $found;
    }

    /**
     * The source brand, when the target language is not Vietnamese, the website has no name of its own
     * for it in that language and the brand holds a letter that language must not hold; else null.
     */
    private static function brandWithoutOwnName(?TranslationContext $context, string $to): ?string
    {
        $brand = trim(self::nfc((string) $context?->brand));
        if ($brand === '' || trim((string) $context?->targetBrand) !== '' || TranslationRules::isVietnamese($to)) {
            return null;
        }

        return self::hasLettersFor($brand, $to) ? $brand : null;
    }

    /** Whether a name holds a Vietnamese letter of either tier the language must not hold. */
    public static function hasLettersFor(string $name, string $to): bool
    {
        $letters = TranslationRules::vietnameseLetters($to);
        $name = self::nfc($name);

        return preg_match('/'.$letters['only'].'/u', $name) === 1 || ($letters['shared'] !== null && preg_match('/'.$letters['shared'].'/u', $name) === 1);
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
     * The words of an answer that start with a lower-case letter and carry a Vietnamese letter (not a brand
     * word) and is not part of a name. In a language that shares Vietnamese's tone-marked letters only the Vietnamese-only letters count.
     *
     * @param  array<string, true>  $brandWords
     * @return list<string>
     */
    private static function lowerLeftovers(string $answer, string $to, array $brandWords): array
    {
        $letters = '/'.(TranslationRules::sharesLetters($to) ? TranslationRules::STRONG_LETTERS : '(?:'.TranslationRules::STRONG_LETTERS.'|'.TranslationRules::SHARED_LETTERS.')').'/u';
        $found = [];
        foreach (preg_split('/(?<=[.!?:;])\s+|\n+/u', self::plain($answer)) ?: [] as $sentence) {
            preg_match_all('/[\p{L}\p{M}]+/u', $sentence, $words);
            foreach ($words[0] as $position => $word) {
                $lower = mb_strtolower($word);
                if ($lower !== $word || isset($brandWords[$lower]) || preg_match($letters, $word) !== 1) {
                    continue;
                }
                // a lower-case word right after a capitalized one inside a sentence is part of a name («Thương mại», «Dịch vụ»)
                $before = $words[0][$position - 1] ?? '';
                if ($position > 1 && $before !== '' && mb_strtolower($before) !== $before) {
                    continue;
                }
                $found[] = $word;
            }
        }

        return $found;
    }

    /**
     * Whether that many leftover words block: at least LEFTOVER_WORDS, and in a language other than ja/zh/ko
     * also LEFTOVER_RATIO of all the answer's words.
     *
     * @param  list<string>  $left
     */
    private static function leftoverBlocks(string $answer, array $left, string $to): bool
    {
        if (count($left) < TranslationRules::LEFTOVER_WORDS) {
            return false;
        }

        return TranslationRules::isCjk($to) || count($left) >= TranslationRules::LEFTOVER_RATIO * (preg_match_all('/[\p{L}\p{M}]+/u', self::plain($answer)) ?: 1);
    }

    /** Whether every word with letters starts with a capital (a proper name such as «Nguyễn Văn An»). */
    private static function allCapitalized(string $text): bool
    {
        preg_match_all('/[\p{L}\p{M}]+/u', self::plain($text), $words);
        foreach ($words[0] as $word) {
            if (mb_strtolower(mb_substr($word, 0, 1)) === mb_substr($word, 0, 1)) {
                return false;
            }
        }

        return $words[0] !== [];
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
     * Time, figure, percentage and small-number issues. Times (8h00, 17h30, 08:00, 5:30 PM, 5 PM) are
     * normalised to 24-hour HH:MM and compared on their own: any difference blocks. Of the other numbers
     * (multiset difference, numbers normalised): a differing figure of FIGURE_DIGITS digits or more, a
     * differing percentage, or a small number both lost and added (a substitution) blocks; small numbers only
     * lost (a weekday, month or ordinal written in words) or only added warn. A date-shaped token is not
     * compared (the answer may write it in words) and a lone added «1» is a counter or article (製品1個).
     *
     * @return list<LintIssue>
     */
    private static function numberIssues(int $i, string $source, string $answer): array
    {
        [$sourceTimes, $sourceText] = self::times(self::plain($source));
        [$answerTimes, $answerText] = self::times(self::plain($answer));
        $issues = [];
        if ($sourceTimes !== $answerTimes) {
            $issues[] = new LintIssue($i, 'times_differ', LintSeverity::Block, self::quote('source: '.implode(' ', $sourceTimes).'; answer: '.implode(' ', $answerTimes)));
        }

        $tolerated = [];
        $ignore = [];
        $sourceNumbers = self::numbers(self::stripDates($sourceText, $tolerated));
        $answerNumbers = self::numbers(self::stripDates($answerText, $ignore));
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
        $extra = array_values(array_filter($extra, static fn (string $n): bool => $n !== '1'));
        if ($missing === [] && $extra === []) {
            return $issues;
        }

        $figure = array_filter([...$missing, ...$extra], static fn (string $n): bool => strlen($n) >= TranslationRules::FIGURE_DIGITS) !== [];
        $percent = array_intersect($missing, self::percentages($sourceText)) !== [] || array_intersect($extra, self::percentages($answerText)) !== [];
        $block = $figure || $percent || ($missing !== [] && $extra !== []);
        $issues[] = new LintIssue($i, $block ? 'numbers_differ' : 'small_numbers_differ', $block ? LintSeverity::Block : LintSeverity::Warn, self::quote('missing: '.implode(' ', $missing).'; extra: '.implode(' ', $extra)));

        return $issues;
    }

    /**
     * The normalised numbers written directly before a percent sign.
     *
     * @return list<string>
     */
    private static function percentages(string $text): array
    {
        preg_match_all('/(\d+(?:[.,]\d+)*)\s?%/u', $text, $m);

        return array_map(self::normalise(...), $m[1]);
    }

    /**
     * The times of a text as sorted 24-hour «HH:MM» tokens, and the text without them. Forms: 8h, 8h00, 17h30
     * («chiều» / «tối» after an hour below 12 add 12), 08:00, 5:30 PM, 5 PM.
     *
     * @return array{list<string>, string}
     */
    private static function times(string $text): array
    {
        $found = [];
        $clock = static function (int $hour, int $minute, ?string $meridiem = null) use (&$found): ?string {
            if ($meridiem !== null) {
                $hour = $hour % 12 + ($meridiem === 'p' ? 12 : 0);
            }
            if ($hour > 23 || $minute > 59) {
                return null;
            }
            $found[] = sprintf('%02d:%02d', $hour, $minute);

            return ' ';
        };
        $text = (string) preg_replace_callback('/(?<![\p{L}\d.,:])(\d{1,2})h(\d{2})?(?![\p{L}\d])(\s*(?:chiều|tối))?/iu', static function (array $m) use ($clock): string {
            $hour = (int) $m[1];
            if (isset($m[3]) && $hour < 12) {
                $hour += 12;
            }

            return $clock($hour, (int) ($m[2] ?? 0)) ?? $m[0];
        }, $text);
        $text = (string) preg_replace_callback('/(?<![\p{L}\d.,:])(\d{1,2}):(\d{2})(?::\d{2})?(?!\d)(?:\s*([ap])\.?m\b\.?)?/iu', static fn (array $m): string => $clock((int) $m[1], (int) $m[2], isset($m[3]) ? strtolower($m[3]) : null) ?? $m[0], $text);
        $text = (string) preg_replace_callback('/(?<![\p{L}\d.,:])(\d{1,2})\s?([ap])\.?m\b\.?/iu', static fn (array $m): string => ((int) $m[1] >= 1 && (int) $m[1] <= 12 ? $clock((int) $m[1], 0, strtolower($m[2])) : null) ?? $m[0], $text);
        sort($found);

        return [$found, $text];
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
