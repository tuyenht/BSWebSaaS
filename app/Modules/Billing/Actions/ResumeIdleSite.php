<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Billing\Support\ResumeOutcome;
use App\Modules\Billing\Support\TrialSiteGuard;
use App\Modules\Tenancy\Events\PublicSiteChanged;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Opens again a website paused as an idle free trial (PauseIdleTrialSites): its status goes back from
 * `paused` to `active` and its last admin visit is now, in one UPDATE that only takes a paused website
 * (a website staff suspended meanwhile stays suspended), audited in the same transaction
 * (billing.site.resumed, the member as actor) and announced to the storefront after the commit
 * (PublicSiteChanged). Who may open it (the owner or an admin, never a support session) is the
 * caller's check (Admin\Http\Middleware\ResumePausedSite).
 *
 * A paused trial website opens again only as TrialSiteGuard allows (the customer's row locked first, then
 * the limit and the owner's trial claim, the claim recorded for it when free): while another trial website
 * of the customer is open, or the owner's trial went to another customer's website, it stays paused
 * (false), so signing in never undoes the pause of a website that fell back onto the trial. A first plan
 * waiting for its payment pays for nothing, so a paused website holding one is judged the same: an order
 * left unpaid never reopens it. A paused website that is no trial (a plan it pays for, a customer plan
 * that is not free) opens as before.
 *
 * attempt() says how it ended, a refusal with the guard's own reason; handle() only whether the website is
 * open now: true also when another request opened it first.
 */
final readonly class ResumeIdleSite
{
    public const string AUDIT = 'billing.site.resumed';

    public function __construct(private TrialSiteGuard $guard) {}

    public function handle(int $siteId): bool
    {
        return $this->attempt($siteId)->isOpen();
    }

    public function attempt(int $siteId): ResumeOutcome
    {
        return DB::transaction(function () use ($siteId): ResumeOutcome {
            $trial = $this->guard->judge($siteId, 'paused');
            if ($trial !== null && $trial['trial'] !== TrialSiteGuard::OPEN) {
                return match ($trial['trial']) {
                    TrialSiteGuard::OVER_LIMIT => ResumeOutcome::OtherTrialOpen,
                    TrialSiteGuard::CLAIMED => ResumeOutcome::TrialUsed,
                    TrialSiteGuard::UNCHECKED => ResumeOutcome::Unchecked,
                    default => throw new LogicException("Unknown trial verdict {$trial['trial']}."),
                };
            }
            $resumed = DB::update(
                "update sites set status = 'active', last_admin_seen_at = now() where id = ? and status = 'paused' and deleted_at is null",
                [$siteId],
            );
            if ($resumed === 1) {
                Audit::recordOrFail(self::AUDIT, ['site_id' => $siteId, 'meta' => ['from' => 'paused']]);
                event(new PublicSiteChanged($siteId));

                return ResumeOutcome::Opened;
            }

            return DB::table('sites')->where('id', $siteId)->value('status') === 'active'
                ? ResumeOutcome::AlreadyOpen
                : ResumeOutcome::NotPaused;
        });
    }
}
