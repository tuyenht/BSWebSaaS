<?php

declare(strict_types=1);

use App\Modules\Mcp\Http\Middleware\AuthenticateConnection;
use App\Modules\Mcp\Http\Middleware\LimitBody;
use App\Modules\Mcp\Providers\McpServiceProvider;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

require_once __DIR__.'/helpers.php';

/*
 * How long a body the three addresses a program posts to take: a longer one gets 413 whether or not it says
 * its length, and one of exactly the longest length is served.
 */

beforeEach(function (): void {
    mcpWebsites();
    mcpOn();
});

afterEach(function (): void {
    mcpOff();
});

/** @param  array<string, string>  $server */
function mcpBody(string $path, string $type, string $body, array $server = []): TestResponse
{
    return test()->call('POST', mcpUrl($path), [], [], [], ['CONTENT_TYPE' => $type, 'HTTP_ACCEPT' => 'application/json, text/event-stream', ...$server], $body);
}

dataset('addresses a program posts to', [
    'registration' => ['/mcp/oauth/register', 'application/json', McpServiceProvider::OAUTH_BODY],
    'token' => ['/mcp/oauth/token', 'application/x-www-form-urlencoded', McpServiceProvider::OAUTH_BODY],
    'call' => ['/mcp/sites/'.MCP_SITE_A, 'application/json', McpServiceProvider::CALL_BODY],
]);

it('refuses a body that says it is too long, without reading the database', function (string $path, string $type, int $limit): void {
    DB::enableQueryLog();
    $answer = mcpBody($path, $type, '', ['CONTENT_LENGTH' => (string) ($limit + 1)])->assertStatus(413)->assertJsonPath('error', 'invalid_request');

    expect(DB::getQueryLog())->toBe([])->and($answer->headers->get('Cache-Control'))->toContain('no-store');
    expect(mcpBody($path, $type, '', ['CONTENT_LENGTH' => (string) $limit])->getStatusCode())->toBeIn([400, 401]);
})->with('addresses a program posts to');

it('measures a body that says no usable length', function (string $path, string $type, int $limit, ?string $length): void {
    $said = $length === null ? [] : ['CONTENT_LENGTH' => $length];

    mcpBody($path, $type, str_repeat(' ', $limit + 1), $said)->assertStatus(413)->assertJsonPath('error', 'invalid_request');
    expect(mcpBody($path, $type, str_repeat(' ', $limit), $said)->getStatusCode())->toBeIn([400, 401]);
})->with('addresses a program posts to')->with(['none' => null, 'empty' => '', 'below zero' => '-1', 'less than was sent' => '5']);

it('serves a registration, an exchange and a call of exactly the longest length', function (): void {
    $metadata = (string) json_encode(['client_name' => 'Claude Code', 'redirect_uris' => [MCP_CALLBACK]]);
    $client = mcpBody('/mcp/oauth/register', 'application/json', str_pad($metadata, McpServiceProvider::OAUTH_BODY))->assertCreated()->json('client_id');
    $form = http_build_query(mcpCodeForm($client, mcpCode(mcpStaff(), $client)));
    $token = mcpBody('/mcp/oauth/token', 'application/x-www-form-urlencoded', str_pad($form, McpServiceProvider::OAUTH_BODY, '&'))->assertOk()->json('access_token');

    mcpBody('/mcp/sites/'.MCP_SITE_A, 'application/json', str_pad('{"jsonrpc":"2.0","id":1,"method":"tools/list","params":{}}', McpServiceProvider::CALL_BODY), ['HTTP_AUTHORIZATION' => 'Bearer '.$token])
        ->assertOk()->assertJsonPath('result.tools.0.name', 'get_website');
});

it('counts a refused body against the address, and looks at its length before the connection', function (string $name): void {
    $before = app('router')->gatherRouteMiddleware(Route::getRoutes()->getByName($name));
    $places = array_values(array_filter(array_map(static fn (string $one): string => explode(':', $one)[0], $before),
        static fn (string $one): bool => in_array($one, [ThrottleRequests::class, LimitBody::class, AuthenticateConnection::class], true)));

    expect($places)->toBe([ThrottleRequests::class, LimitBody::class, ...($name === 'mcp.site' ? [AuthenticateConnection::class] : [])]);
})->with(['mcp.oauth.register', 'mcp.oauth.token', 'mcp.site']);

it('is not found, whatever the length, while connections are off', function (string $path, string $type, int $limit): void {
    config(['mcp.connections.enabled' => false]);

    mcpBody($path, $type, '', ['CONTENT_LENGTH' => (string) ($limit + 1)])->assertNotFound();
})->with('addresses a program posts to');
