<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Middleware;

use App\Modules\Admin\Support\SessionHost;
use App\Modules\Admin\Support\SessionIdle;
use App\Modules\Admin\Support\SupportSignIn;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Ends a signed-in session shown on a host it does not belong to (SessionHost), or unused for too long
 * (SessionIdle), and lets the request go on as a visitor's: the pages behind `auth` then answer as for any guest, and where TrackSignedInDevice
 * runs, a Livewire update or another change sent from a page of that session is refused. In the `web`
 * group, ordered before every middleware that asks who is signed in (bootstrap/app.php), so a route
 * cannot be added without it. The storefront's pages start their session themselves and ask
 * SignedInSession instead.
 *
 * A request it lets on counts as a use of the session, except what the page's own countdown leaves out too:
 * the answers named in keptAlive (resources/js/admin-session.js), the page's question whether the session
 * still stands, and the call that covers the screen. The two must mean the same thing. What a page asks by
 * itself counts on both sides too: a payment waited for, a domain, mail or address change being checked,
 * an AI answer being written, the editor's own beats up to ten minutes after the last key. Such a page
 * left open keeps its session for as long as it asks; only the lock of the screen (423) covers it, set by
 * the member or by itself where the website's owner turned that on (never on the console or in a support session).
 */
final readonly class HoldSessionToHost
{
    /** Request attribute: this request's session was ended here. */
    public const string ENDED = 'session.ended_on_host';

    /** Asks whether the session is signed in, or covers the screen, which a page also does by itself: no use of it. */
    private const array NO_USE = ['admin.session.state', 'platform.session.state', 'admin.session.lock'];

    /** Answers that are no use of the session: not signed in, the form token expired, the screen is locked. */
    private const array NO_USE_ANSWERS = [Response::HTTP_UNAUTHORIZED, 419, Response::HTTP_LOCKED];

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        // the storefront starts its session further in, and asks SignedInSession there
        if (! $request->hasSession()) {
            return $next($request);
        }
        $elsewhere = ! SessionHost::holds($request);
        if (! $elsewhere && ! SessionIdle::over($request)) {
            $response = $next($request);
            if (self::isUse($request, $response->getStatusCode())) {
                SessionIdle::used($request);
            }

            return $response;
        }

        $this->endSupport($elsewhere ? 'another_host' : 'expired');
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        $request->attributes->set(self::ENDED, true);

        return $next($request);
    }

    private static function isUse(Request $request, int $status): bool
    {
        return ! $request->routeIs(...self::NO_USE)
            && ! in_array($status, self::NO_USE_ANSWERS, true)
            // whoever fails to open a locked screen is not shown to be its member
            && ($status === Response::HTTP_OK || ! $request->routeIs('admin.session.unlock'));
    }

    /** A support session ends on record, on its own website. A record that fails never keeps the session. */
    private function endSupport(string $why): void
    {
        try {
            $code = app(SupportSession::class)->current()['session_ulid'] ?? null;
            $member = Auth::user();
            if ($code !== null && $member instanceof User) {
                app(SupportSignIn::class)->endAsMember($member, $code, $why);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }
}
