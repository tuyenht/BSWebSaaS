<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Checks;

/**
 * Whether a claim of a certificate that names none («được chứng nhận an toàn») is the customer's own. It is where
 * the same words, with what they say it is for, stand in the material, and are denied there only where the text
 * denies them too. What it is for stands behind the claim up to the end of its clause; in Japanese and Chinese the
 * signs before it; in English the word before it as well. A claim that says a certificate's name is only asked to be
 * a claim in the material: its name is held to the material by itself. Pure; holds no state.
 */
final class CertificateClaim
{
    private const string CLAIM = '/chứng (?:nhận|chỉ)|certif|認証|认证|認證/u';

    private const string SIGNED = '/認証|认证|認證/u';

    /** The signs before a claim written without spaces that say what it is for: so many at most. */
    private const string SIGNS = '(?:(?!認証|认证|認證)[\p{sc:Han}\p{sc:Katakana}ー]|(?<![\p{sc:Latin}\d])[\p{sc:Latin}\d]++){0,4}';

    /** «fire certificate»: the word before it, when it is one that says something. */
    private const string WORD = '(?<![\p{L}\-])(?:(?!(?:an?|the|our|its|their|your|this|that|of|with|and|to|for|by|in|on|we)\s)[\p{L}\-]++\s)?';

    /** Where a clause ends: a full stop and a colon only before a space, as «ISO 9001:2015» holds one. */
    private const string END = '/[,;!?…()\[\]"«»“”\n、。，；：！？「」（）]|[.:](?=\s|\z)|\s[\-–—]\s/u';

    private const string AND = '/\s(?:và|and|hoặc|or)\s|[和及与與と]|および/u';

    /** What denies the words right behind it, in the same line. */
    private const string DENIED = '(?:(?<!\p{L})(?:chưa|không|chẳng|chả|thiếu|not?|never|without|cannot|\p{L}+n\'t)'
        .'(?: (?:có|được|đạt|cấp|hề|từng|phải|là|còn|bất|kỳ|một|sở|hữu|giấy|yet|been|be|is|are|fully|an?|any|the|have|has|hold|get))* '
        .'|(?:未|[没沒]有?|无|無|不)(?:经|經|通过|通過|获得|獲得|取得|得到|任何)* ?)';

    /** Japanese denies behind it. */
    private const string DENIED_AFTER = '[^。、\n]*?(?:ません|ない|なし)';

    /** Stands for a certificate's name in a text. */
    private const string NAME = "\x01";

    /** Whether the words, plain(), claim a certificate and name none. */
    public static function is(string $words): bool
    {
        return preg_match(self::CLAIM, $words) === 1;
    }

    /**
     * @param  string  $claim  as the text has it, plain()
     * @param  list<string>  $names  the certificates and standards the text names, plain()
     */
    public static function isGiven(string $claim, string $text, array $names, string $material): bool
    {
        [$text, $material] = [self::lines($text, $names), self::lines($material, $names)];
        $signed = preg_match(self::SIGNED, $claim) === 1;
        $isWord = str_starts_with($claim, 'certif');
        $before = match (true) {
            $signed => self::SIGNS,
            $isWord => self::WORD,
            default => '(?<![\p{L}\p{N}])',
        };
        $found = false;
        foreach (preg_split(self::END, $text) ?: [] as $clause) {
            preg_match_all('/'.$before.preg_quote($claim, '/').($signed ? '' : '(?![\p{L}\p{N}])').'/u', $clause, $matches, PREG_OFFSET_CAPTURE);
            foreach ($matches[0] as [$words, $at]) {
                $found = true;
                $head = substr($clause, 0, $at);
                $tail = substr($clause, $at + strlen($words));
                if (! self::stands($words, $head, $tail, $signed, $signed || $isWord, $material)) {
                    return false;
                }
            }
        }

        return $found;
    }

    /** Whether the claim $words, between $head and $tail in its clause, stands in the material. */
    private static function stands(string $words, string $head, string $tail, bool $signed, bool $isSaidBefore, string $material): bool
    {
        $heads = preg_split(self::AND, $head.$words) ?: [''];
        $namedBefore = ($isSaidBefore || trim($tail) === '') && str_contains((string) end($heads), self::NAME);
        if ($namedBefore || str_contains((preg_split(self::AND, $tail) ?: [''])[0], self::NAME)) {
            return self::is($material);
        }
        $phrase = $signed ? $words : trim($words.$tail);
        $denied = '/'.self::DENIED.preg_quote($phrase, '/').($signed ? '|'.preg_quote($phrase, '/').self::DENIED_AFTER : '').'/u';
        if (preg_match('/'.self::DENIED.'\z/u', $head) === 1 || ($signed && preg_match('/\A'.self::DENIED_AFTER.'/u', $tail) === 1)) {
            return preg_match($denied, $material) === 1;
        }

        return TextMeasure::times($phrase, preg_replace($denied, "\n", $material) ?? '') > 0;
    }

    /**
     * The lines of a text, each plain(), with NAME for each of the names.
     *
     * @param  list<string>  $names
     */
    private static function lines(string $text, array $names): string
    {
        $text = implode("\n", array_map(TextMeasure::plain(...), preg_split('/\R/u', mb_scrub($text, 'UTF-8')) ?: []));
        foreach ($names as $name) {
            $text = preg_replace('/(?<![\p{sc:Latin}\d])'.preg_quote($name, '/').'(?![\p{sc:Latin}\d])/u', self::NAME, $text) ?? $text;
        }

        return $text;
    }
}
