<?php

declare(strict_types=1);

namespace App\Modules\Signup\Http\Controllers;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Signup\Support\SignupHandoff;
use App\Modules\Tenancy\Context\CurrentSite;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * The website side of «Mở trang quản trị» after sign-up: redeems the one-time link the sign-up host
 * sent the browser here with (SignupHandoff) and signs the new owner in on this website.
 *
 * A GET because it is where the sign-up host's answer to «Mở trang quản trị» redirects the browser; that
 * page's content policy names this host for it (GuardSignupHost::FORM_TARGETS), and every redirect from
 * here stays on this host. The token leaves the address bar at once (303 to the dashboard) and the
 * Referrer-Policy keeps query strings from other hosts. Refused — the link spent, expired, made for
 * another website or another browser, the account already handed off once, or with a second factor of
 * its own, or with no role on this website — it lands on this website's sign-in page with a plain
 * message telling the customer to sign in the way they signed up (with a password, or with Google when
 * the account has none). A refusal signs nobody out: whoever this browser was signed in as stays so
 * (signing out on a refusal would turn any link into a forced sign-out that could be sent to anyone).
 */
final readonly class SignupHandoffController
{
    public function __construct(private SignupHandoff $handoff, private CurrentSite $current) {}

    public function enter(Request $request): RedirectResponse
    {
        $token = $request->query('token');
        $user = is_string($token) && $token !== '' ? $this->handoff->redeem($token, $this->current->id(), (string) $request->userAgent()) : null;

        // a member of this website (its owner role, given when the website was made), and the
        // account's one hand-off, claimed only now
        if ($user === null || ! $user->roles()->exists() || ! $this->handoff->claim($user)) {
            return redirect()->route('admin.login', [], 303)->withErrors(['email' => __('signup.handoff.invalid')]);
        }

        // whatever this browser had on this host gives way; no "remember me", no intended URL
        Auth::logout();
        $request->session()->invalidate();
        Auth::login($user);
        $request->session()->regenerate();
        Audit::record('auth.login.succeeded', [
            'actor_id' => $user->getAuthIdentifier(),
            'actor_label' => $user->email,
            'meta' => ['factor' => 'signup_handoff'],
        ]);

        return redirect()->route('admin.dashboard', [], 303);
    }
}
