<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Billing\Actions\PauseIdleTrialSites;
use App\Modules\Shared\Support\Cast;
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
            $pause = DB::transaction(static fn (): ?AuditLog => AuditLog::query()
                ->where('site_id', $siteId)
                ->whereIn('action', [PauseIdleTrialSites::AUDIT, TrialSiteGuard::AUDIT])
                ->orderByDesc('created_at')->orderByDesc('id')
                ->first(['action', 'meta', 'created_at']));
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
}
