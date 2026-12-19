<?php

declare(strict_types=1);

namespace App\Modules\Forms\Support;

use App\Modules\Forms\Models\FormSubmission;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Services\SiteCounterBatch;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * The website's leads per day, for "Khách liên hệ · 7 ngày" on "Tổng quan" (site_counters, metric
 * `forms.leads_day`, subject = the day number: days since 1970-01-01 in the website's time zone).
 *
 * A lead counts on the day it was received while it is not spam (status <> 'spam'), whether it sits
 * in the Trash or not: the card says how many people got in touch, and moving a lead to the Trash
 * does not undo that. A lead held past the hourly ceiling sits in spam, so it counts once released, on
 * the day it was sent. Only the last DAYS days are kept: the card reads two windows of seven, and
 * the nightly `counters:reconcile` (LeadCountsReconciler) recounts those days and removes older
 * rows. A change to a day older than that is not written, so a removed row never comes back.
 *
 * Every write that adds or removes a counted lead calls this in its own transaction, BEFORE the write
 * for a removal or a status change (the leads are read as they still are, one grouped statement; the
 * caller locks them first): SubmitForm (received), the inbox's spam moves and their undo
 * (statusChanging), EraseLead, DeleteForm, DeleteLargeForm and PurgeOldLeads (removing). Changes are
 * recorded in SiteCounterBatch and written when the outermost transaction commits, as its last write:
 * a lead's day row is taken only for the commit, never while the request uploads its files or sends
 * its notices. With no website entered nothing is written (the reconcile corrects it).
 *
 * It holds the request's website and SiteCounterBatch (both scoped): take it from the current
 * container where it is used (`app(...)`), never keep one in an object that outlives the request
 * or that Laravel builds from the booted application (an observer or listener under Octane).
 */
final readonly class LeadCounts
{
    public const string DAY = 'forms.leads_day';

    /** How many days are kept: two windows of seven. */
    public const int DAYS = 14;

    public function __construct(private SiteCounterBatch $batch, private CurrentSite $current, private SiteTime $time) {}

    /** Today's day number in the website's time zone. */
    public function today(): int
    {
        return $this->dayOf(CarbonImmutable::now());
    }

    /** The day number of $at in the website's time zone. */
    public function dayOf(DateTimeInterface $at): int
    {
        $local = CarbonImmutable::instance($at)->setTimezone($this->time->zone());

        return intdiv(CarbonImmutable::parse($local->format('Y-m-d').' 00:00:00', 'UTC')->getTimestamp(), 86400);
    }

    /** The first moment (UTC) of day number $day in the website's time zone. */
    public function startOf(int $day): CarbonImmutable
    {
        return CarbonImmutable::createFromTimestampUTC($day * 86400)->shiftTimezone($this->time->zone())->utc();
    }

    /** The oldest day kept. */
    public function firstKept(): int
    {
        return $this->today() - (self::DAYS - 1);
    }

    /** A lead was stored. */
    public function received(FormSubmission $lead): void
    {
        if ($lead->status !== 'spam' && $lead->created_at !== null) {
            $this->add([$this->dayOf($lead->created_at) => 1]);
        }
    }

    /**
     * The leads $leads selects (a query of conditions only) are about to be set to $to: the ones that
     * start or stop counting move their day.
     *
     * @param  Builder<FormSubmission>  $leads
     */
    public function statusChanging(Builder $leads, string $to): void
    {
        if ($to === 'spam') {
            $this->tally($leads->where('form_submissions.status', '<>', 'spam'), -1);
        } else {
            $this->tally($leads->where('form_submissions.status', 'spam'), 1);
        }
    }

    /**
     * The leads with these ids, already read by the caller, are about to be set to $to.
     *
     * @param  list<int>  $ids
     */
    public function idsChanging(array $ids, string $to): void
    {
        if ($ids !== []) {
            $this->statusChanging(FormSubmission::query()->whereIn('id', $ids), $to);
        }
    }

    /**
     * These leads are about to be deleted for good.
     *
     * @param  list<int>  $ids
     */
    public function removing(array $ids): void
    {
        if ($ids !== []) {
            $this->tally(FormSubmission::query()->whereIn('id', $ids)->where('form_submissions.status', '<>', 'spam'), -1);
        }
    }

    /** Every lead of this form is about to be deleted for good (the form with them). */
    public function removingForm(int $formId): void
    {
        $this->tally(FormSubmission::query()->where('form_id', $formId)->where('form_submissions.status', '<>', 'spam'), -1);
    }

    /**
     * The days counted (read in the website's tenant context): the last seven, today included, and
     * the seven before them, as one scalar SQL expression ("last,before") to read beside other
     * totals in one statement (SiteCounters::read()'s $also); parse it with window().
     *
     * @return array{0: string, 1: list<int|string>}
     */
    public function windowSql(): array
    {
        $today = $this->today();

        return [
            "SELECT coalesce(sum(value) FILTER (WHERE subject_id > ?), 0)::text || ',' || coalesce(sum(value) FILTER (WHERE subject_id <= ?), 0)::text
            FROM site_counters WHERE site_id = ? AND metric = ? AND subject_id BETWEEN ? AND ?",
            [$today - 7, $today - 7, $this->current->id(), self::DAY, $today - (self::DAYS - 1), $today],
        ];
    }

    /** @return array{last: int, before: int} windowSql()'s value, read */
    public static function window(mixed $value): array
    {
        $parts = explode(',', Cast::string($value));

        return ['last' => max(0, Cast::int($parts[0])), 'before' => max(0, Cast::int($parts[1] ?? 0))];
    }

    /**
     * Add $sign per lead of $query that falls on a kept day, one grouped statement.
     *
     * @param  Builder<FormSubmission>  $query
     */
    private function tally(Builder $query, int $sign): void
    {
        if (! $this->current->hasId()) {
            return;
        }
        $first = $this->firstKept();
        $rows = $query->where('form_submissions.created_at', '>=', $this->startOf($first))->toBase()
            ->selectRaw("((form_submissions.created_at AT TIME ZONE ?)::date - DATE '1970-01-01') AS day, count(*) AS n", [$this->time->zone()])
            ->groupBy('day')->get();
        $days = [];
        foreach ($rows as $row) {
            $days[Cast::int($row->day ?? null)] = $sign * Cast::int($row->n ?? 0);
        }
        $this->add($days);
    }

    /** @param  array<int, int>  $days  day number => change */
    private function add(array $days): void
    {
        if (! $this->current->hasId()) {
            return;
        }
        $site = $this->current->id();
        $first = $this->firstKept();
        ksort($days);
        foreach ($days as $day => $delta) {
            if ($day >= $first) {
                $this->batch->add($site, [self::DAY => $delta], $day);
            }
        }
    }
}
