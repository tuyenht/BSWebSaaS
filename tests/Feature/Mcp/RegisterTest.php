<?php

use App\Modules\Mcp\Actions\RegisterApplication;
use App\Modules\Mcp\OAuth\LoopbackRedirect;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

require_once __DIR__.'/helpers.php';

/*
 * An application registers itself before anybody signs in: it gets an id and nothing else, only as a
 * public application on the person's own computer, and only under the name the consent screen speaks of.
 */

beforeEach(function (): void {
    mcpWebsites();
    mcpOn();
    $this->freezeSecond();
});

afterEach(function (): void {
    mcpOff();
});

it('registers Claude Code as a public application and stores its name without what follows', function (): void {
    $answer = mcpRegister(['redirect_uris' => [MCP_CALLBACK, 'http://127.0.0.1/cb?x=1']])->assertCreated();
    $row = DB::table('oauth_clients')->first();

    expect(Str::isUuid($answer->json('client_id')))->toBeTrue()
        ->and($answer->json())->toBe([
            'client_id' => $row->id,
            'client_id_issued_at' => now()->getTimestamp(),
            'client_name' => 'Claude Code',
            'redirect_uris' => [MCP_CALLBACK, 'http://127.0.0.1/cb?x=1'],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
            'scope' => 'mcp:read mcp:import mcp:redirects',
        ])
        ->and($row->name)->toBe('Claude Code')
        ->and($row->secret)->toBeNull()
        ->and($row->revoked)->toBeFalse()
        ->and($answer->headers->get('Cache-Control'))->toContain('no-store')
        ->and($answer->headers->get('X-Content-Type-Options'))->toBe('nosniff');
});

it('needs only a name and an address', function (): void {
    mcpRegister(['client_name' => 'Claude Code', 'grant_types' => null, 'response_types' => null, 'token_endpoint_auth_method' => null])->assertCreated();
});

it('refuses other applications and other ways to sign in', function (array $change, string $error): void {
    mcpRegister($change)->assertStatus(400)->assertJson(['error' => $error]);

    expect(DB::table('oauth_clients')->count())->toBe(0)
        ->and(RateLimiter::attempts(RegisterApplication::DAY_KEY))->toBe(0);
})->with([
    'no name' => [['client_name' => null], 'invalid_client_metadata'],
    'another name' => [['client_name' => 'Claude'], 'invalid_client_metadata'],
    'a longer name' => [['client_name' => 'Claude Codex'], 'invalid_client_metadata'],
    'a name in front' => [['client_name' => 'Not Claude Code'], 'invalid_client_metadata'],
    'a second line' => [['client_name' => "Claude Code (a\nb)"], 'invalid_client_metadata'],
    'a line before the bracket' => [['client_name' => "Claude Code\n(a)"], 'invalid_client_metadata'],
    'a hidden direction mark' => [['client_name' => "Claude Code (a\u{202E}b)"], 'invalid_client_metadata'],
    'over 80 characters' => [['client_name' => 'Claude Code ('.str_repeat('a', 70).')'], 'invalid_client_metadata'],
    'a name that is no text' => [['client_name' => ['Claude Code']], 'invalid_client_metadata'],
    'a secret' => [['token_endpoint_auth_method' => 'client_secret_basic'], 'invalid_client_metadata'],
    'client credentials' => [['grant_types' => ['authorization_code', 'client_credentials']], 'invalid_client_metadata'],
    'no grant type' => [['grant_types' => []], 'invalid_client_metadata'],
    'another response type' => [['response_types' => ['token']], 'invalid_client_metadata'],
    'no address' => [['redirect_uris' => []], 'invalid_redirect_uri'],
    'addresses that are no list' => [['redirect_uris' => MCP_CALLBACK], 'invalid_redirect_uri'],
    'six addresses' => [['redirect_uris' => array_fill(0, 6, MCP_CALLBACK)], 'invalid_redirect_uri'],
    'one good and one bad address' => [['redirect_uris' => [MCP_CALLBACK, 'https://example.test/cb']], 'invalid_redirect_uri'],
]);

it('sends codes to the person\'s own computer only', function (string $address, bool $accepted): void {
    expect(LoopbackRedirect::accepts($address))->toBe($accepted);
})->with([
    ['http://localhost', true],
    ['http://localhost/', true],
    ['http://localhost:65535/callback?a=1&b=2', true],
    ['http://127.0.0.1:3118/callback', true],
    ['http://[::1]:3118/callback', true],
    ['https://localhost/callback', false],
    ['http://localhost:65536/callback', false],
    ['http://localhost:0/callback', false],
    ['http://localhost:/callback', false],
    ['http://LOCALHOST/callback', false],
    ['http://127.0.0.2/callback', false],
    ['http://127.1/callback', false],
    ['http://localhost.evil.test/callback', false],
    ['http://127.0.0.1.evil.test/callback', false],
    ['http://user@localhost/callback', false],
    ['http://localhost@evil.test/callback', false],
    ['http://localhost:80@evil.test/callback', false],
    ['http://localhost/callback#part', false],
    ['http://localhost\\@evil.test/callback', false],
    ['http://localhost/call back', false],
    ["http://localhost/callback\n", false],
    ["http://localhost/call\tback", false],
    ['http://localhost/"><script>', false],
    ['http://example.test/callback', false],
    ['claude://callback', false],
    ['', false],
    ['http://localhost/'.str_repeat('a', 239), false],
    ['http://localhost/'.str_repeat('a', 238), true],
]);

it('lets only the port differ from what was registered', function (string $asked, bool $same): void {
    expect(LoopbackRedirect::isOneOf($asked, ['http://127.0.0.1/other', 'http://localhost:3118/callback?a=1']))->toBe($same);
})->with([
    ['http://localhost:3118/callback?a=1', true],
    ['http://localhost:9/callback?a=1', true],
    ['http://localhost/callback?a=1', true],
    ['http://127.0.0.1:3118/callback?a=1', false],
    ['http://localhost:3118/callback', false],
    ['http://localhost:3118/callback?a=2', false],
    ['http://localhost:3118/callback/?a=1', false],
    ['http://localhost:3118/other', false],
    ['https://localhost:3118/callback?a=1', false],
]);

it('stops an address after ten applications in a minute, twenty in an hour and forty in a day', function (): void {
    foreach (range(1, 10) as $_) {
        mcpRegister()->assertCreated();
    }
    mcpRegister()->assertStatus(429)->assertHeader('Retry-After');
    expect(DB::table('oauth_clients')->count())->toBe(10);

    $ten = function (): void {
        $this->travel(61)->seconds();
        foreach (range(1, 10) as $_) {
            mcpRegister()->assertCreated();
        }
    };
    $ten();
    $this->travel(61)->seconds();
    mcpRegister()->assertStatus(429);

    $this->travel(1)->hours();
    $ten();
    $ten();
    $this->travel(2)->hours();
    expect((int) mcpRegister()->assertStatus(429)->headers->get('Retry-After'))->toBeGreaterThan(3600 * 20);

    // one address is far from what the platform takes in a day: the others go on
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9']);
    mcpRegister()->assertCreated();
});

it('counts the address the proxy hands over, a whole IPv6 network as one', function (): void {
    $from = fn (string $address) => $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.5', 'HTTP_X_FORWARDED_FOR' => $address]);
    foreach (range(1, 10) as $i) {
        $from('2001:db8:1:2::'.$i);
        mcpRegister()->assertCreated();
    }

    $from('2001:db8:1:2:ffff::1');
    mcpRegister()->assertStatus(429);
    $from('2001:db8:1:3::1');
    mcpRegister()->assertCreated();
});

it('stops at five hundred applications a day over all addresses, and says so in the log', function (): void {
    foreach (range(1, RegisterApplication::PER_DAY - 1) as $_) {
        RateLimiter::hit(RegisterApplication::DAY_KEY, 86400);
    }
    mcpRegister()->assertCreated();
    Log::spy();

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9']);
    mcpRegister()->assertStatus(429)->assertHeader('Retry-After');
    mcpRegister()->assertStatus(429);

    expect(DB::table('oauth_clients')->count())->toBe(1);
    Log::shouldHaveReceived('warning')->once();
});
