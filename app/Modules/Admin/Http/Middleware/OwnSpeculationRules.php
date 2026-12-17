<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Admin and console pages, their sign-in pages included, name their own empty speculation rules, so Cloudflare Speed Brain leaves
 * them alone. Behind Cloudflare, Speed Brain adds `Speculation-Rules: "/cdn-cgi/speculation"` to every
 * page, and the browser then prefetches each link the moment it is pressed. The edge answers such a
 * prefetch only from its cache, and admin pages are never cached there (private, no-store), so every
 * one came back 503: a wasted request per link, racing the side menu's own warm-up
 * (resources/js/admin-nav-warm.js). Cloudflare never replaces a Speculation-Rules header the origin
 * sends, so naming ours turns Speed Brain off for these pages on every host, with no dashboard rule.
 * The website's own pages keep Speed Brain.
 */
final class OwnSpeculationRules
{
    /** The empty rule set (routes/web.php); a new address if it ever holds rules, as it is cached for a day. */
    public const PATH = '/_speculation.json';

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        // An error page drawn for an exception (the in-shell 403/404) has no type yet at this point:
        // Laravel fills it in after the whole stack, and it is HTML.
        $type = $response->headers->get('Content-Type');

        if (! $response->headers->has('Speculation-Rules') && ($type === null || str_starts_with($type, 'text/html'))) {
            $response->headers->set('Speculation-Rules', '"'.self::PATH.'"');
        }

        return $response;
    }
}
