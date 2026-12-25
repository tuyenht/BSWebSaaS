<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai;

/**
 * Keeps the markup of a translated formatted text as it was in its source: the AI is asked to
 * translate the text between tags and the values of the alt, title and aria-label attributes only,
 * and this puts every tag of the source back in the answer, taking from the answer's matching tag
 * only the values of those three attributes (an emptied one keeps the source's). So a link, a class
 * or a picture's address the AI changed comes back as it was, and a picture's description is in the
 * new language.
 *
 * Another language may put a sentence's links in another order, so among the tags of one kind each tag
 * of the answer takes the source tag it is (pairs()): the words of a link keep the address the AI gave
 * them, not the one that stood in that place in the source. An address the AI gave more often than the
 * source has it, or one the source does not have, is put right: no link of the source is lost.
 * One case cannot be told from the addresses: an answer that both moved two links and gave them one address
 * reads as one that moved none, so each gets the address of its place and the two are swapped.
 *
 * Applied only when the answer has the source's tags in the same order (same names, opening and
 * closing): otherwise the answer is returned as it is, for the caller's own checks (the sanitizer, the
 * evaluation's markup check). Pure functions; no state.
 */
final class TranslatedMarkup
{
    /** The attributes whose values are text a visitor reads or hears. */
    public const array TRANSLATED = ['alt', 'title', 'aria-label'];

    /**
     * A real tag: `<` then a name (a letter, then letters, digits or hyphens; `/` first for a closing
     * tag), then attributes whose quoted values may hold `<` or `>`. A `<` of plain text («<5A», «< 100k»)
     * is not one.
     */
    private const string TAG = '/<\/?[a-z][a-z0-9-]*(?:\s(?:[^<>"\']|"[^"]*"|\'[^\']*\')*)?\/?>/i';

    /** One attribute of a tag, its quoted value read whole (a quote holds no other attribute). */
    private const string ATTRIBUTE = '/([^\s=\/>"\']+)(?:(\s*=\s*)("[^"]*"|\'[^\']*\'|[^\s"\'=<>`]+))?/';

    public static function keep(string $source, string $answer): string
    {
        if (! str_contains($source, '<')) {
            return $answer;
        }
        preg_match_all(self::TAG, $source, $sourceTags);
        preg_match_all(self::TAG, $answer, $answerTags);
        $sourceTags = $sourceTags[0];
        $answerTags = $answerTags[0];
        if (count($sourceTags) !== count($answerTags)) {
            return $answer;
        }
        foreach ($sourceTags as $i => $tag) {
            if (self::name($tag) !== self::name($answerTags[$i])) {
                return $answer;
            }
        }

        $pairs = self::pairs($sourceTags, $answerTags);
        $i = 0;

        return (string) preg_replace_callback(self::TAG, static function () use (&$i, $pairs, $sourceTags, $answerTags): string {
            $merged = self::merge($sourceTags[$pairs[$i]], $answerTags[$i]);
            $i++;

            return $merged;
        }, $answer);
    }

    /**
     * Which source tag each tag of the answer is, both lists holding the same names in the same order.
     *
     * @param  list<string>  $sourceTags
     * @param  list<string>  $answerTags
     * @return array<int, int> place in the answer → place in the source
     */
    private static function pairs(array $sourceTags, array $answerTags): array
    {
        $kinds = [];
        foreach ($sourceTags as $i => $tag) {
            $kinds[self::name($tag)][] = $i;
        }
        $pairs = [];
        foreach ($kinds as $kind => $places) {
            $source = array_map(static fn (int $i): string => $sourceTags[$i], $places);
            $answer = array_map(static fn (int $i): string => $answerTags[$i], $places);
            foreach (self::among((string) $kind, $source, $answer) as $given => $own) {
                $pairs[$places[$given]] = $places[$own];
            }
        }

        return $pairs;
    }

    /**
     * pairs() for the tags of one kind, as many on both sides. When the answer holds the source's tags
     * in any order, each takes its own: the one with its attributes, else (an attribute changed) the one
     * with its address. Otherwise each link takes the first of these it can: the source's link in its place,
     * when the address is that one; another of the source's links with its address, not taken yet; the link
     * of its own place, whatever its address; then, in order, those no other took. The tags of any other
     * kind go by place.
     *
     * @param  list<string>  $source
     * @param  list<string>  $answer
     * @return array<int, int>
     */
    private static function among(string $kind, array $source, array $answer): array
    {
        $pairs = self::matched(array_map(self::identity(...), $source), array_map(self::identity(...), $answer));
        if (count($pairs) === count($answer)) {
            return $pairs;
        }
        $has = array_map(self::address(...), $source);
        $gives = array_map(self::address(...), $answer);
        $pairs = self::matched($has, $gives);
        if (count($pairs) === count($answer)) {
            return $pairs;
        }
        if ($kind !== 'a') {
            return array_keys($answer);
        }
        $pairs = [];
        foreach ($gives as $i => $address) {
            if ($address === $has[$i]) {
                $pairs[$i] = $i;
            }
        }
        $pairs += self::matched(array_diff_key($has, $pairs), array_diff_key($gives, $pairs));
        $left = array_diff(array_keys($source), $pairs);
        foreach (array_keys(array_diff_key($gives, $pairs)) as $i) {
            if (isset($left[$i])) {
                $pairs[$i] = $i;
                unset($left[$i]);
            }
        }
        foreach (array_keys(array_diff_key($gives, $pairs)) as $i) {
            $pairs[$i] = (int) array_shift($left);
        }

        return $pairs;
    }

    /**
     * The first place in $has, not taken yet, of each value of $gives; a value with none is left out.
     *
     * @param  array<int, string>  $has
     * @param  array<int, string>  $gives
     * @return array<int, int>
     */
    private static function matched(array $has, array $gives): array
    {
        $free = [];
        foreach ($has as $at => $value) {
            $free[$value][] = $at;
        }
        $pairs = [];
        foreach ($gives as $i => $value) {
            $at = isset($free[$value]) ? array_shift($free[$value]) : null;
            if ($at !== null) {
                $pairs[$i] = $at;
            }
        }

        return $pairs;
    }

    /** What tells a tag from the others of its kind: every attribute but the translated ones, in any order. */
    private static function identity(string $tag): string
    {
        $attributes = array_diff_key(self::attributes($tag), array_flip(self::TRANSLATED));
        ksort($attributes);

        return serialize($attributes);
    }

    /** Where a link, a picture or a frame points («» for a tag that points nowhere). */
    private static function address(string $tag): string
    {
        $attributes = self::attributes($tag);

        return $attributes['href'] ?? $attributes['data-media-id'] ?? $attributes['src'] ?? '';
    }

    /** `p`, `/p`, `img`: what a tag is, without its attributes. */
    private static function name(string $tag): string
    {
        preg_match('/^<(\/?)([a-z][a-z0-9-]*)/i', $tag, $m);

        return strtolower(($m[1] ?? '').($m[2] ?? ''));
    }

    /** The source's tag, with the answer's values of the translated attributes both carry. */
    private static function merge(string $source, string $answer): string
    {
        $values = self::values($answer);
        if ($values === [] || ! preg_match('/^(<[a-z][a-z0-9-]*)(.*)$/is', $source, $parts)) {
            return $source;
        }

        return $parts[1].preg_replace_callback(self::ATTRIBUTE, static function (array $m) use ($values): string {
            $value = $values[strtolower($m[1])] ?? null;
            if ($value === null || ($m[3] ?? '') === '') {
                return $m[0];
            }

            return $m[1].$m[2].'"'.str_replace('"', '&quot;', $value).'"';
        }, $parts[2]);
    }

    /**
     * The translated attributes' values of a tag, unquoted, by name.
     *
     * @return array<string, string>
     */
    private static function values(string $tag): array
    {
        // an emptied value keeps the source's
        return array_filter(
            array_intersect_key(self::raw($tag), array_flip(self::TRANSLATED)),
            static fn (string $value): bool => trim($value) !== '',
        );
    }

    /**
     * Every attribute's value as a browser reads it (`&amp;` is `&`), by name.
     *
     * @return array<string, string>
     */
    private static function attributes(string $tag): array
    {
        return array_map(static fn (string $value): string => trim(html_entity_decode($value, ENT_QUOTES | ENT_HTML5)), self::raw($tag));
    }

    /**
     * Every attribute's value as written, unquoted, by name.
     *
     * @return array<string, string>
     */
    private static function raw(string $tag): array
    {
        if (! preg_match('/^<[a-z][a-z0-9-]*(.*)$/is', $tag, $parts)) {
            return [];
        }
        preg_match_all(self::ATTRIBUTE, $parts[1], $all, PREG_SET_ORDER);
        $values = [];
        foreach ($all as $m) {
            $raw = $m[3] ?? '';
            $values[strtolower($m[1])] = $raw !== '' && in_array($raw[0], ['"', "'"], true) ? substr($raw, 1, -1) : $raw;
        }

        return $values;
    }
}
