<?php

declare(strict_types=1);

namespace App\Modules\Forms\Support;

use App\Modules\Shared\Contracts\SubjectCounterReconciler;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use Illuminate\Support\Facades\DB;

/**
 * Recounts the website's leads per day (LeadCounts) for `counters:reconcile`: each of the last
 * LeadCounts::DAYS days in the website's time zone is counted from its leads in one statement (a day
 * is small), and the rows of older days are then removed by the command.
 *
 * A day counts the leads kept and those in the Trash alike, so the statement adds two halves. The
 * kept half is a range of the day on form_submissions_kept_created_idx (2089, (site_id, created_at …)
 * WHERE deleted_at IS NULL). The trashed half reads the website's handful of trashed leads; its WHERE
 * is exactly form_submissions_trash_idx's (2089, WHERE deleted_at IS NOT NULL). While
 * form_submissions_live_created_idx (2055) exists the planner may take it for that small half, but
 * neither half needs it once 2089's planned drop happens.
 */
final readonly class LeadCountsReconciler implements SubjectCounterReconciler
{
    public function __construct(private CurrentSite $current, private LeadCounts $leads) {}

    public function metrics(): array
    {
        return [LeadCounts::DAY];
    }

    public function subjects(): array
    {
        $today = $this->leads->today();

        return range($today - (LeadCounts::DAYS - 1), $today);
    }

    public function count(int $chunk, int $subject = 0): array
    {
        [$sql, $bindings] = $this->recount($subject);

        return [LeadCounts::DAY => Cast::int(((array) DB::selectOne($sql, $bindings))['m0'] ?? 0)];
    }

    public function recount(int $subject = 0): array
    {
        $site = $this->current->id();
        $from = $this->leads->startOf($subject)->toIso8601String();
        $to = $this->leads->startOf($subject + 1)->toIso8601String();

        return [
            "SELECT (SELECT count(*) FROM form_submissions WHERE site_id = ? AND deleted_at IS NULL AND status <> 'spam' AND created_at >= ?::timestamptz AND created_at < ?::timestamptz)
                + (SELECT count(*) FROM form_submissions WHERE site_id = ? AND deleted_at IS NOT NULL AND status <> 'spam' AND created_at >= ?::timestamptz AND created_at < ?::timestamptz) AS m0",
            [$site, $from, $to, $site, $from, $to],
        ];
    }
}
