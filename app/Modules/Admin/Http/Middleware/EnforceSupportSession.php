<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Middleware;

use App\Modules\Admin\Errors\AdminErrorPages;
use App\Modules\Admin\Http\Controllers\BuilderPreviewController;
use App\Modules\Admin\Http\Controllers\ChromePreviewController;
use App\Modules\Admin\Support\SupportAccess;
use App\Modules\Admin\Support\SupportBackLink;
use App\Modules\Admin\Support\SupportSessions;
use App\Modules\Admin\Support\SupportSignIn;
use App\Modules\Audit\AuditService;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Entitlement\Entitlement;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ends a support session at the first request after it stops being allowed: it was ended from the
 * console or replaced by a newer session of the same staff member (an end row with its code
 * exists: the member is signed out and nothing more is written), its time is up, it is
 * on another site's host, the member was removed from the site, the staff member lost the right, the
 * owner switched support sign-in off, or the site is no longer active. On the website's platform
 * subdomain the browser then goes back to the console (platform.support.back), which says the
 * session ended; elsewhere to this website's sign-in page. Runs on the admin pages AND on
 * /livewire/update, which skips the admin route middleware.
 */
final readonly class EnforceSupportSession
{
    public function __construct(
        private SupportSession $support,
        private CurrentSite $current,
        private PlatformAccess $platform,
        private SupportAccess $access,
        private Entitlement $entitlement,
        private SupportSessions $sessions,
        private SupportBackLink $back,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $session = $this->support->current();
        if ($session === null) {
            return $next($request);
        }

        $endedElsewhere = $this->endedElsewhere($session);
        $why = $endedElsewhere ? null : $this->whyEnd($session);
        if (! $endedElsewhere && $why === null) {
            return $next($request);
        }

        if ($why !== null) {
            Audit::record(AuditService::SUPPORT_SESSION_ENDED, ['meta' => ['why' => $why]]);
        }
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        // a tab left open on a website that stopped being open: its update, or its editor's «I am here», is told
        // so, for the page's own box
        $closed = $why === 'site_inactive' && ($request->hasHeader('X-Livewire') || $request->routeIs('admin.edit-presence.*')) ? [AdminErrorPages::SITE_CLOSED_HEADER => 'closed'] : [];

        // a Livewire update, a JSON caller and a preview frame cannot follow a redirect to sign in
        abort_if($request->hasHeader('X-Livewire') || $request->expectsJson() || BuilderPreviewController::handles($request) || ChromePreviewController::handles($request), 403, __('admin.support.ended'), $closed);

        // on the website's platform subdomain the browser is the support desk's: back to the console,
        // which says the session ended; on any other address, this website's sign-in page as before
        $back = $this->back->for($request, 'ended');

        return $back !== null
            ? redirect()->to($back)
            : redirect()->route('admin.login')->with('status', __('admin.support.ended'));
    }

    /**
     * Whether the request carries a support session that handle() would end now. Writes no audit row
     * and signs no one out (at most it drops a support key left by another account, as any admin page
     * would), so a page that runs without this middleware (the storefront) can treat it as a visitor's.
     */
    public function over(): bool
    {
        $session = $this->support->current();

        return $session !== null && ($this->endedElsewhere($session) || $this->whyEnd($session) !== null);
    }

    /**
     * Whether the session's end is already on record (one lookup on the session-code index; the
     * session began at most the longest duration, plus the link's minute, before it expires).
     *
     * @param  array{staff_id: int, staff_label: string, reason: string, site_id: int, expires_at: int, session_ulid: string|null}  $session
     */
    private function endedElsewhere(array $session): bool
    {
        if ($session['session_ulid'] === null) {
            return false;
        }

        $since = CarbonImmutable::createFromTimestamp($session['expires_at'])
            ->subMinutes(SupportSessions::longest())->subSeconds(SupportSignIn::TOKEN_TTL);

        return $this->sessions->hasEnded($session['session_ulid'], $since);
    }

    /**
     * @param  array{staff_id: int, staff_label: string, reason: string, site_id: int, expires_at: int, session_ulid: string|null}  $session
     */
    private function whyEnd(array $session): ?string
    {
        if ($session['expires_at'] <= now()->getTimestamp()) {
            return 'expired';
        }
        if (! $this->current->hasId() || $this->current->id() !== $session['site_id']) {
            return 'another_site';
        }
        if (! $this->stillMember($this->current->id())) {
            return 'member_removed';
        }

        $staff = User::query()->find($session['staff_id']);
        if (! $staff instanceof User || ! $this->platform->can($staff, 'platform.sites.impersonate')) {
            return 'staff_lost_right';
        }
        if (! $this->access->allowed()) {
            return 'switched_off';
        }

        return $this->entitlement->siteIsActive() ? null : 'site_inactive';
    }

    /**
     * Whether the member the staff member is signed in as still holds a role on this site: the
     * site's own, or one that belongs to no site, and not in the trash, as for the link itself. Livewire updates skip the route's
     * member check, so a removed member's session would otherwise stay open with no rights.
     */
    private function stillMember(int $siteId): bool
    {
        return DB::table('model_has_roles as m')
            ->join('roles as r', 'r.id', '=', 'm.role_id')
            ->whereNull('r.deleted_at')
            ->where(static fn (Builder $own): Builder => $own->whereNull('r.site_id')->orWhere('r.site_id', $siteId))
            ->where('m.site_id', $siteId)
            ->where('m.model_type', User::class)
            ->where('m.model_id', Auth::id())
            ->exists();
    }
}
