<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Shared\Contracts\PausedSiteReopener;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Entitlement\TrialRules;
use App\Modules\Tenancy\Events\PublicSiteChanged;
use Illuminate\Support\Facades\DB;

/**
 * A website paused as an idle free trial (PauseIdleTrialSites) that is no longer on the free plan opens
 * again (PausedSiteReopener): one UPDATE takes only `paused` websites off the free plan (TrialRules::
 * ON_FREE_PLAN), so a website staff suspended stays suspended and a trial stays paused. Each reopening is
 * audited in the caller's transaction (billing.site.reopened_paid; the actor is whoever is signed in —
 * staff confirming a payment or changing a plan — else none) and announced to the storefront after the
 * commit (PublicSiteChanged; not for a website in the trash). Runs in the plan writer's transaction,
 * where the website rows are already locked.
 */
final readonly class ReopenPaidSites implements PausedSiteReopener
{
    public const string AUDIT = 'billing.site.reopened_paid';

    public function reopenSite(int $siteId): bool
    {
        return $this->reopen('s.id', $siteId) === 1;
    }

    public function reopenCustomerSites(int $customerId): int
    {
        return $this->reopen('s.tenant_id', $customerId);
    }

    /** @param 's.id'|'s.tenant_id' $column */
    private function reopen(string $column, int $id): int
    {
        /** @var list<object{id: int|string, trashed: bool}> $reopened */
        $reopened = DB::select(
            "update sites s set status = 'active' where {$column} = ? and s.status = 'paused' and not ".TrialRules::ON_FREE_PLAN.'
             returning s.id, s.deleted_at is not null as trashed',
            [$id],
        );

        foreach ($reopened as $row) {
            $siteId = Cast::int($row->id);
            Audit::recordOrFail(self::AUDIT, ['site_id' => $siteId, 'meta' => ['from' => 'paused']]);
            if (! $row->trashed) {
                event(new PublicSiteChanged($siteId));
            }
        }

        return count($reopened);
    }
}
