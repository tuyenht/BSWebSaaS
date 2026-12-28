<?php

declare(strict_types=1);

use App\Modules\Admin\Support\AdminAddressLimit;
use App\Modules\Mcp\Http\Middleware\AuthenticateConnection;
use App\Modules\Mcp\Models\McpGrant;
use App\Modules\Mcp\Support\Connection;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256;

require_once __DIR__.'/helpers.php';

/*
 * Each call of a connected application: checked from the token to the person's right to work in the website, answered
 * the same whatever is wrong, and left with no website's context open.
 */

const MCP_NO_SITE = '01JZZZZZZZZZZZZZZZZZZZZZZC';

beforeEach(function (): void {
    mcpWebsites();
    mcpOn();
    $this->user = mcpStaff();
    $this->mcp = mcpRegistered();
    $this->token = mcpToken($this->user, $this->mcp);
    Event::listen(RequestHandled::class, function (RequestHandled $handled): void {
        $this->handled = $handled->request;
    });
});

afterEach(function (): void {
    mcpOff();
});

/** The id a token's text carries. */
function mcpTokenOf(string $token): string
{
    return json_decode((string) base64_decode(strtr(explode('.', $token)[1], '-_', '+/')), true)['jti'];
}

/** A token text as ours, made with another end or another key. */
function mcpForged(string $jti, string $client, string $ends = '+1 hour', ?string $key = null): string
{
    $signer = Configuration::forAsymmetricSigner(new Sha256, InMemory::plainText($key ?? (string) file_get_contents(Passport::keyPath('oauth-private.key'))), InMemory::plainText('unused'));
    $issued = new DateTimeImmutable('-2 hours');

    return $signer->builder()->permittedFor($client)->identifiedBy($jti)->issuedAt($issued)->canOnlyBeUsedAfter($issued)
        ->expiresAt(new DateTimeImmutable($ends))->relatedTo($client)->withClaim('scopes', ['mcp:read'])
        ->getToken($signer->signer(), $signer->signingKey())->toString();
}

function mcpOtherKey(): string
{
    openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]), $key);

    return $key;
}

/** @return array{int, string, array<string, list<string|null>>} what an answer says, with the website and the call count left out */
function mcpSaid(TestResponse $answer, string $ulid): array
{
    $headers = $answer->headers->all();
    unset($headers['date'], $headers['x-ratelimit-remaining']);

    return json_decode(str_replace($ulid, '{ulid}', (string) json_encode([$answer->getStatusCode(), $answer->getContent(), $headers])), true);
}

function mcpSiteStatus(string $status): void
{
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => $status]);
}

/** @return list<string> the statements one call sends */
function mcpQueries(string $token): array
{
    app(PlatformAccess::class)->forgetMemo();
    DB::flushQueryLog();
    DB::enableQueryLog();
    mcpCall($token)->assertOk();
    DB::disableQueryLog();

    return array_column(DB::getQueryLog(), 'query');
}

it('serves a live connection, and leaves no website open', function (): void {
    $answer = mcpCall($this->token)->assertOk()->assertJsonPath('result.serverInfo.name', 'website');
    $connection = Connection::of($this->handled);

    expect($answer->headers->get('Cache-Control'))->toContain('no-store')
        ->and($answer->headers->getCookies())->toBe([])
        ->and($connection->siteId())->toBe(1)
        ->and($connection->grant->oauth_client_id)->toBe($this->mcp)
        ->and($connection->person->is($this->user))->toBeTrue()
        ->and($connection->scopes)->toBe(McpGrant::SCOPES)
        ->and(app(CurrentSite::class)->hasId())->toBeFalse()
        ->and(DB::transactionLevel())->toBe(0);
    mcpCall($this->token, method: 'tools/list')->assertOk()->assertJsonPath('result.tools.*.name', ['get_website', 'list_imported', 'list_old_items', 'read_old_item', 'compare_texts', 'import_images', 'import_drafts', 'import_redirects']);
});

it('answers everything that is not a live connection of the website with the same bytes', function (Closure $call): void {
    [$token, $ulid] = $call->call($this);
    app(PlatformAccess::class)->forgetMemo();
    $said = mcpSaid(mcpCall($token, $ulid), $ulid);

    expect($said)->toBe(mcpSaid(mcpCall(null, MCP_NO_SITE), MCP_NO_SITE))
        ->and($said[0])->toBe(401)
        ->and($said[2]['www-authenticate'])->toBe(['Bearer error="invalid_token", resource_metadata="'.mcpUrl('/.well-known/oauth-protected-resource/mcp/sites/{ulid}').'"']);
})->with([
    'no token' => [fn (): array => [null, MCP_SITE_A]],
    'no token of ours' => [fn (): array => ['not-a-token', MCP_SITE_A]],
    'a token signed with another key' => [fn (): array => [mcpForged(mcpTokenOf($this->token), $this->mcp, key: mcpOtherKey()), MCP_SITE_A]],
    'a token past its hour' => [fn (): array => [mcpForged(mcpTokenOf($this->token), $this->mcp, ends: '-1 second'), MCP_SITE_A]],
    'a signed token without a row' => [fn (): array => [mcpForged(str_repeat('0', 80), $this->mcp), MCP_SITE_A]],
    'a token that was ended' => [function (): array {
        DB::table('oauth_access_tokens')->where('id', mcpTokenOf($this->token))->update(['revoked' => true]);

        return [$this->token, MCP_SITE_A];
    }],
    'an application that was stopped' => [function (): array {
        DB::table('oauth_clients')->where('id', $this->mcp)->update(['revoked' => true]);

        return [$this->token, MCP_SITE_A];
    }],
    'another website the person may work in' => [fn (): array => [$this->token, MCP_SITE_B]],
    'a website that does not exist' => [fn (): array => [$this->token, MCP_NO_SITE]],
    'a website in the trash' => [function (): array {
        DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['deleted_at' => now()]);

        return [$this->token, MCP_SITE_A];
    }],
    'a connection that was stopped' => [function (): array {
        app(Tenancy::class)->enter(1, fn () => DB::table('mcp_grants')->where('oauth_client_id', $this->mcp)->update(['revoked_at' => now()]));

        return [$this->token, MCP_SITE_A];
    }],
    'a connection of somebody else' => [function (): array {
        DB::connection('pgsql_admin')->table('oauth_access_tokens')->where('id', mcpTokenOf($this->token))->update(['user_id' => mcpStaff()->id]);

        return [$this->token, MCP_SITE_A];
    }],
    'a person moved to a group without the right' => [function (): array {
        mcpStaffRole($this->user, 'support');

        return [$this->token, MCP_SITE_A];
    }],
    'a person who is no longer staff' => [function (): array {
        mcpStaffRole($this->user, null);

        return [$this->token, MCP_SITE_A];
    }],
    'a website whose owner lets no support staff in' => [function (): array {
        mcpSupportAccess(false);

        return [$this->token, MCP_SITE_A];
    }],
    'a person whose authenticator app is off' => [function (): array {
        $this->user->forceFill(['two_factor_confirmed_at' => null])->save();

        return [$this->token, MCP_SITE_A];
    }],
    'a closed website without a live connection' => [function (): array {
        mcpSiteStatus('suspended');

        return [mcpToken(mcpStaff(), mcpRegistered(), MCP_SITE_B), MCP_SITE_A];
    }],
]);

it('takes a token text made here, so the refusals above are not about how it is written', function (): void {
    mcpCall(mcpForged(mcpTokenOf($this->token), $this->mcp))->assertOk();
});

it('takes the token from the Authorization header only', function (): void {
    $this->postJson(mcpUrl('/mcp/sites/'.MCP_SITE_A).'?access_token='.$this->token, ['access_token' => $this->token])->assertUnauthorized();
});

it('says that a website is closed only to its own connection, and serves it again once it is open', function (string $status): void {
    mcpSiteStatus($status);
    $answer = mcpCall($this->token)->assertForbidden();

    expect($answer->json('error'))->toBe('website_closed')
        ->and($answer->headers->get('WWW-Authenticate'))->toBeNull()
        ->and(mcpGrant($this->mcp)->last_used_at)->toBeNull();

    mcpSiteStatus('active');
    mcpCall($this->token)->assertOk();
})->with(['suspended', 'archived']);

it('serves a website being set up or paused', function (string $status): void {
    mcpSiteStatus($status);
    mcpCall($this->token)->assertOk();
})->with(['provisioning', 'paused']);

it('serves a connection only from where the website lets its admin be opened, and ends nothing elsewhere', function (): void {
    mcpAdminOnlyFrom(['203.0.113.0/24']);
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.8']);
    $answer = mcpCall($this->token)->assertForbidden();

    expect($answer->json('error'))->toBe('address_not_allowed')
        ->and($answer->json('error_description'))->toContain('limits the network addresses')->toContain('Nothing was ended')->not->toContain('203.0.113')
        ->and($answer->headers->get('WWW-Authenticate'))->toBeNull()
        ->and(mcpGrant($this->mcp)->last_used_at)->toBeNull();

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9']);
    mcpCall($this->token)->assertOk();

    mcpAdminOnlyFrom(null);
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.8']);
    mcpCall($this->token)->assertOk();
});

it('says that a website limits addresses only to its own live connection', function (): void {
    mcpAdminOnlyFrom(['203.0.113.0/24']);
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.8']);
    app(Tenancy::class)->enter(1, fn () => DB::table('mcp_grants')->where('oauth_client_id', $this->mcp)->update(['revoked_at' => now()]));

    expect(mcpSaid(mcpCall($this->token), MCP_SITE_A))->toBe(mcpSaid(mcpCall(null, MCP_NO_SITE), MCP_NO_SITE));
});

it('takes the address the proxy hands over, never one the caller writes', function (string $remote, string $forwarded, int $status): void {
    mcpAdminOnlyFrom(['203.0.113.0/24']);

    mcpCall($this->token, server: ['REMOTE_ADDR' => $remote, 'HTTP_X_FORWARDED_FOR' => $forwarded])->assertStatus($status);
})->with([
    'a listed caller behind the proxy' => ['10.0.0.5', '203.0.113.24', 200],
    'a listed address written ahead of the real one' => ['10.0.0.5', '203.0.113.24, 198.51.100.9', 403],
    'a public address that writes a listed one' => ['198.51.100.9', '203.0.113.24', 403],
]);

it('allows no more than both the token and the connection say', function (): void {
    $token = mcpToken($this->user, $this->mcp, change: ['scope' => 'mcp:read mcp:import']);
    DB::connection('pgsql_admin')->table('oauth_access_tokens')->where('id', mcpTokenOf($token))->update(['scopes' => json_encode(['mcp:use', '*', 'mcp:import', 'mcp:read'])]);
    $allow = fn (string ...$scopes) => app(Tenancy::class)->enter(1, fn () => McpGrant::query()->where('oauth_client_id', $this->mcp)->sole()->update(['scopes' => $scopes]));

    $allow('mcp:read', 'mcp:redirects');
    mcpCall($token)->assertOk();
    expect(Connection::of($this->handled)->scopes)->toBe(['mcp:read']);

    $allow('mcp:redirects');
    $answer = mcpCall($token)->assertForbidden()->assertJsonPath('error', 'insufficient_scope');
    expect($answer->headers->get('WWW-Authenticate'))->toStartWith('Bearer error="insufficient_scope", ');
});

it('writes down the last use, at most every five minutes', function (): void {
    $this->freezeSecond();
    $used = fn (): ?string => mcpGrant($this->mcp)->last_used_at?->toIso8601String();
    $first = now()->toIso8601String();
    mcpCall($this->token)->assertOk();
    expect($used())->toBe($first);

    $this->travel(299)->seconds();
    mcpCall($this->token)->assertOk();
    expect($used())->toBe($first);

    $this->travel(1)->seconds();
    mcpCall($this->token)->assertOk();
    expect($used())->toBe(now()->toIso8601String());
});

it('counts the calls of each connection by itself', function (): void {
    $other = mcpToken($this->user, mcpRegistered());
    RateLimiter::increment('mcp-connection:'.mcpGrant($this->mcp)->id, amount: AuthenticateConnection::PER_MINUTE - 1);

    mcpCall($this->token)->assertOk();
    $answer = mcpCall($this->token)->assertTooManyRequests();
    expect((int) $answer->headers->get('Retry-After'))->toBeGreaterThan(0)->toBeLessThanOrEqual(60);
    mcpCall($other)->assertOk();
});

it('stops an address that keeps calling without a token', function (): void {
    foreach (range(1, 120) as $ignored) {
        mcpCall(null)->assertUnauthorized();
    }
    expect((int) mcpCall(null)->assertTooManyRequests()->headers->get('Retry-After'))->toBeGreaterThan(0);
});

it('refuses a page of another website, whatever token it holds', function (): void {
    mcpCall($this->token, server: ['HTTP_ORIGIN' => 'https://evil.test'])->assertForbidden();
    mcpCall($this->token, server: ['HTTP_ORIGIN' => mcpUrl('')])->assertOk();
});

it('has no other way in than a POST', function (string $method): void {
    $answer = $this->call($method, mcpUrl('/mcp/sites/'.MCP_SITE_A))->assertStatus(405);
    expect($answer->headers->get('Allow'))->toBe('POST');
})->with(['GET', 'DELETE']);

it('knows no server at an address that is no website\'s', function (string $ulid): void {
    // the same answer as any address the console does not have
    expect(mcpCall($this->token, $ulid)->getStatusCode())->toBe($this->postJson(mcpUrl('/no/such/address'))->getStatusCode())->toBeIn([404, 405]);
})->with(['too short' => ['01JZZ'], 'small letters' => [strtolower(MCP_SITE_A)]]);

it('checks a call with nine statements, one more when it writes down the use or reads where the admin may be opened from', function (): void {
    config(['tenancy.assert' => 'strict']);

    expect(mcpQueries($this->token))->toHaveCount(10)
        ->and(mcpQueries($this->token))->toHaveCount(9);
    // the website's address limit is kept in the shared cache for a minute
    app(AdminAddressLimit::class)->forget(1);
    expect(mcpQueries($this->token))->toHaveCount(10);
});

it('asks the database nothing for a call that carries no token of ours', function (): void {
    DB::enableQueryLog();
    mcpCall(null)->assertUnauthorized();
    mcpCall(mcpForged(mcpTokenOf($this->token), $this->mcp, key: mcpOtherKey()))->assertUnauthorized();

    expect(DB::getQueryLog())->toBe([]);
});

it('gives nobody a connection the check did not make', function (): void {
    expect(fn (): Connection => Connection::of(new Request))->toThrow(LogicException::class);
});
