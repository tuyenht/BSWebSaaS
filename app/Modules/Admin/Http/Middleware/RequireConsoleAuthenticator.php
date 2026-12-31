<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Middleware;

use App\Modules\Admin\Livewire\Account;
use App\Modules\Admin\Support\AccountRecoveryPages;
use App\Modules\Admin\Support\LivewireUpdate;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Contracts\AuthenticatorNotice;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Platform staff work on the console only with an authenticator app turned on. A signed-in member
 * on the console host whose app is not confirmed (two_factor_confirmed_at null) reaches only their
 * own account page, where the app is turned on, and what that page itself uses: its Livewire
 * updates (the Account component alone, every component of the batch), signing out, the session
 * ping, their own theme and hint preferences, and the start of a «Liên kết» link. The account recovery
 * pages (AccountRecoveryPages) use no sign-in, so their updates pass too. Everything else
 * on the console is refused: a page opened in the browser goes to the account page's «Bảo mật» tab,
 * anything else (a Livewire update of another screen, a form post, a JSON caller) gets 403. A route
 * may name its own page to show in place of that redirect (NOTICE), where leaving would lose what the
 * person came with; it is refused all the same.
 *
 * Sign-in is unchanged (an e-mailed code still lets them in as the second step); the language switch,
 * the public intro a visitor gets on the front page and the sign-in screens are outside it. Websites'
 * admins are untouched (another host, with a rule of its own while the website asks for it:
 * RequireWebsiteAuthenticator), and so is staff with the app. A console screen never answers
 * under a website's host, for anyone: the screens refuse it themselves (Livewire\Concerns\ConsoleOnly).
 * Reads only the user row the guard has already loaded; keeps nothing between requests.
 */
final readonly class RequireConsoleAuthenticator
{
    /** Console routes still open without the app: the account page and what it uses. */
    public const array OPEN_ROUTES = [
        'platform.account',
        'platform.logout',
        'platform.session.ping',
        'platform.theme.save',
        'platform.theme.reset',
        'platform.hint.dismiss',
        'platform.oauth.start',
    ];

    /** The key of a route's action that names its AuthenticatorNotice. */
    public const string NOTICE = 'authenticator_notice';

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->getHost() !== config('tenancy.platform_host') || ! $this->withoutApp($request) || $this->open($request)) {
            return $next($request);
        }

        if (($request->isMethod('GET') || $request->isMethod('HEAD'))
            && ! $request->hasHeader('X-Livewire') && ! $request->expectsJson()) {
            return $this->notice($request)?->answer($request) ?? redirect()->to(route('platform.account', ['tab' => 'security']).'#ac-h-tfa');
        }

        abort(403);
    }

    private function notice(Request $request): ?AuthenticatorNotice
    {
        $named = $request->route()?->getAction(self::NOTICE);
        $notice = is_string($named) ? app($named) : null;

        return $notice instanceof AuthenticatorNotice ? $notice : null;
    }

    private function withoutApp(Request $request): bool
    {
        $user = $request->user();

        return $user instanceof User && ! $user->hasAuthenticatorApp();
    }

    private function open(Request $request): bool
    {
        if ($request->routeIs('livewire.update')) {
            return LivewireUpdate::only($request, [Account::class, ...AccountRecoveryPages::COMPONENTS]);
        }

        return $request->routeIs(...self::OPEN_ROUTES);
    }
}
