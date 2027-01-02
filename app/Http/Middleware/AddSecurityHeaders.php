<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PreviewMode;
use App\Modules\Signup\Http\Middleware\GuardSignupHost;
use App\Modules\Storefront\Support\PageCsp;
use App\Modules\Tenancy\Context\ResolvedHost;
use App\Modules\Tenancy\Context\SiteResolver;
use App\Modules\Tenancy\Domains\DomainName;
use App\Modules\Tenancy\Support\SignupHost;
use App\Modules\Theme\Chrome\StorefrontCsp;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Adds HTTP security headers to every web response on both planes. First in the `web` group
 * (bootstrap/app.php), so an answer given by any other middleware of the route carries them too.
 *
 * Five baseline headers apply unconditionally (storefront + admin + platform):
 *   Strict-Transport-Security (by kind of host, see hsts()), X-Content-Type-Options, X-Frame-Options,
 *   Referrer-Policy, Permissions-Policy.
 *
 * Content-Security-Policy is plane-specific:
 *   Storefront (pure Blade SSR, known origins) — strict allow-list CSP applied (StorefrontCsp),
 *   as Storefront\Support\PageCsp decides it: loosened (StorefrontCsp::withEmbedCode) only on a page
 *   that printed the website's embed code; widened by the website's Google tags on a page that
 *   printed them, with their exact list sent as Content-Security-Policy-Report-Only. A sign-up page
 *   that names where its form may lead (GuardSignupHost::FORM_TARGETS) adds those hosts to form-action.
 *   Admin + platform (Livewire 4 / Alpine.js) — CSP omitted entirely.
 *   Livewire hydration and Alpine reactivity require 'unsafe-eval'; shipping a
 *   strict CSP on those planes would break the admin UI. Omitting CSP there is
 *   acceptable because access is gated behind authentication and the five
 *   baseline headers still protect against the most common framing / sniffing
 *   attacks.
 *
 * Cache-Control: a page answered to a signed-in person on the admin or the platform console is
 * `no-store, private` (keepsNoCopy()). The storefront's caching headers are never touched here.
 *
 * Plane detection: a request is NOT on the storefront plane when it targets the
 * dedicated platform console host OR when its URL path starts with the
 * configured admin prefix.
 */
final readonly class AddSecurityHeaders
{
    public function __construct(private SiteResolver $sites) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        // ── Five baseline headers (every web response, both planes) ─────────
        $response->headers->set('Strict-Transport-Security', $this->hsts($request));
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        // A page that asked never to be framed, not even by us (the MCP consent page), keeps that.
        if ($response->headers->get('X-Frame-Options') !== 'DENY') {
            $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
        }
        // A page that asked to send no referrer at all (the admin's product preview) keeps that
        // stricter value; every other response gets the baseline.
        if ($response->headers->get('Referrer-Policy') !== 'no-referrer') {
            $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        }
        // The camera is for a website's admin alone («Chụp ảnh» in the library and the picture picker), for a
        // person signed in there, and for its own pages only: never for another site's page it frames, its
        // preview of a storefront page, its sign-in, the storefront, the console or the sign-up host.
        // A second layer: a file the web server sends itself carries no policy and not every browser reads the
        // header, so what decides is the permission each member gives in their own browser.
        $camera = $this->isSiteAdmin($request) ? '(self)' : '()';
        $response->headers->set('Permissions-Policy', 'geolocation=(), microphone=(), camera='.$camera);

        // ── Content-Security-Policy: storefront plane only ───────────────────
        // A page that printed the website's extra embed code (only for a visitor with no session, on
        // a website whose owner switched it on) and was answered as drawn (200, or its 304) gets the
        // one loosened policy; every other response — an error raised after the code was printed
        // included — keeps the strict one.
        // A page that printed the website's Google tags adds their sources, with the exact list sent
        // Report-Only while it is proved (PageCsp).
        if ($this->isStorefrontPlane($request)) {
            $response->headers->remove(PageCsp::REPORT_ONLY_HEADER);
            foreach (app(PageCsp::class)->headers($response->getStatusCode()) as $name => $value) {
                $response->headers->set($name, $value);
            }
            // a sign-up page whose form ends on another host (Google, the new website) names it
            $targets = SignupHost::matches($request) ? Cast::strings($request->attributes->get(GuardSignupHost::FORM_TARGETS)) : [];
            if ($targets !== []) {
                $response->headers->set(PageCsp::HEADER, StorefrontCsp::header(['form-action' => $targets]));
            }
        } elseif ($this->keepsNoCopy($response)) {
            $response->headers->set('Cache-Control', 'no-store, private');
        }

        return $response;
    }

    /**
     * Whether this admin or console answer is a page drawn for a signed-in person that does not yet
     * tell the browser to keep no copy. Livewire says so for a page that holds one of its components;
     * this holds for every other page too, however it is drawn, so Back after the session ended asks
     * the server again. A redirect shows nothing and keeps its own caching (the 301 to a website's
     * running address), as does anything that is not HTML (a download, JSON). Reads who the request
     * already found signed in: no query.
     */
    private function keepsNoCopy(Response $response): bool
    {
        // An error page has no type yet at this point: Laravel fills it in later, and it is HTML.
        $type = $response->headers->get('Content-Type');

        return Auth::guard()->hasUser()
            && ! $response->isRedirection()
            && ($type === null || str_starts_with(strtolower($type), 'text/html'))
            && ! $response->headers->hasCacheControlDirective('no-store');
    }

    /**
     * The platform's own names commit to HTTPS for a year, subdomains included. Any other host —
     * a customer's domain above all — commits for 30 days and speaks for itself only: its
     * subdomains may be served elsewhere (mail, another website), and the customer can still move
     * the domain away. One strong header on a customer's root domain would bind all of that for a
     * year, so the kind of host is decided here for EVERY response (redirects, Livewire updates,
     * errors), not only where the tenancy middleware ran.
     */
    private function hsts(Request $request): string
    {
        $strong = 'max-age=31536000; includeSubDomains';
        $resolved = $request->attributes->get(ResolvedHost::class);
        $host = rtrim(strtolower($request->getHost()), '.');

        // A platform name is decided from config alone: no lookup (the sign-up host reads no table).
        if (DomainName::isReserved($host)) {
            return $strong;
        }

        if (! $resolved instanceof ResolvedHost) {
            try {
                $resolved = $this->sites->resolve($host);
            } catch (Throwable $e) {
                // the answer in hand still leaves with its headers; a platform name was settled above
                report($e);
                $resolved = null;
            }
        }

        return $resolved?->isPlatformSubdomain === true ? $strong : 'max-age=2592000';
    }

    /**
     * Returns true when the request belongs to the storefront plane.
     *
     * A request is NOT storefront when:
     *   – it targets the dedicated platform console host, or
     *   – its path falls under the configured admin URL prefix.
     */
    private function isStorefrontPlane(Request $request): bool
    {
        return ! $this->isConsole($request) && ! $this->isUnderAdminPrefix($request);
    }

    /**
     * A screen of a website's admin, drawn for a signed-in person. The browser takes the policy from the
     * page it loads, and the screens opened from there come without another; every way through the sign-in
     * loads a page anew, so the sign-in itself needs none. Reads who the request already found signed in: no query.
     */
    private function isSiteAdmin(Request $request): bool
    {
        return Auth::guard()->hasUser()
            && ! $this->isConsole($request)
            && ! SignupHost::matches($request)
            && $this->isUnderAdminPrefix($request)
            && ! PreviewMode::on();
    }

    private function isConsole(Request $request): bool
    {
        $rawHost = config('tenancy.platform_host');

        return $request->getHost() === (is_string($rawHost) ? $rawHost : '');
    }

    private function isUnderAdminPrefix(Request $request): bool
    {
        $rawPrefix = config('admin.prefix', 'admin');
        $adminPrefix = trim(is_string($rawPrefix) ? $rawPrefix : 'admin', '/');

        return $request->is($adminPrefix, $adminPrefix.'/*');
    }
}
