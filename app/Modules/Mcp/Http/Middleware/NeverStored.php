<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** No browser, proxy or edge keeps the answer: it may carry a code, a token or a person's name. */
final readonly class NeverStored
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
