<?php

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Laravel\Passport\Passport;

require_once __DIR__.'/helpers.php';

/*
 * Connections are off until somebody switches them on and makes the signing keys. Off, every address of
 * the module is "not found" and nothing else of the platform notices.
 */

beforeEach(function (): void {
    mcpWebsites();
});

afterEach(function (): void {
    mcpOff();
});

/** Every address of the module, with the method an application or a browser uses. */
dataset('mcp addresses', [
    'metadata of a website' => ['GET', '/.well-known/oauth-protected-resource/mcp/sites/'.MCP_SITE_A],
    'metadata of the server' => ['GET', '/.well-known/oauth-authorization-server'],
    'registration' => ['POST', '/mcp/oauth/register'],
    'token' => ['POST', '/mcp/oauth/token'],
    'consent screen' => ['GET', '/mcp/oauth/authorize'],
    'consent choice' => ['POST', '/mcp/oauth/authorize'],
    'call to a website' => ['POST', '/mcp/sites/'.MCP_SITE_A],
    'stream of a website' => ['GET', '/mcp/sites/'.MCP_SITE_A],
    'end of a session' => ['DELETE', '/mcp/sites/'.MCP_SITE_A],
]);

it('is off by default', function (): void {
    expect((require config_path('mcp.php'))['connections']['enabled'])->toBeFalse();
});

it('answers not found while the switch is off, keys or no keys', function (string $method, string $path): void {
    mcpOn();
    config(['mcp.connections.enabled' => false]);

    $this->call($method, mcpUrl($path))->assertNotFound();
})->with('mcp addresses');

it('answers not found while the signing keys are missing, and says so once an hour', function (string $method, string $path): void {
    config(['mcp.connections.enabled' => true]);
    Passport::loadKeysFrom(sys_get_temp_dir().'/mcp-no-keys-here');
    Log::spy();

    $this->call($method, mcpUrl($path))->assertNotFound();
    $this->call($method, mcpUrl($path))->assertNotFound();

    Log::shouldHaveReceived('critical')->once();
})->with('mcp addresses');

it('turns away a choice without the form\'s own token as every page does, on or off, and saves nothing', function (bool $on): void {
    mcpOn();
    $key = mcpKeyOn($this->actingAs(mcpStaff(1))->get(mcpConsentUrl(mcpRegistered())));
    config(['mcp.connections.enabled' => $on]);
    // the framework leaves this check out while tests run
    app()->bind(PreventRequestForgery::class, fn ($app) => new class($app, $app['encrypter']) extends PreventRequestForgery
    {
        protected function runningUnitTests(): bool
        {
            return false;
        }
    });

    mcpDecide($key)->assertStatus(419);
    $sent = $this->post(mcpUrl('/mcp/oauth/authorize'), ['request' => $key, 'decision' => 'deny', '_token' => session()->token()]);

    expect($sent->getStatusCode())->toBe($on ? 200 : 404)
        ->and(DB::connection('pgsql_admin')->table('mcp_grants')->count())->toBe(0);
})->with(['on' => true, 'off' => false]);

it('leaves the rest of the platform as it was, on or off, with keys or without', function (Closure $state): void {
    $state();

    $this->get(mcpUrl('/'))->assertOk();
    $this->get(mcpUrl('/login'))->assertOk();
    $this->get('http://a.test/no-such-page')->assertNotFound();
})->with([
    'off' => [fn () => null],
    'on without keys' => [function (): void {
        config(['mcp.connections.enabled' => true]);
        Passport::loadKeysFrom(sys_get_temp_dir().'/mcp-no-keys-here');
    }],
    'on' => [fn () => mcpOn()],
]);

it('notices new keys without a restart', function (): void {
    config(['mcp.connections.enabled' => true]);
    Passport::loadKeysFrom(sys_get_temp_dir().'/mcp-no-keys-here');
    $this->get(mcpUrl('/.well-known/oauth-authorization-server'))->assertNotFound();

    mcpOn();
    $this->get(mcpUrl('/.well-known/oauth-authorization-server'))->assertOk();
});

it('answers an application in JSON whatever it accepts', function (): void {
    $answer = $this->call('POST', mcpUrl('/mcp/oauth/register'));

    expect($answer->headers->get('Content-Type'))->toContain('application/json')
        ->and($answer->headers->get('Set-Cookie'))->toBeNull();
});
