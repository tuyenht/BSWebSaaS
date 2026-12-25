<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/** The innermost middleware of a route: the controller did all its work, then the request faults. */
final class FaultAfterController
{
    public static function on(string $routeName): void
    {
        $route = Route::getRoutes()->getByName($routeName);
        assert($route !== null);
        $route->middleware(self::class);
        $route->computedMiddleware = null; // gathered already when the route served a request before
    }

    public function handle(Request $request, Closure $next): Response
    {
        $next($request);

        throw new RuntimeException('a fault after the controller');
    }
}
