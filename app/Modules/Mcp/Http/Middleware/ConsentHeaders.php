<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The consent screen is never drawn inside another page (a click on «Cho phép» must be meant), never kept
 * by a browser or proxy, and tells nobody where the person came from. AddSecurityHeaders, which runs after
 * this one, keeps the stricter values it finds.
 */
final readonly class ConsentHeaders
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Content-Security-Policy', "frame-ancestors 'none'");
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
