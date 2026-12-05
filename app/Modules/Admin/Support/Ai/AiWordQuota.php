<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Entitlement\Entitlement;
use Illuminate\Support\Facades\DB;

/**
 * The current website's monthly AI word quota (FeatureRegistry `ai.words_monthly`: a staff override,
 * else the plan's, else config bs-ai.words_monthly) and what it used this month (`ai_word_usage`,
 * the month of the website's own time zone). A word is a source word sent to the AI provider.
 *
 *  - state(): the month's use and limit in ONE statement (the limit read in SQL beside the use).
 *  - charge(): adds the words in one INSERT … ON CONFLICT DO UPDATE that refuses to go past the
 *    limit (`WHERE words_used + n <= limit`), never read then written (D15). Two requests racing for
 *    the last words queue on the month's row (ON CONFLICT re-reads the newest committed value) and
 *    the second is refused. The row stays locked until the caller's transaction ends: a caller that
 *    reserves before a slow call (EntryAiTranslation) lets only one call of the website run at a time
 *    (its own lock), so no other request of that website waits on the row.
 *  - refund(): gives words back to the month a charge was made in (an atomic decrement, never below 0).
 *  - The website is named explicitly (site_id = ?) on top of RLS, from the current tenant context;
 *    without one every method throws (CurrentSite::id()).
 *
 * Resolves its request-scoped collaborators at each call; holds no state.
 */
final readonly class AiWordQuota
{
    public const string FEATURE = 'ai.words_monthly';

    /** Letters of Thai, Lao, Khmer or Myanmar counted as one word (their words average 4–6 letters). */
    public const int SCRIPT_CHARS = 4;

    /**
     * The words of this month: used, the limit and what is left (never below 0).
     *
     * @return array{used: int, limit: int, left: int}
     */
    public function state(): array
    {
        $entitlement = app(Entitlement::class);
        [$limitSql, $limitBindings] = $entitlement->featureValueExpression(self::FEATURE);
        $row = (array) DB::selectOne(
            "SELECT (SELECT words_used FROM ai_word_usage WHERE site_id = ? AND period = ?::date) AS used, ({$limitSql}) AS lim",
            [app(CurrentSite::class)->id(), $this->period(), ...$limitBindings],
        );
        $used = Cast::int($row['used'] ?? 0);
        $limit = max(0, Cast::int($entitlement->valueFrom($row['lim'] ?? null, self::FEATURE)));

        return ['used' => $used, 'limit' => $limit, 'left' => max(0, $limit - $used)];
    }

    /**
     * Count $words against this month, only while the month's total stays within $limit: the new total,
     * or null when it would go past (nothing is counted then).
     */
    public function charge(int $words, int $limit): ?int
    {
        if ($words <= 0) {
            return $this->state()['used'];
        }

        // No row yet: inserted only when the words alone fit. A row already there: updated only when
        // its count plus the words fits (ON CONFLICT re-reads the newest committed value).
        $row = DB::selectOne(
            'INSERT INTO ai_word_usage (site_id, period, words_used, created_at, updated_at)
            SELECT ?, ?::date, ?::int, now(), now() WHERE ?::int <= ?::int
            ON CONFLICT (site_id, period) DO UPDATE SET words_used = ai_word_usage.words_used + EXCLUDED.words_used, updated_at = now()
                WHERE ai_word_usage.words_used + EXCLUDED.words_used <= ?::int
            RETURNING words_used',
            [app(CurrentSite::class)->id(), $this->period(), $words, $words, $limit, $limit],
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

    /** The first day of the website's running month (its own time zone), Y-m-d. */
    public function period(): string
    {
        return app(SiteTime::class)->now()->startOfMonth()->toDateString();
    }

    /**
     * How many words a list of texts holds: formatted text read without its markup and entities, words
     * split on white space (Vietnamese syllables count one each, as a reader counts them). Scripts
     * written without spaces would pass as one «word» per sentence, so they are counted by character:
     * every Chinese character, kana and fullwidth letter is a word (Japanese, Chinese), and every
     * SCRIPT_CHARS letters of Thai, Lao, Khmer or Myanmar make one, a part rounded up. A part with no
     * letter or digit is not a word.
     *
     * @param  list<string>  $texts
     */
    public static function words(array $texts): int
    {
        $count = 0;
        foreach ($texts as $text) {
            $plain = html_entity_decode(strip_tags(str_replace('<', ' <', $text)), ENT_QUOTES | ENT_HTML5);
            // each character of a script without spaces stands apart, then a run of the abugidas counts
            // per SCRIPT_CHARS letters
            $plain = (string) preg_replace('/([\p{Han}\p{Hiragana}\p{Katakana}\x{FF21}-\x{FF3A}\x{FF41}-\x{FF5A}\x{FF10}-\x{FF19}])/u', ' $1 ', $plain);
            $plain = (string) preg_replace_callback(
                '/[\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}]+/u',
                static fn (array $run): string => ' '.str_repeat('w ', (int) ceil(mb_strlen($run[0]) / self::SCRIPT_CHARS)),
                $plain,
            );
            $parts = preg_split('/[\s\x{00A0}\x{200B}\x{3000}]+/u', $plain, -1, PREG_SPLIT_NO_EMPTY);
            // a part with no letter or digit (a lone «。», «—» or «•») is not a word
            $count += count(preg_grep('/[\p{L}\p{N}]/u', is_array($parts) ? $parts : []) ?: []);
        }

        return $count;
    }
}
