<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Tracking\Consent;

use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteTime;
use Illuminate\Support\Facades\DB;

/**
 * The daily tally of the website's stored consent choices (consent_choice_daily), for the admin's
 * «Lượt chọn 30 ngày qua». Every call works on the website in context (RLS, and an explicit site_id).
 *
 * A stored choice counts once, on the website's calendar day (DAY), by what the visitor ended up
 * allowing out of what the banner offered (OUTCOME): never by the raw choices, since the banner's
 * script sends false for a group without a tool and for ads under GPC. The one SQL classification
 * serves the live count (record()) and the rebuild from the records (rebuild()), so the two cannot
 * drift apart by code.
 *
 * Kept up by POST /_consent: record() runs right after the record's insert, in the same transaction
 * and after the visitor's advisory lock (lock order: advisory lock, then the day's row — no
 * deadlock), so the record and its count commit or roll back together. A choice that
 * stores nothing counts nothing. Past the hourly ceiling, a choice that also grants what was not
 * granted is stored as the withdrawal alone and counts as one, while one that only takes consent back
 * is stored, and counts, as it was sent. On a page that does not show the current notice, whatever a
 * choice that keeps or adds a group takes back, or a full withdrawal under a version no record names,
 * is stored, and counts, as a withdrawal.
 * `consent:reconcile-choices` calls rebuild(); `consent:prune` removes days past KEEP_DAYS. A later change of the website's timezone files new
 * choices under the new clock; only a rebuild moves the days already counted.
 */
final readonly class ConsentChoiceTally
{
    /** Days of tallies kept, today included (the website's calendar). */
    public const int KEEP_DAYS = 90;

    /** The counters a choice may land in, in the order the admin shows the shares. */
    public const array SHARES = ['accepted', 'rejected', 'customized'];

    /** Every counter, withdrawals (not part of the shares) last. */
    public const array COUNTERS = [...self::SHARES, 'withdrawn'];

    /** The website's calendar day of a record `r`; binds the website's timezone. */
    public const string DAY = '(r.created_at at time zone ?)::date';

    /**
     * What a record `r` answering notice `n` counts as, in this order:
     *  1. a withdrawal (source withdraw): withdrawn — never folded into the refusals;
     *  2. the browser's GPC signal on its own (source gpc): nothing;
     *  3. nothing allowed: rejected (also «Đồng ý» when GPC left nothing to allow);
     *  4. every offered group allowed: accepted. Offered = the groups the notice's snapshot names
     *     tools for (`text->'tools'`, an object; a notice naming none offers nothing), less ads when
     *     the visitor's browser sent GPC;
     *  5. anything else: customized.
     * NULL for a record that counts nowhere. Reads no bind.
     */
    public const string OUTCOME = <<<'SQL'
        case
            when r.source = 'withdraw' then 'withdrawn'
            when r.source = 'gpc' then null
            when r.choices = '{"analytics": false, "ads": false, "functional": false}'::jsonb then 'rejected'
            when not exists (
                select 1
                from jsonb_object_keys(case when jsonb_typeof(n.text -> 'tools') = 'object' then n.text -> 'tools' else '{}'::jsonb end) as offered (grp)
                where not (r.gpc and offered.grp = 'ads')
                  and (r.choices -> offered.grp) is distinct from 'true'::jsonb
            ) then 'accepted'
            else 'customized'
        end
        SQL;

    /** Binds: timezone, site id, record id. */
    private const string RECORD = 'insert into consent_choice_daily as d (site_id, day, accepted, rejected, customized, withdrawn)
        select r.site_id, '.self::DAY.",
               (c.outcome = 'accepted')::int, (c.outcome = 'rejected')::int, (c.outcome = 'customized')::int, (c.outcome = 'withdrawn')::int
        from consent_records r
        join consent_notices n on n.site_id = r.site_id and n.id = r.notice_id
        cross join lateral (select ".self::OUTCOME.' as outcome) c
        where r.site_id = ? and r.id = ? and c.outcome is not null
        on conflict (site_id, day) do update set
            accepted = d.accepted + excluded.accepted, rejected = d.rejected + excluded.rejected,
            customized = d.customized + excluded.customized, withdrawn = d.withdrawn + excluded.withdrawn,
            updated_at = now()';

    /**
     * Each day's counts from the records made since a day's start: notice by notice (a website has a
     * few), each one range of the (site_id, notice_id, created_at) index, as consent:prune walks them.
     * Binds: first day, timezone, timezone, site id.
     */
    private const string REBUILD = "select c.day::text as day,
            count(*) filter (where c.outcome = 'accepted')::int as accepted,
            count(*) filter (where c.outcome = 'rejected')::int as rejected,
            count(*) filter (where c.outcome = 'customized')::int as customized,
            count(*) filter (where c.outcome = 'withdrawn')::int as withdrawn
        from consent_notices n
        cross join lateral (
            select r.created_at, r.choices, r.gpc, r.source
            from consent_records r
            where r.site_id = n.site_id and r.notice_id = n.id and r.created_at >= ((?::date)::timestamp at time zone ?)
        ) r
        cross join lateral (select ".self::DAY.' as day, '.self::OUTCOME.' as outcome) c
        where n.site_id = ? and c.outcome is not null
        group by c.day
        order by c.day';

    public function __construct(private CurrentSite $site, private SiteTime $time) {}

    /** Counts the website's stored record $recordId on its day; a record that counts nowhere (or of another website) writes nothing. */
    public function record(int $recordId): void
    {
        DB::insert(self::RECORD, [$this->time->zone(), $this->site->id(), $recordId]);
    }

    /**
     * Sets every day of the last $days website days (today included) to what the records say, and
     * removes the window's days no counted record is left for; with $dryRun, only compares, locking
     * nothing, so a choice being stored meanwhile never waits for the preview. A real run locks the
     * window's rows first, so a choice being stored meanwhile either has committed (and is read) or
     * waits and adds to the rebuilt count. A day with no row yet has nothing to lock: every choice
     * stored on it while the run counts is overwritten by the rebuilt count. On the first fill that
     * is today, so the preview afterwards shows the day and a second run puts it right.
     *
     * @return list<array{day: string, stored: array{int, int, int, int}, records: array{int, int, int, int}}> the days that differed, in day order
     */
    public function rebuild(int $days, bool $dryRun): array
    {
        $siteId = $this->site->id();
        $zone = $this->time->zone();
        $from = Cast::string(DB::scalar('select ((now() at time zone ?)::date - ?::int + 1)::text', [$zone, max(1, $days)]));

        $stored = [];
        $rows = ConsentChoiceDaily::query()
            ->select(['day', ...self::COUNTERS])
            ->where('day', '>=', $from)
            ->orderBy('day')
            ->when(! $dryRun, static fn ($query) => $query->lockForUpdate())
            ->get();
        foreach ($rows as $row) {
            $stored[$row->day->toDateString()] = [$row->accepted, $row->rejected, $row->customized, $row->withdrawn];
        }

        $counted = [];
        foreach (DB::select(self::REBUILD, [$from, $zone, $zone, $siteId]) as $row) {
            $values = (array) $row;
            $counted[Cast::string($values['day'])] = array_map(fn (string $counter): int => Cast::int($values[$counter]), self::COUNTERS);
        }

        $differed = [];
        $seen = array_unique([...array_keys($stored), ...array_keys($counted)]);
        sort($seen);
        foreach ($seen as $day) {
            $before = $stored[$day] ?? [0, 0, 0, 0];
            $after = $counted[$day] ?? [0, 0, 0, 0];
            if ($before !== $after) {
                /** @var array{int, int, int, int} $before */
                /** @var array{int, int, int, int} $after */
                $differed[] = ['day' => $day, 'stored' => $before, 'records' => $after];
            }
        }

        if (! $dryRun) {
            foreach ($differed as $diff) {
                if (isset($counted[$diff['day']])) {
                    DB::insert(
                        'insert into consent_choice_daily (site_id, day, accepted, rejected, customized, withdrawn) values (?, ?::date, ?, ?, ?, ?)
                         on conflict (site_id, day) do update set accepted = excluded.accepted, rejected = excluded.rejected,
                             customized = excluded.customized, withdrawn = excluded.withdrawn, updated_at = now()',
                        [$siteId, $diff['day'], ...$diff['records']],
                    );
                }
            }
            $gone = array_values(array_diff(array_keys($stored), array_keys($counted)));
            if ($gone !== []) {
                ConsentChoiceDaily::query()->whereIn('day', $gone)->delete();
            }
        }

        return $differed;
    }

    /**
     * The shares of accepted, rejected and customized choices over the last $days website days
     * (today included), in whole percents that add up to 100 (largest remainder; a tie goes to the
     * first in SHARES order), and how many choices they are out of. All 0 with no choice. Withdrawals
     * are not part of them. One query.
     *
     * @return array{total: int, accepted: int, rejected: int, customized: int}
     */
    public function shares(int $days): array
    {
        $row = (array) DB::selectOne(
            'select coalesce(sum(accepted), 0)::int as accepted, coalesce(sum(rejected), 0)::int as rejected, coalesce(sum(customized), 0)::int as customized
             from consent_choice_daily
             where site_id = ? and day > (now() at time zone ?)::date - ?::int',
            [$this->site->id(), $this->time->zone(), max(1, $days)],
        );
        $counts = [];
        foreach (self::SHARES as $share) {
            $counts[$share] = Cast::int($row[$share] ?? 0);
        }
        $total = array_sum($counts);
        if ($total === 0) {
            return ['total' => 0, 'accepted' => 0, 'rejected' => 0, 'customized' => 0];
        }

        $percent = [];
        $remainders = [];
        foreach ($counts as $share => $count) {
            $percent[$share] = intdiv($count * 100, $total);
            $remainders[$share] = ($count * 100) % $total;
        }
        $order = self::SHARES;
        usort($order, fn (string $a, string $b): int => $remainders[$b] <=> $remainders[$a]);   // stable: ties keep SHARES order
        foreach (array_slice($order, 0, 100 - array_sum($percent)) as $share) {
            $percent[$share]++;
        }

        return ['total' => $total, 'accepted' => $percent['accepted'], 'rejected' => $percent['rejected'], 'customized' => $percent['customized']];
    }
}
