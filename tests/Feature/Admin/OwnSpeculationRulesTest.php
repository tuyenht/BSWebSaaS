<?php

use App\Modules\Admin\Http\Middleware\OwnSpeculationRules;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Support\Facades\Route;

/*
 * Admin and console pages (sign-in and error pages included) name their own, empty speculation rules, so Cloudflare Speed Brain (which never
 * replaces an origin's Speculation-Rules header) stops prefetching their links: the edge answered each
 * such prefetch 503, as admin pages are never in its cache. The website's pages keep Speed Brain.
 */

it('names the empty rules on an admin page and on a console page', function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();

    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'editor', ['entries.view']));
    $this->withoutVite()->actingAs($user->fresh())->get('http://a.test/admin/content')
        ->assertOk()->assertHeader('Speculation-Rules', '"/_speculation.json"');
    // the in-shell «no permission» page is drawn for an exception, before Laravel gives it its type
    $this->get('http://a.test/admin/menus')
        ->assertForbidden()->assertHeader('Speculation-Rules', '"/_speculation.json"');

    $operator = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $operator->assignRole('super_admin'));
    app(PlatformAccess::class)->forgetMemo();
    $this->actingAs($operator->fresh())->get('http://'.config('tenancy.platform_host').'/sites')
        ->assertOk()->assertHeader('Speculation-Rules', '"/_speculation.json"');
});

it('names them on the sign-in pages too', function (): void {
    seedTenancy();

    $this->withoutVite()->get('http://a.test/admin/login')
        ->assertOk()->assertHeader('Speculation-Rules', '"/_speculation.json"');
    $this->get('http://'.config('tenancy.platform_host').'/login')
        ->assertOk()->assertHeader('Speculation-Rules', '"/_speculation.json"');
});

it('serves the empty rules with the type the browser requires, no session and a day of cache', function (): void {
    $response = $this->get('http://a.test'.OwnSpeculationRules::PATH);

    $response->assertOk()
        ->assertHeader('Content-Type', 'application/speculationrules+json')
        ->assertCookieMissing(config('session.cookie'));
    expect($response->getContent())->toBe('{}')
        ->and(json_decode((string) $response->getContent(), true))->toBe([])
        ->and($response->headers->get('Cache-Control'))->toContain('public')->toContain('max-age=86400');
});

it('keeps a rules header already set and leaves answers that are not pages alone', function (): void {
    Route::middleware(OwnSpeculationRules::class)->get('/_test/spec-own', fn () => response('<p>x</p>')->header('Speculation-Rules', '"/mine.json"'));
    Route::middleware(OwnSpeculationRules::class)->get('/_test/spec-json', fn () => response()->json(['ok' => true]));
    Route::middleware(OwnSpeculationRules::class)->get('/_test/spec-page', fn () => response('<p>x</p>'));

    $this->get('/_test/spec-own')->assertHeader('Speculation-Rules', '"/mine.json"');
    $this->get('/_test/spec-json')->assertHeaderMissing('Speculation-Rules');
    $this->get('/_test/spec-page')->assertHeader('Speculation-Rules', '"/_speculation.json"');
});

it('leaves the website pages to Speed Brain', function (): void {
    seedTenancy();

    // a page the website draws (its «not found» page: the seeded site has no home page)
    $page = $this->withoutVite()->get('http://a.test/khong-co-trang-nay');
    $page->assertNotFound()->assertHeaderMissing('Speculation-Rules');
    expect((string) $page->headers->get('Content-Type'))->toStartWith('text/html');
});
