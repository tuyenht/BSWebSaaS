<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Admin\Http\Middleware\EnforceSupportSession;
use App\Modules\Admin\Http\Middleware\RequireUnlockedScreen;
use App\Modules\Admin\Http\Middleware\RestrictAdminAddress;
use App\Modules\Admin\Http\Middleware\TrackSignedInDevice;
use App\Modules\Shared\Contracts\SignedInSession;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Auth;

/**
 * The admin's own rules for a signed-in session, asked without signing anyone out: the password
 * check of `auth.session` (AuthenticateSession, whose hash comparison this reuses), the ended
 * sessions of TrackSignedInDevice (one signed in on another host counts as ended), the support-session
 * limits of EnforceSupportSession and the website's address limit of RestrictAdminAddress (a request
 * from an address its admin refuses is a visitor's here too), and a locked screen of
 * RequireUnlockedScreen, and a session unused for too long (SessionIdle, which HoldSessionToHost ends on
 * the admin's pages). A session that holds is in use here too: only pages for members ask. Each middleware keeps acting on its own
 * pages; this only answers whether they would let the session on.
 */
final class AdminSignedInSession extends AuthenticateSession implements SignedInSession
{
    public function __construct(
        AuthFactory $auth,
        private readonly TrackSignedInDevice $devices,
        private readonly EnforceSupportSession $support,
        private readonly RestrictAdminAddress $address,
        private readonly RequireUnlockedScreen $screen,
    ) {
        parent::__construct($auth);
    }

    public function stillValid(Request $request): bool
    {
        if (! $request->hasSession() || $request->user() === null) {
            return true;
        }

        $holds = ! SessionIdle::over($request) && $this->passwordHolds($request) && ! $this->devices->endedFor($request) && ! $this->support->over()
            && $this->address->admits($request) && ! $this->screen->holds($request);
        if ($holds) {
            SessionIdle::used($request);
        }

        return $holds;
    }

    /**
     * AuthenticateSession::handle without its sign-out: a remembered sign-in whose cookie names
     * another password, or a session that stored another password's hash, no longer holds. A session
     * with no stored hash yet holds (the middleware stores it on the next admin page).
     */
    private function passwordHolds(Request $request): bool
    {
        $password = $request->user()?->getAuthPassword();
        if (! is_string($password) || $password === '') {
            return true;
        }

        $guard = Auth::guard();
        if ($guard->viaRemember()) {
            $fromCookie = explode('|', (string) $request->cookies->get($guard->getRecallerName()))[2] ?? null;
            if ($fromCookie === null || $fromCookie === '' || ! $this->validatePasswordHash($password, $fromCookie)) {
                return false;
            }
        }

        $stored = $request->session()->get('password_hash_'.Auth::getDefaultDriver());

        return ! is_string($stored) || $this->validatePasswordHash($password, $stored);
    }
}
