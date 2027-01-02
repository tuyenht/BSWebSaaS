<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Billing\Actions\PauseIdleTrialSites;
use App\Modules\Billing\Actions\ResumeIdleSite;
use App\Modules\Billing\Actions\SuspendSite;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Support\AdminVisits;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Why a website was paused, as its newest pause on record says: left idle (PauseIdleTrialSites), or
 * refused as a free trial (TrialSiteGuard::pause(): its plan ended, or its owner's trial was used).
 * One read of audit_logs, newest first, on its (site_id, created_at) index. The caller names the website:
 * audit_logs has no row-level security.
 */
final readonly class PauseReason
{
    /**
     * After how many days without a visit website $siteId was paused as idle: the days its pause recorded,
     * else, for a pause that recorded none, the days of the rule now (config `trial.idle_pause_days`). Null
     * when its newest pause has another reason, none is on record, or it cannot be read (reported), so a
     * screen says «nobody opened it» only when that is known. Read in a savepoint: a failure leaves the
     * caller's transaction usable.
     */
    public function idleDays(int $siteId): ?int
    {
        return $this->latest($siteId)?->idleDays;
    }

    /** The newest pause of website $siteId on record; null when none is, or it cannot be read (reported). */
    public function latest(int $siteId): ?PauseRecord
    {
        try {
            $pause = $this->newest($siteId);
        } catch (QueryException $e) {
            report($e);

            return null;
        }

        if ($pause === null || $pause->created_at === null) {
            return null;
        }
        $days = $pause->action === PauseIdleTrialSites::AUDIT ? Cast::int($pause->meta['days'] ?? config('trial.idle_pause_days')) : 0;

        return new PauseRecord($pause->created_at, $days < 1 ? null : $days);
    }

    /**
     * Whether the newest pause of website $siteId on record is the idle one. Unlike latest(), a record that
     * cannot be read throws, so a queued job is tried again instead of taking it for another reason.
     *
     * @throws QueryException
     */
    public function newestIsIdle(int $siteId): bool
    {
        return $this->newest($siteId)?->action === PauseIdleTrialSites::AUDIT;
    }

    /** The newest pause row, read in a savepoint: a failure leaves the caller's transaction usable. */
    private function newest(int $siteId): ?AuditLog
    {
        return DB::transaction(static fn (): ?AuditLog => AuditLog::query()
            ->where('site_id', $siteId)
            ->whereIn('action', [PauseIdleTrialSites::AUDIT, TrialSiteGuard::AUDIT])
            ->orderByDesc('created_at')->orderByDesc('id')
            ->first(['action', 'meta', 'created_at']));
    }

    /**
     * When a member last opened the admin before $pause, given sites.last_admin_seen_at; null when that is not
     * known. The column counts idle days, and three things start them without a visit: staff opening the website
     * from the console (paused or suspended), a plan change that puts it on the free trial, and the release that
     * added the column. A moment one of the first two has on record (within a minute: the row and the column are
     * written by one transaction, on two clocks) is no visit, nor is the first moment the column holds
     * (AdminVisits::anyBefore).
     */
    public function visitBefore(PauseRecord $pause, int $siteId, int $tenantId, ?CarbonInterface $seen): ?CarbonInterface
    {
        if ($pause->idleDays === null || $seen === null || $seen->greaterThan($pause->at)) {
            return null;
        }
        $from = $seen->toImmutable()->utc()->subMinute();
        $to = $seen->toImmutable()->utc()->addMinute();
        try {
            $noVisit = DB::transaction(static fn (): bool => AuditLog::query()
                ->where('site_id', $siteId)->whereIn('action', [ResumeIdleSite::AUDIT, SuspendSite::OPENED])
                ->whereNotNull('meta->reason')
                ->whereBetween('created_at', [$from->format('Y-m-d H:i:s.uP'), $to->format('Y-m-d H:i:s.uP')])->exists()
                || app(AdminVisits::class)->planChangedBetween($tenantId, $from, $to)
                || ! app(AdminVisits::class)->anyBefore($seen));
        } catch (QueryException $e) {
            report($e);

            return null;
        }

        return $noVisit ? null : $seen;
    }
}
