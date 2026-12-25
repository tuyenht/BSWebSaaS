<?php

declare(strict_types=1);

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Testing\TestResponse;

require_once __DIR__.'/helpers.php';

/*
 * The states around the consent screen: another language keeps the request, the authenticator app is asked
 * for on the screen itself, and neither makes a refused request usable.
 */

beforeEach(function (): void {
    $this->freezeSecond();
    mcpWebsites();
    mcpOn();
});

afterEach(function (): void {
    mcpOff();
});

/** Where the language row of a screen leads for $code ('' when it has none). */
function mcpLanguageLink(TestResponse $screen, string $code): string
{
    preg_match_all('/href="([^"]*\/locale\?[^"]*)"/', (string) $screen->getContent(), $found);
    foreach (array_map(static fn (string $href): string => html_entity_decode($href, ENT_QUOTES), $found[1]) as $href) {
        if (str_contains($href, 'set='.$code)) {
            return $href;
        }
    }

    return '';
}

/** Picks a language on a screen; returns the address the browser is sent on to. */
function mcpPickLanguage(TestResponse $screen, string $code): string
{
    return (string) test()->get(mcpLanguageLink($screen, $code))->assertRedirect()->assertSessionHas('locale', $code)->headers->get('Location');
}

/** «Tôi đã bật, tiếp tục»: the address its button opens. */
function mcpContinueLink(TestResponse $screen): string
{
    preg_match('/id="mc-again"[^>]*href="([^"]+)"/', (string) $screen->getContent(), $found);

    return mcpUrl('/mcp/oauth/authorize').html_entity_decode($found[1] ?? 'none', ENT_QUOTES);
}

/** The screen that asks for the authenticator app, with nothing on it to allow or to lead away. */
function mcpAsksForApp(TestResponse $answer, bool $notYet): void
{
    $answer->assertForbidden()->assertHeaderMissing('Location')
        ->assertSee(__('mcp.authenticator.title'))->assertSee(__('auth.step2_nudge_app_btn'))->assertSee(__('mcp.authenticator.again'))
        ->assertDontSee('name="decision"', false)->assertDontSee('data-next', false)
        ->assertHeader('X-Frame-Options', 'DENY')->assertHeader('Referrer-Policy', 'no-referrer');
    expect(str_contains((string) $answer->getContent(), e(__('mcp.authenticator.not_yet', ['page' => __('admin.account.title')]))))->toBe($notYet)
        ->and((string) $answer->headers->get('Cache-Control'))->toContain('no-store')
        ->and(session('mcp.consents'))->toBeNull();
}

function mcpAppOn(User $user, bool $on): void
{
    $user->forceFill(['two_factor_confirmed_at' => $on ? now() : null])->save();
}

it('stands in another language after a pick, with the same request still to be answered', function (string $code): void {
    $client = mcpRegistered();
    $url = mcpConsentUrl($client, ['state' => ' a b+&=%2F#', 'scope' => 'mcp:redirects mcp:read']);
    $screen = $this->actingAs(mcpStaff())->get($url)->assertOk()->assertSee('aria-current="true"', false);

    $to = mcpPickLanguage($screen, $code);
    expect($to)->toBe($url);
    $again = $this->get($to)->assertOk()->assertSee(__('mcp.consent.title', [], $code))->assertSee('lang="'.$code.'"', false)
        ->assertSee(__('mcp.scope.read.name', [], $code))->assertDontSee(__('mcp.scope.import.name', [], $code));
    $done = mcpDecide(mcpKeyOn($again))->assertOk();
    parse_str((string) parse_url(mcpNext($done), PHP_URL_QUERY), $answer);

    expect($answer['state'])->toBe(' a b+&=%2F#')->and(mcpGrant($client)->scopes)->toBe(['mcp:read', 'mcp:redirects']);
})->with(['en', 'vi', 'ja', 'zh']);

it('keeps a request refused through every language', function (Closure $spoil, string $why, int $status): void {
    $url = $spoil($this);
    $stop = $this->get($url);
    mcpStopped($stop, $why, $status);

    foreach (['en', 'zh', 'vi'] as $code) {
        $to = mcpPickLanguage($stop, $code);
        expect($to)->toBe($url);
        app()->setLocale($code);
        $stop = $this->get($to);
        mcpStopped($stop, $why, $status);
    }
})->with([
    // the browser's address with each name kept once and put in order would be a whole request
    'a name given twice' => [function ($test): string {
        $test->actingAs(mcpStaff());

        return mcpConsentUrl(mcpRegistered()).'&state=state-2';
    }, 'expired', 400],
    'a stopped connection' => [function ($test): string {
        $client = mcpRegistered();
        mcpCode(mcpStaff(), $client);
        app(Tenancy::class)->enter(1, fn () => DB::table('mcp_grants')->update(['revoked_at' => now()]));
        DB::connection('pgsql_admin')->table('oauth_auth_codes')->delete();

        return mcpConsentUrl($client);
    }, 'expired', 400],
    'a closed website' => [function ($test): string {
        $test->actingAs(mcpStaff());
        DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => 'suspended']);

        return mcpConsentUrl(mcpRegistered());
    }, 'closed', 400],
    'may not manage websites' => [function ($test): string {
        $test->actingAs(mcpStaff('support'));

        return mcpConsentUrl(mcpRegistered());
    }, 'no_right', 403],
    'a website that lets no support staff in' => [function ($test): string {
        $test->actingAs(mcpStaff());
        mcpSupportAccess(false);

        return mcpConsentUrl(mcpRegistered());
    }, 'support_off', 403],
    'outside the network' => [function ($test): string {
        $test->withServerVariables(['REMOTE_ADDR' => '198.51.100.8'])->actingAs(mcpStaff());
        mcpAdminOnlyFrom(['203.0.113.0/24']);

        return mcpConsentUrl(mcpRegistered());
    }, 'outside_network', 403],
]);

it('does not give a used key a second screen in another language', function (): void {
    $key = mcpKeyOn($this->actingAs(mcpStaff())->get(mcpConsentUrl(mcpRegistered())));
    mcpDecide($key, 'deny')->assertOk();
    $used = mcpDecide($key);
    mcpStopped($used, 'expired', 400);

    $to = mcpPickLanguage($used, 'en');
    expect($to)->toBe(mcpUrl('/mcp/oauth/authorize'));
    app()->setLocale('en');
    mcpStopped($this->get($to), 'expired', 400);
});

it('carries no request on from a choice that ended as used up', function (): void {
    $user = mcpStaff();
    $key = mcpKeyOn($this->actingAs($user)->get(mcpConsentUrl(mcpRegistered())));
    mcpNewPassword($user);
    $stop = mcpDecide($key);
    mcpStopped($stop, 'expired', 400);

    expect(mcpPickLanguage($stop, 'en'))->toBe(mcpUrl('/mcp/oauth/authorize'));
});

it('says why again in another language when the choice itself was refused', function (): void {
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.8'])->actingAs(mcpStaff());
    $key = mcpKeyOn($this->get(mcpConsentUrl(mcpRegistered(), ['state' => 'a b+&=', 'scope' => 'mcp:read'])));
    mcpAdminOnlyFrom(['203.0.113.0/24']);
    $refused = mcpDecide($key);
    mcpStopped($refused, 'outside_network', 403);
    $refused->assertSee('button.focus(', false);

    $to = mcpPickLanguage($refused, 'en');
    app()->setLocale('en');
    mcpStopped($this->get($to), 'outside_network', 403);
    // the choice was made: its own key stays used
    mcpStopped(mcpDecide($key), 'expired', 400);
});

it('keeps the request whole in another language after a choice that could not be saved', function (): void {
    Exceptions::fake();
    $client = mcpRegistered();
    $key = mcpKeyOn($this->actingAs(mcpStaff())->get(mcpConsentUrl($client, ['state' => ' a b+&=', 'scope' => 'mcp:read'])));
    AuditLog::creating(static fn (AuditLog $line) => str_starts_with($line->action, 'mcp.') ? throw new RuntimeException('no log') : null);
    $failed = mcpDecide($key)->assertStatus(500);
    AuditLog::flushEventListeners();
    AuditLog::clearBootedModels();

    $done = mcpDecide(mcpKeyOn($this->get(mcpPickLanguage($failed, 'ja'))->assertOk()))->assertOk();
    parse_str((string) parse_url(mcpNext($done), PHP_URL_QUERY), $answer);
    expect($answer['state'])->toBe(' a b+&=')->and(mcpGrant($client)->scopes)->toBe(['mcp:read']);
});

it('offers no other language once the browser is on its way back to the application', function (string $decision): void {
    $done = mcpDecide(mcpKeyOn($this->actingAs(mcpStaff())->get(mcpConsentUrl(mcpRegistered()))), $decision)->assertOk();

    expect(mcpLanguageLink($done, 'en'))->toBe('')->and(mcpNext($done))->not->toBe('');
    $done->assertSee('auth-fs-btn', false);
})->with(['allow', 'deny']);

it('leads from the language switch to the consent screen and nowhere else', function (string $query, string $to): void {
    $this->actingAs(mcpStaff())->get(mcpUrl('/locale').'?set=en&'.$query)->assertRedirect(mcpUrl('/mcp/oauth/authorize').$to);
})->with([
    'another website' => ['consent=https%3A%2F%2Fevil.test', '?https://evil.test'],
    'a line break' => ['consent=a%0D%0ALocation%3A%20x', ''],
    'a list' => ['consent[]=a', ''],
    'nothing' => ['consent=', ''],
]);

it('takes the focus only after a choice', function (): void {
    $user = mcpStaff();
    $screen = $this->actingAs($user)->get(mcpConsentUrl(mcpRegistered()))->assertDontSee('autofocus')->assertDontSee('button.focus(', false);
    $used = mcpKeyOn($screen);
    mcpDecide($used)->assertSee('button.focus(', false);
    mcpDecide($used)->assertStatus(400)->assertSee('button.focus(', false);
    $this->get(mcpUrl('/mcp/oauth/authorize'))->assertStatus(400)->assertDontSee('autofocus')->assertDontSee('button.focus(', false);

    mcpAppOn($user, false);
    $this->get(mcpConsentUrl(mcpRegistered()))->assertForbidden()->assertDontSee('autofocus')->assertDontSee('button.focus(', false);
});

it('reads the reason out with «Đóng» where there is one', function (): void {
    $key = mcpKeyOn($this->actingAs(mcpStaff())->get(mcpConsentUrl(mcpRegistered())));
    $done = mcpDecide($key, 'deny')->assertOk();
    $stop = mcpDecide($key)->assertStatus(400);

    expect((string) $stop->getContent())->toMatch('/<div class="auth-alert[^"]*" id="mc-reason" role="alert">/')
        ->toMatch('/<button [^>]*id="mc-close"[^>]*aria-describedby="mc-reason"/')
        ->and((string) $done->getContent())->toContain('id="mc-close"')->not->toContain('aria-describedby="mc-reason"');
});

it('breaks a long name or address inside the box that says why', function (): void {
    $this->actingAs(mcpStaff())->get(mcpUrl('/mcp/oauth/authorize'))->assertStatus(400)
        ->assertSee('.auth-alert--icon>span{min-width:0;overflow-wrap:anywhere}', false)
        ->assertSeeInOrder(['auth-alert--icon" id="mc-reason"', '</svg>', '<span>'.e(__('mcp.stop.expired.text'))], false);
});

it('grants nothing for a choice sent after signing out, nor for the same choice after signing in again', function (): void {
    $user = mcpStaff();
    $client = mcpRegistered();
    $key = mcpKeyOn($this->actingAs($user)->get(mcpConsentUrl($client))->assertOk());
    expect($key)->not->toBe('');
    $this->post(route('platform.logout'))->assertRedirect(route('platform.login'));

    mcpDecide($key)->assertRedirect(route('platform.login'));
    $this->actingAs($user->fresh());
    mcpStopped(mcpDecide($key), 'expired', 400);
    expect(mcpGrant($client))->toBeNull()->and(DB::table('oauth_auth_codes')->count())->toBe(0);
});

it('explains how to turn the authenticator app on and keeps the request in this tab', function (): void {
    $user = mcpStaff();
    mcpAppOn($user, false);
    $client = mcpRegistered();
    $url = mcpConsentUrl($client, ['state' => ' a b+&=', 'scope' => 'mcp:read']);

    $asks = $this->actingAs($user)->get($url);
    mcpAsksForApp($asks, notYet: false);
    $asks->assertDontSee("getElementById('mc-again').focus(", false)->assertSee('href="'.e(route('platform.account', ['tab' => 'security']).'#ac-h-tfa').'" target="_blank" rel="noopener"', false);

    // pressed too early: said on the screen, as often as it is pressed
    $early = $this->get(mcpContinueLink($asks));
    mcpAsksForApp($early, notYet: true);
    $early->assertSee("getElementById('mc-again').focus(", false);
    $early = $this->get(mcpContinueLink($early));
    mcpAsksForApp($early, notYet: true);
    $japanese = $this->get(mcpPickLanguage($early, 'ja'));
    app()->setLocale('ja');
    mcpAsksForApp($japanese, notYet: true);

    mcpAppOn($user, true);
    $done = mcpDecide(mcpKeyOn($this->get(mcpContinueLink($japanese))->assertOk()))->assertOk();
    parse_str((string) parse_url(mcpNext($done), PHP_URL_QUERY), $answer);
    expect($answer['state'])->toBe(' a b+&=')->and(mcpGrant($client)->scopes)->toBe(['mcp:read']);
});

it('still takes no choice while the authenticator app is off', function (): void {
    $user = mcpStaff();
    $client = mcpRegistered();
    $key = mcpKeyOn($this->actingAs($user)->get(mcpConsentUrl($client))->assertOk());
    mcpAppOn($user, false);

    mcpDecide($key)->assertForbidden();
    $this->getJson(mcpConsentUrl($client))->assertForbidden()->assertDontSee(__('mcp.authenticator.title'));
    expect(mcpGrant($client))->toBeNull()->and(DB::table('oauth_auth_codes')->count())->toBe(0);
});

it('asks for the authenticator app without a word about the website or the application', function (): void {
    $user = mcpStaff();
    mcpAppOn($user, false);
    $client = mcpRegistered();
    $this->actingAs($user);
    DB::enableQueryLog();
    $plain = fn (string $url): string => str_replace(e(rawurlencode((string) parse_url($url, PHP_URL_QUERY))), 'Q', str_replace(e((string) parse_url($url, PHP_URL_QUERY)), 'Q', (string) $this->get($url)->assertForbidden()->getContent()));

    $open = $plain(mcpConsentUrl($client));
    $asked = implode(' ', array_column(DB::getQueryLog(), 'query'));
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => 'archived']);

    expect($open)->toContain(e(__('mcp.authenticator.title')))->not->toContain('a.test')
        ->and($plain(mcpConsentUrl($client)))->toBe($open)
        ->and($plain(mcpConsentUrl($client, ['resource' => mcpUrl('/mcp/sites/01JZZZZZZZZZZZZZZZZZZZZZZC')])))->toBe($open)
        ->and($plain(mcpConsentUrl('0190a0a0-0000-7000-8000-000000000000')))->toBe($open)
        ->and($asked)->not->toContain('"sites"')->not->toContain('oauth_clients')->not->toContain('mcp_grants');
});

it('turns a request that was never whole away after the authenticator app is on', function (): void {
    $user = mcpStaff();
    mcpAppOn($user, false);
    $asks = $this->actingAs($user)->get(mcpConsentUrl(mcpRegistered()).'&state=state-2');
    mcpAsksForApp($asks, notYet: false);

    mcpAppOn($user, true);
    mcpStopped($this->get(mcpContinueLink($asks)), 'expired', 400);
});

it('shows the way to the authenticator app to platform staff only', function (): void {
    $this->get(mcpConsentUrl(mcpRegistered()))->assertRedirect(route('platform.login'));

    $user = User::factory()->create(['two_factor_confirmed_at' => null]);
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'editor', []));
    $this->actingAs($user)->get(mcpConsentUrl(mcpRegistered()))->assertForbidden()->assertDontSee(__('mcp.authenticator.title'));
});

it('writes every state in the four languages', function (string $code): void {
    $user = mcpStaff();
    $client = mcpRegistered();
    mcpCode($user, $client);
    $new = mcpRegistered();
    $this->actingAs($user)->withServerVariables(['REMOTE_ADDR' => '198.51.100.8']);
    session()->put('locale', $code);
    $screens = [
        'consent' => $this->get(mcpConsentUrl($new)),
        'expired' => $this->get(mcpUrl('/mcp/oauth/authorize')),
        'other_website' => $this->get(mcpConsentUrl($client, ['resource' => mcpUrl('/mcp/sites/'.MCP_SITE_B)])),
        'closed' => $this->get(mcpConsentUrl($new, ['resource' => mcpUrl('/mcp/sites/01JZZZZZZZZZZZZZZZZZZZZZZC')])),
    ];
    mcpAdminOnlyFrom(['203.0.113.0/24']);
    $screens['outside_network'] = $this->get(mcpConsentUrl($new));
    mcpSupportAccess(false);
    $screens['support_off'] = $this->get(mcpConsentUrl($new));
    mcpAppOn($user, false);
    $screens['authenticator'] = $this->get(mcpConsentUrl($new).'&again=1');
    $screens['no_right'] = $this->actingAs(mcpStaff('support'))->get(mcpConsentUrl($new));

    foreach ($screens as $name => $screen) {
        $words = in_array($name, ['consent', 'authenticator'], true) ? 'mcp.'.$name : 'mcp.stop.'.$name;
        $html = (string) $screen->getContent();
        expect($html)->toContain('<html lang="'.$code.'"')->toContain('>'.e(__($words.'.title', [], $code)).'</h1>')
            ->and(strip_tags($html))->not->toMatch('/\bmcp\.(stop|authenticator|consent)\b/')->not->toMatch('/:(website|host|page|button|again)\b/');
        foreach (['EN', 'VI', 'JA', 'ZH'] as $label) {
            expect(mcpLanguageLink($screen, strtolower($label)))->not->toBe('');
        }
    }
})->with(['en', 'vi', 'ja', 'zh']);
