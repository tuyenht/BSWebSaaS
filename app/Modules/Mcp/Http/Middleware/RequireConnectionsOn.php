<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Http\Middleware;

use App\Modules\Mcp\Support\McpConnections;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** "Not found" on every address of the module while connections are switched off or have no signing keys. */
final readonly class RequireConnectionsOn
{
    public function __construct(private McpConnections $connections) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($this->connections->available(), 404);

        return $next($request);
    }
}
