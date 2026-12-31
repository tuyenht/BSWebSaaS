<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Middleware;

use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Http\Middleware\EnsureSiteActive;
use App\Modules\Tenancy\Support\AdminVisits;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Notes that a member opened the website's admin (sites.last_admin_seen_at, AdminVisits: at most one
 * UPDATE a day per website, no database query on the other visits), which keeps a free trial from
 * being paused as idle. Runs after tenant.member, so the user is signed in and admitted, and after
 * RequireUnlockedScreen, which answers a locked session before this. Not counted: locking and unlocking,
 * a support session (staff signed in as a member: the member did not come back) and platform staff
 * (super_admin, admitted to every website without a role on it). Neither check queries: the support
 * session lives in the session, and tenant.member has just asked PlatformAccess, which keeps the answer
 * for the request. Nor is a request a paused website answers without being reopened (ResumePausedSite): the
 * last visit before the pause is what tells how long nobody came (PauseReason).
 */
final readonly class RecordAdminVisit
{
    public function __construct(
        private CurrentSite $current,
        private SupportSession $support,
        private PlatformAccess $platform,
        private AdminVisits $visits,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($request->attributes->get(EnsureSiteActive::PAUSED) !== true && ! $request->routeIs(...RequireUnlockedScreen::OPEN_ROUTES)
            && $user instanceof User && $this->current->hasId() && ! $this->support->active() && ! $this->platform->isSuperAdmin($user)) {
            $this->visits->record($this->current->id());
        }

        return $next($request);
    }
}
