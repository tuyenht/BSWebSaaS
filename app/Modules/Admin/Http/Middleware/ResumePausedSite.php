<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Middleware;

use App\Modules\Billing\Actions\ResumeIdleSite;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Exceptions\SiteNotActive;
use App\Modules\Tenancy\Http\Middleware\EnsureSiteActive;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * A free-trial website paused as idle (billing:pause-idle-trials) opens again when its owner or an
 * admin signs in: the signed-in admin's routes let a paused website through `site.active:paused`
 * (EnsureSiteActive), and this check, after the sign-in and membership checks (auth, auth.session,
 * tenant.member), decides. The owner or an admin of the website (the built-in role `owner` or `admin`
 * on it — a role of the system, not one the website made and named so — not in the trash) reopens it (ResumeIdleSite, audited) and goes on to the page; everyone else
 * (another member, platform staff, a support session — staff signed in as a member) gets the same
 * 403 as before (SiteNotActive, the admin's «Website đang tạm ngưng» page) and the website stays
 * paused. On an open website it reads nothing: only a request EnsureSiteActive marked paused is looked at.
 */
final readonly class ResumePausedSite
{
    /** The roles whose sign-in reopens a paused website. */
    public const array ROLES = ['owner', 'admin'];

    public function __construct(
        private CurrentSite $current,
        private SupportSession $support,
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
        if (! $user instanceof User || ! $this->current->hasId() || $this->support->active()
            || ! $this->ownerOrAdmin($user, $this->current->id()) || ! $this->resume->handle($this->current->id())) {
            throw new SiteNotActive('paused');
        }
        $request->attributes->remove(EnsureSiteActive::PAUSED);

        return $next($request);
    }

    private function ownerOrAdmin(User $user, int $siteId): bool
    {
        return DB::table('model_has_roles as m')
            ->join('roles as r', 'r.id', '=', 'm.role_id')
            ->whereNull('r.deleted_at')
            ->where('r.is_system', true)
            ->whereIn('r.name', self::ROLES)
            ->where('m.site_id', $siteId)
            ->where('m.model_type', User::class)
            ->where('m.model_id', $user->getKey())
            ->exists();
    }
}
