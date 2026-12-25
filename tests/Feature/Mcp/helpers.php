<?php

use App\Modules\Admin\Support\AdminAddressLimit;
use App\Modules\Admin\Support\SupportAccess;
use App\Modules\Identity\Events\PasswordChanged;
use App\Modules\Identity\Models\User;
use App\Modules\Mcp\Actions\RegisterApplication;
use App\Modules\Mcp\Models\McpGrant;
use App\Modules\Rbac\Actions\ManagePlatformStaff;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Rbac\Support\PlatformStaffRoster;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;

/*
 * What the tests of the MCP connection share: the switch on with a key pair made for this process, the
 * addresses, and an application registered the way Claude Code does it.
 */

const MCP_SITE_A = '01JZZZZZZZZZZZZZZZZZZZZZZA';
const MCP_SITE_B = '01JZZZZZZZZZZZZZZZZZZZZZZB';
const MCP_CALLBACK = 'http://localhost:3118/callback';
/** The secret an application keeps, and the proof of it (S256) it shows first. */
const MCP_VERIFIER = 'mcp-verifier-mcp-verifier-mcp-verifier-0123456789';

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
    truncateRbac();
    seedTenancy();
    test()->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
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

/**
 * One of the platform's staff with the authenticator app on, in the group $role, with no role on any website:
 * nobody holds both kinds. Only super_admin may manage websites among the groups the product ships.
 */
function mcpStaff(string $role = 'super_admin'): User
{
    $user = User::factory()->create(['name' => 'Nguyễn Thu Hà', 'two_factor_confirmed_at' => now()]);
    mcpStaffRole($user, $role);

    return $user->fresh();
}

/** Puts $user in the group $role, or in none, as an accepted invitation or the staff screen leaves them; announces nothing. */
function mcpStaffRole(User $user, ?string $role): void
{
    $roster = app(PlatformStaffRoster::class);
    $roster->alone(fn () => $roster->setRole($user, $role));
}

/** Another super admin takes $user off the platform's staff, on the staff screen's own path. */
function mcpOffStaff(User $user): void
{
    $person = $user->fresh();
    app(ManagePlatformStaff::class)->remove(mcpStaff(), $person, app(PlatformStaffRoster::class)->roleOf($person));
}

/** The website's owner lets the platform's support staff in, or stops doing so, as its settings screen stores it. */
function mcpSupportAccess(bool $on, int $site = 1): void
{
    app(Tenancy::class)->enter($site, fn () => SiteSetting::query()->updateOrCreate(
        ['group_name' => SupportAccess::GROUP, 'key' => SupportAccess::KEY], ['value' => ['enabled' => $on]],
    ));
}

function mcpRegistered(): string
{
    return mcpRegister()->assertCreated()->json('client_id');
}

function mcpChallenge(): string
{
    return rtrim(strtr(base64_encode(hash('sha256', MCP_VERIFIER, true)), '+/', '-_'), '=');
}

/**
 * The address an application opens in the person's browser.
 *
 * @param  array<string, string|null>  $change  null takes a parameter out
 */
function mcpConsentUrl(string $client, array $change = []): string
{
    return mcpUrl('/mcp/oauth/authorize').'?'.http_build_query(array_filter([...[
        'response_type' => 'code',
        'client_id' => $client,
        'redirect_uri' => MCP_CALLBACK,
        'code_challenge' => mcpChallenge(),
        'code_challenge_method' => 'S256',
        'state' => 'state-1',
        'resource' => mcpUrl('/mcp/sites/'.MCP_SITE_A),
    ], ...$change], static fn (?string $value): bool => $value !== null));
}

/** The one-time key a consent screen carries. */
function mcpKeyOn(TestResponse $screen): string
{
    preg_match('/name="request" value="([A-Za-z0-9]{40})"/', (string) $screen->getContent(), $found);

    return $found[1] ?? '';
}

function mcpDecide(string $key, string $decision = 'allow'): TestResponse
{
    return test()->post(mcpUrl('/mcp/oauth/authorize'), ['request' => $key, 'decision' => $decision]);
}

/** One of our stop screens: its own sentence (some share a title), no way onward and nothing written. */
function mcpStopped(TestResponse $answer, string $why, int $status): void
{
    $answer->assertStatus($status)
        ->assertSee(__('mcp.stop.'.$why.'.title'))->assertSee(__('mcp.close'))
        ->assertDontSee('name="decision"', false)->assertDontSee('data-next', false)
        ->assertHeaderMissing('Location');
    foreach (preg_split('/:(?:website|host)\b/', __('mcp.stop.'.$why.'.text')) ?: [] as $part) {
        $answer->assertSee(trim($part));
    }
    expect(DB::table('oauth_auth_codes')->count())->toBe(0);
}

/** Where the finished screen sends the browser. */
function mcpNext(TestResponse $done): string
{
    preg_match('/data-next="([^"]+)"/', (string) $done->getContent(), $found);

    return html_entity_decode($found[1] ?? '', ENT_QUOTES);
}

/**
 * $user allows $client; returns the one-time code.
 *
 * @param  array<string, string|null>  $change
 */
function mcpCode(User $user, string $client, array $change = []): string
{
    $done = mcpDecide(mcpKeyOn(test()->actingAs($user)->get(mcpConsentUrl($client, $change))))->assertOk();
    parse_str((string) parse_url(mcpNext($done), PHP_URL_QUERY), $answer);

    return $answer['code'] ?? '';
}

function mcpGrant(string $client, int $site = 1): ?McpGrant
{
    return app(Tenancy::class)->enter($site, fn (): ?McpGrant => McpGrant::query()->where('oauth_client_id', $client)->first());
}

/**
 * The exchange an application makes by itself, as a form body.
 *
 * @param  array<string, string|null>  $form
 */
function mcpExchange(array $form, string $extra = ''): TestResponse
{
    return test()->call('POST', mcpUrl('/mcp/oauth/token'), [], [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded', 'HTTP_ACCEPT' => 'application/json'],
        http_build_query(array_filter($form, static fn (?string $value): bool => $value !== null)).$extra);
}

/** @return array<string, string> */
function mcpCodeForm(string $client, string $code): array
{
    return ['grant_type' => 'authorization_code', 'client_id' => $client, 'code' => $code, 'redirect_uri' => MCP_CALLBACK,
        'code_verifier' => MCP_VERIFIER, 'resource' => mcpUrl('/mcp/sites/'.MCP_SITE_A)];
}

/** @return array<string, string> */
function mcpRefreshForm(string $client, string $refresh): array
{
    return ['grant_type' => 'refresh_token', 'client_id' => $client, 'refresh_token' => $refresh, 'resource' => mcpUrl('/mcp/sites/'.MCP_SITE_A)];
}

/**
 * An access token of $client for the website $ulid, allowed by $user.
 *
 * @param  array<string, string|null>  $change  of the consent address
 */
function mcpToken(User $user, string $client, string $ulid = MCP_SITE_A, array $change = []): string
{
    $resource = mcpUrl('/mcp/sites/'.$ulid);
    $code = mcpCode($user, $client, [...$change, 'resource' => $resource]);

    return mcpExchange([...mcpCodeForm($client, $code), 'resource' => $resource])->assertOk()->json('access_token');
}

/**
 * One call an application makes to the MCP server of the website $ulid.
 *
 * @param  array<string, string>  $server  more request headers, as PHP names them
 */
function mcpCall(?string $token, string $ulid = MCP_SITE_A, string $method = 'initialize', array $server = []): TestResponse
{
    $message = ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $method !== 'initialize' ? (object) [] : [
        'protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'claude-code', 'version' => '2.1'],
    ]];

    return test()->call('POST', mcpUrl('/mcp/sites/'.$ulid), [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json, text/event-stream',
        ...($token === null ? [] : ['HTTP_AUTHORIZATION' => 'Bearer '.$token]),
        ...$server,
    ], (string) json_encode($message));
}

/**
 * One call with $body as it stands, whatever it is. A worker starts each request without what the last one
 * remembered of rights and languages; $fresh false leaves all of it, as if a worker did not.
 */
function mcpSend(string $token, string $body, string $ulid = MCP_SITE_A, bool $fresh = true): TestResponse
{
    if ($fresh) {
        app(PlatformAccess::class)->forgetMemo();
        app(SiteLocale::class)->forget();
    }

    return test()->call('POST', mcpUrl('/mcp/sites/'.$ulid), [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json, text/event-stream', 'HTTP_AUTHORIZATION' => 'Bearer '.$token,
    ], $body);
}

/** @param  array<string, mixed>  $arguments */
function mcpTool(string $token, string $tool, array $arguments = [], string $ulid = MCP_SITE_A, bool $fresh = true): TestResponse
{
    return mcpSend($token, (string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => (object) $arguments]]), $ulid, $fresh);
}

/** @return array<string, mixed> what a tool that was not refused answers */
function mcpAnswer(TestResponse $said): array
{
    $said->assertOk()->assertJsonPath('result.isError', false);

    return $said->json('result.structuredContent');
}

/** The text of a refused call: `code: sentence`, then `next: …`. */
function mcpToolRefused(TestResponse $said, string $code): string
{
    $said->assertOk()->assertJsonPath('result.isError', true)->assertJsonMissingPath('result.structuredContent');
    $text = $said->json('result.content.0.text');
    expect($text)->toStartWith($code.': ')->toContain("\nnext: ")->not->toContain('mcp.tool.');

    return $text;
}

/** @param  array<string, mixed>  $values */
function mcpImported(int $site, string $url, array $values = []): int
{
    return (int) DB::connection('pgsql_admin')->table('import_items')->insertGetId($values + [
        'ulid' => (string) Str::ulid(), 'site_id' => $site, 'item_kind' => 'page', 'locale' => 'vi',
        'source_key' => DB::raw("decode('".hash('sha256', $url)."', 'hex')"), 'source_url' => $url, 'status' => 'created',
    ]);
}

/**
 * A page of the website with a text and an address in one language.
 *
 * @param  array<string, mixed>  $values
 */
function mcpPage(int $site, string $path, string $status = 'published', string $locale = 'vi', array $values = []): int
{
    $admin = DB::connection('pgsql_admin');
    $id = (int) $admin->table('entries')->insertGetId($values + ['site_id' => $site, 'ulid' => (string) Str::ulid(), 'type' => 'page', 'status' => $status, 'meta' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    $admin->table('entry_translations')->insert(['site_id' => $site, 'entry_id' => $id, 'locale' => $locale, 'title' => 'Trang', 'slug' => trim($path, '/'), 'status' => $status === 'published' ? 'published' : 'draft', 'body' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    $admin->table('routes')->insert(['site_id' => $site, 'locale' => $locale, 'path' => $path, 'entry_id' => $id]);

    return $id;
}

/**
 * The website lets its admin be opened from $addresses only, as its own settings screen stores it; null lifts the limit.
 *
 * @param  list<string>|null  $addresses
 */
function mcpAdminOnlyFrom(?array $addresses, int $site = 1): void
{
    app(Tenancy::class)->enter($site, fn () => SiteSetting::query()->updateOrCreate(
        ['group_name' => AdminAddressLimit::GROUP, 'key' => AdminAddressLimit::KEY],
        ['value' => ['on' => $addresses !== null, 'entries' => array_map(static fn (string $one): array => ['address' => $one, 'note' => ''], $addresses ?? [])]],
    ));
}

/** What the account page and the reset link both do: the new password and its event in one transaction. $user keeps the old one. */
function mcpNewPassword(User $user): void
{
    DB::transaction(function () use ($user): void {
        $fresh = User::query()->lockForUpdate()->findOrFail($user->id);
        $fresh->forceFill(['password' => Hash::make('a-new-password-456')])->save();
        event(new PasswordChanged($fresh));
    });
}
