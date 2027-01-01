<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * How long a signed-in session goes without use before it is over: SignInRules::idleMinutes().
 *
 * The time of the last use is in the session itself, written on the sign-in event
 * (TrackSignedInDevice::signedIn), after each answered request (HoldSessionToHost, which also ends a
 * session that is over) and on a storefront page only members see (AdminSignedInSession). A session that
 * names none, signed in before the time was kept, is not over and counts from its first request. A
 * visitor's session is never read or written.
 *
 * The session is saved whole at the end of a request. Of two that overlap, the last to finish writes last
 * and its time is the later one, unless that one counts as no use (HoldSessionToHost) or is an ordinary
 * storefront page, which saves the session but names no use: the time is then the one that request found
 * when it began, and the session can end early by that much, never late.
 *
 * A request still at work when the time runs out counts only once answered: another request sent in those
 * seconds ends the session, and the first one's answer then writes its own copy back, signed in.
 */
final class SessionIdle
{
    public const string KEY = 'signed_in_last_use';

    /** Whether the request's session is signed in and has gone unused for too long. */
    public static function over(Request $request): bool
    {
        $last = self::signedIn($request) ? $request->session()->get(self::KEY) : null;
        if (! is_int($last)) {
            return false;
        }
        $idle = now()->getTimestamp() - $last;

        // younger than the lowest number there can be: a session in use never asks for the number
        return $idle > SignInRules::RANGES[SignInRules::IDLE_MINUTES]['min'] * 60
            && $idle > app(SignInRules::class)->idleMinutes() * 60;
    }

    /** The request's session, when signed in, is in use now. The time never moves back. */
    public static function used(Request $request): void
    {
        if (self::signedIn($request)) {
            $last = $request->session()->get(self::KEY);
            $now = now()->getTimestamp();
            $request->session()->put(self::KEY, is_int($last) ? max($last, $now) : $now);
        }
    }

    private static function signedIn(Request $request): bool
    {
        return $request->hasSession() && $request->session()->has(Auth::guard()->getName());
    }
}
