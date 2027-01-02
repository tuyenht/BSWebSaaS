<?php

declare(strict_types=1);

namespace App\Modules\Shared\Support;

/**
 * Typed text as it may be stored: without the control characters a person never means to type.
 * PostgreSQL refuses a NUL in text and JSON (the save would fail with a server error), and the other
 * control characters only ever arrive pasted or forged. The editors run every text field they save
 * through here before validating it, so the checks see what is stored.
 */
final class PlainText
{
    /**
     * A one-line field (a title, a link): control characters are removed, and line breaks and tabs
     * become one space. The ends are trimmed.
     */
    public static function line(string $value): string
    {
        $value = self::replace('/[^\P{Cc}\t\n\r\x{0B}\x{0C}\x{85}]+/u', '', $value);

        return trim(self::replace('/[\t\n\r\x{0B}\x{0C}\x{85}]+/u', ' ', $value));
    }

    /**
     * A short label (a card's badge, a byline): one line as line() makes it, every run of spaces
     * squeezed to one. Invisible format characters (a direction mark, a zero-width space) are removed
     * too, the joiners that hold emoji and some scripts together kept. Markup is not removed here
     * (removing it could cut real text such as "<50mm"): a caller refuses it with hasMarkup().
     */
    public static function label(string $value): string
    {
        $value = self::replace('/(?![\x{200C}\x{200D}])\p{Cf}/u', '', self::line($value));

        return trim(self::replace('/\s+/u', ' ', $value));
    }

    /**
     * A Google title or description as one line: invisible format characters (zero-width spaces,
     * right-to-left overrides) are removed, every run of line breaks, tabs, other control characters
     * and spaces becomes one space, and the ends are trimmed. Google shows these fields on one line,
     * and a stray control or direction character would land in the page's <head>.
     */
    public static function singleLine(string $value): string
    {
        // The joiners (U+200C, U+200D) stay: they hold emoji sequences and some scripts together.
        $value = preg_replace('/(?![\x{200C}\x{200D}])\p{Cf}/u', '', $value) ?? $value;

        return trim(preg_replace('/[\p{Cc}\p{Zl}\p{Zp}\s]+/u', ' ', $value) ?? $value);
    }

    /**
     * Whether the text shows anything: a letter, digit, mark or symbol. Spaces of every kind (a
     * no-break space included), line breaks and invisible format characters (a zero-width space) do
     * not count. trim() sees only ASCII spaces, so it would let a no-break space pass as text.
     */
    public static function hasVisible(string $value): bool
    {
        return preg_match('/[^\s\p{Z}\p{C}]/u', $value) === 1;
    }

    /** Whether formatted text shows a word once its tags are removed and its entities (`&#8203;`) read as characters. */
    public static function htmlHasVisible(string $html): bool
    {
        return self::hasVisible(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /** Whether the text holds an HTML tag or comment (`<b>`, `</i>`, `<!-- -->`); a bare `<` or `>` is not one. */
    public static function hasMarkup(string $value): bool
    {
        return preg_match('/<\/?[a-z!][^>]*>/i', $value) === 1;
    }

    /**
     * Text without its tags and comments. A `<` that opens no tag is text and stays, with what follows it:
     * one before a digit, a space or another sign («<5 mm», «<= 10»), and one with no `>` anywhere after it.
     * strip_tags() alone would drop everything from there to the next `>`, or to the end. Inside a comment, a
     * `<?` or a quote of a tag that is never closed, it is still part of that tag. A `<` kept before
     * a letter, `/`, `!` or `?` gets a space after it («a < b»), so the answer never holds a tag that the
     * text did not have.
     */
    public static function withoutTags(string $text): string
    {
        $text = str_replace("\x01", '', $text);   // stands for a kept sign while the tags are taken out
        $end = strrpos($text, '>');
        $head = $end === false ? '' : substr($text, 0, $end + 1);
        $tail = str_replace('<', "\x01", substr($text, strlen($head)));
        $plain = strip_tags((preg_replace('~<(?![a-z/!?])~i', "\x01", $head) ?? $head).$tail);

        return str_replace("\x01", '<', preg_replace('~\x01(?=[a-z/!?])~i', "\x01 ", $plain) ?? $plain);
    }

    /**
     * A multi-line field (an excerpt, block text): control characters are removed, except line breaks
     * (written as \n) and tabs. The ends are trimmed when $trim is true.
     */
    public static function lines(string $value, bool $trim = true): string
    {
        $value = self::replace('/[^\P{Cc}\t\n]+/u', '', self::replace('/\r\n?/u', "\n", $value));

        return $trim ? trim($value) : $value;
    }

    /**
     * Lines as somebody types or pastes them: every kind of line break is one "\n", and a tab, which comes along
     * with words copied from a table, a space. Nothing is removed.
     */
    public static function breaks(string $value): string
    {
        return str_replace(["\r\n", "\r", "\u{2028}", "\u{2029}", "\t"], ["\n", "\n", "\n", "\n", ' '], $value);
    }

    /**
     * Every string inside a nested array cleaned as multi-line text (keys and other values kept), for
     * structured content such as the page blocks. Text is not trimmed: spacing inside markup stays.
     *
     * @template T of array<array-key, mixed>
     *
     * @param  T  $values
     * @return T
     */
    public static function linesIn(array $values): array
    {
        array_walk_recursive($values, static function (mixed &$value): void {
            if (is_string($value)) {
                $value = self::lines($value, trim: false);
            }
        });

        return $values;
    }

    /** preg_replace that leaves text it cannot read as UTF-8 as it was, instead of emptying it. */
    private static function replace(string $pattern, string $replacement, string $value): string
    {
        return preg_replace($pattern, $replacement, $value) ?? $value;
    }
}
