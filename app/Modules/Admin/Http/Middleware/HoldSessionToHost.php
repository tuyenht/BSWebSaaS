<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Middleware;

use App\Modules\Admin\Support\SessionHost;
use App\Modules\Admin\Support\SupportSignIn;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Ends a signed-in session shown on a host it does not belong to (SessionHost) and lets the request go
 * on as a visitor's: the pages behind `auth` then answer as for any guest, and where TrackSignedInDevice
 * runs, a Livewire update or another change sent from a page of that session is refused. In the `web`
 * group, ordered before every middleware that asks who is signed in (bootstrap/app.php), so a route
 * cannot be added without it. The storefront's pages start their session themselves and ask
 * SignedInSession instead.
 */
final readonly class HoldSessionToHost
{
    /** Request attribute: this request's session was ended here. */
    public const string ENDED = 'session.ended_on_host';

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (SessionHost::holds($request)) {
            return $next($request);
        }

        $this->endSupport();
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        $request->attributes->set(self::ENDED, true);

        return $next($request);
    }

    /** A support session ends on record, on its own website. A record that fails never keeps the session. */
    private function endSupport(): void
    {
        try {
            $code = app(SupportSession::class)->current()['session_ulid'] ?? null;
            $member = Auth::user();
            if ($code !== null && $member instanceof User) {
                app(SupportSignIn::class)->endAsMember($member, $code, 'another_host');
            }
        } catch (Throwable $e) {
            report($e);
        }
    }
}
