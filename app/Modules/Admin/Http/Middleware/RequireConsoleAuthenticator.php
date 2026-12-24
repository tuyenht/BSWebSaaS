<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Middleware;

use App\Modules\Admin\Livewire\Account;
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
 * ping, their own theme and hint preferences, and the start of a «Liên kết» link. Everything else
 * on the console is refused: a page opened in the browser goes to the account page's «Bảo mật» tab,
 * anything else (a Livewire update of another screen, a form post, a JSON caller) gets 403. A route
 * may name its own page to show in place of that redirect (NOTICE), where leaving would lose what the
 * person came with; it is refused all the same.
 *
 * Sign-in is unchanged (an e-mailed code still lets them in as the second step); the language switch,
 * the console's front page and its sign-in screens are outside the signed-in group. Websites'
 * admins are untouched (another host), and so is staff with the app. A console screen never answers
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
            return $this->notice($request)?->answer($request) ?? redirect()->route('platform.account', ['tab' => 'security']);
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
            return $this->onlyAccount($request);
        }

        return $request->routeIs(...self::OPEN_ROUTES);
    }

    /**
     * Whether every component a Livewire update names is the account page. The name is read before
     * Livewire checks the snapshot's checksum, which then refuses a snapshot whose name was changed.
     */
    private function onlyAccount(Request $request): bool
    {
        $names = $this->componentNames($request);
        $account = app('livewire.finder')->normalizeName(Account::class);
        if ($names === null || $names === [] || $account === null) {
            return false;
        }

        foreach ($names as $name) {
            if ($name !== $account) {
                return false;
            }
        }

        return true;
    }

    /**
     * The component names a Livewire update's snapshots carry, or null when one cannot be read.
     *
     * @return list<string>|null
     */
    private function componentNames(Request $request): ?array
    {
        $components = $request->input('components');
        if (! is_array($components)) {
            return null;
        }
        $names = [];
        foreach ($components as $component) {
            $snapshot = is_array($component) && is_string($component['snapshot'] ?? null)
                ? json_decode($component['snapshot'], true)
                : null;
            $name = is_array($snapshot) && is_array($snapshot['memo'] ?? null) ? ($snapshot['memo']['name'] ?? null) : null;
            if (! is_string($name)) {
                return null;
            }
            $names[] = $name;
        }

        return $names;
    }
}
