<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Tenancy\Events\PublicSiteChanged;
use Illuminate\Support\Facades\DB;

/**
 * Opens again a website paused as an idle free trial (PauseIdleTrialSites): its status goes back from
 * `paused` to `active` and its last admin visit is now, in one UPDATE that only takes a paused website
 * (a website staff suspended meanwhile stays suspended), audited in the same transaction
 * (billing.site.resumed, the member as actor) and announced to the storefront after the commit
 * (PublicSiteChanged). Who may open it (the owner or an admin, never a support session) is the
 * caller's check (Admin\Http\Middleware\ResumePausedSite).
 *
 * Returns whether the website is open now: true also when another request opened it first.
 */
final readonly class ResumeIdleSite
{
    public const string AUDIT = 'billing.site.resumed';

    public function handle(int $siteId): bool
    {
        return DB::transaction(function () use ($siteId): bool {
            $resumed = DB::update(
                "update sites set status = 'active', last_admin_seen_at = now() where id = ? and status = 'paused' and deleted_at is null",
                [$siteId],
            );
            if ($resumed === 1) {
                Audit::recordOrFail(self::AUDIT, ['site_id' => $siteId, 'meta' => ['from' => 'paused']]);
                event(new PublicSiteChanged($siteId));

                return true;
            }

            return DB::table('sites')->where('id', $siteId)->value('status') === 'active';
        });
    }
}
