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

    /** @return list<string> */
    public static function read(mixed $value, ?string $brand = null): array
    {
        $notes = [];
        $words = 0;
        foreach (is_array($value) ? $value : [] as $note) {
            $text = is_string($note) && self::isManner($note, (string) $brand) ? PostText::clean($note) : '';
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

    private static function isManner(string $note, string $brand): bool
    {
        $text = PostText::clean($note);

        return PlainText::hasVisible($text) && mb_strlen($text) <= self::CHARS
            && PostText::flaw($note) === null
            && preg_match('/\p{N}|@/u', $text) !== 1
            && PostFigures::unsupported('', [$text]) === []
            && ! PostText::namesService($text, '')
            && ! self::namesSomebody($text, $brand);
    }

    private static function namesSomebody(string $text, string $brand): bool
    {
        $text = preg_replace(self::COMMON, ' ', $text) ?? $text;
        if (trim($brand) !== '') {
            $text = preg_replace('/(?<![\p{L}\p{N}])'.preg_quote(trim($brand), '/').'(?![\p{L}\p{N}])/iu', ' ', $text) ?? $text;
        }
        if (preg_match(self::NAMED, $text) === 1) {
            return true;
        }
        // where a sentence starts a capital says nothing, unless another follows it
        $text = preg_replace_callback(
            '/(?:\A|[.!?:;。！？])[\s\p{Ps}\p{Pi}"\']*\p{Lu}[\p{Ll}\p{M}]*+(?![\p{L}]|\s+(?!(?:'.self::NO_NAME.')(?!\p{L}))\p{Lu})/u',
            static fn (array $start): string => mb_strtolower($start[0]),
            $text,
        ) ?? $text;
        preg_match_all('/(?<![\p{L}\p{M}])\p{Lu}[\p{L}\p{M}]*/u', $text, $capitals);
        foreach ($capitals[0] as $word) {
            if (preg_match('/\A(?:'.self::ADDRESS.')\z/iu', $word) !== 1) {
                return true;
            }
        }

        return false;
    }
}
