<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Support;

use App\Modules\Cms\Validation\EntryContentRules;

/**
 * The excerpt of an old item as its draft gets it. WordPress makes one for a post that has none, from the first 55
 * words of its text, and marks the cut with «[…]»: that mark goes, and what is longer than the editor takes is
 * shortened at a word and ends in «…». Many themes mark the cut with a bare «…» instead, as a person may end a
 * sentence: such a one is shortened only when it is too long to keep. One that ends in no mark was written by a
 * person and stays as it is, too long or not. `isShortened`: words were lost here, beside those WordPress left out.
 */
final readonly class OldExcerpt
{
    private const string MARK = '/\[(?:…|\.\.\.|&hellip;)\]\s*+\z/u';

    private const string BARE_MARK = '/(?:…|\.{3})\s*+\z/u';

    /** Letters of a language that puts no space between its words: a text may be cut between any two of them. */
    private const string NO_SPACES = '\p{sc:Han}\p{sc:Hiragana}\p{sc:Katakana}\p{sc:Thai}\p{sc:Lao}\p{sc:Khmer}\p{sc:Myanmar}';

    private function __construct(public string $text, public bool $isShortened) {}

    public static function of(string $excerpt): self
    {
        $text = preg_replace(self::MARK, '', $excerpt) ?? $excerpt;
        if ($text === $excerpt && (mb_strlen($excerpt) <= EntryContentRules::EXCERPT_MAX || preg_match(self::BARE_MARK, $excerpt) !== 1)) {
            return new self($excerpt, false);
        }
        // far more than is kept of it: a text of any length is not looked through to its end
        $text = self::ended(mb_substr($text, 0, 4 * EntryContentRules::EXCERPT_MAX));
        if ($text === '' || mb_strlen($text) < EntryContentRules::EXCERPT_MAX) {
            return new self($text === '' ? '' : $text.'…', false);
        }
        // whole characters, a letter with its accents being one, with one place kept for the «…»
        $cut = (string) grapheme_extract($text, EntryContentRules::EXCERPT_MAX - 1, GRAPHEME_EXTR_MAXCHARS);
        $next = mb_substr($text, mb_strlen($cut), 1);
        if (preg_match('/[^\s'.self::NO_SPACES.']/u', $next) === 1) {
            // inside a word: back to where it begins, unless the text would lose half of itself (no word is so long)
            $whole = (string) preg_replace('/[^\s'.self::NO_SPACES.']++\z/u', '', $cut);
            $cut = mb_strlen($whole) * 2 < EntryContentRules::EXCERPT_MAX ? $cut : $whole;
        }

        return new self(self::ended($cut).'…', true);
    }

    /** Without the spaces and commas a cut leaves at the end. */
    private static function ended(string $text): string
    {
        return (string) preg_replace('/[\s.,;:…、。，．；：]++\z/u', '', $text);
    }
}
