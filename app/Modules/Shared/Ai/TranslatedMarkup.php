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

        $i = 0;

        return (string) preg_replace_callback(self::TAG, static function () use (&$i, $sourceTags, $answerTags): string {
            $merged = self::merge($sourceTags[$i], $answerTags[$i]);
            $i++;

            return $merged;
        }, $answer);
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
        if (! preg_match('/^<[a-z][a-z0-9-]*(.*)$/is', $tag, $parts)) {
            return [];
        }
        preg_match_all(self::ATTRIBUTE, $parts[1], $all, PREG_SET_ORDER);
        $values = [];
        foreach ($all as $m) {
            $name = strtolower($m[1]);
            $raw = $m[3] ?? '';
            $value = $raw !== '' && in_array($raw[0], ['"', "'"], true) ? substr($raw, 1, -1) : $raw;
            // an emptied value keeps the source's
            if (trim($value) !== '' && in_array($name, self::TRANSLATED, true)) {
                $values[$name] = $value;
            }
        }

        return $values;
    }
}
