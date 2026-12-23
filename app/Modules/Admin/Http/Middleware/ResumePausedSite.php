<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Middleware;

use App\Modules\Admin\Errors\PausedRefusal;
use App\Modules\Admin\Support\SiteReopenedNotice;
use App\Modules\Billing\Actions\ResumeIdleSite;
use App\Modules\Billing\Support\ResumeOutcome;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Exceptions\SiteNotActive;
use App\Modules\Tenancy\Http\Middleware\EnsureSiteActive;
use Closure;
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
 * and an admin when ResumeIdleSite refuses or fails (a failure is reported, its savepoint rolled back). The
 * reason goes with the request (PausedRefusal) for the page that says it; platform staff and a support
 * session (staff signed in as a member) carry none and get the plain «Website đang tạm ngưng» page.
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
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->attributes->get(EnsureSiteActive::PAUSED) !== true) {
            return $next($request);
        }

        $user = $request->user();
        if (! $user instanceof User || ! $this->current->hasId() || $this->support->active()) {
            throw new SiteNotActive('paused');
        }

        $siteId = $this->current->id();
        $refusal = $this->open($user, $siteId);
        if ($refusal instanceof PausedRefusal) {
            $refusal->writeTo($request);
        }
        if ($refusal !== null) {
            throw new SiteNotActive('paused');
        }
        $request->attributes->remove(EnsureSiteActive::PAUSED);

        return $next($request);
    }

    /** Opens the website for its owner or an admin: null once it is open, else why not (false: no reason to say). */
    private function open(User $user, int $siteId): PausedRefusal|false|null
    {
        $roles = $this->reopeningRoles($user, $siteId);
        if ($roles === []) {
            return $this->platform->isOperator($user) ? false : PausedRefusal::Member;
        }

        try {
            $outcome = $this->resume->attempt($siteId);
        } catch (Throwable $e) {
            report($e);

            return PausedRefusal::NotReopened;
        }
        if ($outcome === ResumeOutcome::Opened) {
            SiteReopenedNotice::leave($siteId);
        }
        if ($outcome === ResumeOutcome::Unchecked) {
            Log::warning('A paused website was not reopened: its trial claim cannot be checked without the claim key', ['site_id' => $siteId]);
        }
        $owner = in_array('owner', $roles, true);

        return match ($outcome) {
            ResumeOutcome::Opened, ResumeOutcome::AlreadyOpen => null,
            ResumeOutcome::OtherTrialOpen => $owner ? PausedRefusal::OwnerOtherTrial : PausedRefusal::AdminOtherTrial,
            ResumeOutcome::TrialUsed => $owner ? PausedRefusal::OwnerTrialUsed : PausedRefusal::AdminTrialUsed,
            ResumeOutcome::Unchecked => PausedRefusal::NotReopened,
            ResumeOutcome::NotPaused => false,
        };
    }

    /** @return list<string> those of ROLES the user holds on the website */
    private function reopeningRoles(User $user, int $siteId): array
    {
        return array_values(DB::table('model_has_roles as m')
            ->join('roles as r', 'r.id', '=', 'm.role_id')
            ->whereNull('r.deleted_at')
            ->where('r.is_system', true)
            ->whereIn('r.name', self::ROLES)
            ->where('m.site_id', $siteId)
            ->where('m.model_type', User::class)
            ->where('m.model_id', $user->getKey())
            ->pluck('r.name')->map(static fn (mixed $name): string => Cast::string($name))->all());
    }
}
