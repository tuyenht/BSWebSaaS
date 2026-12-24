<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use App\Modules\Shared\Contracts\AiUsageBook;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Entitlement\Entitlement;
use Illuminate\Support\Facades\DB;

/**
 * The current website's monthly AI word quota (FeatureRegistry `ai.words_monthly`, pooled: the sum
 * over its customer's websites that Entitlement::featureValueExpression() reads, config
 * bs-ai.words_monthly where a plan names no number; no website override) and what its subscription
 * used this month: the
 * POOLED book of every website of the customer (ai_usage_monthly through ai_usage_pool(), owner
 * decision 1), month by calendar month in Asia/Ho_Chi_Minh (Shared\Contracts\AiUsageBook::period(),
 * owner decision 9). A word is a source word sent to the AI provider.
 *
 *  - state(): the month's pooled use, the limit and the customer's live credit lots (words bought once,
 *    spent after the allowance) in ONE statement (the limit read in SQL beside the use). What is left is
 *    the room the ledger holds against: what the allowance has not paid yet, plus the lots. The units a
 *    running part holds are not «used» here: AiGateway::reserve() checks them.
 *  - words(): how many words a list of texts counts.
 *  - charge() / refund(): the P0 per-website book (`ai_word_usage`), kept for its tests until the
 *    contract step drops that table. Nothing charges it any more: the translate gateway holds and
 *    settles through Shared\Contracts\AiUsageBook (Admin\Support\Ai\AiQuotaBook) since migration
 *    2108_01_01_000200, which copied the running month of `ai_word_usage` into the pool. charge()
 *    adds the words in one INSERT … ON CONFLICT DO UPDATE that refuses to go past the limit, never
 *    read then written (D15); refund() is an atomic decrement, never below 0.
 *  - The website is the current tenant context; without one every method throws.
 *
 * Resolves its request-scoped collaborators at each call; holds no state.
 */
final readonly class AiWordQuota
{
    public const string FEATURE = 'ai.words_monthly';

    /** Code points of Thai, Lao, Khmer, Myanmar… counted as one word (a word averages 4–6 with its marks). */
    public const int SCRIPT_CHARS = 4;

    /** A part longer than this many characters counts one word per this many, rounded up. */
    public const int PART_CHARS = 24;

    /** A list of texts counts at least one word per this many characters as sent (markup included). */
    public const int RAW_CHARS = 16;

    /**
     * The words of this month: `used` by the subscription's websites together, `from_lots` the part of
     * them credit lots paid, `limit` the month's allowance, `lots_left` what the live lots still hold,
     * and what is `left` of both (never below 0).
     *
     * `limit` never includes the lots, and it is what AiGateway::reserve() takes: the ledger adds the
     * lots itself, so a limit raised by them would count them twice and leave them unspent.
     *
     * @param  string|null  $period  the month to read (period()); the running one when null
     * @return array{used: int, limit: int, left: int, from_lots: int, lots_left: int}
     */
    public function state(?string $period = null): array
    {
        $entitlement = app(Entitlement::class);
        [$limitSql, $limitBindings] = $entitlement->featureValueExpression(self::FEATURE);
        $row = (array) DB::selectOne(
            "SELECT ({$limitSql}) AS lim, p.used, p.from_lots, p.lots_left FROM public.ai_usage_pool(?::date, 'words') AS p",
            [...$limitBindings, $period ?? $this->period()],
        );
        $used = Cast::int($row['used'] ?? 0);
        $fromLots = Cast::int($row['from_lots'] ?? 0);
        $lotsLeft = Cast::int($row['lots_left'] ?? 0);
        $limit = max(0, Cast::int($entitlement->valueFrom($row['lim'] ?? null, self::FEATURE)));

        return [
            'used' => $used,
            'limit' => $limit,
            'left' => max(0, $limit - ($used - $fromLots)) + $lotsLeft,
            'from_lots' => $fromLots,
            'lots_left' => $lotsLeft,
        ];
    }

    /**
     * The plan gives no AI words and no paid lot stands in for it: what AI does is out of the plan.
     *
     * @param  array{used: int, limit: int, left: int, from_lots: int, lots_left: int}  $state
     */
    public static function none(array $state): bool
    {
        return $state['limit'] <= 0 && $state['left'] <= 0;
    }

    /**
     * $state once the ledger answered that the month's use is now $used: the allowance pays first, then
     * the lots, as the ledger does. Computed, never read again: a paid call's answer must not depend on
     * one more query. For display only: a lot or an allowance changed during the call shows at the next
     * read, and a use lower than before is a month that has just turned, counted from nothing.
     *
     * @param  array{used: int, limit: int, left: int, from_lots: int, lots_left: int}  $state  read before the call
     * @return array{used: int, limit: int, left: int, from_lots: int, lots_left: int}
     */
    public static function charged(array $state, int $used): array
    {
        [$before, $paid] = $used < $state['used'] ? [0, 0] : [$state['used'], $state['from_lots']];
        $room = max(0, $state['limit'] - ($before - $paid));
        $byLots = min($state['lots_left'], max(0, $used - $before - $room));
        $fromLots = $paid + $byLots;
        $lotsLeft = $state['lots_left'] - $byLots;

        return [
            'used' => $used,
            'limit' => $state['limit'],
            'left' => max(0, $state['limit'] - ($used - $fromLots)) + $lotsLeft,
            'from_lots' => $fromLots,
            'lots_left' => $lotsLeft,
        ];
    }

    /**
     * Count $words against this month, only while the month's total stays within $limit: the new total,
     * or null when it would go past (nothing is counted then). $period names the month (period(), read
     * once by a caller that later refunds, so a call crossing the month's midnight charges and refunds
     * the same month); the running one when null. $limit may be the customer's pool, wider than an int (the
     * sum over its websites): it is compared as a bigint, capped at the most the month's count (an int
     * column) can hold, so a total past that is refused rather than failing the statement.
     */
    public function charge(int $words, int $limit, ?string $period = null): ?int
    {
        $period ??= $this->period();
        if ($words <= 0) {
            return $this->state($period)['used'];
        }

        // No row yet: inserted only when the words alone fit. A row already there: updated only when
        // its count plus the words fits (ON CONFLICT re-reads the newest committed value).
        $row = DB::selectOne(
            'INSERT INTO ai_word_usage (site_id, period, words_used, created_at, updated_at)
            SELECT ?, ?::date, ?::int, now(), now() WHERE ?::bigint <= least(?::bigint, 2147483647)
            ON CONFLICT (site_id, period) DO UPDATE SET words_used = ai_word_usage.words_used + EXCLUDED.words_used, updated_at = now()
                WHERE ai_word_usage.words_used::bigint + EXCLUDED.words_used <= least(?::bigint, 2147483647)
            RETURNING words_used',
            [app(CurrentSite::class)->id(), $period, $words, $words, $limit, $limit],
        );

        return is_object($row) ? Cast::int($row->words_used ?? null) : null;
    }

    /**
     * Give back $words charged to the month $period (from period(), read before the charge, so a call
     * that crosses midnight at the month's end refunds the month it charged). Never below 0.
     */
    public function refund(int $words, string $period): void
    {
        if ($words <= 0) {
            return;
        }
        DB::update(
            'UPDATE ai_word_usage SET words_used = GREATEST(0, words_used - ?::int), updated_at = now() WHERE site_id = ? AND period = ?::date',
            [$words, app(CurrentSite::class)->id(), $period],
        );
    }

    /** The first day of the quota's running month (AiUsageBook::period(): Asia/Ho_Chi_Minh), Y-m-d. */
    public function period(): string
    {
        return app(AiUsageBook::class)->period();
    }

    /**
     * The month's words as the bar says them: the chip, its tooltip, and whether few are left. The
     * tooltip's «đã dùng» is what the month's allowance paid, beside the allowance; what is left counts
     * the paid lots too.
     *
     * @param  array{used: int, limit: int, left: int, from_lots: int, lots_left: int}  $state
     * @return array{quota: string, quotaTip: string, low: bool}
     */
    public static function labels(array $state): array
    {
        $left = number_format($state['left'], 0, ',', '.');

        return [
            'quota' => Cast::string(__($state['left'] > 0 ? 'entries.ai.quota' : 'entries.ai.quota_out', ['left' => $left])),
            'quotaTip' => Cast::string(__($state['lots_left'] > 0 ? 'entries.ai.quota_tip_lots' : 'entries.ai.quota_tip', [
                'limit' => number_format($state['limit'], 0, ',', '.'),
                'used' => number_format($state['used'] - $state['from_lots'], 0, ',', '.'),
                'left' => $left,
                'lots' => number_format($state['lots_left'], 0, ',', '.'),
            ])),
            'low' => self::low($state),
        ];
    }

    /**
     * Whether few words are left, the one rule of the «sắp hết» colour: a fifth or less of what the month
     * had (the paid words counted), or fewer than one «Gợi ý tiêu đề & mô tả» holds. It stops nothing.
     *
     * @param  array{used: int, limit: int, left: int, from_lots: int, lots_left: int}  $state
     */
    public static function low(array $state): bool
    {
        return $state['limit'] + $state['from_lots'] + $state['lots_left'] >= $state['left'] * 5
            || $state['left'] < AiSeoRun::units();
    }

    /**
     * How many words a list of texts holds: formatted text read without its markup and entities, words
     * split on white space (Vietnamese syllables count one each, as a reader counts them). Scripts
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
    public static function words(array $texts): int
    {
        $count = 0;
        $length = 0;
        foreach ($texts as $text) {
            $text = mb_scrub($text, 'UTF-8');
            $length += mb_strlen($text);
            $plain = html_entity_decode(strip_tags(str_replace('<', ' <', $text)), ENT_QUOTES | ENT_HTML5);
            // each character of a script without spaces stands apart, then a run of the abugidas counts
            // per SCRIPT_CHARS letters
            $plain = (string) preg_replace('/([\p{Han}\p{Hiragana}\p{Katakana}\p{Yi}\x{FF21}-\x{FF3A}\x{FF41}-\x{FF5A}\x{FF10}-\x{FF19}])/u', ' $1 ', $plain);
            $plain = (string) preg_replace_callback(
                '/[\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}\p{Tibetan}\p{Javanese}\p{Balinese}\p{Tai_Viet}\p{Tai_Tham}]+/u',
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
