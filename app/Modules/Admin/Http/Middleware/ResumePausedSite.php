<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Middleware;

use App\Modules\Admin\Errors\PausedRefusal;
use App\Modules\Admin\Support\LivewireUpdate;
use App\Modules\Admin\Support\SiteReopenedNotice;
use App\Modules\Billing\Actions\ResumeIdleSite;
use App\Modules\Billing\Support\PauseReason;
use App\Modules\Billing\Support\ResumeOutcome;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Http\Middleware\EnsureTenantMember;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Exceptions\SiteNotActive;
use App\Modules\Tenancy\Http\Middleware\EnsureSiteActive;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * A paused free-trial website (billing:pause-idle-trials, or its plan ended) opens again when its owner or
 * an admin signs in: the signed-in admin's routes let a paused website through `site.active:paused`
 * (EnsureSiteActive), and this check, after the sign-in and membership checks (auth, auth.session,
 * tenant.member), decides. The owner or an admin of the website (the built-in role `owner` or `admin`
 * on it — a role of the system, not one the website made and named so — not in the trash) reopens it
 * (ResumeIdleSite, audited) and goes on to the page, and its «Tổng quan» says so once (SiteReopenedNotice).
 *
 * Everyone else gets the same 403 as before (SiteNotActive) and the website stays paused; so do the owner
 * and an admin when ResumeIdleSite refuses, or fails on a page they opened (reported, its savepoint rolled
 * back; a sent form, a request marked X-Livewire and a caller that wants JSON get the fault itself, as any
 * other). The reason goes with the request (PausedRefusal) for the page that says it; platform staff and a support
 * session (staff signed in as a member) carry none and get the plain «Website đang tạm ngưng» page.
 * An update of a page opened earlier (/livewire/update, where Livewire runs this check again) never opens the
 * website, whoever sends it: it is refused, and what it asked for is not done. An update is no proof that a
 * person came back: some screens ask again by themselves every few seconds, so a tab left open would undo the
 * pause at once, and take a place of the customer's trial limit, with nobody there. Its owner or an admin
 * opens the website by loading any page of its admin; the tab left open then works on as it was.
 * An open editor's «I am here» (EditPresenceController), sent by a timer, is refused for the same reason.
 * A menu warm-up (KeepFlashOnNavWarm) neither opens nor judges a paused website: it is refused at once, an
 * answer the browser never uses.
 * The website switcher's list (admin.websites.mine) is the one read that goes on without it: the member leaves
 * for another website of theirs, also from the page that refuses them here. It opens nothing, and the request
 * stays marked PAUSED, so that it counts as no visit either (RecordAdminVisit).
 * A locked screen (RequireUnlockedScreen) neither opens nor is refused here: whoever it is goes on to that check,
 * later in the same group, which answers with the lock box; so do «Khóa màn hình» and «Mở khóa» themselves, which
 * are no visit. The page loaded after the unlock opens the website or refuses, as above.
 * On an open website it reads nothing: only a request EnsureSiteActive marked paused is looked at.
 */
final readonly class ResumePausedSite
{
    /** The roles whose sign-in reopens a paused website. */
    public const array ROLES = ['owner', 'admin'];

    public function __construct(
        private CurrentSite $current,
        private SupportSession $support,
        private PlatformAccess $platform,
        private ResumeIdleSite $resume,
        private PauseReason $pauses,
        private EnsureTenantMember $members,
        private RequireUnlockedScreen $screen,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->attributes->get(EnsureSiteActive::PAUSED) !== true) {
            return $next($request);
        }

        // a locked session's update was refused by the update route before Livewire ran this check
        if (! LivewireUpdate::beingServed() && ($request->routeIs(...RequireUnlockedScreen::OPEN_ROUTES) || $this->screen->holds($request))) {
            return $next($request);
        }

        // neither a tab left open (its updates, an editor's «I am here») nor the pointer resting on a menu link
        // is a visit: none of them opens the website
        if (LivewireUpdate::beingServed() || $request->routeIs('admin.edit-presence.*') || $request->headers->get(KeepFlashOnNavWarm::HEADER) === '1') {
            throw new SiteNotActive('paused');
        }

        $user = $request->user();
        if (! $user instanceof User || ! $this->current->hasId() || $this->support->active()) {
            throw new SiteNotActive('paused');
        }

        // platform staff without a role here pass too: their list holds only websites they are a member of
        if ($request->routeIs('admin.websites.mine')) {
            return $next($request);
        }

        $siteId = $this->current->id();
        $refusal = $this->open($request, $user, $siteId);
        if ($refusal instanceof PausedRefusal) {
            $refusal->writeTo($request);
        }
        if ($refusal !== null) {
            throw new SiteNotActive('paused');
        }
        $request->attributes->remove(EnsureSiteActive::PAUSED);

        return $next($request);
    }

    /**
     * Who reads the refusal of an update from a tab left open on a paused website, as a fixed word for the
     * page's script, by the rules a page load goes by (open()): `owner` (loading a page opens it for them: they
     * are its owner or an admin, and the trial's judgement refuses nothing), `hold` (an owner or admin whom that
     * judgement refuses, over the limit or the trial used: a page load says why and what to do), `member` (any
     * other member), `closed` (platform staff, a support session, or any doubt). The words for `owner` and
     * `member` say the website was left idle, so a pause not on record as that reads `closed` for them. It reads
     * only: the website stays paused.
     */
    public function openTabReader(Request $request): string
    {
        $user = $request->user();
        if (! $user instanceof User || ! $this->current->hasId() || $this->support->active()) {
            return 'closed';
        }
        $siteId = $this->current->id();
        try {
            return DB::transaction(function () use ($user, $siteId): string {
                if (self::mayReopen($user, $siteId)) {
                    $refusal = $this->resume->refusal($siteId);
                    if ($refusal !== null) {
                        return in_array($refusal, [ResumeOutcome::OverLimit, ResumeOutcome::TrialUsed], true) ? 'hold' : 'closed';
                    }
                    $reader = 'owner';
                } else {
                    $reader = ! $this->platform->isOperator($user) && $this->members->admits($user) ? 'member' : 'closed';
                }

                return $this->pauses->idleDays($siteId) === null ? 'closed' : $reader;
            });
        } catch (Throwable $e) {
            report($e);

            return 'closed';
        }
    }

    /** Opens the website for its owner or an admin: null once it is open, else why not (false: no reason to say). */
    private function open(Request $request, User $user, int $siteId): PausedRefusal|false|null
    {
        if (! self::mayReopen($user, $siteId)) {
            return $this->platform->isOperator($user) ? false : PausedRefusal::Member;
        }

        try {
            $outcome = $this->resume->attempt($siteId);
        } catch (Throwable $e) {
            if (! $request->isMethodSafe() || $request->hasHeader('X-Livewire') || $request->wantsJson()) {
                throw $e; // the page that offers «Thử lại» is only for a page the member opened
            }
            report($e);

            return PausedRefusal::NotReopened;
        }
        if ($outcome === ResumeOutcome::Opened) {
            SiteReopenedNotice::leave($siteId);
        }
        if ($outcome === ResumeOutcome::Unchecked) {
            Log::warning('A paused website was not reopened: its trial claim cannot be checked without the claim key', ['site_id' => $siteId]);
        }

        return match ($outcome) {
            ResumeOutcome::Opened, ResumeOutcome::AlreadyOpen => null,
            ResumeOutcome::OverLimit => $this->isCustomerOwner($user, $siteId) ? PausedRefusal::OwnerOverLimit : PausedRefusal::Admin,
            ResumeOutcome::TrialUsed => $this->isCustomerOwner($user, $siteId) ? PausedRefusal::OwnerTrialUsed : PausedRefusal::Admin,
            ResumeOutcome::Unchecked => PausedRefusal::NotReopened,
            ResumeOutcome::NotPaused => false,
        };
    }

    /** Whether the user is the person the trial is judged for: the owner of the website's customer, whatever their role here. */
    private function isCustomerOwner(User $user, int $siteId): bool
    {
        return DB::table('sites as s')
            ->join('tenants as t', 't.id', '=', 's.tenant_id')
            ->where('s.id', $siteId)
            ->where('t.owner_user_id', $user->getKey())
            ->exists();
    }

    /** Whether the user's sign-in may reopen the website: they hold one of ROLES on it. */
    public static function mayReopen(User $user, int $siteId): bool
    {
        return DB::table('model_has_roles as m')
            ->join('roles as r', 'r.id', '=', 'm.role_id')
            ->whereNull('r.deleted_at')
            ->where('r.is_system', true)
            ->whereIn('r.name', self::ROLES)
            ->where('m.site_id', $siteId)
            // the website's own role, or one that belongs to no website, as when the member check reads their roles
            ->where(static fn (Builder $own): Builder => $own->whereNull('r.site_id')->orWhere('r.site_id', $siteId))
            ->where('m.model_type', User::class)
            ->where('m.model_id', $user->getKey())
            ->exists();
    }
}
