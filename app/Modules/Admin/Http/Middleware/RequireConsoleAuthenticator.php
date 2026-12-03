<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Middleware;

use App\Modules\Admin\Livewire\Account;
use App\Modules\Identity\Models\User;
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
 * anything else (a Livewire update of another screen, a form post, a JSON caller) gets 403.
 *
 * Sign-in is unchanged (an e-mailed code still lets them in as the second step); the language switch,
 * the console's front page and its sign-in screens are outside the signed-in group. Websites'
 * admins are untouched (another host), and so is staff with the app; only a console screen's
 * update (an old snapshot) sent under a website's host by someone without the app is refused there. Reads only the user row the
 * guard has already loaded; keeps nothing between requests.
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

    /** The name prefix of the console's own screens (Livewire components). */
    private const string CONSOLE_SCREENS = 'admin.platform.';

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->withoutApp($request)) {
            return $next($request);
        }
        if ($request->getHost() !== config('tenancy.platform_host')) {
            // A console screen's update sent under a website's host (an old snapshot keeps working
            // anywhere) still needs the app; everything else on a website is not the console's business.
            if ($request->routeIs('livewire.update') && $this->namesConsoleScreen($request)) {
                abort(403);
            }

            return $next($request);
        }
        if ($this->open($request)) {
            return $next($request);
        }

        if (($request->isMethod('GET') || $request->isMethod('HEAD'))
            && ! $request->hasHeader('X-Livewire') && ! $request->expectsJson()) {
            return redirect()->route('platform.account', ['tab' => 'security']);
        }

        abort(403);
    }

    private function withoutApp(Request $request): bool
    {
        $user = $request->user();

        return $user instanceof User && $user->two_factor_confirmed_at === null;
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

    /** Whether a Livewire update names a console screen (or cannot be read, which is refused too). */
    private function namesConsoleScreen(Request $request): bool
    {
        $names = $this->componentNames($request);
        if ($names === null) {
            return true;
        }
        foreach ($names as $name) {
            if (str_starts_with($name, self::CONSOLE_SCREENS)) {
                return true;
            }
        }

        return false;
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
