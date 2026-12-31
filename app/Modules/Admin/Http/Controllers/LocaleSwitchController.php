<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Errors\AdminErrorPages;
use App\Modules\Admin\Http\Middleware\RequireUnlockedScreen;
use App\Modules\Admin\Support\AdminPlane;
use App\Modules\Admin\Support\Locales;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Identity\Support\UserPreferences;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * The language switcher of both planes' top bars: the session's language (applied by SetLocale), kept
 * to the codes that have a lang/{code}.json file.
 *
 * A signed-in member's pick is saved as theirs too, so a mail written later by a worker reads in the
 * language they chose. This is a plain GET address, which another website can make a browser open, so
 * the account is written only for the admin's own wire:navigate link: its X-Livewire-Navigate header
 * cannot be sent from another website, nor by an image or a typed address. During a support session
 * the account belongs to the customer, and while the screen is locked nothing of the account is written: only the
 * session changes.
 *
 * The console's consent screen for an outside application is the page it was on by what the link carries
 * (`consent`, that screen's own query string), not by the page before: another tab may have been opened
 * since, and the browser's memory of an address drops a name given twice, which that screen refuses.
 */
final class LocaleSwitchController
{
    public function __invoke(Request $request, SupportSession $support, RequireUnlockedScreen $lock): RedirectResponse
    {
        $code = $request->query('set');

        if (is_string($code) && in_array($code, Locales::codes(), true)) {
            $request->session()->put('locale', $code);

            $member = Auth::user();
            if ($member instanceof User && $request->headers->has('X-Livewire-Navigate') && ! $support->active()
                && ($member->preferences['locale'] ?? null) !== $code && ! $lock->holds($request)) {
                UserPreferences::set($member, ['locale'], $code);
            }
        }

        return $request->query->has('consent') && AdminPlane::isPlatform()
            ? $this->toConsent($request->query('consent'))
            : $this->back($request);
    }

    /**
     * The consent screen of this host with $query as it was: printable characters only, or none of it.
     * The name of that route is all this module knows of the outside connections.
     */
    private function toConsent(mixed $query): RedirectResponse
    {
        $query = is_string($query) && preg_match('/\A[\x21-\x7E]+\z/', $query) === 1 ? '?'.$query : '';

        return redirect()->to(route('mcp.oauth.authorize').$query);
    }

    /**
     * Back to the page the switcher was on. This address can also be where a sign-in returns to (the
     * session had ended when it was opened): the page before is then a sign-in page, or the step of a
     * Google or Facebook sign-in that works once, which has nothing left for a signed-in member, so
     * they go to the first page of the admin. The page before is never this address itself, which would
     * send the browser round in circles, nor a page of another host, whoever asks. What was read of the
     * page before is what is returned to: its path and query, on this website's own address.
     */
    private function back(Request $request): RedirectResponse
    {
        $fallback = Auth::check() ? AdminErrorPages::home() : AdminPlane::route('login');
        $previous = parse_url(url()->previous($fallback));
        $path = is_array($previous) ? ($previous['path'] ?? '/') : '';
        $host = is_array($previous) ? ($previous['host'] ?? '') : '';

        if (strcasecmp($host, $request->getHost()) !== 0 || trim($path, '/') === $request->path()
            || (Auth::check() && (str_contains($path, '/oauth/')
                || AdminErrorPages::safeReturnPath($request, $path, $host) === null))) {
            return redirect()->to($fallback);
        }

        return redirect()->to(rtrim(url('/'), '/').'/'.ltrim($path, '/')
            .(isset($previous['query']) ? '?'.$previous['query'] : ''));
    }
}
