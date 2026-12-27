<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Billing\Support\PaidSitePlans;
use App\Modules\Billing\Support\ResumeOutcome;
use App\Modules\Billing\Support\TrialSiteGuard;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Entitlement\SiteLimit;
use App\Modules\Tenancy\Entitlement\TrialRules;
use App\Modules\Tenancy\Events\PublicSiteChanged;
use App\Modules\Tenancy\Support\SitesMadeToBePaid;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use stdClass;

/**
 * Opens again a website paused as an idle free trial (PauseIdleTrialSites): its status goes back from
 * `paused` to `active` and its last admin visit is now, in one UPDATE that only takes a paused website
 * (a website staff suspended meanwhile stays suspended), audited in the same transaction
 * (billing.site.resumed, the member as actor) and announced to the storefront after the commit
 * (PublicSiteChanged). Who may open it is the caller's check: the owner or an admin signing in, never a
 * support session (Admin\Http\Middleware\ResumePausedSite), or platform staff who may change websites,
 * from the console (Admin\Livewire\Platform\Sites\ReopenDialog).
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
 * open now: true also when another request opened it first. reopenForStaff() is attempt() with the staff
 * member as actor and their reason in the same audit row: one event, one code, whoever caused it.
 * refusal() says beforehand what attempt() would refuse for, and leaves nothing behind.
 */
final readonly class ResumeIdleSite
{
    public const string AUDIT = 'billing.site.resumed';

    /** The longest reason a staff member may give. */
    public const int REASON_MAX = 500;

    public function __construct(private TrialSiteGuard $guard, private SiteLimit $limit) {}

    public function handle(int $siteId): bool
    {
        return $this->attempt($siteId)->isOpen();
    }

    public function attempt(int $siteId): ResumeOutcome
    {
        return $this->open($siteId, [], []);
    }

    /** Whether a reason says something: a letter or a digit is in it, the blank Hangul fillers aside. The dialog asks the browser the same. */
    public static function saysSomething(string $reason): bool
    {
        return preg_match('/(?![\x{115F}\x{1160}\x{3164}\x{FFA0}])[\p{L}\p{N}]/u', $reason) === 1;
    }

    /** Opens it for a staff member, with their reason on record (trimmed; it says something, REASON_MAX characters at most). */
    public function reopenForStaff(int $siteId, User $staff, string $reason): ResumeOutcome
    {
        $reason = Str::trim($reason);
        if (! self::saysSomething($reason) || mb_strlen($reason) > self::REASON_MAX) {
            throw new InvalidArgumentException('A staff member reopens a website with a reason in words, of at most '.self::REASON_MAX.' characters.');
        }

        return $this->open($siteId, ['actor_id' => $staff->getKey(), 'actor_label' => $staff->email], ['reason' => $reason]);
    }

    /**
     * Why attempt() would leave the website paused now (OverLimit, TrialUsed or Unchecked), null when it
     * would not: the same judgement, rolled back, so no trial claim is recorded by asking.
     */
    public function refusal(int $siteId): ?ResumeOutcome
    {
        DB::beginTransaction();
        try {
            return $this->refused($siteId);
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Whether the owner's other paused free trials would still open once website $siteId has: refusal()
     * judges one website beside the OPEN ones only, so websites paused together do not count against each
     * other there. False when the customer's paused trials do not all fit under its limit, when it has another one
     * and asked for this website as its trial (which opens beside no other), or when the same owner has another
     * customer with one paused (one trial per person). Reads only.
     */
    public function opensWithTheOthers(int $siteId): bool
    {
        $customer = DB::selectOne('select c.id, c.owner_user_id from tenants c where c.id = (select s.tenant_id from sites s where s.id = ?)', [$siteId]);
        if (! $customer instanceof stdClass) {
            return true;
        }
        $customerId = Cast::int($customer->id);
        $pausedTrial = "s.status = 'paused' and s.deleted_at is null and ".TrialRules::ON_FREE_PLAN.' and not '.PaidSitePlans::held('s', PaidSitePlans::PAID);

        $others = Cast::int(DB::scalar('select count(*) from sites s where s.tenant_id = ? and s.id <> ? and '.$pausedTrial, [$customerId, $siteId]));
        if ($others > 0 && (SitesMadeToBePaid::askedAsTrial($siteId)
            || $this->limit->counted($customerId, $siteId, openOnly: true) + $others >= $this->limit->max($customerId))) {
            return false;
        }

        return $customer->owner_user_id === null || DB::scalar(
            'select exists (select 1 from sites s join tenants c on c.id = s.tenant_id where c.owner_user_id = ? and c.id <> ? and '.$pausedTrial.')',
            [Cast::int($customer->owner_user_id), $customerId],
        ) !== true;
    }

    /**
     * @param  array<string, mixed>  $actor  the audit row's actor (none: whoever is signed in)
     * @param  array<string, string>  $meta
     */
    private function open(int $siteId, array $actor, array $meta): ResumeOutcome
    {
        return DB::transaction(function () use ($siteId, $actor, $meta): ResumeOutcome {
            $refused = $this->refused($siteId);
            if ($refused !== null) {
                return $refused;
            }
            $resumed = DB::update(
                "update sites set status = 'active', last_admin_seen_at = now() where id = ? and status = 'paused' and deleted_at is null",
                [$siteId],
            );
            if ($resumed === 1) {
                Audit::recordOrFail(self::AUDIT, [...$actor, 'site_id' => $siteId, 'meta' => ['from' => 'paused', ...$meta]]);
                event(new PublicSiteChanged($siteId));

                return ResumeOutcome::Opened;
            }

            return DB::table('sites')->where('id', $siteId)->value('status') === 'active'
                ? ResumeOutcome::AlreadyOpen
                : ResumeOutcome::NotPaused;
        });
    }

    /** What the trial's judgement refuses the website for, inside the caller's transaction; null when it may open. */
    private function refused(int $siteId): ?ResumeOutcome
    {
        $trial = $this->guard->judge($siteId, 'paused');

        return $trial === null ? null : match ($trial['trial']) {
            TrialSiteGuard::OPEN => null,
            TrialSiteGuard::OVER_LIMIT => ResumeOutcome::OverLimit,
            TrialSiteGuard::CLAIMED => ResumeOutcome::TrialUsed,
            TrialSiteGuard::UNCHECKED => ResumeOutcome::Unchecked,
            default => throw new LogicException("Unknown trial verdict {$trial['trial']}."),
        };
    }
}
