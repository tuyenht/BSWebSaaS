<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Content;

use App\Modules\Shared\Ai\Writing\PostVoice;
use App\Modules\Shared\Support\PlainText;

/**
 * Reads the notes on a manner of writing that came with an outline. A note says how to write, never what: one
 * with a figure, an address, a link, an e-mail, a phone number, an AI service, or the name of a person or of a
 * company other than the brand is left out, and so is one that is no plain text. What is wrong here never fails
 * the outline: the notes left are used, none is as good as some. Deterministic, no AI. Pure and stateless.
 *
 * Names are told by their capitals: a capital letter anywhere but at the start of a sentence, or two such words
 * together there, unless they are the brand's or an address form (ADDRESS). Chinese and Japanese have none, so
 * there the titles and company forms behind a name are looked for. A harmless note lost this way costs nothing.
 *
 * The posts the notes were made from tell more: a word opening a sentence of a note is a name when a post writes it
 * with a capital inside a sentence, and two Han or Katakana characters in a row that a post holds too are no manner,
 * apart from the words for one (STYLE). Not told: a name the posts write at the start of their sentences alone, and
 * a Han or Katakana name of one character without a title. Every text is gone through once.
 *
 * @phpstan-type Known array{inside: array<array-key, true>, pairs: array<array-key, true>}
 */
final class VoiceNotes
{
    /** The most characters of one note. */
    private const int CHARS = 200;

    /** Words of address that may be written with a capital and name nobody. */
    private const string ADDRESS = 'quý|kính|khách|hàng|vị|anh|chị|em|bạn|cô|chú|bác|ông|bà|chúng|tôi|mình|ta|i|we|you';

    /** Those of them no name goes on with: a sentence may start with a verb and one of these («Dùng Quý khách»). */
    private const string NO_NAME = 'Quý|Kính|Chúng|I|We|You';

    /** Written with capitals, or like a name, in any text. */
    private const string COMMON = '/(?<!\p{L})(?:tiếng Việt|Việt Nam|Vietnamese|English)(?!\p{L})|お客(?:様|さま|さん)|皆(?:様|さま|さん)/iu';

    /** A person's or a company's name in Japanese and Chinese: its title or company form. */
    private const string NAMED = '/株式会社|有限会社|合同会社|有限公司|集团|集團|[\p{Han}\p{Katakana}](?:様|さん|氏|先生|女士|小姐)/u';

    /** A word with a capital. */
    private const string CAPITAL = '/(?<![\p{L}\p{M}])\p{Lu}[\p{L}\p{M}]*+/u';

    /** Where a sentence of a post ends. A colon ends none: what stands behind it may be a name («Tác giả: Lan»). */
    private const string SENTENCE_END = '/[.!?…][\p{Pe}\p{Pf}"\']*+\s++|[。！？]/u';

    /** Japanese and Chinese words for a manner of writing, which a post may hold as well. */
    private const string STYLE = '/専門用語|感嘆符|疑問形|体言止|箇条書|具体例|文章|文体|文末|文頭|段落|見出|読者|丁寧|敬体|常体|口調|語尾|表現|簡潔|具体|専門|用語'
        .'|質問|結論|会話|使用|短文|長文|一文|改行|漢字|カタカナ|タイトル|スタイル|トーン|シンプル|カジュアル|フォーマル'
        .'|句子|短句|长句|标题|开头|结尾|读者|客户|顾客|语气|称呼|文字|简短|简洁|简单|亲切|正式|口语|专业|例子|提问|问题|问句|数字|列表'
        .'|我们|你们|大家|常用|避免|直接|自然|清楚|清晰|友好|用词|写作|每段|每句/u';

    /**
     * @param  list<string>  $samples  the posts the notes were made from
     * @return list<string>
     */
    public static function read(mixed $value, ?string $brand = null, array $samples = []): array
    {
        $known = self::known($samples, (string) $brand);
        $notes = [];
        $words = 0;
        foreach (is_array($value) ? $value : [] as $note) {
            $text = is_string($note) && self::holdsManner($note, (string) $brand, $known) ? PostText::clean($note) : '';
            $count = PostText::words($text);
            if ($text === '' || in_array($text, $notes, true) || $words + $count > PostVoice::NOTE_WORDS) {
                continue;
            }
            $notes[] = $text;
            $words += $count;
            if (count($notes) === PostVoice::NOTES) {
                break;
            }
        }

        return $notes;
    }

    /** Whether one note says how to write and nothing else, whoever wrote it. */
    public static function isManner(string $note, ?string $brand = null): bool
    {
        return self::holdsManner($note, (string) $brand, ['inside' => [], 'pairs' => []]);
    }

    /** @param  Known  $known */
    private static function holdsManner(string $note, string $brand, array $known): bool
    {
        $text = PostText::clean($note);

        return PlainText::hasVisible($text) && mb_strlen($text) <= self::CHARS
            && PostText::flaw($note) === null
            && preg_match('/\p{N}|@/u', $text) !== 1
            && PostFigures::unsupported('', [$text]) === []
            && ! PostText::namesService($text, '')
            && ! self::namesSomebody(self::without($text, $brand, ' '), $known);
    }

    /**
     * What the posts say of names: the words, in small letters, that stand with a capital inside a sentence, and every
     * two Han or Katakana characters in a row. The brand and COMMON are no names.
     *
     * @param  list<string>  $samples
     * @return Known
     */
    private static function known(array $samples, string $brand): array
    {
        $inside = [];
        $pairs = [];
        foreach ($samples as $sample) {
            foreach (preg_split('/\R/u', mb_scrub($sample, 'UTF-8')) ?: [] as $line) {
                // the digit keeps the place: a word behind the brand does not open the sentence
                $line = self::without(PostText::clean($line), $brand, '0');
                $pairs += self::pairs($line);
                foreach (preg_split(self::SENTENCE_END, $line) ?: [] as $sentence) {
                    $opens = preg_match('/\A[^\p{L}\p{N}]*+/u', $sentence, $before) === 1 ? strlen($before[0]) : 0;
                    preg_match_all(self::CAPITAL, $sentence, $capitals, PREG_OFFSET_CAPTURE);
                    foreach ($capitals[0] as [$word, $at]) {
                        if ($at > $opens) {
                            $inside[mb_strtolower($word)] = true;
                        }
                    }
                }
            }
        }

        return ['inside' => $inside, 'pairs' => $pairs];
    }

    /** A text with $by in the place of the brand and of the words that name nobody in any text. */
    private static function without(string $text, string $brand, string $by): string
    {
        $text = preg_replace(self::COMMON, $by, $text) ?? $text;

        return trim($brand) === '' ? $text
            : preg_replace('/(?<![\p{L}\p{N}])'.preg_quote(trim($brand), '/').'(?![\p{L}\p{N}])/iu', $by, $text) ?? $text;
    }

    /** @return array<array-key, true> every two Han or Katakana characters that stand side by side */
    private static function pairs(string $text): array
    {
        $pairs = [];
        preg_match_all('/[\p{Han}\p{Katakana}ー]{2,}+/u', $text, $runs);
        foreach ($runs[0] as $run) {
            $letters = mb_str_split($run);
            for ($i = 1, $count = count($letters); $i < $count; $i++) {
                $pairs[$letters[$i - 1].$letters[$i]] = true;
            }
        }

        return $pairs;
    }

    /** @param  Known  $known */
    private static function namesSomebody(string $text, array $known): bool
    {
        if (preg_match(self::NAMED, $text) === 1
            || array_intersect_key(self::pairs(preg_replace(self::STYLE, ' ', $text) ?? $text), $known['pairs']) !== []) {
            return true;
        }
        // where a sentence starts a capital says nothing, unless another follows it or a post writes the word so inside one
        $text = preg_replace_callback(
            '/(?:\A|[.!?:;。！？])[\s\p{Ps}\p{Pi}"\']*(?<word>\p{Lu}[\p{Ll}\p{M}]*+)(?![\p{L}]|\s+(?!(?:'.self::NO_NAME.')(?!\p{L}))\p{Lu})/u',
            static fn (array $start): string => isset($known['inside'][mb_strtolower($start['word'])]) ? $start[0] : mb_strtolower($start[0]),
            $text,
        ) ?? $text;
        preg_match_all(self::CAPITAL, $text, $capitals);
        foreach ($capitals[0] as $word) {
            if (preg_match('/\A(?:'.self::ADDRESS.')\z/iu', $word) !== 1) {
                return true;
            }
        }

        return false;
    }
}
