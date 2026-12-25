<?php

use App\Modules\Admin\Http\Middleware\RequireConsoleAuthenticator;
use App\Modules\Admin\Support\FirstHints;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/*
 * Platform staff work on the console only with an authenticator app turned on. Without it a
 * signed-in operator reaches only the account page (where the app is turned on) and what that page
 * uses: its own Livewire updates, signing out, the session ping, the language switch, their own
 * theme and hint preferences and the start of a «Liên kết». Every other console page goes to the
 * account page's «Bảo mật» tab, but the one where an outside application asks for access, which says so
 * itself and is refused all the same; any other request there is refused, and so is a console screen's
 * update sent under a website's host. Websites' admins and staff with the app are untouched.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    fakePwnedVerifier();
    app()->setLocale('vi');
});

function cagUrl(string $path): string
{
    return 'http://'.config('tenancy.platform_host').$path;
}

function cagOperator(bool $app, string $role = 'super_admin'): User
{
    $user = User::factory()->create([
        'password' => Hash::make('cag-password-123'),
        'two_factor_confirmed_at' => $app ? now() : null,
    ]);
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
    app(PlatformAccess::class)->forgetMemo();
    RateLimiter::clear('account-reauth:'.$user->id);

    return $user->fresh();
}

/** Console pages an operator works on (every GET route of the signed-in console but the account page). */
function cagWorkPages(): array
{
    $tenant = trim(Tenant::query()->firstOrFail()->ulid);
    $site = trim(Site::query()->orderBy('id')->firstOrFail()->ulid);

    return [
        '/', '/tenants', "/tenants/{$tenant}", '/sites', "/sites/{$site}", "/sites/{$site}/domains",
        "/sites/{$site}/workflows", '/audit', '/support', '/support/back', '/notifications', '/search', '/plans',
        '/plans/new', '/payments', '/promotions', '/promotions/new', '/pricing', '/staff', '/ai', '/settings/email', '/settings/social', '/settings/security',
    ];
}

/** The wire:snapshot of the page's component named $name, or of its first other component when $name is null. */
function cagSnapshot(string $html, ?string $name = 'admin.account'): string
{
    preg_match_all('/wire:snapshot="([^"]*)"/', $html, $found);
    foreach ($found[1] as $raw) {
        $json = html_entity_decode($raw, ENT_QUOTES);
        $memo = json_decode($json, true)['memo']['name'] ?? null;
        if ($name === null ? $memo !== 'admin.account' : $memo === $name) {
            return $json;
        }
    }

    throw new RuntimeException('No component snapshot on the page.');
}

/**
 * A Livewire update as the page's script sends it, on $host.
 *
 * @param  list<string>  $snapshots
 * @param  array<string, mixed>  $updates
 * @param  list<array{0: string, 1?: list<mixed>}>  $calls
 */
function cagUpdate(TestCase $test, User $user, array $snapshots, array $updates = [], array $calls = [], ?string $host = null): TestResponse
{
    $response = $test->actingAs($user)->withHeader('X-Livewire', '1')
        ->postJson('http://'.($host ?? config('tenancy.platform_host')).'/livewire/update', ['components' => array_map(fn (string $snapshot): array => [
            'snapshot' => $snapshot, 'updates' => $updates,
            'calls' => array_map(fn (array $call): array => ['method' => $call[0], 'params' => $call[1] ?? [], 'metadata' => []], $calls),
        ], $snapshots)]);
    $test->flushHeaders();

    return $response;
}

function cagNextSnapshot(TestResponse $response): string
{
    return (string) $response->assertOk()->json('components.0.snapshot');
}

it('sends an operator without the app from every console page to the account page\'s «Bảo mật» tab', function (): void {
    $operator = cagOperator(app: false);
    $account = cagUrl('/account?tab=security#ac-h-tfa');

    foreach (cagWorkPages() as $path) {
        $this->actingAs($operator)->get(cagUrl($path))->assertRedirect($account);
    }
    // «/admin» goes on to the console's first page, and from there here
    $this->actingAs($operator)->get(cagUrl('/admin'))->assertRedirect(route('platform.dashboard'));
    // not a way round: HEAD as GET, a JSON caller refused; OPTIONS answers no page
    $this->actingAs($operator)->call('HEAD', cagUrl('/tenants'))->assertRedirect($account);
    $this->actingAs($operator)->getJson(cagUrl('/tenants'))->assertForbidden();
    $options = $this->actingAs($operator)->call('OPTIONS', cagUrl('/tenants'));
    expect($options->getContent())->toBe('')->and($options->status())->not->toBe(302);
});

it('opens the account page, its own updates, signing out, the session ping and the language switch', function (): void {
    $operator = cagOperator(app: false);

    $html = (string) $this->actingAs($operator)->get(cagUrl('/account?tab=security#ac-h-tfa'))->assertOk()
        ->assertSee(__('admin.account.tfa_plat_need_title'))->getContent();
    $this->actingAs($operator)->get(cagUrl('/account'))->assertOk();
    cagUpdate($this, $operator, [cagSnapshot($html)], ['tab' => 'profile'])->assertOk();

    $this->actingAs($operator)->post(cagUrl('/session/ping'))->assertNoContent();
    $this->actingAs($operator)->postJson(cagUrl('/theme-preference'), ['mode' => 'dark'])->assertSuccessful();
    $this->actingAs($operator)->deleteJson(cagUrl('/theme-preference'))->assertSuccessful();
    $this->actingAs($operator)->postJson(cagUrl('/hint-preference'), ['key' => FirstHints::KEYS[0]])->assertSuccessful();
    // «Liên kết» starts (no app configured here, so it comes back to the page's linked tab with a note)
    $link = $this->actingAs($operator)->post(cagUrl('/oauth/google/start'));
    expect($link->status())->toBe(302)
        ->and((string) $link->headers->get('Location'))->not->toContain('tab=security');
    $this->actingAs($operator)->get(cagUrl('/locale?set=en'))->assertRedirect()->assertSessionHas('locale', 'en');

    $this->actingAs($operator)->post(cagUrl('/logout'))->assertRedirect(cagUrl('/login'));
    $this->assertGuest();
});

it('refuses an operator without the app any other component\'s update, alone, batched or renamed', function (): void {
    $operator = cagOperator(app: false);
    $withApp = cagOperator(app: true);
    $tenants = cagSnapshot((string) $this->actingAs($withApp)->get(cagUrl('/tenants'))->assertOk()->getContent(), null);
    // the same update goes through for staff with the app
    cagUpdate($this, $withApp, [$tenants], [], [['$refresh']])->assertOk();

    // another person in the browser: a fresh session (auth.session signs out a session that changes hands)
    $this->flushSession();
    $account = cagSnapshot((string) $this->actingAs($operator)->get(cagUrl('/account'))->assertOk()->getContent());

    cagUpdate($this, $operator, [$tenants], [], [['$refresh']])->assertForbidden();
    cagUpdate($this, $operator, [$account, $tenants])->assertForbidden();
    cagUpdate($this, $operator, [$tenants, $account])->assertForbidden();
    cagUpdate($this, $operator, [])->assertForbidden();

    // a snapshot renamed to the account page passes the gate but not Livewire's own checksum
    $renamed = json_decode($tenants, true);
    $renamed['memo']['name'] = 'admin.account';
    $forged = cagUpdate($this, $operator, [json_encode($renamed)], [], [['$refresh']]);
    // Livewire's corrupt-payload refusal: 419 or 500 depending on how the environment renders it (a
    // debug page repeats the request, so the check is on what Livewire answers: no component at all)
    expect($forged->status())->toBeIn([419, 500])
        ->and(json_decode((string) $forged->getContent(), true)['components'] ?? null)->toBeNull();
});

it('leaves staff with the app free on every console page', function (): void {
    $operator = cagOperator(app: true, role: 'super_admin');

    foreach (cagWorkPages() as $path) {
        $response = $this->actingAs($operator)->get(cagUrl($path));
        expect($response->headers->get('Location') ?? '')->not->toContain('/account')
            ->and($response->status())->not->toBe(403);
    }
    $this->actingAs($operator)->get(cagUrl('/tenants'))->assertOk();
    $this->actingAs($operator)->getJson(cagUrl('/tenants'))->assertOk();
});

it('opens the console at the next request once the app is turned on on the account page', function (): void {
    $operator = cagOperator(app: false);
    $this->actingAs($operator)->get(cagUrl('/tenants'))->assertRedirect(cagUrl('/account?tab=security#ac-h-tfa'));

    // the page's own steps, each a real update through the gate
    $snapshot = cagSnapshot((string) $this->actingAs($operator)->get(cagUrl('/account'))->assertOk()->getContent());
    $snapshot = cagNextSnapshot(cagUpdate($this, $operator, [$snapshot], [], [['openDialog', ['enable']]]));
    $snapshot = cagNextSnapshot(cagUpdate($this, $operator, [$snapshot], ['confirmPassword' => 'cag-password-123'], [['startTwoFactor']]));
    $snapshot = cagNextSnapshot(cagUpdate($this, $operator, [$snapshot], [], [['twoFactorNext']]));
    $secret = (string) session('account.tfa_secret');
    expect($secret)->not->toBe('');
    cagNextSnapshot(cagUpdate($this, $operator, [$snapshot], ['tfaCode' => totpCode($secret)], [['confirmTwoFactor']]));
    expect($operator->fresh()->two_factor_confirmed_at)->not->toBeNull();

    // the next request reads the user row again
    app('auth')->forgetGuards();
    $this->actingAs($operator->fresh())->get(cagUrl('/tenants'))->assertOk();
});

it('refuses a console screen\'s update sent under a website\'s host, with the app or without', function (): void {
    $operator = cagOperator(app: false);
    $withApp = cagOperator(app: true);
    $tenants = cagSnapshot((string) $this->actingAs($withApp)->get(cagUrl('/tenants'))->assertOk()->getContent(), null);
    $ulid = Tenant::query()->firstOrFail()->ulid;

    $refused = cagUpdate($this, $withApp, [$tenants], [], [['$refresh']], 'a.test')->assertNotFound();
    expect((string) $refused->getContent())->not->toContain($ulid);
    $this->flushSession();
    $refused = cagUpdate($this, $operator, [$tenants], [], [['$refresh']], 'a.test')->assertNotFound();
    expect((string) $refused->getContent())->not->toContain($ulid);
});

it('draws no Livewire component on the console\'s account page but the page itself (its bell is a still frame)', function (): void {
    $operator = cagOperator(app: false);
    $html = (string) $this->actingAs($operator)->get(cagUrl('/account'))->assertOk()->getContent();

    preg_match_all('/wire:snapshot="([^"]*)"/', $html, $found);
    $names = array_map(fn (string $raw): mixed => json_decode(html_entity_decode($raw, ENT_QUOTES), true)['memo']['name'] ?? null, $found[1]);
    expect(array_values(array_unique($names)))->toBe(['admin.account'])
        ->and($html)->toContain('data-bs-lazy="bsBell"');
});

it('leaves a website\'s admin alone: a member without the app works there as before', function (): void {
    $member = blockLibraryUser(1, 'admin');
    expect($member->two_factor_confirmed_at)->toBeNull();

    $this->actingAs($member)->get('http://a.test/admin')->assertOk();
    $html = (string) $this->actingAs($member)->get('http://a.test/admin/account')->assertOk()->getContent();
    cagUpdate($this, $member, [cagSnapshot($html)], ['tab' => 'profile'], [], 'a.test')->assertOk();
});

it('runs the gate on the console and on /livewire/update, and only there', function (): void {
    $console = app('router')->getRoutes()->getByName('platform.tenants.index')->gatherMiddleware();
    $update = app('router')->getRoutes()->getByName('livewire.update')->gatherMiddleware();
    $tenantAdmin = app('router')->getRoutes()->getByName('admin.account')->gatherMiddleware();

    expect($console)->toContain(RequireConsoleAuthenticator::class)
        ->and($update)->toContain(RequireConsoleAuthenticator::class)
        ->and($tenantAdmin)->not->toContain(RequireConsoleAuthenticator::class);
});

it('lets one console page only say itself that the app is needed first', function (): void {
    $own = collect(app('router')->getRoutes()->getRoutes())
        ->filter(fn ($route): bool => array_key_exists(RequireConsoleAuthenticator::NOTICE, $route->getAction()))
        ->map(fn ($route): ?string => $route->getName())->values()->all();

    expect($own)->toBe(['mcp.oauth.authorize']);
});
