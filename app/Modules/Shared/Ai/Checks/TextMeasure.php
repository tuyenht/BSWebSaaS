<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Checks;

use App\Modules\Shared\Ai\Content\PostText;
use App\Modules\Shared\Ai\Content\TranslationRules;
use App\Modules\Shared\Support\ScriptSigns;
use Normalizer;

/**
 * How long a sentence, a paragraph or a short answer is in one language, and how often a phrase stands in it.
 *
 * Lengths are words, counted as the writer counts them (PostText::words, a Vietnamese syllable is one).
 * Japanese, Chinese and Korean are held to characters instead: the limit in characters of a Latin text is
 * halved, as every length asked in those languages is (TranslationRules::range).
 */
final readonly class TextMeasure
{
    /** The longest easy sentence and paragraph: words, and characters before they are halved. */
    private const array SENTENCE = [30, 160];

    private const array PARAGRAPH = [60, 320];

    /** The least of a short answer; its most is a paragraph. */
    private const array ANSWER = [20, 100];

    /** The least a sentence has for its length to be part of a rhythm. */
    private const array RHYTHM = [5, 30];

    /** Scripts written without spaces: a phrase may begin and end inside a run of them. */
    private const string UNSPACED = ScriptSigns::HAN.'\p{sc:Hiragana}'.ScriptSigns::KATAKANA.'ー';

    /**
     * The end of a sentence: a Latin mark before a space, a full-width one anywhere, «!» and «?» also between
     * letters of a script written without spaces.
     */
    private const string SENTENCE_END = '/(?:(?<![.!?…])[.!?…]++[\p{Pe}\p{Pf}"\']*+(?=\s|\z)|[。！？｡]++[\p{Pe}\p{Pf}]*+'
        .'|(?<=['.self::UNSPACED.'])[!?]++[\p{Pe}\p{Pf}]*+(?=[\p{Ps}\p{Pi}]*+['.self::UNSPACED.']))\s*+/u';

    public bool $inCharacters;

    public function __construct(string $language)
    {
        $this->inCharacters = TranslationRules::isCjk($language);
    }

    /** What a length is of, as the key of the number: `words` or `characters`. */
    public function unit(): string
    {
        return $this->inCharacters ? 'characters' : 'words';
    }

    public function sentenceMost(): int
    {
        return $this->limit(self::SENTENCE);
    }

    public function paragraphMost(): int
    {
        return $this->limit(self::PARAGRAPH);
    }

    public function answerLeast(): int
    {
        return $this->limit(self::ANSWER);
    }

    /** Whether a text of this length is a short answer. */
    public function isAnswer(int $length): bool
    {
        return $length >= $this->answerLeast() && $length <= $this->paragraphMost();
    }

    public function rhythmLeast(): int
    {
        return $this->limit(self::RHYTHM);
    }

    public function length(string $text): int
    {
        if (! $this->inCharacters) {
            return PostText::words($text);
        }
        $text = self::composed($text);

        return mb_strlen(preg_replace('/\s++/u', '', $text) ?? $text);
    }

    /**
     * The sentences of a text, its lines apart. An abbreviation before a space («TP. HCM») ends one too, so a
     * sentence can be taken for shorter than it is, never for longer.
     *
     * @return list<string>
     */
    public static function sentences(string $text): array
    {
        $sentences = [];
        foreach (explode("\n", $text) as $line) {
            array_push($sentences, ...(preg_split(self::SENTENCE_END, $line, -1, PREG_SPLIT_NO_EMPTY) ?: []));
        }

        return array_values(array_filter($sentences, static fn (string $sentence): bool => preg_match('/[\p{L}\p{N}]/u', $sentence) === 1));
    }

    /** A text as a reader sees it: no invisible format characters, a letter and its marks as one. */
    public static function composed(string $text): string
    {
        $text = mb_scrub($text, 'UTF-8');
        $text = preg_replace('/\p{Cf}++/u', '', $text) ?? $text;
        $composed = Normalizer::normalize($text, Normalizer::FORM_C);

        return is_string($composed) ? $composed : $text;
    }

    /** A text for comparison: small letters, one form of every letter and apostrophe, single spaces. */
    public static function plain(string $text): string
    {
        $text = self::composed($text);
        $composed = Normalizer::normalize($text, Normalizer::FORM_KC);
        $text = str_replace(['’', '‘'], "'", mb_strtolower(is_string($composed) ? $composed : $text, 'UTF-8'));

        return trim(preg_replace('/\s++/u', ' ', $text) ?? $text);
    }

    /**
     * How often the whole phrase stands in the text, both plain(): never inside a longer word. Korean writes its
     * particles onto a word, so a phrase may end before Hangul.
     */
    public static function times(string $phrase, string $text): int
    {
        if ($phrase === '') {
            return 0;
        }
        $before = preg_match('/\A['.self::UNSPACED.']/u', $phrase) === 1 ? '' : '(?<![\p{L}\p{N}\p{M}](?<!['.self::UNSPACED.']))';
        $after = preg_match('/['.self::UNSPACED.']\z/u', $phrase) === 1 ? '' : '(?!(?![\p{sc:Hangul}'.self::UNSPACED.'])[\p{L}\p{N}\p{M}])';

        return (int) preg_match_all('/'.$before.preg_quote($phrase, '/').$after.'/u', $text);
    }

    /** @param  array{int, int}  $limit */
    private function limit(array $limit): int
    {
        return $this->inCharacters ? TranslationRules::range([$limit[1], $limit[1]], 'ja')[0] : $limit[0];
    }
}
