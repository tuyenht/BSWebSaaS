<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Http\Middleware;

use App\Modules\Mcp\Exceptions\OAuthRefusal;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 413 for a body longer than the address takes: by its Content-Length, and by reading no further than one byte
 * past the limit, so a body sent without a usable length is measured too, except a multipart one, which PHP has
 * taken apart. It spares the module's own work on the body only: PHP has read a form, and the framework a JSON
 * body, by the time any middleware runs.
 */
final readonly class LimitBody
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string $bytes): Response
    {
        $limit = (int) $bytes;
        if ((int) $request->headers->get('Content-Length', '0') > $limit || $this->longerThan($limit, $request)) {
            return new OAuthRefusal('invalid_request', 'The body is longer than this address takes.', Response::HTTP_REQUEST_ENTITY_TOO_LARGE)->response();
        }

        return $next($request);
    }

    private function longerThan(int $limit, Request $request): bool
    {
        return strlen((string) stream_get_contents($request->getContent(true), $limit + 1)) > $limit;
    }
}
