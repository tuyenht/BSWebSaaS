<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use App\Modules\Shared\Ai\AiWords;
use App\Modules\Shared\Contracts\AiUsageBook;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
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
 *    spent after the allowance) in ONE statement (AiBookMeter, which «Gói & mức dùng» reads too: the
 *    limit in SQL beside the use). What is left is the room the ledger holds against: what the allowance
 *    has not paid yet, plus the lots. The units a running part holds are not «used» here:
 *    AiGateway::reserve() checks them.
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

    /** A part longer than this many characters counts one word per this many (AiWords). */
    public const int PART_CHARS = AiWords::PART_CHARS;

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
        return app(AiBookMeter::class)->pool('words', $period);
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
            'left' => AiBookMeter::left($state['limit'], $used, $fromLots, $lotsLeft),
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
     * How many words a list of texts holds, as AiWords counts them for every AI job.
     *
     * @param  list<string>  $texts
     */
    public static function words(array $texts): int
    {
        return AiWords::count($texts);
    }
}
