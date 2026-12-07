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
 *    the second is refused. The row stays locked until the caller's transaction ends, so a caller
 *    around a slow call charges AFTER it (EntryAiTranslation: the words are held in the cache beside
 *    the call, Shared\Ai\AiGateway::reserve, and charged with the write), and the parts of one
 *    website running side by side wait on the row only for the moment between a charge and its
 *    commit. The month's FIRST charge inserts the row, whose foreign key holds
 *    the website's `sites` row FOR KEY SHARE until commit: a website change that locks that row
 *    (primary domain, default language) waits for that one call, once a month.
 *  - refund(): gives words back to the month a charge was made in (an atomic decrement, never below 0).
 *  - The website is named explicitly (site_id = ?) on top of RLS, from the current tenant context;
 *    without one every method throws (CurrentSite::id()).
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
     * The words of this month: used, the limit and what is left (never below 0).
     *
     * @param  string|null  $period  the month to read (period()); the running one when null
     * @return array{used: int, limit: int, left: int}
     */
    public function state(?string $period = null): array
    {
        $entitlement = app(Entitlement::class);
        [$limitSql, $limitBindings] = $entitlement->featureValueExpression(self::FEATURE);
        $row = (array) DB::selectOne(
            "SELECT (SELECT words_used FROM ai_word_usage WHERE site_id = ? AND period = ?::date) AS used, ({$limitSql}) AS lim",
            [app(CurrentSite::class)->id(), $period ?? $this->period(), ...$limitBindings],
        );
        $used = Cast::int($row['used'] ?? 0);
        $limit = max(0, Cast::int($entitlement->valueFrom($row['lim'] ?? null, self::FEATURE)));

        return ['used' => $used, 'limit' => $limit, 'left' => max(0, $limit - $used)];
    }

    /**
     * Count $words against this month, only while the month's total stays within $limit: the new total,
     * or null when it would go past (nothing is counted then). $period names the month (period(), read
     * once by a caller that later refunds, so a call crossing the month's midnight charges and refunds
     * the same month); the running one when null.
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
            SELECT ?, ?::date, ?::int, now(), now() WHERE ?::int <= ?::int
            ON CONFLICT (site_id, period) DO UPDATE SET words_used = ai_word_usage.words_used + EXCLUDED.words_used, updated_at = now()
                WHERE ai_word_usage.words_used + EXCLUDED.words_used <= ?::int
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
