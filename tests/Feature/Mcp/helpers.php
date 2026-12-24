<?php

use App\Modules\Mcp\Actions\RegisterApplication;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;

/*
 * What the tests of the MCP connection share: the switch on with a key pair made for this process, the
 * addresses, and an application registered the way Claude Code does it.
 */

const MCP_SITE_A = '01JZZZZZZZZZZZZZZZZZZZZZZA';
const MCP_SITE_B = '01JZZZZZZZZZZZZZZZZZZZZZZB';
const MCP_CALLBACK = 'http://localhost:3118/callback';

/** Turns connections on with signing keys made now, in a directory of this process, and an empty store. */
function mcpOn(): void
{
    static $directory = null;
    if ($directory === null) {
        $directory = sys_get_temp_dir().'/mcp-keys-'.getmypid().'-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($directory, 0700);
        $pair = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($pair, $private);
        file_put_contents($directory.'/oauth-private.key', $private);
        file_put_contents($directory.'/oauth-public.key', openssl_pkey_get_details($pair)['key']);
        chmod($directory.'/oauth-private.key', 0600);
        chmod($directory.'/oauth-public.key', 0600);
        register_shutdown_function(static function () use ($directory): void {
            array_map(unlink(...), glob($directory.'/*.key') ?: []);
            @rmdir($directory);
        });
    }

    Passport::loadKeysFrom($directory);
    config(['mcp.connections.enabled' => true]);
}

/** Back to how the application starts: no key directory of ours (the switch goes with the test's config). */
function mcpOff(): void
{
    Passport::$keyPath = null;
}

/** Websites A and B with ulids an address can carry, no application registered, no limiter counted. */
function mcpWebsites(): void
{
    seedTenancy();
    $admin = DB::connection('pgsql_admin');
    $admin->table('oauth_clients')->delete();
    $admin->table('sites')->where('id', 1)->update(['ulid' => MCP_SITE_A]);
    $admin->table('sites')->where('id', 2)->update(['ulid' => MCP_SITE_B]);
    Cache::flush();
    RateLimiter::clear(RegisterApplication::DAY_KEY);
}

function mcpUrl(string $path): string
{
    return 'https://'.config('tenancy.platform_host').$path;
}

/** @param  array<string, mixed>  $change  null takes a field out */
function mcpRegister(array $change = []): TestResponse
{
    $metadata = array_filter([...[
        'client_name' => 'Claude Code (bs)',
        'redirect_uris' => [MCP_CALLBACK],
        'grant_types' => ['authorization_code', 'refresh_token'],
        'response_types' => ['code'],
        'token_endpoint_auth_method' => 'none',
    ], ...$change], static fn (mixed $value): bool => $value !== null);

    return test()->postJson(mcpUrl('/mcp/oauth/register'), $metadata);
}
