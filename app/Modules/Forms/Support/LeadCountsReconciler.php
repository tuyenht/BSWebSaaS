<?php

declare(strict_types=1);

namespace App\Modules\Forms\Support;

use App\Modules\Shared\Contracts\SubjectCounterReconciler;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use Illuminate\Support\Facades\DB;

/**
 * Recounts the website's leads per day (LeadCounts) for `counters:reconcile`: each of the last
 * LeadCounts::DAYS days in the website's time zone is counted from its leads over the
 * (site_id, created_at) index — a day is small, so count() reads it in one statement — and the rows
 * of older days are then removed by the command.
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
        return [
            "SELECT count(*) AS m0 FROM form_submissions WHERE site_id = ? AND status <> 'spam' AND created_at >= ?::timestamptz AND created_at < ?::timestamptz",
            [$this->current->id(), $this->leads->startOf($subject)->toIso8601String(), $this->leads->startOf($subject + 1)->toIso8601String()],
        ];
    }
}
