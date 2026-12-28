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
     * exactly those tags in their order, left one without its words, or changed where a link leads.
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

    /**
     * Whether the links of $text lead where those of $source do. A link with the words or the picture of one of
     * the source leads where that one does. The others, whose words are new, are told by their order alone: they
     * stand in the order of the links of the source that no words or picture told. Links that share one picture
     * are not told apart by it: with new words, one may stand for the other.
     */
    private static function linksKeepWords(string $source, string $text): bool
    {
        $has = self::links($source);
        $leads = [];
        foreach ($has as [$tag, $marks]) {
            foreach ($marks as $mark) {
                $leads[$mark][] = $tag;
            }
        }
        $left = array_column($has, 0);
        $new = [];
        foreach (self::links($text) as [$tag, $marks]) {
            $known = array_filter($marks, static fn (string $mark): bool => isset($leads[$mark]));
            foreach ($known as $mark) {
                if (! in_array($tag, $leads[$mark], true)) {
                    return false;
                }
            }
            if ($known === []) {
                $new[] = $tag;
            } elseif (($place = array_search($tag, $left, true)) !== false) {
                unset($left[$place]);
            }
        }

        return $new === array_values($left);
    }

    /**
     * The opening tag of each link and what it is told by: its words in small letters without their marks, and
     * the tags of its pictures (address and description, which an edit may not change).
     *
     * @return list<array{string, list<string>}>
     */
    private static function links(string $text): array
    {
        $links = [];
        $open = null;
        $inside = '';
        $pictures = [];
        foreach (preg_split('/('.substr(TranslatedMarkup::TAG, 1, -2).')/i', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [] as $i => $part) {
            $name = $i % 2 === 1 ? (self::names($part)[0] ?? '') : '';
            if ($name === '<a') {
                [$open, $inside, $pictures] = [$part, '', []];
            } elseif ($name !== '</a') {
                $inside .= $part;
                if ($name === '<img') {
                    $pictures[] = $part;
                }
            } elseif ($open !== null) {
                $words = trim(mb_strtolower(preg_replace('/[^\p{L}\p{N}]+/u', ' ', self::plain($inside)) ?? $inside));
                $links[] = [$open, $words === '' ? $pictures : [$words, ...$pictures]];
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
