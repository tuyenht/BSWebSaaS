<?php

use App\Modules\Mcp\Http\Middleware\AuthenticateConnection;
use App\Modules\Mcp\Http\Middleware\RequireConnectionsOn;
use App\Modules\Mcp\Models\McpGrant;
use App\Modules\Mcp\Providers\McpServiceProvider;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Server\Middleware\AddWwwAuthenticateHeader;
use Laravel\Mcp\Server\Middleware\ValidateOrigin;

require_once __DIR__.'/helpers.php';

/*
 * The addresses of the MCP connection: only on the platform host, and the two files that tell an
 * application how to connect.
 */

beforeEach(function (): void {
    mcpWebsites();
    mcpOn();
});

afterEach(function (): void {
    mcpOff();
});

/** @return array<string, RoutingRoute> the module's routes by name */
function mcpRoutes(): array
{
    return array_filter(Route::getRoutes()->getRoutesByName(), static fn (string $name): bool => str_starts_with($name, 'mcp.'), ARRAY_FILTER_USE_KEY);
}

it('opens its addresses on the platform host only', function (): void {
    $routes = mcpRoutes();

    expect(array_keys($routes))->toEqualCanonicalizing(['mcp.metadata.resource', 'mcp.metadata.server', 'mcp.oauth.register', 'mcp.oauth.token', 'mcp.oauth.authorize', 'mcp.oauth.decide', 'mcp.site']);
    foreach ($routes as $name => $route) {
        expect($route->getDomain())->toBe(config('tenancy.platform_host'), $name);
    }

    foreach (['/.well-known/oauth-protected-resource/mcp/sites/'.MCP_SITE_A, '/.well-known/oauth-authorization-server'] as $path) {
        $this->get(mcpUrl($path))->assertOk();
        $this->get('http://a.test'.$path)->assertNotFound();
    }
    expect($this->postJson('http://a.test/mcp/oauth/register', [])->getStatusCode())->toBeIn([404, 405]);
    expect($this->postJson('http://a.test/mcp/sites/'.MCP_SITE_A, [])->getStatusCode())->toBeIn([404, 405]);
    $this->get('http://a.test/mcp/sites/'.MCP_SITE_A)->assertNotFound();
    $this->get('http://a.test/mcp/oauth/authorize')->assertNotFound();
    expect($this->post('http://a.test/mcp/oauth/authorize')->getStatusCode())->toBeIn([404, 405]);
});

it('puts the switch, the origin check and the limit before every way to a website, and the check of the connection before its server', function (): void {
    $ways = array_filter(Route::getRoutes()->getRoutes(), static fn (RoutingRoute $route): bool => str_starts_with($route->uri(), 'mcp/sites'));

    expect(array_values(array_map(static fn (RoutingRoute $route): string => $route->methods()[0], $ways)))->toEqualCanonicalizing(['GET', 'DELETE', 'POST']);
    foreach ($ways as $way) {
        $before = app('router')->gatherRouteMiddleware($way);
        expect($way->getDomain())->toBe(config('tenancy.platform_host'))
            ->and($before)->toContain(RequireConnectionsOn::class, ValidateOrigin::class, ThrottleRequests::class.':'.McpServiceProvider::CALL_LIMITER)
            ->and(in_array(AuthenticateConnection::class, $before, true))->toBe($way->getName() === 'mcp.site')
            ->and($before)->not->toContain(AddWwwAuthenticateHeader::class);
    }
});

it('starts no session for an application', function (): void {
    foreach (['mcp.metadata.resource', 'mcp.metadata.server', 'mcp.oauth.register', 'mcp.oauth.token', 'mcp.site'] as $name) {
        expect(mcpRoutes()[$name]->gatherMiddleware())->not->toContain('web', $name);
    }
});

it('says which server signs people in, the same for a website that exists and one that does not', function (): void {
    DB::enableQueryLog();
    $answers = [];
    foreach ([MCP_SITE_A, '01JZZZZZZZZZZZZZZZZZZZZZZZ'] as $ulid) {
        $answers[] = str_replace($ulid, '{ulid}', $this->get(mcpUrl('/.well-known/oauth-protected-resource/mcp/sites/'.$ulid))->assertOk()->getContent());
    }

    expect($answers[0])->toBe($answers[1])
        ->and(DB::getQueryLog())->toBe([])
        ->and(json_decode($answers[0], true))->toBe([
            'resource' => mcpUrl('/mcp/sites/{ulid}'),
            'authorization_servers' => [mcpUrl('')],
            'scopes_supported' => McpGrant::SCOPES,
            'bearer_methods_supported' => ['header'],
        ]);
});

it('knows no file for an address that is no website\'s', function (string $ulid): void {
    $this->get(mcpUrl('/.well-known/oauth-protected-resource/mcp/sites/'.$ulid))->assertNotFound();
})->with(['too short' => ['01JZZ'], 'a letter that is never used' => ['01JZZZZZZZZZZZZZZZZZZZZZZU'], 'small letters' => [strtolower(MCP_SITE_A)], 'over the largest' => ['81JZZZZZZZZZZZZZZZZZZZZZZA']]);

it('describes a server for public applications with S256 only', function (): void {
    $this->get(mcpUrl('/.well-known/oauth-authorization-server'))->assertOk()->assertExactJson([
        'issuer' => mcpUrl(''),
        'authorization_endpoint' => mcpUrl('/mcp/oauth/authorize'),
        'token_endpoint' => mcpUrl('/mcp/oauth/token'),
        'registration_endpoint' => mcpUrl('/mcp/oauth/register'),
        'scopes_supported' => McpGrant::SCOPES,
        'response_types_supported' => ['code'],
        'grant_types_supported' => ['authorization_code', 'refresh_token'],
        'code_challenge_methods_supported' => ['S256'],
        'token_endpoint_auth_methods_supported' => ['none'],
    ]);
});
