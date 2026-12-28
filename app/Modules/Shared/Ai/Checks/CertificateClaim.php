<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Checks;

/**
 * Whether what a text says of a certificate is the customer's own: their material says it too. What the material denies
 * or puts off is given only for a text that denies it or puts it off as well, and a text that denies one only where the
 * material does either; a text that puts off what the customer has («bạn sẽ nhận hàng từ xưởng đạt…») claims nothing
 * false. A name is itself. A claim without one («được chứng nhận an toàn») is for the same
 * thing where one of the two goes on as the other does, by whole words; one beside a name only needs a claim in the
 * material, as the name is judged by itself. Plain rules, which misread some sentences: a person reads every claim again
 * all the same. Pure; holds no state.
 */
final class CertificateClaim
{
    private const string CLAIM = '(?<!\p{L})(?:chứng (?:nhận|chỉ)|certif(?:ied|y|ies|icates?|ications?))(?!\p{L})|認証|认证|認證';

    /** Where a clause ends: a full stop and a colon only before a space, as «ISO 9001:2015» holds one. */
    private const string END = '/[,;!?…()\[\]"«»“”\n、。，；：！？「」（）]|[.:](?=\s|\z)|\s[\-–—]\s/u';

    private const string AND = '/\s(?:và|and|hoặc|or)\s|[和及与與と]|および/u';

    /** Denies what follows in the clause; «không chỉ», «not only» and «không gian» do not. */
    private const string DENIED = '/(?<!\p{L})(?:chưa|không|chẳng|thiếu|not?|never|without|cannot|\p{L}+n\'t)(?!\p{L}| (?:chỉ|những|only|gian)(?!\p{L}))'
        .'|未(?![来來])|[没沒]|[尚暂暫并並][无無]|不(?:是|具)/u';

    /** Puts off what follows; «đang» before a word of having or working by it («đang áp dụng») says that it is there. */
    private const string PUT_OFF = '/(?<!\p{L})(?:đang(?! (?:áp dụng|có(?! (?:kế hoạch|dự định|ý định|hồ sơ))|sở hữu|đạt|giữ|nắm giữ|được chứng nhận|vận hành|hoạt động|sản xuất|làm việc(?! với)|theo(?! (?:đuổi|học)))(?!\p{L}))'
        .'|sắp|chờ|xin|sẽ|will|soon|hope|hoping|awaiting|pending|applying|seeking)(?!\p{L})|正在|即将|即將|申请|申請|等待/u';

    /** The same two said behind the claim, as Japanese does. */
    private const string DENIED_BEHIND = '/ません|ない|なし/u';

    private const string PUT_OFF_BEHIND = '/予定|申請|申请|目指/u';

    /** The word before «certificate», when it says something. */
    private const string WORD = '/(?<![\p{L}\-])(?!(?:an?|the|our|its|their|your|this|that|of|with|to|for|by|in|on|we|no|any|has|have|had|holds?|get|without)\s)[\p{L}\-]++(?=\s\z)/u';

    /** Stands for a certificate's name. */
    private const string NAME = "\x01";

    /** So many bytes of a clause are read on either side of a claim, however long it goes on. */
    private const int NEAR = 600;

    /** Whether the words, plain(), claim a certificate and name none. */
    public static function is(string $words): bool
    {
        return preg_match('/'.self::CLAIM.'/u', $words) === 1;
    }

    /**
     * @param  string  $words  the claim or the name as the text has it, plain()
     * @param  list<string>  $names  the certificates and standards the text names, plain()
     * @param  string  $text  lines(), as is $material
     */
    public static function isGiven(string $words, array $names, string $text, string $material): bool
    {
        $isClaim = self::is($words);
        $names = array_map(static fn (string $name): string => '/(?<![\p{sc:Latin}\d])'.preg_quote($name, '/').'(?![\p{sc:Latin}\d])/u', $isClaim ? $names : [$words]);
        $said = self::said($isClaim ? preg_quote($words, '/').'(?!\p{sc:Latin})' : self::NAME, preg_replace($names, self::NAME, $text) ?? '');
        $given = $said === [] ? [] : self::said($isClaim ? self::CLAIM : self::NAME, preg_replace($names, self::NAME, $material) ?? '');

        return $said !== [] && array_all($said, static fn (array $one): bool => array_any($given, static fn (array $other): bool => ($one[1] || ! $other[1]) && (! $one[0] || $other[1])
            && (! $isClaim || $one[2] || $one[3] === '' || str_starts_with($one[3].' ', $other[3].' ') || str_starts_with($other[3].' ', $one[3].' '))));
    }

    /** The lines of a text, each plain(). */
    public static function lines(string $text): string
    {
        return implode("\n", array_map(TextMeasure::plain(...), preg_split('/\R|\x01/u', mb_scrub($text, 'UTF-8')) ?: []));
    }

    /** @return list<array{bool, bool, bool, string}> of each place where $pattern stands: denied, denied or put off, beside a name, what it is for */
    private static function said(string $pattern, string $text): array
    {
        $said = [];
        foreach (preg_split(self::END, $text) ?: [] as $clause) {
            preg_match_all("/{$pattern}/u", $clause, $found, PREG_OFFSET_CAPTURE);
            foreach ($found[0] as [$words, $at]) {
                [$head, $tail] = [mb_strcut(substr($clause, 0, $at), -self::NEAR), mb_strcut($clause, $at + strlen($words), self::NEAR)];
                [$before, $behind] = [array_last(preg_split(self::AND, $head) ?: ['']), (preg_split(self::AND, $tail) ?: [''])[0]];
                $isDenied = preg_match(self::DENIED, $head) === 1 || preg_match(self::DENIED_BEHIND, $tail) === 1;
                $said[] = [$isDenied, $isDenied || preg_match(self::PUT_OFF, $head) === 1 || preg_match(self::PUT_OFF_BEHIND, $tail) === 1, str_contains($before.$behind, self::NAME), self::isFor($words, $before, $behind)];
            }
        }

        return $said;
    }

    /** The words behind the claim; for «certificate» the word before it; in Japanese and Chinese the signs before it, the nearest first. */
    private static function isFor(string $claim, string $before, string $behind): string
    {
        if (preg_match('/認証|认证|認證/u', $claim) === 1) {
            preg_match_all('/[\p{sc:Latin}\d]+|./u', array_last(preg_split('/[过過得]|[^\p{sc:Han}\p{sc:Katakana}ー\p{sc:Latin}\d]/u', $before) ?: ['']), $signs);

            return implode(' ', array_reverse($signs[0]));
        }

        return str_contains($claim, 'certificat') && preg_match(self::WORD, $before, $word) === 1 ? $word[0] : trim($behind);
    }
}
