<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai;

use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PlainText;
use App\Modules\Shared\Support\ScriptSigns;

/**
 * The one count of AI words: what the word book charges for a text and what an edit is held, limited and
 * charged by. Pure and stateless.
 */
final class AiWords
{
    /** Code points of Thai, Lao, Khmer, Myanmar… counted as one word (a word averages 4–6 with its marks). */
    public const int SCRIPT_CHARS = 4;

    /** A part longer than this many characters counts one word per this many, rounded up. */
    public const int PART_CHARS = 24;

    /** A list of texts counts at least one word per this many characters as sent (markup included). */
    public const int RAW_CHARS = 16;

    /**
     * How many words a list of texts holds: formatted text read without its markup and entities (a `<` that
     * opens no tag is text), words split on white space (Vietnamese syllables count one each, as a reader counts them). Scripts
     * written without spaces would pass as one «word» per sentence, so they are counted by character:
     * every Chinese character, kana and fullwidth letter is a word (Japanese, Chinese), and every
     * SCRIPT_CHARS code points of Thai, Lao, Khmer, Myanmar, Tibetan, Javanese or Balinese (vowel and
     * tone marks included) make one, a part rounded up; so does every 4 of Tai Viet and Tai Tham, and
     * every Yi syllable is a word. A part with no letter, digit or symbol (a lone «—») is not a word,
     * but a text that holds anything at all counts at least one. A part longer than PART_CHARS (a link,
     * text joined by commas) counts one word per PART_CHARS characters, and the whole list never counts
     * fewer words than its length as sent / RAW_CHARS (markup and attributes are sent too). Natural
     * prose averages well under RAW_CHARS characters a word in every language, so the floor binds only
     * on text that is mostly markup, links or letters without spaces. Invalid UTF-8 is read with its
     * broken bytes replaced, never as nothing.
     *
     * @param  list<string>  $texts
     */
    public static function count(array $texts): int
    {
        $count = 0;
        $length = 0;
        foreach ($texts as $text) {
            $text = mb_scrub($text, 'UTF-8');
            $length += mb_strlen($text);
            $plain = html_entity_decode(PlainText::withoutTags(str_replace('<', ' <', $text)), ENT_QUOTES | ENT_HTML5);
            // each character of a script without spaces stands apart, then a run of the abugidas counts
            // per SCRIPT_CHARS letters
            $plain = (string) preg_replace('/(['.ScriptSigns::HAN.'\p{sc:Hiragana}'.ScriptSigns::KATAKANA.'\p{sc:Yi}\x{FF21}-\x{FF3A}\x{FF41}-\x{FF5A}\x{FF10}-\x{FF19}])/u', ' $1 ', $plain);
            $plain = (string) preg_replace_callback(
                '/[\p{sc:Thai}\p{sc:Lao}\p{sc:Khmer}\p{sc:Myanmar}\p{sc:Tibetan}\p{sc:Javanese}\p{sc:Balinese}\p{sc:Tai_Viet}\p{sc:Tai_Tham}\x{A92E}\x{A9CF}]+/u',
                static fn (array $run): string => ' '.str_repeat('w ', (int) ceil(mb_strlen($run[0]) / self::SCRIPT_CHARS)),
                $plain,
            );
            $parts = preg_split('/[\s\x{00A0}\x{200B}\x{2060}\x{3000}]+/u', $plain, -1, PREG_SPLIT_NO_EMPTY);
            if (! is_array($parts) || $parts === []) {
                continue;
            }
            // a part with no letter, digit or symbol (a lone «。» or «—») is not a word; a long part is
            // several; a text that holds anything is at least one
            $words = 0;
            foreach (preg_grep('/[\p{L}\p{N}\p{So}]/u', $parts) ?: [] as $part) {
                $words += max(1, (int) ceil(mb_strlen(Cast::string($part)) / self::PART_CHARS));
            }
            $count += max(1, $words);
        }

        return max($count, (int) ceil($length / self::RAW_CHARS));
    }
}
