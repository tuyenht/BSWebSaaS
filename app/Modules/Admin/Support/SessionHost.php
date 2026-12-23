<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * The host a signed-in session belongs to. Every website and the console share one account table and
 * one session store, so the session itself names the host it was signed in on and holds nowhere else.
 *
 * The host is written on the sign-in event (TrackSignedInDevice::signedIn), so no way of signing in
 * can leave it out; a session that names none does not hold. HoldSessionToHost asks on every page
 * that starts a session, SignedInSession on the storefront. The host is the request's own (lower
 * case, no port), compared exactly: two hosts of one website are two hosts, as they are for the
 * browser's cookies.
 */
final class SessionHost
{
    public const string KEY = 'signed_in_host';

    /** A member just signed in on this request: their session (the one the guard wrote to) belongs to its host. */
    public static function stamp(Request $request): void
    {
        session()->put(self::KEY, $request->getHost());
    }

    /**
     * False when the request's session is signed in and belongs to another host, or names none. Reads
     * the session only, no query.
     */
    public static function holds(Request $request): bool
    {
        if (! $request->hasSession()) {
            return true;
        }
        $session = $request->session();

        return ! $session->has(Auth::guard()->getName()) || $session->get(self::KEY) === $request->getHost();
    }
}
