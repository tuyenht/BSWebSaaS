<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Notifications\SupportSignInNotification;
use App\Modules\Admin\Support\SupportBackLink;
use App\Modules\Admin\Support\SupportSignIn;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Models\Role;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Models\Site;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Exceptions\RoleDoesNotExist;
use Throwable;

/**
 * The website side of support sign-in (design.md v2.34): redeem the console's link, and leave.
 *
 * enter() is a GET because the console sends the browser across hosts: CSP form-action 'self'
 * forbids a cross-host form post. The token leaves the address bar at once (303 to the dashboard)
 * and the Referrer-Policy keeps query strings from other hosts.
 */
final readonly class SupportSignInController
{
    public function __construct(
        private SupportSignIn $signIn,
        private SupportSession $support,
        private CurrentSite $current,
        private SupportBackLink $back,
    ) {}

    public function enter(Request $request): RedirectResponse
    {
        $token = $request->query('token');
        $link = is_string($token) && $token !== ''
            ? $this->signIn->redeem($token, $this->current->id(), (string) $request->userAgent())
            : null;
        $staff = $link !== null ? $this->signIn->staffOf($link['staff_id'], $link['account']) : null;
        $member = $link !== null ? User::query()->find($link['member_id']) : null;

        if ($link === null || ! $staff instanceof User || ! $member instanceof User) {
            return $this->refuse($request);
        }

        try {
            $this->signIn->assertStaff($staff);
        } catch (AuthorizationException) {
            return $this->refuse($request);
        }
        $refused = $this->signIn->refusal($staff, $member);
        if ($refused !== null) {
            return $this->refuse($request, $refused);
        }

        // Whatever this browser had on this host gives way; no "remember me", no intended URL.
        if ($this->support->active()) {
            Audit::record('support.session.ended', ['meta' => ['why' => 'replaced']]);
        }
        Auth::logout();
        $request->session()->invalidate();
        // One open session per staff member: the others they still have (any site, any browser) end
        // here, before this one starts, so each end row carries the code of the session it ends.
        $this->signIn->endOthers($staff, $link['session_ulid']);
        // The entered row is what the console lists and ends, and what the next enter ends: no row,
        // no session. A failure here signs the browser out again before the error goes on, and the
        // error page the router makes of it takes the request's transaction back: this row, and the end
        // rows above, so the staff member's other sessions stay open. A fault after this controller
        // does the same (UndoSignInOnRollback).
        try {
            Auth::login($member);
            $request->session()->regenerate();

            $this->support->start($staff, $member, $this->current->id(), $link['reason'], now()->addMinutes($link['minutes']), $link['session_ulid']);
            // The member as the site knows them now, written here in the site's context: the console's
            // list reads them from this row and never from another site's role tables.
            DB::transaction(function () use ($staff, $member, $link): void {
                Audit::recordOrFail('support.session.entered', ['meta' => [
                    'reason' => $link['reason'],
                    'minutes' => $link['minutes'],
                    'member_name' => SupportSession::labelOf($member),
                    'member_roles' => $this->rolesOf($member),
                ]]);
                $this->tellOwners($staff, $member, $link['reason']);
            });
        } catch (Throwable $e) {
            // Not logout(): it may write the member's remember token, and the transaction may be aborted.
            Auth::guard()->logoutCurrentDevice();
            $request->session()->invalidate();

            throw $e;
        }

        return redirect()->route('admin.dashboard', [], 303);
    }

    public function leave(Request $request): RedirectResponse
    {
        $wasSupport = $this->support->active();
        if ($wasSupport) {
            Audit::record('support.session.ended', ['meta' => ['why' => 'left']]);
        }

        $site = Site::query()->find($this->current->id());
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return $wasSupport && $site instanceof Site
            ? redirect()->away(route('platform.sites.show', ['ulid' => $site->getAttribute('ulid')]))
            : redirect()->route('admin.login');
    }

    /**
     * The member's roles on the current site, highest first, as plain data (the console names
     * them in the reader's language).
     *
     * @return list<array{name: string, system: bool}>
     */
    private function rolesOf(User $member): array
    {
        $roles = [];
        foreach ($member->roles()->orderByDesc('roles.level')->orderBy('roles.id')->get(['roles.name', 'roles.is_system']) as $role) {
            if ($role instanceof Role) {
                $roles[] = ['name' => $role->name, 'system' => $role->is_system];
            }
        }

        return $roles;
    }

    /**
     * Back to the console that sent the link, which reopens its box with what went wrong and the
     * reason the staff member wrote (platform.support.back) — only for a request that carried a token
     * and came in on the website's platform subdomain (SupportBackLink). Anyone else (no token: an
     * address typed or probed; a customer's own domain) gets this website's sign-in page as before,
     * and never sees the console's address.
     */
    private function refuse(Request $request, string $code = 'link_invalid'): RedirectResponse
    {
        $token = $request->query('token');
        $back = is_string($token) && $token !== '' ? $this->back->for($request, $code) : null;

        return $back !== null
            ? redirect()->to($back)
            : redirect()->route('admin.login')->withErrors(['email' => __('admin.support.link_invalid')]);
    }

    /**
     * Every owner of the website hears of it — in the bell and by mail (a locked notice). Queued before
     * the commit, unlike other mail about a written row: a notice that cannot be queued must stop the
     * session from opening. Should the request fail after this, they are told of a sign-in
     * that did not last.
     */
    private function tellOwners(User $staff, User $member, string $reason): void
    {
        try {
            $owners = User::role('owner')->get();
        } catch (RoleDoesNotExist) {
            return;
        }

        $at = app(SiteTime::class)->now()->format('d/m/Y H:i');
        foreach ($owners as $owner) {
            $owner->notify((new SupportSignInNotification(
                // '' when the account has no name: the notice then says «support staff» in the language it is read in
                trim(Cast::string($staff->getAttribute('name'))),
                SupportSession::labelOf($member),
                $reason,
                $at,
            ))->forCurrentSite());
        }
    }
}
