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
 * together there, unless they are the brand's, an address form (ADDRESS) or written so by everybody (COMMON,
 * CAPITALS). Chinese and Japanese have none, so there the titles and company forms behind a name are looked for.
 *
 * The posts the notes were made from tell more: a word opening a sentence of a note is a name when a post has it
 * behind a title or a family name, or beside another capital inside a sentence, or when the posts write it inside
 * their sentences with a capital more often than in small letters. A heading in title case tells of titles and family
 * names alone. Two Han or Katakana characters in a row that a post holds too are no manner, apart from the words for
 * one (STYLE); `sc:` leaves out the marks both scripts share, such as «、». Every text is gone through once.
 *
 * Not told: a name the posts write only at the start of their sentences or in a heading in title case; one that is a
 * common word too, stands alone without a title and is written small as often; a Han or Katakana name that is a word
 * of STYLE, or of one character without a title. A website's own note has no posts beside it: there one name opening
 * a sentence passes, and so does every Han or Katakana name without a title or company form.
 *
 * @phpstan-type Known array{names: array<array-key, true>, pairs: array<array-key, true>}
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
    private const string COMMON = '/(?<!\p{L})(?:tiếng Việt|Việt Nam|miền (?:Bắc|Trung|Nam|Tây)|Vietnamese|English)(?!\p{L})'
        .'|お客(?:様|さま|さん)|皆(?:様|さま|さん)|(?:読者|顧客|利用者|会員)(?:様|さま|さん)|(?<![\p{sc:Han}\p{sc:Katakana}])[同多一仕]様'
        .'|(?:读者|客户|顾客)(?:为|是|叫)?(?:先生|女士|小姐)(?:[或和、\/](?:先生|女士|小姐))*+/iu';

    /** Words on spelling and form a note writes with capitals. In a post they may be a name («CHỊ HOA»). */
    private const string CAPITALS = '/(?<!\p{L})(?:(?i:in|viết|chữ) HOA|(?:ALL )?CAPS|US|UK|British|American|Title Case|Markdown|Emoji|HTML|SEO|FAQ|CTA)(?!\p{L})/u';

    /** A person's or a company's name in Japanese and Chinese by its title or company form; one behind a short title or an initial. */
    private const string NAMED = '/株式会社|有限会社|合同会社|有限公司|集团|集團|[\p{sc:Han}\p{sc:Katakana}](?:様|さん|氏|先生|女士|小姐)'
        .'|(?<!\p{L})(?:(?i:'.self::SHORT_TITLE.')|\p{Lu})\.\s*+\p{Lu}/u';

    /** Titles written short, with a dot or without. */
    private const string SHORT_TITLE = 'Mrs?|Ms|Dr|Prof|Rev|Capt|Eng|St|KS|KTS|ThS|Th\.S|TS|PGS|GS|BS|LS|TP|TX';

    /** A title or a common family name, and up to three words behind it, looked at only: they may be a title too. «Chú Ý» is «note». */
    private const string TITLED = '/(?<![\p{L}\p{M}])(?:(?i:'.self::SHORT_TITLE.')(?:\.\s*+|\s++)'
        .'|(?i:anh|chị|ông|bà|cô|chú|bác|thầy|cậu|dì|bé|bạn|sư|sĩ|đốc|trưởng|viên|thợ|tên)\s++(?!Ý(?!\p{L}))'
        .'|(?:Nguyễn|Trần|Lê|Phạm|Hoàng|Huỳnh|Phan|Vũ|Võ|Đặng|Bùi|Đỗ|Ngô|Đinh|Nguyen|Tran|Pham|Huynh)\s++)'
        .'(?=(\p{Lu}[\p{L}\p{M}]*+(?:\s\p{Lu}[\p{L}\p{M}]*+){0,2}))/u';

    /** A word with a capital. */
    private const string CAPITAL = '/(?<![\p{L}\p{M}])\p{Lu}[\p{L}\p{M}]*+/u';

    private const string SMALL = '/(?<![\p{L}\p{M}])\p{Ll}[\p{L}\p{M}]*+/u';

    /**
     * What tells the last sentence of a line from a heading in title case: a full stop, a mark of a list or a word in
     * small letters that joins no others. Without it a line of HEADING capitals or more is such a heading.
     */
    private const string PLAIN = '/[,;|\/–—•]|[.。]\W*+\z|(?<![\p{L}\p{M}\'’])(?!(?:an?|the|to|of|for|in|on|at|by|and|or|with|from|as|is|vs'
        .'|và|của|cho|với|là|các|những|ở|tại|từ|để|trong|khi|về|theo|hay|hoặc)(?![\p{L}\p{M}]))\p{Ll}/u';

    private const int HEADING = 3;

    /**
     * Where a sentence of a post ends. A colon ends none: what stands behind it may be a name («Tác giả: Lan»). Nor
     * does the dot behind a capitalised word of four letters or fewer: it may be a title or an initial («Mr. Smith»).
     */
    private const string SENTENCE_END = '/(?<![\p{L}\p{M}])\p{Lu}\p{L}{0,3}+\.(*SKIP)(*FAIL)|[.!?…][\p{Pe}\p{Pf}"\']*+\s++|[。！？]/u';

    /** Japanese and Chinese words for a manner of writing, which a post may hold as well. */
    private const string STYLE = '/専門用語|感嘆符|疑問形|体言止|箇条書|具体例|文章|文体|文末|文頭|段落|見出|読者|丁寧|敬体|常体|口調|語尾|表現|簡潔|具体|専門|用語'
        .'|質問|結論|会話|使用|短文|長文|一文|改行|漢字'
        .'|身近|説明|紹介|生活|日常|言葉|言回|手順|方法|冒頭|最初|最後|理由|内容|要点|相手|自分|私達|親近感|比喩|数字|敬語|断定|名詞|動詞|形容詞|主語|接続詞'
        .'|句読点|記号|絵文字|一人称|案内|自然|客観|事実|情報|必要|基本|全体|順番|部分|印象|視点|経験|話題|場面|解決|回答|確認|参考|比較|大切|重要'
        .'|(?<![\p{sc:Katakana}ー])(?:カタカナ|タイトル|スタイル|トーン|シンプル|カジュアル|フォーマル|ポイント|メリット|デメリット|リズム|テンポ|ユーモア|フレーズ'
        .'|キーワード|メッセージ|イメージ|ストーリー|ステップ|リスト|アドバイス)(?![\p{sc:Katakana}ー])'
        .'|句子|短句|长句|标题|开头|结尾|读者|客户|顾客|语气|称呼|文字|简短|简洁|简单|亲切|正式|口语|专业|例子|提问|问题|问句|列表'
        .'|我们|你们|大家|常用|避免|直接|清楚|清晰|友好|用词|写作|每段|每句'
        .'|语言|通俗易懂|通俗|步骤|介绍|联系|讲述|说明|解释|说法|原因|故事|道理|形容词|动词|名词|主动|被动|感叹号|感叹|标点|符号|段落|篇幅|长度|比喻|夸张|修辞'
        .'|朴实|温暖|热情|诚恳|轻松|幽默|客观|重点|主题|内容|术语|词语|词汇|语句|口吻|风格|方式|人称|自称|尊称|聊天|对话|交流|邀请|欢迎|提醒|举例|对比|场景'
        .'|细节|案例|经验|感受|需要|可以|不要|不用|少用|多用|尽量|经常|通常|每个|每次|一个|一句|两句|一段|几个|逐条|顺序|结构|具体|实用|容易|理解|阅读'
        .'|生活中|[的了是着们这很把被给吗呢吧]|成语|网络|汉字|缩写|表情|自己|如何|什么|因为|所以|如果|但是|而且|以及|一样|一起|之前|之后|没有/u';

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
        return self::holdsManner($note, (string) $brand, ['names' => [], 'pairs' => []]);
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
            && ! self::namesSomebody(self::without($text, $brand), $known);
    }

    /**
     * What the posts say of names: the words, in small letters, that are one, and every two Han or Katakana characters
     * in a row. The brand and COMMON are no names.
     *
     * @param  list<string>  $samples
     * @return Known
     */
    private static function known(array $samples, string $brand): array
    {
        [$names, $pairs, $inside, $small] = [[], [], [], []];
        foreach ($samples as $sample) {
            $text = self::without(PostText::clean(preg_replace('/\R/u', ' ¶ ', mb_scrub($sample, 'UTF-8')) ?? $sample), $brand);
            $pairs += self::pairs($text);
            preg_match_all(self::SMALL, $text, $words);
            foreach ($words[0] as $word) {
                $small[$word] = ($small[$word] ?? 0) + 1;
            }
            preg_match_all(self::TITLED, $text, $titled);
            foreach (array_unique($titled[1]) as $name) {
                $names += array_fill_keys(explode(' ', $name), true);
            }
            foreach (explode('¶', $text) as $line) {
                $sentences = preg_split(self::SENTENCE_END, $line) ?: [$line];
                foreach ($sentences as $i => $sentence) {
                    $count = preg_match_all(self::CAPITAL, $sentence, $capitals, PREG_OFFSET_CAPTURE);
                    if ($count === 0) {
                        continue;
                    }
                    $plain = isset($sentences[$i + 1]) || preg_match(self::PLAIN, $sentence) === 1;
                    if (! $plain && $count >= self::HEADING) {
                        continue;
                    }
                    $opens = preg_match('/\A[^\p{L}\p{N}]*+/u', $sentence, $before) === 1 ? strlen($before[0]) : 0;
                    $beside = false;
                    foreach ($capitals[0] as $n => [$word, $at]) {
                        // clean() leaves one space between two words
                        $follows = $at + strlen($word) + 1 === ($capitals[0][$n + 1][1] ?? null) && $sentence[$at + strlen($word)] === ' ';
                        if ($at > $opens) {
                            $inside[$word] = ($inside[$word] ?? 0) + 1;
                            if ($plain && ($beside || $follows)) {
                                $names[$word] = true;
                            }
                        }
                        $beside = $follows;
                    }
                }
            }
        }
        $known = [];
        foreach (array_keys($names) as $word) {
            $known[mb_strtolower($word)] = true;
        }
        $often = [];
        foreach ($inside as $word => $times) {
            $word = mb_strtolower($word);
            $often[$word] = ($often[$word] ?? 0) + $times;
            if ($often[$word] > ($small[$word] ?? 0)) {
                $known[$word] = true;
            }
        }

        return ['names' => $known, 'pairs' => $pairs];
    }

    /** A text with a digit in the place of the brand and of COMMON: a word behind them does not open the sentence. */
    private static function without(string $text, string $brand): string
    {
        $text = preg_replace(self::COMMON, '0', $text) ?? $text;

        return trim($brand) === '' ? $text
            : preg_replace('/(?<![\p{L}\p{N}])'.preg_quote(trim($brand), '/').'(?![\p{L}\p{N}])/iu', '0', $text) ?? $text;
    }

    /** @return array<array-key, true> every two Han or Katakana characters that stand side by side */
    private static function pairs(string $text): array
    {
        $pairs = [];
        preg_match_all('/[\p{sc:Han}\p{sc:Katakana}ー]{2,}+/u', $text, $runs);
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
        $text = preg_replace(self::CAPITALS, '0', $text) ?? $text;
        if (preg_match(self::NAMED, $text) === 1
            || array_intersect_key(self::pairs(preg_replace(self::STYLE, ' ', $text) ?? $text), $known['pairs']) !== []) {
            return true;
        }
        // where a sentence starts a capital says nothing, unless another follows it or the posts tell it is a name
        $text = preg_replace_callback(
            '/(?:\A|[.!?:;。！？])[\s\p{Ps}\p{Pi}"\']*(?<word>\p{Lu}[\p{Ll}\p{M}]*+)(?![\p{L}]|\s+(?!(?:'.self::NO_NAME.')(?!\p{L}))\p{Lu})/u',
            static fn (array $start): string => isset($known['names'][mb_strtolower($start['word'])]) ? $start[0] : mb_strtolower($start[0]),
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
