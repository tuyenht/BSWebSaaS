<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Content;

use App\Modules\Shared\Support\PlainText;
use App\Modules\Shared\Support\ScriptSigns;
use Normalizer;

/**
 * The checks every text of a written post passes, whatever its block: plain text only, in the language
 * asked, naming no AI service, no address the customer did not give. Deterministic, no AI. Pure and
 * stateless.
 */
final class PostText
{
    /** Texts of fewer words are too short to tell their language. */
    private const int LANGUAGE_WORDS = 6;

    /** The least share of a Vietnamese text's words that carry a Vietnamese letter (prose has well over half). */
    private const float VIETNAMESE_SHARE = 0.2;

    /** The share of Chinese, Japanese or Korean letters a text in those languages has at least, and one in another at most. */
    private const float CJK_SHARE = 0.3;

    /**
     * The least share of words with a Vietnamese letter that makes a text, or one clause of it, Vietnamese
     * whatever names stand in it: English with Vietnamese names and dishes stays under it. A language that
     * writes some of those letters itself is told by the rest alone, which Vietnamese has fewer of.
     */
    private const float IN_VIETNAMESE = 0.6;

    private const float IN_VIETNAMESE_STRONG = 0.5;

    /** A clause of fewer words may be a name or a dish. */
    private const int CLAUSE_WORDS = 6;

    /** The share of a text's words that may stand in Vietnamese clauses (the full name of a company, an address). */
    private const float VIETNAMESE_CLAUSES = 0.4;

    /** An address of any other scheme than the web's. */
    private const string SCHEME = '~(?<![\p{L}\d])(?:(?!https?://)[a-z][a-z0-9+.\-]{1,20}://|(?:mailto|javascript|vbscript|tel|data):(?=\S))~iu';

    /** A website's name up to its ending: every label starts and ends with a letter or digit, and none is read from its middle. */
    public const string LABELS = '(?<![\p{L}\d@]|[\p{L}\d@][.\-_])(?:[\p{L}\d][\p{L}\d\-_]{0,62}+(?<=[\p{L}\d])\.){1,30}';

    /** Where an address begins in the customer's texts: not inside a longer name, mailbox or path. */
    public const string ADDRESS_BEGINS = '(?:(?<![\p{L}\d.+%@/]|[\p{L}\d._\-][\-_])|(?<=://))(?i:www\.)?';

    /**
     * A web address: with its scheme or www, or a name with a path, port or query behind it, whatever its
     * ending. An ending of NO_ADDRESS is none («Node.js/React», «TP.HCM/Bình Dương»).
     */
    private const string ADDRESS = '~(?:(?<![\p{L}\d]|[\p{L}\d][.\-])(?:https?://\S|www\.\S)|(?!tp\.)'.self::LABELS.'(?!(?:'.self::NO_ADDRESS.')(?![a-z\d\-]))(?:[a-z]{2,24}|xn--[a-z\d\-]+)(?:/\S|:\d{2,5}(?!\d)|[?#][\p{L}\d]))[^\s<>"«»“”()]*~iu';

    /** Endings of files, abbreviations and units that no website's name has. */
    private const string NO_ADDRESS = 'jsx?|tsx?|css|php|json|xml|html?|pdf|docx?|xlsx?|pptx?|csv|txt|jpe?g|png|gif|svg|webp|mp[34]|rar|dwg|dxf|stp|stl|psd|cpp|sql|hcm|tnhh|cki{1,2}|cp|kd|min';

    /** The endings, in small letters, that make an ideographic full stop before them the dot of a website's name (dotted()). */
    private const string DOTTED_ENDINGS = 'com|vn|net|org|info|biz|io|co|shop|store|online|site|app|dev|xyz|top|me|ly|ru|cn|jp|link|click|uk|be|gl|eu|ai|cc|tk';

    private const string HTML = '~<[a-z!/?]|&(?:#\d{2,7}|#x[0-9a-f]{2,6}|[a-z]{2,8}\d{0,2});~i';

    /** Marks a Markdown reader would act on: emphasis, code, headings, quotes, bullets, rules, tables, links. */
    private const string MARKDOWN = '~\*\*|__|\~\~|`|(?<![\p{L}\d*])\*[^\s*][^*\n]*\*(?![\p{L}\d*])|(?<![\p{L}\d_])_[^\s_][^_\n]*_(?![\p{L}\d_])|^\s{0,3}(?:#{1,6}\s|>\s|[-*+•]\s|(?:-{3,}|={3,}|\*{3,})\s*$|\|)|\|\s*:?-{3,}|\]\s?\(~mu';

    /**
     * A blank left for someone to fill in: «{{ten}}», «[số điện thoại]»; whole where it is closed. In brackets two
     * letters stand together before any digit. Each «[» that never closes is read to the end of the text, so a text
     * of thousands of them takes long: flaw() is asked of a text whose length is already held to a limit.
     */
    private const string BLANK = '~\{\{[^{}]*+\}\}|\{%[^%{}]*+%\}|\{\{|\}\}|\{%|\[(?:[^\]\d\p{L}]++|\p{L}(?!\p{L}))*+\p{L}[^\]]*+\]~u';

    private const string SERVICE = '/(?<![\p{L}\d])(?:Anthropic|Claude|OpenAI|ChatGPT)(?![\p{L}\d])/iu';

    /** What an AI calls itself. A material that holds one of these is about such a product. */
    private const string AI_NOUN = '(?:mô hình ngôn ngữ|mô hình AI|trợ lý (?:ảo )?AI|chatbot AI|(?:large )?language model|AI (?:language )?model|AI (?:assistant|chatbot))';

    /** What a company in the trade calls itself: "an AI chatbot company". */
    private const string TRADE = '(?:company|startup|business|firm|agency|provider|maker|developer|vendor|team|expert)(?![\p{L}])';

    /** Words between what an AI calls itself and the comma before «we»; "As an AI chatbot company, we" is a company. */
    private const string WITH_WORDS = '(?:\s+(?!'.self::TRADE.')[\p{L}\p{M}\-]+){1,8},';

    /** The same after a bare «AI», which most often names a trade: only when it is said to be made. */
    private const string AI_MADE = 'AI(?=\s+(?:trained|developed|created|built|made|designed|được|do)\s)'.self::WITH_WORDS;

    /**
     * The AI speaking of itself, as «tôi» or as «chúng tôi»: «Tôi là một trợ lý AI», "As an AI, we cannot". What
     * a text says of a product («Minh Trí là một trợ lý AI») and of people ("I am an AI engineer") is not.
     */
    private const string SELF = '/(?<![\p{L}])(?:'
        .'as an? (?:'.self::AI_NOUN.'|AI),?\s+(?:I|it|my)(?![\p{L}])'
        .'|as an? (?:(?:'.self::AI_NOUN.'|AI),|'.self::AI_NOUN.self::WITH_WORDS.'|'.self::AI_MADE.')\s+(?:I|we|my|our)(?![\p{L}])'
        .'|(?<![\p{L}\d]\s)as an? (?:'.self::AI_NOUN.'|AI)\s+(?:we|our)(?![\p{L}])'
        .'|I(?:[\'’]m| am) (?:just |only )?an? (?:'.self::AI_NOUN.'|AI(?=\s*(?:[.,;!?\n]|\z)|\s(?:and|that|created|trained|developed|made)(?![\p{L}])))'
        // a company says "we are an AI and data company": a comma or «and» tells only before what the AI says next
        .'|we(?:[\'’]re| are) (?:just |only )?an? (?:'.self::AI_NOUN.'(?![^.,;!?\n]{0,60}\s'.self::TRADE.')'
        // a language model is no trade, unless the trade is named within a few words behind it
        .'|(?:AI |large )?language model(?![\p{L}]|(?:\s(?!(?:that|which|who|by|to|as|I|we|our|your|not|can|cannot|do|will|here|with|without|built|created|trained|designed|developed|made)(?![\p{L}]))[\p{L}\-]+){0,5}\s'.self::TRADE.')'
        .'|AI(?=\s*(?:[.;!?\n]|\z)|\s(?:that|created|trained|developed|made)(?![\p{L}])|(?:,|\s+and|,\s+and)\s+(?:(?:so|therefore)\s+)?(?:I|we|our|cannot|can[\'’]t|will\s+not|do\s+not|don[\'’]t)(?![\p{L}])))'
        .'|(?:tôi|chúng tôi|mình|em)\s+(?:chỉ\s+)?là\s+(?:một\s+)?(?:'.self::AI_NOUN.'|AI(?=\s*(?:[.,;!?\n]|\z)|\s(?:được|do|nên|và)(?![\p{L}])))'
        .'|(?:là|với tư cách)\s+(?:một\s+)?(?:'.self::AI_NOUN.'(?:\slớn)?|AI),?\s+(?:tôi|mình|em)(?![\p{L}])'
        .'|(?:với (?:tư cách|vai trò)(?:\slà)?|(?<![\p{L}\d]\s)là)\s+(?:một\s+)?(?:(?:'.self::AI_NOUN.'(?:\slớn)?|AI),?|'.self::AI_NOUN.self::WITH_WORDS.'|'.self::AI_MADE.')\s+(?:chúng\s+)?(?:tôi|mình|em)(?![\p{L}])'
        .')/iu';

    /**
     * What stands in a text that plain text does not hold, in English for the repair call; null for none.
     * Both the text as it came and the one clean() hands on are read, as a person or a browser would: control
     * characters and invisible ones, the joiners included, hide no mark. A web address is one unless $given,
     * the customer's own texts and links, holds it. A text made from $source may hold the marks and blanks that
     * stand there, each as often as there.
     */
    public static function flaw(string $text, string $given = '', string $source = ''): ?string
    {
        $own = self::views($source);
        foreach (array_unique(self::views($text)) as $i => $view) {
            $flaw = match (true) {
                preg_match(self::HTML, $view) === 1 => 'HTML',
                self::holdsLink($view, $given) => 'a link',
                self::holdsMore(self::MARKDOWN, $view, $own[$i]) => 'Markdown marks',
                self::holdsMore(self::BLANK, $view, $own[$i]) => 'a blank to fill in',
                default => null,
            };
            if ($flaw !== null) {
                return $flaw;
            }
        }

        return null;
    }

    /**
     * The blanks to fill in of a text, each once, in small letters and with single spaces.
     *
     * @return list<string>
     */
    public static function blanks(string $text): array
    {
        return array_values(array_unique(self::found(self::BLANK, self::views($text)[1])));
    }

    /**
     * A text as it came and as clean() hands it on, both without control and invisible characters.
     *
     * @return array{string, string}
     */
    private static function views(string $text): array
    {
        $text = mb_scrub($text, 'UTF-8');
        $bare = static fn (string $view): string => preg_replace('/(?:[^\P{Cc}\t\n\r\x{0B}\x{0C}\x{85}]|\p{Cf})+/u', '', $view) ?? $view;

        return [$bare($text), $bare(self::clean($text))];
    }

    /** Whether a text holds something $pattern finds that $own does not, or more often than it. */
    private static function holdsMore(string $pattern, string $text, string $own): bool
    {
        $has = array_count_values(self::found($pattern, $own));
        foreach (array_count_values(self::found($pattern, $text)) as $words => $times) {
            if ($times > ($has[$words] ?? 0)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> what $pattern finds in a text, in small letters and with single spaces */
    private static function found(string $pattern, string $text): array
    {
        preg_match_all($pattern, $text, $found);

        return array_map(static fn (string $words): string => trim(mb_strtolower(preg_replace('/\s+/u', ' ', $words) ?? $words)), $found[0]);
    }

    /**
     * A text with the dots of a website's name written «.», character for character: a browser reads the
     * full-width and ideographic ones as that. The ideographic ones also end a sentence, and a name may open
     * the next one («iOS。Android/Windows»): they are a dot only behind a plain letter or digit and right
     * before one of DOTTED_ENDINGS, or between «www» and such a letter. A website of any other ending written
     * with one is not found.
     */
    public static function dotted(string $text): string
    {
        return preg_replace('/(?<=[\p{L}\d])\x{FF0E}(?=[\p{L}\d])|(?<=[A-Za-z\d])[\x{3002}\x{FF61}](?=(?:'.self::DOTTED_ENDINGS.')(?![\p{L}\d\-]))|(?i:(?<![\p{L}\d]www)(?<=www))[\x{3002}\x{FF61}](?=[A-Za-z\d])/u', '.', $text) ?? $text;
    }

    /** Whether a text holds a web address that $given does not, or an address of any other kind. */
    private static function holdsLink(string $text, string $given): bool
    {
        [$text, $given] = [self::dotted($text), self::dotted($given)];
        if (preg_match(self::SCHEME, $text) === 1) {
            return true;
        }
        preg_match_all(self::ADDRESS, $text, $found);
        foreach (array_unique($found[0]) as $address) {
            $address = (string) preg_replace('~\A(?:https?://)?(?:www\.)?|[.,;:!?…\'’]+\z~iu', '', $address);
            $host = substr($address, 0, strcspn($address, '/?#:'));
            // the host in any case, the rest letter for letter: «bit.ly/a» and «bit.ly/A» are two places
            $same = '~'.self::ADDRESS_BEGINS.'(?i:'.preg_quote($host, '~').')'.preg_quote(substr($address, strlen($host)), '~').'(?![\p{L}\d\-_/%?=&#@:]|\.[\p{L}\d])~u';
            if ($host === '' || preg_match($same, $given) !== 1) {
                return true;
            }
        }

        return false;
    }

    /** A text without a flaw as it is passed on: one line, composed letters, no control or invisible characters. */
    public static function clean(string $text): string
    {
        $text = PlainText::label(mb_scrub($text, 'UTF-8'));
        $composed = Normalizer::normalize($text, Normalizer::FORM_C);

        return is_string($composed) ? $composed : $text;
    }

    /**
     * The words of a text, as the AI word book counts them: the parts between spaces that hold a letter or
     * a digit, and every Chinese or Japanese character by itself.
     */
    public static function words(string $text): int
    {
        $spaced = preg_replace('/['.ScriptSigns::HAN.'\p{sc:Hiragana}'.ScriptSigns::KATAKANA.']/u', ' $0 ', mb_scrub($text, 'UTF-8')) ?? $text;

        return count(preg_grep('/[\p{L}\p{N}]/u', preg_split('/[\s\x{00A0}\x{3000}]+/u', $spaced, -1, PREG_SPLIT_NO_EMPTY) ?: []) ?: []);
    }

    /**
     * Whether a text names an AI service the customer's own texts do not, or speaks as an AI. A customer
     * whose own texts are about an AI assistant or model may have a post in which it speaks for itself.
     */
    public static function namesService(string $text, string $material): bool
    {
        if (preg_match(self::SELF, $text) === 1 && preg_match('/'.self::AI_NOUN.'/iu', $material) !== 1) {
            return true;
        }
        preg_match_all(self::SERVICE, $text, $found);
        foreach ($found[0] as $name) {
            if (mb_stripos($material, $name) === false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the texts are plainly not in $language, as far as letters can tell: Vietnamese without its
     * letters, Chinese, Japanese or Korean without theirs (or the other way round), Vietnamese left in any
     * other language. That last one is judged over the whole answer: enough words that $material, the
     * customer's own texts, does not hold (TranslationLint::wrongLanguage), or whole clauses of Vietnamese,
     * wherever their words come from; the customer's own names, dishes and addresses are neither. Two
     * languages of the same letters, such as English and French, are not told apart.
     *
     * @param  list<string>  $texts
     */
    public static function wrongLanguage(array $texts, string $language, ?string $brand = null, string $material = ''): bool
    {
        $text = Normalizer::normalize(mb_scrub(implode("\n", $texts), 'UTF-8'), Normalizer::FORM_C);
        if (! is_string($text) || self::words($text) < self::LANGUAGE_WORDS) {
            return false;
        }
        $letters = max(1, (int) preg_match_all('/\p{L}/u', $text));
        $share = preg_match_all('/['.ScriptSigns::HAN.'\p{sc:Hiragana}'.ScriptSigns::KATAKANA.'\p{sc:Hangul}]/u', $text) / $letters;
        $kana = preg_match_all('/[\p{sc:Hiragana}'.ScriptSigns::KATAKANA.']/u', $text) / $letters;
        $hangul = preg_match_all('/['.ScriptSigns::HANGUL.']/u', $text) / $letters;
        if (TranslationRules::isVietnamese($language)) {
            return self::vietnameseWords($text) < self::VIETNAMESE_SHARE * self::words($text);
        }

        return match (TranslationRules::base($language)) {
            'ja' => $share < self::CJK_SHARE || $kana === 0 || $hangul > 0.1,
            'zh' => $share < self::CJK_SHARE || $kana > 0.1 || $hangul > 0.1,
            'ko' => $hangul < self::CJK_SHARE,
            default => $share > self::CJK_SHARE || self::staysVietnamese($text, $language) || TranslationLint::wrongLanguage('', [$text], $language, $brand."\n".$material),
        };
    }

    /** Whether a text is Vietnamese as a whole, or too much of it stands in Vietnamese clauses. */
    private static function staysVietnamese(string $text, string $language): bool
    {
        $strong = TranslationRules::sharesLetters($language);
        $least = $strong ? self::IN_VIETNAMESE_STRONG : self::IN_VIETNAMESE;
        $words = self::words($text);
        if (self::vietnameseWords($text, $strong) >= $least * $words) {
            return true;
        }
        $within = 0;
        foreach (preg_split('/[.,;:!?()\n–—]+/u', $text) ?: [] as $clause) {
            $count = self::words($clause);
            $within += $count >= self::CLAUSE_WORDS && self::vietnameseWords($clause, $strong) >= $least * $count ? $count : 0;
        }

        return $within >= self::VIETNAMESE_CLAUSES * $words;
    }

    /** The words with a Vietnamese letter; with $strong only the letters no other Latin script has count. */
    private static function vietnameseWords(string $text, bool $strong = false): int
    {
        $letters = $strong ? TranslationRules::STRONG_LETTERS : '(?:'.TranslationRules::STRONG_LETTERS.'|'.TranslationRules::SHARED_LETTERS.')';

        return (int) preg_match_all('/(?<![\p{L}\p{M}])[\p{L}\p{M}]*?'.$letters.'[\p{L}\p{M}]*/u', $text);
    }
}
