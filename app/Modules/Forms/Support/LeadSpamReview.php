<?php

declare(strict_types=1);

namespace App\Modules\Forms\Support;

use App\Modules\Forms\Models\FormSubmission;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Services\SiteCounterBatch;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * «Thư rác chưa xem lại» on «Khách liên hệ»: how many leads were filed in «Thư rác» on arrival, by the
 * automatic filter or held past the website's hourly ceiling («Bị giữ lại»), since this member last opened
 * that tab, without counting leads. «Filed» below means either; unreadSql() also says how many are held.
 *
 *  - The website keeps a running number of the leads filed there (site_counters, metric
 *    ARRIVED, subject 0). SubmitForm raises it by 1 for each one, in the transaction that stores the
 *    lead (SiteCounterBatch writes it as the commit's last write). It is never lowered: a lead
 *    moved out of «Thư rác», trashed or purged still arrived. A lead a member moves into «Thư rác»
 *    themselves does not raise it: the filter did not file it, and that member has just seen it.
 *  - Each member keeps the number as it stood when they last opened the tab (lead_spam_seen). Unread =
 *    the website's number − the member's, never below 0, and never more than the leads the filter
 *    filed that are in «Thư rác» now (filed()): a member who never opened it, or long ago, sees what
 *    is there to look at, not the website's lifetime number.
 *  - The number is not recounted by `counters:reconcile`: the leads it counted may have left
 *    «Thư rác» or been purged since, so there is nothing true to recount it from, and a recount would
 *    lower it. Its one writer runs in the transaction that stores the lead, so it cannot miss one.
 *
 * Holds the request's website and SiteCounterBatch (both scoped): take it from the current container
 * where it is used (`app(...)`), never keep one in an object that outlives the request.
 */
final readonly class LeadSpamReview
{
    public const string ARRIVED = 'forms.spam_arrived';

    /** The most leads unread() counts: a number past it is shown as it. */
    public const int MOST = 10000;

    public function __construct(private SiteCounterBatch $batch, private CurrentSite $current) {}

    /**
     * Whether $lead is one the counter counted and sits in «Thư rác» as it was stored: filed there on
     * arrival (status spam with the flag is_spam: judged by the filter, or held past the website's
     * ceiling, which adds is_held) and untouched since (updated_at still its created_at). A lead a member
     * moves into «Thư rác» gets a later updated_at, so it never reads as filed here, as it never raised
     * the number. A filed lead a member moved out and back (an undone release too) reads as seen.
     * filed() is the same rule in SQL (unreadSql() and markSeen() split it around their bounded scan).
     */
    public static function filedForReview(FormSubmission $lead): bool
    {
        return $lead->status === 'spam' && $lead->is_spam
            && $lead->created_at !== null && $lead->updated_at !== null && $lead->created_at->equalTo($lead->updated_at);
    }

    /**
     * filedForReview() on a lead query.
     *
     * @param  Builder<FormSubmission>  $leads
     * @return Builder<FormSubmission>
     */
    public static function filed(Builder $leads): Builder
    {
        return $leads->where('form_submissions.status', 'spam')->whereRaw('form_submissions.is_spam')
            ->whereColumn('form_submissions.updated_at', 'form_submissions.created_at');
    }

    /** A lead was stored: one filed for review raises the website's number when the transaction commits. */
    public function received(FormSubmission $lead): void
    {
        if (self::filedForReview($lead) && $this->current->hasId()) {
            $this->batch->add($this->current->id(), [self::ARRIVED => 1]);
        }
    }

    /** How many leads filed for review this member has not seen yet: one statement. */
    public function unread(int $userId): int
    {
        [$sql, $bindings] = $this->unreadSql($userId);

        return self::unreadOf(DB::scalar($sql, $bindings))['n'];
    }

    /** @return array{n: int, held: int} unreadSql()'s value, read: the leads waiting, and how many of them are held */
    public static function unreadOf(mixed $value): array
    {
        $parts = explode(',', Cast::string($value));

        return ['n' => max(0, Cast::int($parts[0])), 'held' => max(0, Cast::int($parts[1] ?? 0))];
    }

    /**
     * unread() and how many of those leads are held, as one scalar SQL expression ("unread,held": read
     * it with unreadOf()), to read beside other figures in one statement (the leads screen reads it with
     * its group counts). It takes the website's number less the member's mark (two rows by their unique
     * keys), then the newest leads filed in «Thư rác» now, counted only up to that difference (none at
     * all when it is 0) and never past MOST.
     *
     * The scan is bounded too: only the MOST newest leads in «Thư rác» are read, in the order of the
     * status index, and filed()'s two other conditions are checked on those. Without that bound, a
     * website whose «Thư rác» holds mostly leads members moved there would be read in full on every
     * render while the difference is above what is filed. A filed lead older than the MOST newest in
     * «Thư rác» is not counted, as the screen's own group counts stop at the same number.
     *
     * @param  Builder<FormSubmission>|null  $leads  the leads a screen may show (the kept ones by default)
     * @return array{0: string, 1: list<int|string>} the SQL and its bindings
     */
    public function unreadSql(int $userId, ?Builder $leads = null): array
    {
        [$diff, $diffBindings] = $this->diffSql($userId);
        $newest = self::newestSpam($leads, ['form_submissions.is_spam', 'form_submissions.is_held', 'form_submissions.created_at', 'form_submissions.updated_at', 'form_submissions.ulid']);

        return [
            "SELECT count(*)::text || ',' || (count(*) FILTER (WHERE filed_now.is_held))::text FROM (SELECT newest.is_held FROM (".$newest->toSql().') AS newest'
                .' WHERE newest.is_spam AND newest.updated_at = newest.created_at'
                .' ORDER BY newest.created_at DESC, newest.ulid DESC LIMIT LEAST('.$diff.', '.self::MOST.')) AS filed_now',
            [...self::bindings($newest->getBindings()), ...$diffBindings],
        ];
    }

    /**
     * How many leads sent in the last hour are still held, as one scalar SQL expression (the band on top
     * of «Thư rác»): counted on that hour's leads in «Thư rác», the MOST newest at most, in the order of the
     * status index.
     *
     * @param  Builder<FormSubmission>|null  $leads  the leads a screen may show (the kept ones by default)
     * @return array{0: string, 1: list<int|string>} the SQL and its bindings
     */
    public static function heldLastHourSql(?Builder $leads = null): array
    {
        $newest = self::newestSpam($leads, ['form_submissions.is_held'])
            ->where('form_submissions.created_at', '>=', CarbonImmutable::now()->subHour()->toIso8601String());

        return ['SELECT count(*) FROM ('.$newest->toSql().') AS newest WHERE newest.is_held', self::bindings($newest->getBindings())];
    }

    /**
     * The member opened «Thư rác»: what the website has filed so far counts as seen, as of now. One
     * upsert (two members, or two tabs of one, never lose a write; the number kept never goes back),
     * which reads in the same statement what the member had not seen until now: «Mới vào» marks at
     * most that many of the newest filed leads, looked for among the MOST newest in «Thư rác» only
     * (as unreadSql() counts them). Returns whether they had opened it before and when;
     * how many they had not seen (the website's number less their mark, at most MOST); and the oldest
     * of the newest `waiting` filed leads by (created_at, ulid), null when fewer are filed now.
     *
     * @param  Builder<FormSubmission>|null  $leads  the leads a screen may show (the kept ones by default)
     * @return array{seen: bool, at: CarbonImmutable|null, waiting: int, floor: array{at: CarbonImmutable, ulid: string}|null}
     */
    public function markSeen(int $userId, ?Builder $leads = null): array
    {
        $site = $this->current->id();
        [$diff, $diffBindings] = $this->diffSql($userId);
        $newest = self::newestSpam($leads, ['form_submissions.is_spam', 'form_submissions.created_at', 'form_submissions.updated_at', 'form_submissions.ulid']);
        $row = (array) DB::selectOne(
            'WITH waiting AS (SELECT LEAST('.$diff.', '.self::MOST.') AS n),
            prev AS (SELECT spam_seen_at FROM lead_spam_seen WHERE site_id = ? AND user_id = ?),
            oldest_new AS (SELECT newest.created_at, newest.ulid FROM ('.$newest->toSql().') AS newest
                WHERE newest.is_spam AND newest.updated_at = newest.created_at
                ORDER BY newest.created_at DESC, newest.ulid DESC
                LIMIT LEAST((SELECT n FROM waiting), 1) OFFSET GREATEST((SELECT n FROM waiting) - 1, 0)),
            up AS (
                INSERT INTO lead_spam_seen (site_id, user_id, spam_seen_count, spam_seen_at, created_at, updated_at)
                VALUES (?, ?, coalesce((SELECT value FROM site_counters WHERE site_id = ? AND metric = ? AND subject_id = 0), 0), now(), now(), now())
                ON CONFLICT (site_id, user_id) DO UPDATE
                    SET spam_seen_count = GREATEST(lead_spam_seen.spam_seen_count, EXCLUDED.spam_seen_count),
                        spam_seen_at = EXCLUDED.spam_seen_at, updated_at = EXCLUDED.updated_at
                RETURNING 1
            )
            SELECT (SELECT spam_seen_at FROM prev) AS before, (SELECT n FROM waiting) AS waiting,
                (SELECT created_at FROM oldest_new) AS floor_at, (SELECT ulid FROM oldest_new) AS floor_ulid, (SELECT count(*) FROM up) AS written',
            [...$diffBindings, $site, $userId, ...self::bindings($newest->getBindings()), $site, $userId, $site, self::ARRIVED],
        );
        $before = $row['before'] ?? null;
        $floorAt = $row['floor_at'] ?? null;
        $floorUlid = $row['floor_ulid'] ?? null;

        return [
            'seen' => $before !== null,
            'at' => $before !== null ? CarbonImmutable::parse(Cast::string($before))->utc() : null,
            'waiting' => max(0, Cast::int($row['waiting'] ?? 0)),
            'floor' => $floorAt !== null && $floorUlid !== null ? ['at' => CarbonImmutable::parse(Cast::string($floorAt))->utc(), 'ulid' => Cast::string($floorUlid)] : null,
        ];
    }

    /**
     * The MOST newest leads in «Thư rác» among $leads, in the order of the status index (newest first,
     * ulid breaking ties): the bounded set unreadSql() and markSeen() check filed()'s other two
     * conditions on, so neither reads more than MOST rows however many «Thư rác» holds.
     *
     * @param  Builder<FormSubmission>|null  $leads  the leads a screen may show (the kept ones by default)
     * @param  list<string>  $columns
     */
    private static function newestSpam(?Builder $leads, array $columns): QueryBuilder
    {
        return ($leads ?? FormSubmission::query()->whereNull('form_submissions.deleted_at'))
            ->where('form_submissions.status', 'spam')->toBase()->select($columns)
            ->orderByDesc('form_submissions.created_at')->orderByDesc('form_submissions.ulid')->limit(self::MOST);
    }

    /**
     * The website's number less the member's mark, never below 0: two rows by their unique keys.
     *
     * @return array{0: string, 1: list<int|string>}
     */
    private function diffSql(int $userId): array
    {
        $site = $this->current->id();

        return [
            'GREATEST(coalesce((SELECT value FROM site_counters WHERE site_id = ? AND metric = ? AND subject_id = 0), 0)
                - coalesce((SELECT spam_seen_count FROM lead_spam_seen WHERE site_id = ? AND user_id = ?), 0), 0)',
            [$site, self::ARRIVED, $site, $userId],
        ];
    }

    /**
     * A lead query's bindings (ids, the website, a status), as the raw statement takes them.
     *
     * @param  array<mixed>  $bindings
     * @return list<int|string>
     */
    private static function bindings(array $bindings): array
    {
        return array_values(array_map(fn (mixed $value): int|string => is_int($value) ? $value : Cast::string($value), $bindings));
    }
}
