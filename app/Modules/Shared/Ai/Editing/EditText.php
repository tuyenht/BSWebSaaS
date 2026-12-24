<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Editing;

use App\Modules\Shared\Ai\Content\PostText;
use App\Modules\Shared\Ai\TranslatedMarkup;
use App\Modules\Shared\Support\PlainText;
use Normalizer;

/**
 * The text of a passage, which may hold inline tags: what a reader sees of it, how many words that is, and
 * whether an edited text still has the tags of its source. Pure and stateless.
 */
final class EditText
{
    /** Tags that stand inside a line: taken out, they part no words. */
    private const string INLINE = '~\A</?(?:a|abbr|b|cite|code|del|em|i|ins|mark|q|s|small|span|strong|sub|sup|u)(?![a-z0-9-])~i';

    private const string ENTITY = '/&(?:#\d{1,7}|#x[0-9a-f]{1,6}|[a-z][a-z0-9]{1,31});/i';

    /** A pair of tags with nothing between them: a link or an emphasis that lost its words. */
    private const string EMPTY_PAIR = '~<([a-z][a-z0-9-]*)(?:\s[^<>]*)?>(?:\s|&nbsp;)*</\1\s*>~iu';

    /** Letters of a script without spaces that count as one word, as the AI word book has it. */
    private const string ABUGIDA = '/[\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}\p{Tibetan}\p{Javanese}\p{Balinese}\p{Tai_Viet}\p{Tai_Tham}]{1,4}/u';

    /** Whether a text is formatted text: it holds a tag or an entity. */
    public static function isFormatted(string $text): bool
    {
        return self::tags($text) !== [] || preg_match(self::ENTITY, $text) === 1;
    }

    /** What a reader sees of a text: no tags, and the entities of a formatted text as the characters they are. */
    public static function plain(string $text): string
    {
        if (! self::isFormatted($text)) {
            return $text;
        }
        $bare = preg_replace_callback(TranslatedMarkup::TAG, static fn (array $tag): string => preg_match(self::INLINE, $tag[0]) === 1 ? '' : "\n", $text) ?? $text;

        return html_entity_decode($bare, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /** The words of a text as a reader sees it, counted as the AI word book counts them. */
    public static function words(string $text): int
    {
        return PostText::words(preg_replace(self::ABUGIDA, ' $0 ', mb_scrub(self::plain($text), 'UTF-8')) ?? $text);
    }

    /**
     * A text without control and invisible characters, its letters composed and its spaces single. Line breaks
     * stay when $lines is true, else they are spaces.
     */
    public static function tidy(string $text, bool $lines): string
    {
        $text = PlainText::lines(mb_scrub($text, 'UTF-8'));
        $text = preg_replace('/(?![\x{200C}\x{200D}])\p{Cf}/u', '', $text) ?? $text;
        $text = trim(preg_replace($lines ? '/[ \t]+/' : '/[ \t\n]+/', ' ', $text) ?? $text);
        $composed = Normalizer::normalize($text, Normalizer::FORM_C);

        return is_string($composed) ? $composed : $text;
    }

    /**
     * $answer with the tags of $source, each with the attributes it has there; null when it does not hold
     * exactly those tags in their order, or left one without its words.
     */
    public static function keepTags(string $source, string $answer): ?string
    {
        if (self::names($source) !== self::names($answer)) {
            return null;
        }
        $kept = TranslatedMarkup::keep($source, $answer);
        $has = self::tags($source);
        $gives = self::tags($kept);
        // keep() lets an answer write a description or title anew: an edit may not
        sort($has);
        sort($gives);

        return $has === $gives && preg_match_all(self::EMPTY_PAIR, $kept) <= preg_match_all(self::EMPTY_PAIR, $source) ? $kept : null;
    }

    /** @return list<string> */
    private static function tags(string $text): array
    {
        preg_match_all(TranslatedMarkup::TAG, $text, $tags);

        return $tags[0];
    }

    /** @return list<string> the tags without their attributes, in order */
    private static function names(string $text): array
    {
        return array_map(static fn (string $tag): string => strtolower((string) preg_replace('~\A(</?[a-z][a-z0-9-]*).*\z~is', '$1', $tag)), self::tags($text));
    }
}
