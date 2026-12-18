<?php

declare(strict_types=1);

namespace App\Modules\Forms\Support;

use App\Modules\Forms\Models\FormSubmission;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Services\SiteCounterBatch;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * «Thư rác chưa xem lại» on «Khách liên hệ»: how many leads the automatic filter filed in «Thư rác»
 * since this member last opened that tab, without counting leads.
 *
 *  - The website keeps a running number of the leads the filter filed there (site_counters, metric
 *    ARRIVED, subject 0). SubmitForm raises it by 1 for each one, in the transaction that stores the
 *    lead (SiteCounterBatch writes it as the commit's last write). It is never lowered: a lead
 *    moved out of «Thư rác», trashed or purged still arrived. A lead a member moves into «Thư rác»
 *    themselves does not raise it: the filter did not file it, and that member has just seen it.
 *  - Each member keeps the number as it stood when they last opened the tab (lead_spam_seen). Unread =
 *    the website's number − the member's, never below 0; a member who never opened it has the whole
 *    number unread.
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

    public function __construct(private SiteCounterBatch $batch, private CurrentSite $current) {}

    /**
     * Whether a person should look at $lead in «Thư rác» because the platform put it there. Today that
     * is a lead the automatic filter filed. A lead held back because the website took too many at once
     * joins here when that status exists: it raises ARRIVED through received() like a filtered one,
     * and the band's split («X bị giữ lại…, Y do bộ lọc») then reads its own number beside this one.
     */
    public static function filedForReview(FormSubmission $lead): bool
    {
        return $lead->status === 'spam' && $lead->is_spam;
    }

    /** A lead was stored: one filed for review raises the website's number when the transaction commits. */
    public function received(FormSubmission $lead): void
    {
        if (self::filedForReview($lead) && $this->current->hasId()) {
            $this->batch->add($this->current->id(), [self::ARRIVED => 1]);
        }
    }

    /** How many leads filed for review this member has not seen yet: one statement, no count of leads. */
    public function unread(int $userId): int
    {
        [$sql, $bindings] = $this->unreadSql($userId);

        return max(0, Cast::int(DB::scalar($sql, $bindings)));
    }

    /**
     * unread() as one scalar SQL expression, to read beside other figures in one statement (the
     * leads screen reads it with its group counts): two rows by their unique keys.
     *
     * @return array{0: string, 1: list<int|string>} the SQL and its bindings
     */
    public function unreadSql(int $userId): array
    {
        $site = $this->current->id();

        return [
            'SELECT GREATEST(coalesce((SELECT value FROM site_counters WHERE site_id = ? AND metric = ? AND subject_id = 0), 0)
                - coalesce((SELECT spam_seen_count FROM lead_spam_seen WHERE site_id = ? AND user_id = ?), 0), 0)',
            [$site, self::ARRIVED, $site, $userId],
        ];
    }

    /**
     * The member opened «Thư rác»: what the website has filed so far counts as seen, as of now. One
     * upsert (two members, or two tabs of one, never lose a write; the number kept never goes back).
     *
     * @return array{seen: bool, at: CarbonImmutable|null} whether they had opened it before, and when
     *                                                     (read in the same statement, before it is moved)
     */
    public function markSeen(int $userId): array
    {
        $site = $this->current->id();
        $row = (array) DB::selectOne(
            'WITH prev AS (SELECT spam_seen_at FROM lead_spam_seen WHERE site_id = ? AND user_id = ?),
            up AS (
                INSERT INTO lead_spam_seen (site_id, user_id, spam_seen_count, spam_seen_at, created_at, updated_at)
                VALUES (?, ?, coalesce((SELECT value FROM site_counters WHERE site_id = ? AND metric = ? AND subject_id = 0), 0), now(), now(), now())
                ON CONFLICT (site_id, user_id) DO UPDATE
                    SET spam_seen_count = GREATEST(lead_spam_seen.spam_seen_count, EXCLUDED.spam_seen_count),
                        spam_seen_at = EXCLUDED.spam_seen_at, updated_at = EXCLUDED.updated_at
                RETURNING 1
            )
            SELECT (SELECT spam_seen_at FROM prev) AS before, (SELECT count(*) FROM up) AS written',
            [$site, $userId, $site, $userId, $site, self::ARRIVED],
        );
        $before = $row['before'] ?? null;

        return ['seen' => $before !== null, 'at' => $before !== null ? CarbonImmutable::parse(Cast::string($before))->utc() : null];
    }
}
