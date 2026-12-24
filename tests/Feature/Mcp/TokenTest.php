<?php

declare(strict_types=1);

use App\Modules\Identity\Models\User;
use App\Modules\Mcp\Models\McpGrant;
use App\Modules\Mcp\OAuth\ScopeRepository;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use Defuse\Crypto\Crypto;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Bridge\Client as ClientEntity;
use Laravel\Passport\Bridge\Scope;
use Laravel\Passport\Passport;
use League\OAuth2\Server\Exception\OAuthServerException;

require_once __DIR__.'/helpers.php';

/*
 * The exchange: a code or a refresh token becomes an access token once, for the application, the website and
 * the person that were allowed, and only while that still holds.
 */

beforeEach(function (): void {
    mcpWebsites();
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity cascade');
    mcpOn();
    $this->user = mcpStaff(1);
    $this->mcp = mcpRegistered();
});

afterEach(function (): void {
    mcpOff();
});

/** Refused, saying nothing about why beyond the error word. */
function mcpRefused(TestResponse $answer, string $error, int $status = 400): void
{
    $answer->assertStatus($status)->assertJsonPath('error', $error);
    expect(array_keys($answer->json()))->toBe(['error', 'error_description']);
}

/** @return array{tokens: int, refresh: int} what still works for $client */
function mcpLive(string $client): array
{
    $tokens = DB::table('oauth_access_tokens')->where('client_id', $client);

    return [
        'tokens' => (clone $tokens)->where('revoked', false)->count(),
        'refresh' => DB::table('oauth_refresh_tokens')->whereIn('access_token_id', $tokens->select('id'))->where('revoked', false)->count(),
    ];
}

function mcpReuseLines(): int
{
    return DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'mcp.connection.token_reused')->where('site_id', 1)->count();
}

/** @return ArrayObject<int, array{string, string, array<string, mixed>}> the application's log lines from now on */
function mcpLogged(): ArrayObject
{
    $lines = new ArrayObject;
    Event::listen(MessageLogged::class, static fn (MessageLogged $line) => $lines->append([$line->level, $line->message, $line->context]));

    return $lines;
}

/** The refresh tokens used so far were used $seconds ago. */
function mcpUsedAgo(int $seconds): void
{
    DB::table('oauth_access_tokens')->where('revoked', true)->update(['updated_at' => now()->subSeconds($seconds)]);
}

/** The refresh token $refresh as it would be, had it been given out $seconds earlier. */
function mcpAged(string $refresh, int $seconds): string
{
    $key = Passport::tokenEncryptionKey(app(Encrypter::class));
    $token = json_decode(Crypto::decryptWithPassword($refresh, $key), true);

    return Crypto::encryptWithPassword((string) json_encode([...$token, 'expire_time' => $token['expire_time'] - $seconds]), $key);
}

it('gives an hour\'s token and a year\'s renewal for a code, never stored on the way', function (): void {
    $answer = mcpExchange(mcpCodeForm($this->mcp, mcpCode($this->user, $this->mcp, ['scope' => 'mcp:read mcp:import'])))->assertOk();
    $row = DB::table('oauth_access_tokens')->where('client_id', $this->mcp)->sole();
    $renewal = DB::table('oauth_refresh_tokens')->where('access_token_id', $row->id)->sole();

    expect(array_keys($answer->json()))->toEqualCanonicalizing(['token_type', 'expires_in', 'access_token', 'refresh_token', 'scope'])
        ->and($answer->json('token_type'))->toBe('Bearer')
        ->and($answer->json('expires_in'))->toBeGreaterThan(3590)->toBeLessThanOrEqual(3600)
        ->and($answer->json('scope'))->toBe('mcp:read mcp:import')
        ->and($answer->headers->get('Cache-Control'))->toContain('no-store')
        ->and($answer->headers->getCookies())->toBe([])
        ->and($row->user_id)->toBe($this->user->id)
        ->and(json_decode($row->scopes, true))->toBe(['mcp:read', 'mcp:import'])
        ->and((int) round(now()->diffInDays($renewal->expires_at)))->toBe(365)
        ->and(mcpGrant($this->mcp)->code_traded_at?->diffInSeconds(now()))->toBeLessThan(30);
});

it('does not show the person in the text of the token', function (): void {
    $token = mcpExchange(mcpCodeForm($this->mcp, mcpCode($this->user, $this->mcp)))->json('access_token');
    $claims = json_decode((string) base64_decode(strtr(explode('.', $token)[1], '-_', '+/')), true);

    expect($claims['sub'])->toBe($this->mcp)->and($claims['aud'])->toBe($this->mcp)
        ->and(array_keys($claims))->toEqualCanonicalizing(['aud', 'jti', 'iat', 'nbf', 'exp', 'sub', 'scopes']);
});

it('takes the same application on another port', function (): void {
    $code = mcpCode($this->user, $this->mcp, ['redirect_uri' => 'http://localhost:51999/callback']);

    mcpRefused(mcpExchange(mcpCodeForm($this->mcp, $code)), 'invalid_grant');
    mcpExchange([...mcpCodeForm($this->mcp, $code), 'redirect_uri' => 'http://localhost:51999/callback'])->assertOk();
});

it('refuses a code that does not fit, and leaves it usable by its owner', function (Closure $change, string $error, int $status = 400): void {
    $form = mcpCodeForm($this->mcp, mcpCode($this->user, $this->mcp));

    mcpRefused(mcpExchange([...$form, ...$change()]), $error, $status);
    expect(mcpLive($this->mcp))->toBe(['tokens' => 0, 'refresh' => 0]);
    mcpExchange($form)->assertOk();
})->with([
    'another application' => [fn (): array => ['client_id' => mcpRegistered()], 'invalid_grant'],
    'an unknown application' => [fn (): array => ['client_id' => '0190a0a0-0000-7000-8000-000000000000'], 'invalid_client', 401],
    'another website' => [fn (): array => ['resource' => mcpUrl('/mcp/sites/'.MCP_SITE_B)], 'invalid_grant'],
    'an unknown website' => [fn (): array => ['resource' => mcpUrl('/mcp/sites/01JZZZZZZZZZZZZZZZZZZZZZZC')], 'invalid_grant'],
    'no website' => [fn (): array => ['resource' => null], 'invalid_target'],
    'something else than a website' => [fn (): array => ['resource' => 'https://evil.test/mcp/sites/'.MCP_SITE_A], 'invalid_target'],
    'another verifier' => [fn (): array => ['code_verifier' => strrev(MCP_VERIFIER)], 'invalid_grant'],
    'no verifier' => [fn (): array => ['code_verifier' => null], 'invalid_request'],
    'another redirect address' => [fn (): array => ['redirect_uri' => 'http://localhost:3118/other'], 'invalid_grant'],
    'an altered code' => [fn (): array => ['code' => 'def50200aa'], 'invalid_grant'],
    'another kind of grant' => [fn (): array => ['grant_type' => 'client_credentials'], 'unsupported_grant_type'],
    'the password grant' => [fn (): array => ['grant_type' => 'password'], 'unsupported_grant_type'],
]);

it('answers a website that does not exist exactly like one this application has no connection to', function (string $kind): void {
    $code = mcpCode($this->user, $this->mcp);
    $form = $kind === 'code' ? mcpCodeForm($this->mcp, $code) : mcpRefreshForm($this->mcp, mcpExchange(mcpCodeForm($this->mcp, $code))->json('refresh_token'));
    [$b, $unknown] = array_map(fn (string $ulid): TestResponse => mcpExchange([...$form, 'resource' => mcpUrl('/mcp/sites/'.$ulid)]), [MCP_SITE_B, '01JZZZZZZZZZZZZZZZZZZZZZZC']);

    mcpRefused($b, 'invalid_grant');
    expect($unknown->getStatusCode())->toBe($b->getStatusCode())->and($unknown->getContent())->toBe($b->getContent());
})->with(['code', 'refresh token']);

it('reads only a form body with each parameter once', function (): void {
    $form = mcpCodeForm($this->mcp, mcpCode($this->user, $this->mcp));

    mcpRefused(mcpExchange($form, '&resource=x'), 'invalid_request');
    mcpRefused($this->postJson(mcpUrl('/mcp/oauth/token'), $form), 'invalid_request');
    mcpRefused($this->post(mcpUrl('/mcp/oauth/token').'?'.http_build_query($form), [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded']), 'unsupported_grant_type');
    mcpExchange($form)->assertOk();
});

it('ends what a code gave when the code comes back, and keeps the connection', function (): void {
    $form = mcpCodeForm($this->mcp, mcpCode($this->user, $this->mcp));
    mcpExchange($form)->assertOk();

    mcpRefused(mcpExchange($form), 'invalid_grant');
    expect(mcpLive($this->mcp))->toBe(['tokens' => 0, 'refresh' => 0])
        ->and(mcpGrant($this->mcp)->revoked_at)->toBeNull()
        ->and(mcpReuseLines())->toBe(1);

    mcpRefused(mcpExchange($form), 'invalid_grant');
    expect(mcpReuseLines())->toBe(1);
    mcpExchange(mcpCodeForm($this->mcp, mcpCode($this->user, $this->mcp)))->assertOk();
});

it('ends what the application held before when the code of a new consent is traded', function (): void {
    $first = mcpExchange(mcpCodeForm($this->mcp, mcpCode($this->user, $this->mcp)))->json('refresh_token');
    // somebody else renews with the first refresh token; its owner comes second and is refused
    $elsewhere = mcpExchange(mcpRefreshForm($this->mcp, $first))->assertOk()->json();
    mcpRefused(mcpExchange(mcpRefreshForm($this->mcp, $first)), 'invalid_grant');
    $other = mcpRegistered();
    mcpExchange(mcpCodeForm($other, mcpCode($this->user, $other)))->assertOk();

    $code = mcpCode($this->user, $this->mcp);
    expect(mcpLive($this->mcp))->toBe(['tokens' => 1, 'refresh' => 1]);
    $again = mcpExchange(mcpCodeForm($this->mcp, $code))->assertOk()->json();

    expect(mcpLive($this->mcp))->toBe(['tokens' => 1, 'refresh' => 1])
        ->and(mcpLive($other))->toBe(['tokens' => 1, 'refresh' => 1]);
    mcpCall($elsewhere['access_token'])->assertUnauthorized();
    mcpRefused(mcpExchange(mcpRefreshForm($this->mcp, $elsewhere['refresh_token'])), 'invalid_grant');
    mcpCall($again['access_token'])->assertOk();
    mcpExchange(mcpRefreshForm($this->mcp, $again['refresh_token']))->assertOk();
});

it('ends nothing for a code that is refused', function (): void {
    mcpExchange(mcpCodeForm($this->mcp, mcpCode($this->user, $this->mcp)))->assertOk();

    mcpRefused(mcpExchange([...mcpCodeForm($this->mcp, mcpCode($this->user, $this->mcp)), 'code_verifier' => strrev(MCP_VERIFIER)]), 'invalid_grant');
    expect(mcpLive($this->mcp))->toBe(['tokens' => 1, 'refresh' => 1]);
});

it('ends nothing when a used code is shown for another website', function (string $ulid): void {
    $form = mcpCodeForm($this->mcp, mcpCode($this->user, $this->mcp));
    mcpExchange($form)->assertOk();

    mcpRefused(mcpExchange([...$form, 'resource' => mcpUrl('/mcp/sites/'.$ulid)]), 'invalid_grant');
    expect(mcpLive($this->mcp))->toBe(['tokens' => 1, 'refresh' => 1])->and(mcpReuseLines())->toBe(0);
})->with(['website B' => MCP_SITE_B, 'no such website' => '01JZZZZZZZZZZZZZZZZZZZZZZC']);

it('renews once and replaces both tokens', function (): void {
    $first = mcpExchange(mcpCodeForm($this->mcp, mcpCode($this->user, $this->mcp)))->json();
    $second = mcpExchange(mcpRefreshForm($this->mcp, $first['refresh_token']))->assertOk()->json();

    expect($second['access_token'])->not->toBe($first['access_token'])
        ->and($second['refresh_token'])->not->toBe($first['refresh_token'])
        ->and(mcpLive($this->mcp))->toBe(['tokens' => 1, 'refresh' => 1]);
    mcpExchange(mcpRefreshForm($this->mcp, $second['refresh_token']))->assertOk();
});

it('only refuses a refresh token used twice within a minute, with one line in the log, and ends the tokens after that', function (int $seconds, bool $ends): void {
    $first = mcpExchange(mcpCodeForm($this->mcp, mcpCode($this->user, $this->mcp)))->json('refresh_token');
    mcpExchange(mcpRefreshForm($this->mcp, $first))->assertOk();
    mcpUsedAgo($seconds);
    $logged = mcpLogged();

    mcpRefused(mcpExchange(mcpRefreshForm($this->mcp, $first)), 'invalid_grant');
    expect(mcpLive($this->mcp))->toBe($ends ? ['tokens' => 0, 'refresh' => 0] : ['tokens' => 1, 'refresh' => 1])
        ->and(mcpReuseLines())->toBe($ends ? 1 : 0)
        ->and(mcpGrant($this->mcp)->revoked_at)->toBeNull()
        // the whole line: neither a token nor an address
        ->and($logged->getArrayCopy())->toBe($ends ? [] : [['warning', 'An MCP refresh token that was used or ended less than a minute ago was sent: refused, and this request ended nothing.',
            ['connection' => mcpGrant($this->mcp)->ulid, 'application' => $this->mcp]]]);
})->with(['30 seconds' => [30, false], '61 seconds' => [61, true]]);

it('says of a refresh token never used no more than that it was used or ended', function (): void {
    $first = mcpExchange(mcpCodeForm($this->mcp, mcpCode($this->user, $this->mcp)))->json('refresh_token');
    $current = mcpExchange(mcpRefreshForm($this->mcp, $first))->assertOk()->json('refresh_token');
    mcpUsedAgo(61);
    mcpRefused(mcpExchange(mcpRefreshForm($this->mcp, $first)), 'invalid_grant');
    $logged = mcpLogged();

    // ended a moment ago by the other one's late second use
    mcpRefused(mcpExchange(mcpRefreshForm($this->mcp, $current)), 'invalid_grant');
    expect(array_column($logged->getArrayCopy(), 1))->toBe(['An MCP refresh token that was used or ended less than a minute ago was sent: refused, and this request ended nothing.'])
        ->and(mcpReuseLines())->toBe(1);
});

it('logs nothing about a connection when its used refresh token is shown for another website', function (): void {
    $first = mcpExchange(mcpCodeForm($this->mcp, mcpCode($this->user, $this->mcp)))->json('refresh_token');
    mcpExchange(mcpRefreshForm($this->mcp, $first))->assertOk();
    $logged = mcpLogged();

    mcpRefused(mcpExchange([...mcpRefreshForm($this->mcp, $first), 'resource' => mcpUrl('/mcp/sites/'.MCP_SITE_B)]), 'invalid_grant');
    expect($logged->getArrayCopy())->toBe([]);
});

it('treats a used refresh token whose row was purged as used', function (): void {
    $first = mcpExchange(mcpCodeForm($this->mcp, mcpCode($this->user, $this->mcp)))->json('refresh_token');
    mcpExchange(mcpRefreshForm($this->mcp, $first))->assertOk();
    DB::table('oauth_refresh_tokens')->where('revoked', true)->delete();

    mcpRefused(mcpExchange(mcpRefreshForm($this->mcp, $first)), 'invalid_grant');
    expect(mcpLive($this->mcp))->toBe(['tokens' => 0, 'refresh' => 0])->and(mcpReuseLines())->toBe(1);
});

it('refuses the refresh tokens of an earlier consent and leaves the new ones alone', function (bool $cleaned): void {
    $first = mcpExchange(mcpCodeForm($this->mcp, mcpCode($this->user, $this->mcp)))->json('refresh_token');
    $second = mcpExchange(mcpRefreshForm($this->mcp, $first))->assertOk()->json('refresh_token');
    $new = mcpExchange(mcpCodeForm($this->mcp, mcpCode($this->user, $this->mcp)))->assertOk()->json();
    mcpUsedAgo(61);
    if ($cleaned) {
        DB::connection('pgsql_admin')->table('oauth_access_tokens')->where('client_id', $this->mcp)->where('revoked', true)->update(['expires_at' => now()->subDays(8)]);
        Artisan::call('passport:purge', ['--expired' => true]);
        expect(DB::table('oauth_refresh_tokens')->count())->toBe(1);
    }

    // both were given out an hour before the new consent; shown twice, they change nothing the second time either
    foreach ([$first, $second, $second] as $old) {
        mcpRefused(mcpExchange(mcpRefreshForm($this->mcp, mcpAged($old, 3600))), 'invalid_grant');
    }
    expect(mcpLive($this->mcp))->toBe(['tokens' => 1, 'refresh' => 1])->and(mcpReuseLines())->toBe(0);
    mcpCall($new['access_token'])->assertOk();
    mcpExchange(mcpRefreshForm($this->mcp, $new['refresh_token']))->assertOk();
})->with(['their rows are there' => false, 'the clean-up removed their rows' => true]);

it('tells an earlier consent by when the last code was traded, and ends the tokens when in doubt', function (?int $before, bool $ends): void {
    $first = mcpExchange(mcpCodeForm($this->mcp, mcpCode($this->user, $this->mcp)))->json('refresh_token');
    $issued = Carbon::parse(DB::table('oauth_refresh_tokens')->sole()->expires_at)->subDays(365);
    mcpExchange(mcpRefreshForm($this->mcp, $first))->assertOk();
    mcpUsedAgo(61);
    app(Tenancy::class)->enter(1, fn () => DB::table('mcp_grants')->where('oauth_client_id', $this->mcp)
        ->update(['code_traded_at' => $before === null ? null : $issued->addSeconds($before)]));

    mcpRefused(mcpExchange(mcpRefreshForm($this->mcp, $first)), 'invalid_grant');
    expect(mcpLive($this->mcp))->toBe($ends ? ['tokens' => 0, 'refresh' => 0] : ['tokens' => 1, 'refresh' => 1])
        ->and(mcpReuseLines())->toBe($ends ? 1 : 0);
})->with([
    'given out after the code was traded' => [-3600, true],
    'in the same second' => [0, true],
    'before it by no more than two clocks may differ' => [5, true],
    'before it by more' => [6, false],
    'no trade is known' => [null, true],
]);

it('ends nothing when another application shows a used refresh token', function (): void {
    $first = mcpExchange(mcpCodeForm($this->mcp, mcpCode($this->user, $this->mcp)))->json('refresh_token');
    mcpExchange(mcpRefreshForm($this->mcp, $first))->assertOk();
    $other = mcpRegistered();
    mcpExchange(mcpCodeForm($other, mcpCode($this->user, $other)))->assertOk();
    mcpUsedAgo(61);

    mcpRefused(mcpExchange(mcpRefreshForm($other, $first)), 'invalid_grant');
    expect(mcpLive($this->mcp))->toBe(['tokens' => 1, 'refresh' => 1])
        ->and(mcpLive($other))->toBe(['tokens' => 1, 'refresh' => 1])
        ->and(mcpReuseLines())->toBe(0);
});

it('names nobody as the one who used a code again, only whose connection it is', function (): void {
    $form = mcpCodeForm($this->mcp, mcpCode($this->user, $this->mcp));
    // the application sends this by itself: nobody is signed in
    app('auth')->forgetGuards();
    mcpExchange($form)->assertOk();
    mcpExchange($form);
    $line = DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'mcp.connection.token_reused')->sole();
    $grant = mcpGrant($this->mcp);

    expect($line->actor_id)->toBeNull()->and($line->actor_label)->toBeNull()
        ->and(json_decode($line->meta, true))->toEqual(['connection' => $grant->ulid, 'member' => 'Nguyễn Thu Hà'])
        ->and($line->auditable_id)->toBe($grant->id);
});

it('writes neither token, code nor address into the line about a reuse', function (): void {
    $form = mcpCodeForm($this->mcp, mcpCode($this->user, $this->mcp));
    $tokens = mcpExchange($form)->json();
    mcpExchange($form);
    $line = json_encode(DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'mcp.connection.token_reused')->sole());

    expect($line)->not->toContain($form['code'])->not->toContain($tokens['refresh_token'])->not->toContain($tokens['access_token'])->not->toContain('localhost:3118');
});

it('refuses to renew with a token that does not fit', function (Closure $change, string $error): void {
    $code = mcpCode($this->user, $this->mcp);
    $refresh = mcpExchange(mcpCodeForm($this->mcp, $code))->json('refresh_token');

    mcpRefused(mcpExchange([...mcpRefreshForm($this->mcp, $refresh), ...$change($code)]), $error);
    expect(mcpLive($this->mcp))->toBe(['tokens' => 1, 'refresh' => 1]);
    mcpExchange(mcpRefreshForm($this->mcp, $refresh))->assertOk();
})->with([
    'another application' => [fn (): array => ['client_id' => mcpRegistered()], 'invalid_grant'],
    'another website' => [fn (): array => ['resource' => mcpUrl('/mcp/sites/'.MCP_SITE_B)], 'invalid_grant'],
    'no website' => [fn (): array => ['resource' => null], 'invalid_target'],
    'an altered token' => [fn (): array => ['refresh_token' => 'def50200aa'], 'invalid_grant'],
    'a code in its place' => [fn (string $code): array => ['refresh_token' => $code], 'invalid_grant'],
    'an unknown scope' => [fn (): array => ['scope' => 'mcp:use'], 'invalid_scope'],
]);

it('renews with no more than the connection allows now', function (): void {
    $refresh = mcpExchange(mcpCodeForm($this->mcp, mcpCode($this->user, $this->mcp)))->json('refresh_token');
    app(Tenancy::class)->enter(1, fn () => McpGrant::query()->where('oauth_client_id', $this->mcp)->sole()->update(['scopes' => ['mcp:read']]));

    expect(mcpExchange(mcpRefreshForm($this->mcp, $refresh))->assertOk()->json('scope'))->toBe('mcp:read');
});

it('gives no token once what was allowed no longer holds', function (string $kind, Closure $change, string $error = 'invalid_grant', int $status = 400): void {
    $code = mcpCode($this->user, $this->mcp);
    $form = $kind === 'code' ? mcpCodeForm($this->mcp, $code) : mcpRefreshForm($this->mcp, mcpExchange(mcpCodeForm($this->mcp, $code))->json('refresh_token'));
    $before = mcpLive($this->mcp);
    $change($this->user, $this->mcp);
    app(PlatformAccess::class)->forgetMemo();

    mcpRefused(mcpExchange($form), $error, $status);
    expect(mcpLive($this->mcp))->toBe($before);
})->with(['code', 'refresh token'])->with([
    'no longer a member' => [fn (User $user) => app(Tenancy::class)->enter(1, fn () => $user->roles()->detach())],
    'no longer staff' => [fn (User $user) => app(PlatformAccess::class)->onPlatform(fn () => $user->roles()->detach())],
    'authenticator app turned off' => [fn (User $user) => $user->forceFill(['two_factor_confirmed_at' => null])->save()],
    'connection stopped' => [fn (User $user, string $client) => app(Tenancy::class)->enter(1, fn () => DB::table('mcp_grants')->where('oauth_client_id', $client)->update(['revoked_at' => now()]))],
    'application stopped' => [fn (User $user, string $client) => DB::table('oauth_clients')->where('id', $client)->update(['revoked' => true]), 'invalid_client', 401],
]);

it('gives no token when nothing is left of what was allowed', function (): void {
    $refresh = mcpExchange(mcpCodeForm($this->mcp, mcpCode($this->user, $this->mcp, ['scope' => 'mcp:read'])))->json('refresh_token');
    app(Tenancy::class)->enter(1, fn () => McpGrant::query()->where('oauth_client_id', $this->mcp)->sole()->update(['scopes' => ['mcp:import']]));

    mcpRefused(mcpExchange(mcpRefreshForm($this->mcp, $refresh)), 'invalid_grant');
});

it('knows only the scopes of a connection', function (): void {
    $scopes = app(ScopeRepository::class);

    expect($scopes->getScopeEntityByIdentifier('mcp:use'))->toBeNull()
        ->and($scopes->getScopeEntityByIdentifier('*'))->toBeNull()
        ->and($scopes->getScopeEntityByIdentifier('mcp:read'))->toEqual(new Scope('mcp:read'));
});

it('finds no connection of another website', function (): void {
    mcpCode($this->user, $this->mcp);
    $ask = fn (int $site): array => app(Tenancy::class)->enter($site, fn (): array => app(ScopeRepository::class)
        ->finalizeScopes([new Scope('mcp:read')], 'refresh_token', new ClientEntity($this->mcp, 'x', []), (string) $this->user->id));

    expect($ask(1))->toHaveCount(1)
        ->and(fn (): array => $ask(2))->toThrow(OAuthServerException::class);
});
