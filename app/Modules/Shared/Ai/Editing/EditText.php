<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Editing;

use App\Modules\Shared\Ai\TranslatedMarkup;
use App\Modules\Shared\Support\PlainText;
use Normalizer;

/**
 * The text of a passage, which may hold inline tags: what a reader sees of it, whether that holds a word,
 * and whether an edited text still has the tags of its source. Pure and stateless.
 */
final class EditText
{
    /** Tags that stand inside a line: taken out, they part no words. */
    private const string INLINE = '~\A</?(?:a|abbr|b|cite|code|del|em|i|ins|mark|q|s|small|span|strong|sub|sup|u)(?![a-z0-9-])~i';

    private const string ENTITY = '/&(?:#\d{1,7}|#x[0-9a-f]{1,6}|[a-z][a-z0-9]{1,31});/i';

    /** A pair of tags with nothing between them: a link or an emphasis that lost its words. */
    private const string EMPTY_PAIR = '~<([a-z][a-z0-9-]*)(?:\s[^<>]*)?>(?:\s|&nbsp;)*</\1\s*>~iu';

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

    /** Whether a reader sees a letter or a digit in a text: a picture alone has none. */
    public static function hasWords(string $text): bool
    {
        return preg_match('/[\p{L}\p{N}]/u', mb_scrub(self::plain($text), 'UTF-8')) === 1;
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
     * exactly those tags in their order, left one without its words, or put the words of one link on another.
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

        return $has === $gives && preg_match_all(self::EMPTY_PAIR, $kept) <= preg_match_all(self::EMPTY_PAIR, $source) && self::linksKeepWords($source, $kept) ? $kept : null;
    }

    /** Whether every link of $text whose words are those of a link of $source leads where that one does. */
    private static function linksKeepWords(string $source, string $text): bool
    {
        $leads = [];
        foreach (self::links($source) as [$tag, $words]) {
            $leads[$words][] = $tag;
        }
        foreach (self::links($text) as [$tag, $words]) {
            if (isset($leads[$words]) && ! in_array($tag, $leads[$words], true)) {
                return false;
            }
        }

        return true;
    }

    /** @return list<array{string, string}> the opening tag of each link with words, and its words in small letters without their marks */
    private static function links(string $text): array
    {
        $links = [];
        $open = null;
        $inside = '';
        foreach (preg_split('/('.substr(TranslatedMarkup::TAG, 1, -2).')/i', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [] as $i => $part) {
            $name = $i % 2 === 1 ? (self::names($part)[0] ?? '') : '';
            if ($name === '<a') {
                [$open, $inside] = [$part, ''];
            } elseif ($name !== '</a') {
                $inside .= $part;
            } elseif ($open !== null) {
                $words = trim(mb_strtolower(preg_replace('/[^\p{L}\p{N}]+/u', ' ', self::plain($inside)) ?? $inside));
                if ($words !== '') {
                    $links[] = [$open, $words];
                }
                $open = null;
            }
        }

        return $links;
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
