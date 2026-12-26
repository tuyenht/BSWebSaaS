<?php

declare(strict_types=1);

use App\Modules\Admin\Support\Customers\CustomerPermissions;
use App\Modules\Admin\Support\PlatformSettings;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Shared\Support\PlatformBrand;
use App\Modules\Tenancy\Context\Tenancy;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route;
use Laravel\Passport\Bridge\Client as ClientEntity;
use Laravel\Passport\Bridge\User as UserEntity;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\RequestTypes\AuthorizationRequest;

require_once __DIR__.'/helpers.php';

/*
 * The consent screen: who may allow an application, what is asked, and that a choice counts once, for the
 * person and the website that were on the screen.
 */

beforeEach(function (): void {
    $this->freezeSecond();
    mcpWebsites();
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity cascade');
    mcpOn();
});

afterEach(function (): void {
    mcpOff();
});

/** @return list<string> */
function mcpAudited(): array
{
    return DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'like', 'mcp.%')->orderBy('id')->pluck('action')->all();
}

it('shows who asks for what, on which website and as whom, and writes nothing yet', function (): void {
    $user = mcpStaff();
    $screen = $this->actingAs($user)->get(mcpConsentUrl(mcpRegistered()))->assertOk();

    $screen->assertSee(__('mcp.consent.title'))->assertSee('a.test')->assertSee('Nguyễn Thu Hà')->assertDontSee($user->email)
        ->assertSee(mb_substr($user->email, 0, 1).'•••@')
        ->assertSeeInOrder([__('mcp.scope.read.name'), __('mcp.scope.import.name'), __('mcp.scope.redirects.name')])
        ->assertSee(__('mcp.consent.term'))->assertSee(__('mcp.consent.note'))->assertDontSee('autofocus');
    expect(mcpKeyOn($screen))->toHaveLength(40)
        ->and(DB::table('oauth_auth_codes')->count())->toBe(0)
        ->and(mcpAudited())->toBe([]);
});

it('carries the logo staff uploaded for the platform', function (): void {
    config(['media.driver' => 'cloudflare', 'media.cloudflare.base' => 'https://files.test']);
    app(PlatformSettings::class)->put(PlatformBrand::GROUP, PlatformBrand::KEY, ['logo' => 'sys/logo-0123456789ab.png']);
    app(PlatformBrand::class)->forget();
    try {
        $this->actingAs(mcpStaff())->get(mcpConsentUrl(mcpRegistered()))->assertOk()->assertSeeHtml('<img src="https://files.test/sys/logo-0123456789ab.png?w=640"');
    } finally {
        DB::connection('pgsql_admin')->table('platform_settings')->where('group_name', PlatformBrand::GROUP)->delete();
        app(PlatformBrand::class)->forget();
    }
});

it('lists only the scopes asked for', function (): void {
    $this->actingAs(mcpStaff())->get(mcpConsentUrl(mcpRegistered(), ['scope' => 'mcp:import']))->assertOk()
        ->assertSee(__('mcp.scope.import.name'))->assertDontSee(__('mcp.scope.read.name'))->assertDontSee(__('mcp.scope.redirects.name'));
});

it('connects the application to this website for this person, once, with a line in the website\'s log', function (): void {
    $user = mcpStaff();
    $client = mcpRegistered();
    $done = mcpDecide(mcpKeyOn($this->actingAs($user)->get(mcpConsentUrl($client, ['scope' => 'mcp:redirects mcp:read', 'state' => ' a b+&=']))->assertOk()));

    $done->assertOk()->assertSee(__('mcp.done.allowed.done'));
    $next = mcpNext($done);
    parse_str((string) parse_url($next, PHP_URL_QUERY), $answer);
    $grant = mcpGrant($client);
    $line = DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'mcp.connection.allowed')->sole();

    expect($next)->toStartWith(MCP_CALLBACK.'?code=')
        ->and($answer['state'])->toBe(' a b+&=')
        ->and($grant->user_id)->toBe($user->id)
        ->and($grant->scopes)->toBe(['mcp:read', 'mcp:redirects'])
        ->and(DB::table('oauth_auth_codes')->where('client_id', $client)->where('user_id', $user->id)->count())->toBe(1)
        ->and($line->site_id)->toBe(1)
        ->and($line->actor_id)->toBe($user->id)
        ->and((string) $line->meta)->not->toContain($answer['code'])->not->toContain('localhost')->not->toContain('state')
        ->and(mcpGrant($client, 2))->toBeNull();
});

it('goes back with a refusal when the person refuses, and writes nothing', function (): void {
    $client = mcpRegistered();
    $key = mcpKeyOn($this->actingAs(mcpStaff())->get(mcpConsentUrl($client)));
    $done = mcpDecide($key, 'deny')->assertOk()->assertSee(__('mcp.done.denied.line'));

    expect(mcpNext($done))->toBe(MCP_CALLBACK.'?error=access_denied&state=state-1')
        ->and(mcpGrant($client))->toBeNull()
        ->and(mcpAudited())->toBe([]);
    mcpStopped(mcpDecide($key), 'expired', 400);
});

it('answers a request that is not whole with a stop screen, never by sending the browser on', function (array $change, string $extra = ''): void {
    $user = mcpStaff();

    mcpStopped($this->actingAs($user)->get(mcpConsentUrl(mcpRegistered(), $change).$extra), 'expired', 400);
})->with([
    'no response type' => [['response_type' => null]],
    'another response type' => [['response_type' => 'token']],
    'no application' => [['client_id' => null]],
    'an unknown application' => [['client_id' => '0190a0a0-0000-7000-8000-000000000000']],
    'an application id that is no uuid' => [['client_id' => 'https://evil.test/client.json']],
    'no redirect address' => [['redirect_uri' => null]],
    'another host' => [['redirect_uri' => 'http://evil.test/callback']],
    'https' => [['redirect_uri' => 'https://localhost:3118/callback']],
    'another path' => [['redirect_uri' => 'http://localhost:3118/other']],
    'another loopback name' => [['redirect_uri' => 'http://127.0.0.1:3118/callback']],
    'a user name in it' => [['redirect_uri' => 'http://localhost@evil.test/callback']],
    'a longer host' => [['redirect_uri' => 'http://localhost.evil.test/callback']],
    'a longer loopback address' => [['redirect_uri' => 'http://127.0.0.1.evil.test/callback']],
    'no challenge' => [['code_challenge' => null]],
    'a short challenge' => [['code_challenge' => 'abc']],
    'no method' => [['code_challenge_method' => null]],
    'the plain method' => [['code_challenge_method' => 'plain']],
    'no state' => [['state' => null]],
    'a state too long' => [['state' => str_repeat('a', 513)]],
    'an unknown scope' => [['scope' => 'mcp:read mcp:use']],
    'no website' => [['resource' => null]],
    'something else than a website' => [['resource' => 'https://evil.test/mcp/sites/'.MCP_SITE_A]],
    'a website named twice' => [[], '&resource=x'],
    'an address given twice' => [[], '&redirect_uri=http%3A%2F%2Fevil.test'],
]);

it('takes another port than the registered one', function (): void {
    $this->actingAs(mcpStaff())->get(mcpConsentUrl(mcpRegistered(), ['redirect_uri' => 'http://localhost:51999/callback']))->assertOk();
});

it('says the same of a website that is closed and of one that does not exist, naming neither', function (string $status, bool $registered): void {
    $user = mcpStaff();
    $client = $registered ? mcpRegistered() : '0190a0a0-0000-7000-8000-000000000000';
    $none = '01JZZZZZZZZZZZZZZZZZZZZZZC';
    $unknown = $this->actingAs($user)->get(mcpConsentUrl($client, ['resource' => mcpUrl('/mcp/sites/'.$none)]));
    mcpStopped($unknown, 'closed', 400);
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update($status === 'deleted' ? ['deleted_at' => now()] : ['status' => $status]);

    $closed = $this->get(mcpConsentUrl($client));
    mcpStopped($closed, 'closed', 400);
    // the language links carry the request the browser sent, so its own website address is the only difference
    expect(str_replace(MCP_SITE_A, $none, (string) $closed->getContent()))->toBe($unknown->getContent())
        ->and($closed->getContent())->not->toContain('a.test');
})->with(['suspended', 'archived', 'deleted'])->with(['a registered application' => true, 'an unknown application' => false]);

it('says the website takes no connection when it closed after the screen was drawn', function (): void {
    $client = mcpRegistered();
    $key = mcpKeyOn($this->actingAs(mcpStaff())->get(mcpConsentUrl($client)));
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => 'suspended']);

    $stop = mcpDecide($key);
    mcpStopped($stop, 'closed', 400);
    $stop->assertSee('auth-alert--info', false)->assertSee('button.focus(', false);
    expect(mcpGrant($client))->toBeNull();
});

it('stops staff whose group may not manage websites, an older account with a role on the website too', function (string $role, bool $onWebsite): void {
    $user = mcpStaff($role);
    if ($onWebsite) {
        app(Tenancy::class)->enter(1, fn () => grantRole($user, 'owner', PermissionRegistry::TENANT_PERMISSIONS));
    }

    mcpStopped($this->actingAs($user->fresh())->get(mcpConsentUrl(mcpRegistered())), 'no_right', 403);
})->with(['support', 'billing'])->with(['no role on the website' => false, 'a role on the website' => true]);

it('stops staff while the website\'s owner lets no support staff in, on that website only', function (): void {
    $this->actingAs(mcpStaff());
    $client = mcpRegistered();
    mcpSupportAccess(false);

    $stop = $this->get(mcpConsentUrl($client));
    mcpStopped($stop, 'support_off', 403);
    $stop->assertSee('auth-alert--info', false);
    $this->get(mcpConsentUrl($client, ['resource' => mcpUrl('/mcp/sites/'.MCP_SITE_B)]))->assertOk();

    mcpSupportAccess(true);
    mcpSupportAccess(false, 2);
    $this->get(mcpConsentUrl($client))->assertOk();
    mcpStopped($this->get(mcpConsentUrl($client, ['resource' => mcpUrl('/mcp/sites/'.MCP_SITE_B)])), 'support_off', 403);
});

it('says the first thing that is missing: the right, then the owner\'s switch, then the network', function (): void {
    $user = mcpStaff('support');
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.8'])->actingAs($user);
    $url = mcpConsentUrl(mcpRegistered());
    mcpSupportAccess(false);
    mcpAdminOnlyFrom(['203.0.113.0/24']);

    mcpStopped($this->get($url), 'no_right', 403);
    mcpStaffRole($user, 'super_admin');
    mcpStopped($this->get($url), 'support_off', 403);
    mcpSupportAccess(true);
    mcpStopped($this->get($url), 'outside_network', 403);
    mcpAdminOnlyFrom(null);
    $this->get($url)->assertOk();
});

it('names the website to staff without the right only as the console does already: every group reads the customers, whose page lists their websites', function (): void {
    foreach (array_diff(PermissionRegistry::platformRoleNames(), ['super_admin']) as $role) {
        $user = mcpStaff($role);

        expect(app(CustomerPermissions::class)->canView($user))->toBeTrue($role);
        $this->actingAs($user)->get(mcpConsentUrl(mcpRegistered()))->assertSee('a.test')
            ->assertSee(__('mcp.stop.no_right.text', ['website' => 'A']));
    }
});

it('asks again whether the person may when they choose, and says why not', function (Closure $change, ?string $why): void {
    $user = mcpStaff();
    $client = mcpRegistered();
    $key = mcpKeyOn($this->actingAs($user)->get(mcpConsentUrl($client)));
    $change($user->fresh());

    $answer = mcpDecide($key)->assertForbidden();
    if ($why !== null) {
        mcpStopped($answer, $why, 403);
    }
    expect(mcpGrant($client))->toBeNull()
        ->and(DB::table('oauth_auth_codes')->count())->toBe(0);
})->with([
    'moved to support' => [fn (User $user) => mcpStaffRole($user, 'support'), 'no_right'],
    'moved to billing' => [fn (User $user) => mcpStaffRole($user, 'billing'), 'no_right'],
    'an older account of the website, moved to support' => [function (User $user): void {
        mcpStaffRole($user, 'support');
        app(Tenancy::class)->enter(1, fn () => grantRole($user, 'owner', PermissionRegistry::TENANT_PERMISSIONS));
    }, 'no_right'],
    // the console itself is closed to them
    'no longer staff' => [fn (User $user) => mcpStaffRole($user, null), null],
    'the owner lets no support staff in any more' => [fn () => mcpSupportAccess(false), 'support_off'],
    'moved to support, and the switch is off as well' => [function (User $user): void {
        mcpStaffRole($user, 'support');
        mcpSupportAccess(false);
    }, 'no_right'],
]);

it('calls the right, the switch and its page what the console and the website\'s settings call them, and never names the platform\'s brand', function (string $locale): void {
    $said = json_decode((string) file_get_contents(lang_path($locale.'.json')), true);
    $quoted = [
        'mcp.stop.no_right.text' => ['rbac.role.super_admin', 'guide.sites.p1'],
        'mcp.stop.support_off.text' => ['admin.adv.sp.title', 'admin.adv.title'],
        'mcp.stop.outside_network.text' => ['admin.adv.title'],
        'mcp.consent.note' => ['admin.adv.sp.title'],
    ];

    foreach ($quoted as $text => $names) {
        expect($said[$text])->toContain(...array_map(fn (string $name): string => $said[$name], $names))
            ->not->toContain('Bảo Sơn')->not->toContain('Bao Son');
        if ($text !== 'mcp.consent.note') {
            expect($said[$text])->toContain(':website');
        }
    }
})->with(['vi', 'en', 'ja', 'zh']);

it('sends a guest to sign in and brings them back to the same request', function (): void {
    $url = mcpConsentUrl(mcpRegistered());
    $this->get($url)->assertRedirect();

    expect(session('url.intended'))->toStartWith(mcpUrl('/mcp/oauth/authorize'))->toContain('resource=');
});

it('refuses someone who is not platform staff', function (): void {
    $user = User::factory()->create(['two_factor_confirmed_at' => now()]);
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'editor', []));

    $this->actingAs($user)->get(mcpConsentUrl(mcpRegistered()))->assertForbidden();
});

it('connects nothing from an address the website\'s admin is closed to, on the screen and at the choice', function (): void {
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.8'])->actingAs(mcpStaff());
    $client = mcpRegistered();
    $key = mcpKeyOn($this->get(mcpConsentUrl($client))->assertOk());
    mcpAdminOnlyFrom(['203.0.113.0/24']);

    mcpStopped(mcpDecide($key), 'outside_network', 403);
    $stop = $this->get(mcpConsentUrl($client));
    mcpStopped($stop, 'outside_network', 403);
    $stop->assertSee('auth-alert--info', false)->assertDontSee('203.0.113');
    expect(mcpGrant($client))->toBeNull()->and(mcpAudited())->toBe([]);

    // another website of the same person, and a listed address, are not in question
    $this->get(mcpConsentUrl($client, ['resource' => mcpUrl('/mcp/sites/'.MCP_SITE_B)]))->assertOk();
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9']);
    mcpDecide(mcpKeyOn($this->get(mcpConsentUrl($client))->assertOk()))->assertOk();
    expect(mcpGrant($client))->not->toBeNull();
});

it('takes no choice signed in with a password that was changed since', function (): void {
    $user = mcpStaff();
    $client = mcpRegistered();
    $key = mcpKeyOn($this->actingAs($user)->get(mcpConsentUrl($client)));
    // the request has read the person already when the new password is saved
    mcpNewPassword($user);

    mcpStopped(mcpDecide($key), 'expired', 400);
    expect(mcpGrant($client))->toBeNull()->and(mcpAudited())->toBe([]);
});

it('keeps an application to one website, without naming the other', function (): void {
    $user = mcpStaff();
    $client = mcpRegistered();
    mcpCode($user, $client);
    $toB = ['resource' => mcpUrl('/mcp/sites/'.MCP_SITE_B)];
    $stop = $this->get(mcpConsentUrl($client, $toB))->assertForbidden()->assertSee(__('mcp.stop.other_website.title'));

    expect($stop->getContent())->toContain(e(__('mcp.stop.other_website.text', ['host' => 'b.test'])))->not->toContain('a.test')->not->toContain(MCP_SITE_A)
        ->and(mcpGrant($client, 2))->toBeNull();
});

it('writes nothing when only the database knows the application belongs to another website', function (): void {
    $user = mcpStaff();
    $client = mcpRegistered();
    $keyB = mcpKeyOn($this->actingAs($user)->get(mcpConsentUrl($client, ['resource' => mcpUrl('/mcp/sites/'.MCP_SITE_B)])));
    mcpCode($user, $client);
    DB::connection('pgsql_admin')->table('oauth_auth_codes')->delete();
    $lines = count(mcpAudited());

    mcpDecide($keyB)->assertForbidden()->assertSee(__('mcp.stop.other_website.title'));
    expect(mcpGrant($client, 2))->toBeNull()
        ->and(DB::table('oauth_auth_codes')->count())->toBe(0)
        ->and(mcpAudited())->toHaveCount($lines);
});

it('asks every time, and a second consent changes what the connection may do', function (): void {
    $user = mcpStaff();
    $client = mcpRegistered();
    mcpCode($user, $client);
    $first = mcpGrant($client);

    $this->get(mcpConsentUrl($client).'&prompt=none')->assertOk()->assertSee('name="decision"', false);
    mcpCode($user, $client);
    mcpCode($user, $client, ['scope' => 'mcp:read']);
    $grant = mcpGrant($client);

    expect($grant->id)->toBe($first->id)
        ->and($grant->scopes)->toBe(['mcp:read'])
        ->and(mcpAudited())->toBe(['mcp.connection.allowed', 'mcp.connection.allowed', 'mcp.connection.scopes_changed']);
});

it('makes the application register again after a stop, and for another person', function (Closure $before): void {
    $user = mcpStaff();
    $client = mcpRegistered();
    mcpCode($user, $client);
    $next = $before($client) ?? $user;

    $this->actingAs($next)->get(mcpConsentUrl($client))->assertStatus(400)->assertSee(__('mcp.stop.expired.title'));
})->with([
    'stopped' => [function (string $client): void {
        app(Tenancy::class)->enter(1, fn () => DB::table('mcp_grants')->where('oauth_client_id', $client)->update(['revoked_at' => now()]));
    }],
    'application revoked' => [function (string $client): void {
        DB::table('oauth_clients')->where('id', $client)->update(['revoked' => true]);
    }],
    'another person' => [fn (string $client): User => mcpStaff()],
]);

it('takes a choice once, for ten minutes, from the person who saw the screen', function (Closure $spoil): void {
    $user = mcpStaff();
    $key = mcpKeyOn($this->actingAs($user)->get(mcpConsentUrl(mcpRegistered())));

    mcpStopped(mcpDecide($spoil($this, $key) ?? $key), 'expired', 400);
})->with([
    'unknown key' => [fn ($test, string $key): string => strrev($key)],
    'late' => [function ($test): void {
        $test->travel(601)->seconds();
    }],
    'another person in the same browser' => [function ($test): void {
        $test->actingAs(mcpStaff());
    }],
]);

it('counts a choice sent twice once, even when both requests read the same session', function (): void {
    $user = mcpStaff();
    $key = mcpKeyOn($this->actingAs($user)->get(mcpConsentUrl(mcpRegistered())));
    $session = session()->get('mcp.consents');
    mcpDecide($key)->assertOk();
    session()->put('mcp.consents', $session);

    mcpDecide($key)->assertStatus(400)->assertSee(__('mcp.stop.expired.title'));
    expect(DB::table('oauth_auth_codes')->count())->toBe(1);
});

it('keeps the last five screens a person has open', function (): void {
    $this->actingAs(mcpStaff());
    $client = mcpRegistered();
    $keys = array_map(fn (): string => mcpKeyOn($this->get(mcpConsentUrl($client))), range(1, 6));

    expect(array_keys(session('mcp.consents')))->toBe(array_slice($keys, 1));
});

it('changes nothing for a form that was altered', function (): void {
    $client = mcpRegistered();
    $key = mcpKeyOn($this->actingAs(mcpStaff())->get(mcpConsentUrl($client, ['scope' => 'mcp:read'])));
    $done = $this->post(mcpUrl('/mcp/oauth/authorize'), ['request' => $key, 'decision' => 'allow', 'scope' => 'mcp:import', 'resource' => MCP_SITE_B, 'redirect_uri' => 'http://evil.test', 'state' => 'x']);

    expect(mcpNext($done))->toStartWith(MCP_CALLBACK.'?')->toEndWith('state=state-1')
        ->and(mcpGrant($client)->scopes)->toBe(['mcp:read'])
        ->and(mcpGrant($client, 2))->toBeNull();
});

it('draws the same screen again when the choice cannot be saved, and takes it the second time', function (): void {
    Exceptions::fake();
    $client = mcpRegistered();
    $key = mcpKeyOn($this->actingAs(mcpStaff())->get(mcpConsentUrl($client)));
    AuditLog::creating(static fn (AuditLog $line) => str_starts_with($line->action, 'mcp.') ? throw new RuntimeException('no log') : null);

    $failed = mcpDecide($key)->assertStatus(500)->assertSee(__('mcp.consent.failed'));
    expect(mcpKeyOn($failed))->toBe($key)
        ->and(mcpGrant($client))->toBeNull()
        ->and(DB::table('oauth_auth_codes')->count())->toBe(0);

    AuditLog::flushEventListeners();
    AuditLog::clearBootedModels();
    mcpDecide($key)->assertOk()->assertSee(__('mcp.done.allowed.done'));
});

it('is never framed, stored or named to another website', function (): void {
    $user = mcpStaff();
    $client = mcpRegistered();
    $screen = $this->actingAs($user)->get(mcpConsentUrl($client));

    foreach ([$screen, $this->get(mcpUrl('/mcp/oauth/authorize')), mcpDecide(mcpKeyOn($screen))] as $answer) {
        $answer->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Content-Security-Policy', "frame-ancestors 'none'")
            ->assertHeader('Referrer-Policy', 'no-referrer');
        expect($answer->headers->get('Cache-Control'))->toContain('no-store');
    }
    $this->get(mcpUrl('/account'))->assertHeader('X-Frame-Options', 'SAMEORIGIN');
});

it('takes a choice only from its own form', function (): void {
    $route = Route::getRoutes()->getByName('mcp.oauth.decide');

    expect(app('router')->gatherRouteMiddleware($route))->toContain(PreventRequestForgery::class);
    $this->actingAs(mcpStaff())->get(mcpConsentUrl(mcpRegistered()))->assertSee('name="_token"', false);
});

it('gives no code for any proof but S256, whoever asks the server', function (?string $method): void {
    $asked = new AuthorizationRequest;
    $asked->setGrantTypeId('authorization_code');
    $asked->setClient(new ClientEntity(mcpRegistered(), 'x', [MCP_CALLBACK]));
    $asked->setUser(new UserEntity((string) mcpStaff()->id));
    $asked->setRedirectUri(MCP_CALLBACK);
    $asked->setAuthorizationApproved(true);
    if ($method !== null) {
        $asked->setCodeChallenge(mcpChallenge());
        $asked->setCodeChallengeMethod($method);
    }

    app(AuthorizationServer::class)->completeAuthorizationRequest($asked, new Response);
})->with(['plain' => 'plain', 'none' => null])->throws(OAuthServerException::class);

it('has every text of the screens in the four languages', function (): void {
    $keys = fn (string $locale): array => array_values(array_filter(
        array_keys(json_decode((string) file_get_contents(lang_path($locale.'.json')), true)),
        fn (string $key): bool => str_starts_with($key, 'mcp.'),
    ));

    expect($keys('vi'))->not->toBe([]);
    foreach (['en', 'ja', 'zh'] as $locale) {
        expect($keys($locale))->toBe($keys('vi'));
    }
});
