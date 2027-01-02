<?php

/*
 * Security gap-fix: HTTP response headers.
 *
 * Invariants:
 *   1. Every web response carries the 5 baseline hardening headers.
 *   2. Storefront responses also carry a strict Content-Security-Policy.
 *   3. Admin and platform responses carry the 5 baselines but NO strict CSP —
 *      Livewire 4 / Alpine.js require 'unsafe-eval'; a strict policy breaks them.
 *   4. Admin and platform pages still render 200 (CSP omission did not break them).
 *   5. The baseline is on every answer of a web route, whichever middleware gave it.
 *   6. A page answered to a signed-in person on the admin or the console is never kept by the
 *      browser; the storefront's caching headers stay as they are.
 */

use App\Http\Middleware\AddSecurityHeaders;
use App\Modules\Admin\Http\Middleware\AddServerTiming;
use App\Modules\Storefront\Support\PageCsp;
use App\Modules\Storefront\Tracking\GoogleTag;
use App\Modules\Storefront\Tracking\SiteIntegration;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Http\Middleware\SetCurrentSite;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Chrome\StorefrontChrome;
use App\Modules\Theme\Chrome\StorefrontCsp;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Route as RouteItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sentinel\Http\Middleware\SentinelMiddleware;

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
});

// ── Storefront — baseline headers ────────────────────────────────────────────

it('storefront response carries all 5 baseline security headers', function (): void {
    seedHomepage(1, 'Trang chủ');

    $this->get('http://a.test/')
        ->assertOk()
        ->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
        ->assertHeader('Permissions-Policy', 'geolocation=(), microphone=(), camera=()');
});

// ── Storefront — allow-list CSP ──────────────────────────────────────────────

it('storefront response carries the allow-list Content-Security-Policy', function (): void {
    seedHomepage(1, 'Trang chủ');

    $response = $this->get('http://a.test/');
    $response->assertOk();

    $csp = (string) $response->headers->get('Content-Security-Policy', '');

    expect($csp)
        ->toContain("default-src 'self'")
        ->toContain("img-src 'self' https://files.baoson.net data:")
        // The hero's background video plays its library file from the same media host — exactly
        // that host, never data: or a wildcard (without it the policy falls back to default-src).
        ->toMatch('#(?:^|; )media-src \'self\' https://files\.baoson\.net(?:;|$)#')
        ->toContain("style-src 'self' 'unsafe-inline'")
        // Cloudflare Turnstile (lead-form anti-spam, §23/R20) loads a script + iframe from
        // challenges.cloudflare.com → both directives must allow that one trusted origin.
        // plus the hashes of the three inline scripts (the text-size boot, the consent bar's and the late header's) and no 'unsafe-inline'.
        ->toContain("script-src 'self' ".StorefrontChrome::textSizeBootHash().' '.StorefrontChrome::consentBarBootHash().' https://challenges.cloudflare.com')
        ->toMatch('/script-src[^;]*'.preg_quote(StorefrontChrome::lateHeaderBootHash(), '/').'/')
        ->not->toMatch("/script-src[^;]*'unsafe-inline'/")
        // Maps + Turnstile, and the two video players a visitor starts by pressing play (the
        // click-to-load façade builds the iframe only then) — exactly these, nothing wider.
        ->toMatch('#(?:^|; )frame-src https://www\.google\.com https://challenges\.cloudflare\.com https://www\.youtube-nocookie\.com https://player\.vimeo\.com(?:;|$)#')
        ->toContain("base-uri 'self'")
        ->toContain("form-action 'self'");
});

it('allows images from the configured media hosts, not a hardcoded one', function (): void {
    seedHomepage(1, 'Trang chủ');
    config([
        'media.cloudflare.base' => 'https://cdn.example.test/',
        'media.imgproxy.base' => 'https://img.example.test:8443/x',
    ]);

    $csp = (string) $this->get('http://a.test/')->assertOk()->headers->get('Content-Security-Policy', '');

    expect($csp)->toContain("img-src 'self' https://cdn.example.test https://img.example.test:8443 data:")
        ->toMatch('#(?:^|; )media-src \'self\' https://cdn\.example\.test https://img\.example\.test:8443(?:;|$)#')
        ->not->toContain('files.baoson.net');
});

// ── Admin plane — baseline only, no strict CSP ───────────────────────────────

it('admin login carries baseline headers but no Content-Security-Policy', function (): void {
    // The admin login is guest-accessible (no auth required); tenant context is
    // resolved by SetCurrentSite via the a.test host seeded in beforeEach.
    $this->get('http://a.test/admin/login')
        ->assertOk()
        ->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
        ->assertHeader('Permissions-Policy', 'geolocation=(), microphone=(), camera=()')
        ->assertHeaderMissing('Content-Security-Policy');
});

// ── Platform plane — baseline only, no strict CSP ────────────────────────────

it('platform login carries baseline headers but no Content-Security-Policy', function (): void {
    // The platform login has no tenant context (dedicated host, no SetCurrentSite).
    $this->get('http://platform.bswebsaas.test/login')
        ->assertOk()
        ->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
        ->assertHeader('Permissions-Policy', 'geolocation=(), microphone=(), camera=()')
        ->assertHeaderMissing('Content-Security-Policy');
});

// ── Every answer of a web route, whichever middleware gave it ────────────────

const PLATFORM_HSTS = 'max-age=31536000; includeSubDomains';

/** The five baseline headers, each sent once. The camera is closed: only a signed-in admin page opens it. */
function assertBaselineHeaders(TestResponse $response, string $hsts = PLATFORM_HSTS): void
{
    foreach ([
        'Strict-Transport-Security' => $hsts,
        'X-Content-Type-Options' => 'nosniff',
        'X-Frame-Options' => 'SAMEORIGIN',
        'Referrer-Policy' => 'strict-origin-when-cross-origin',
        'Permissions-Policy' => 'geolocation=(), microphone=(), camera=()',
    ] as $name => $value) {
        expect($response->headers->all($name))->toBe([$value], $name);
    }
}

it('runs around every other middleware of a web route that can answer by itself', function (): void {
    // AddServerTiming only adds a header; Horizon's own gate always lets through outside a local machine
    $answersNothing = [AddServerTiming::class, SentinelMiddleware::class];
    $orders = collect(Route::getRoutes()->getRoutes())
        ->map(fn (RouteItem $route): array => [$route->uri(), array_map(
            fn (mixed $m): string => is_string($m) ? Str::before($m, ':') : 'closure',
            app('router')->gatherRouteMiddleware($route),
        )])
        ->filter(fn (array $r): bool => in_array(AddSecurityHeaders::class, $r[1], true));
    $late = $orders
        ->filter(fn (array $r): bool => array_diff(array_slice($r[1], 0, (int) array_search(AddSecurityHeaders::class, $r[1], true)), $answersNothing) !== [])
        ->pluck(0)->all();

    expect($orders->count())->toBeGreaterThan(100)
        ->and($late)->toBe([]);
});

it('leaves no route without the headers but the ones that draw no page of ours', function (): void {
    // Livewire's own script and style files, files of the public disk, the health check
    $known = '#^(livewire-[0-9a-f]+/(livewire(\.csp)?(\.min)?\.js(\.map)?|(js|css)/.+)|storage/\{path\}|up)$#';
    $bare = collect(Route::getRoutes()->getRoutes())
        ->reject(fn (RouteItem $route): bool => in_array(AddSecurityHeaders::class, app('router')->gatherRouteMiddleware($route), true))
        ->map(fn (RouteItem $route): string => $route->uri())
        ->reject(fn (string $uri): bool => preg_match($known, $uri) === 1)
        ->values()->all();

    expect($bare)->toBe([]);
});

it('sends a guest to the sign-in with the baseline headers', function (string $url, string $signIn): void {
    $response = $this->get($url)->assertRedirect($signIn)->assertHeaderMissing('Content-Security-Policy');

    assertBaselineHeaders($response);
})->with([
    'the admin' => ['http://a.test/admin/content', 'http://a.test/admin/login'],
    'the console' => ['http://platform.bswebsaas.test/tenants', 'http://platform.bswebsaas.test/login'],
]);

it('refuses a missing form token with the baseline headers', function (string $url, bool $policy): void {
    config(['signup.enabled' => true]);
    // the test runner skips the form token check; this binding puts it back for this test
    app()->bind(PreventRequestForgery::class, fn ($app) => new class($app, $app['encrypter']) extends PreventRequestForgery
    {
        protected function runningUnitTests(): bool
        {
            return false;
        }
    });

    $response = $this->post($url)->assertStatus(419);

    assertBaselineHeaders($response);
    expect($response->headers->all('Content-Security-Policy'))->toBe($policy ? [StorefrontCsp::header()] : []);
})->with([
    'the admin' => ['http://a.test/admin/logout', false],
    'the console' => ['http://platform.bswebsaas.test/logout', false],
    'the sign-up host' => ['https://signup.test/dang-ky', true],
]);

it('answers a request over a limit with the baseline headers', function (string $url): void {
    Route::middleware(['web', SetCurrentSite::class, 'throttle:1,1'])->get('admin/_headers/limited', fn () => 'ok');
    Route::domain('platform.bswebsaas.test')->middleware(['web', 'throttle:1,1'])->get('_headers/limited', fn () => 'ok');

    $this->get($url)->assertOk();
    $response = $this->get($url)->assertTooManyRequests()->assertHeaderMissing('Content-Security-Policy');

    assertBaselineHeaders($response);
})->with([
    'the admin' => ['http://a.test/admin/_headers/limited'],
    'the console' => ['http://platform.bswebsaas.test/_headers/limited'],
]);

it('keeps the answer in hand when the kind of host cannot be looked up', function (): void {
    Exceptions::fake();
    DB::connection()->beforeExecuting(function (string $query): void {
        if (str_contains($query, 'from "domains"')) {
            throw new RuntimeException('no lookup');
        }
    });

    $response = $this->get('http://no-lookup.example/admin/content')->assertRedirect('http://no-lookup.example/admin/login');

    assertBaselineHeaders($response, 'max-age=2592000');
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'no lookup');
});

it('answers the sign-up host with the baseline headers and the strict policy, each once', function (bool $open, string $path, int $status): void {
    config(['signup.enabled' => $open]);

    $response = $this->get('https://signup.test'.$path)->assertStatus($status);

    assertBaselineHeaders($response);
    expect($response->headers->all('Content-Security-Policy'))->toBe([StorefrontCsp::header()]);
})->with([
    'closed' => [false, '/dang-ky', 404],
    'open, the sign-up page' => [true, '/dang-ky', 200],
    'open, an address that is not for sign-up' => [true, '/tin-tuc', 404],
]);

it('opens the camera to the admin screens of a signed-in person only', function (string $url, string $signedIn): void {
    config(['signup.enabled' => true]);
    seedHomepage(1, 'Trang chủ');
    $sent = fn (): array => $this->get($url)->headers->all('Permissions-Policy');
    $policy = fn (string $camera): array => ['geolocation=(), microphone=(), camera='.$camera];

    expect($sent())->toBe($policy('()'));
    $this->actingAs(blockLibraryUser(1, 'owner'));
    expect($sent())->toBe($policy($signedIn));
})->with([
    'the admin\'s front door' => ['http://a.test/admin', '(self)'],
    'the library' => ['http://a.test/admin/media', '(self)'],
    'a page whose name starts like the admin' => ['http://a.test/administrator', '()'],
    'the storefront' => ['http://a.test/', '()'],
    'the console' => ['http://platform.bswebsaas.test/login', '()'],
    'the sign-up host under the admin\'s prefix' => ['https://signup.test/admin', '()'],
    'the console under the admin\'s prefix' => ['http://platform.bswebsaas.test/admin/login', '()'],
]);

it('keeps the camera from the storefront page an admin previews', function (): void {
    $response = $this->actingAs(blockLibraryUser(1, 'owner'))->get('http://a.test/admin/settings/advanced/preview')->assertOk();

    expect($response->headers->all('Permissions-Policy'))->toBe(['geolocation=(), microphone=(), camera=()']);
});

// ── The storefront's policy and caching ──────────────────────────────────────

it('leaves the storefront its policy and its edge caching, with no cookie', function (): void {
    // midday on the site's clock: the page's lifetime is not cut by the site's midnight
    $this->travelTo(now('Asia/Ho_Chi_Minh')->setTime(12, 0));
    seedHomepage(1, 'Trang chủ');

    $page = $this->get('http://a.test/')->assertOk();
    $missing = $this->get('http://a.test/khong-co-trang-nay')->assertNotFound();

    foreach ([$page, $missing] as $response) {
        assertBaselineHeaders($response);
        expect($response->headers->all('Content-Security-Policy'))->toBe([StorefrontCsp::header()])
            ->and($response->headers->getCookies())->toBe([]);
    }
    expect($page->headers->get('Cache-Control'))->toBe('max-age=0, public, s-maxage=300, stale-while-revalidate=60')
        ->and($missing->headers->get('Cache-Control'))->toBe('no-store, private');
});

it('still widens the policy on a page that printed the website\'s Google tags or its embed code', function (): void {
    enableTrackingIntegrations(1);
    seedHomepage(1, 'Trang chủ');
    app(Tenancy::class)->enter(1, function (): void {
        SiteIntegration::query()->create(['provider' => 'ga4', 'enabled' => true, 'public_id' => 'G-AAAA1111', 'load_strategy' => 'now']);
        SiteSetting::query()->create(['group_name' => 'tracking', 'key' => 'config', 'value' => ['consent_mode' => 'mode', 'server_side' => false, 'consent_off_at' => null]]);
    });

    $tags = $this->get('http://a.test/')->assertOk();
    expect((string) $tags->headers->get('Content-Security-Policy'))->toContain(GoogleTag::initHash())
        ->and($tags->headers->has(PageCsp::REPORT_ONLY_HEADER))->toBeTrue();

    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->create(['group_name' => 'storefront', 'key' => 'embed_code', 'value' => [
        'on' => true, 'code' => ['head' => '<meta name="extra" content="1">'], 'acknowledged_at' => '2026-11-22T03:00:00Z', 'acknowledged_by' => null,
    ]]));
    app()->forgetScopedInstances(); // each request starts afresh, as under Octane

    $embed = $this->get('http://a.test/')->assertOk();
    expect($embed->headers->all('Content-Security-Policy'))->toBe([StorefrontCsp::withEmbedCode()])
        ->and($embed->headers->has(PageCsp::REPORT_ONLY_HEADER))->toBeFalse();
});

// ── Pages of a signed-in person are not kept by the browser ──────────────────

/** Answers of a signed-in plane that hold no Livewire component: a page, a redirect, a file. */
function plainAnswers(): void
{
    $answers = function (): void {
        Route::get('page', fn () => response('<h1>Trang</h1>'));
        Route::get('moved', fn () => redirect()->to('/', 301, ['Cache-Control' => 'max-age=300, public']));
        Route::get('file', fn () => response('a,b', 200, ['Content-Type' => 'text/csv', 'Cache-Control' => 'max-age=60, private']));
    };
    Route::middleware(['web', SetCurrentSite::class, 'auth', 'auth.session'])->prefix('admin/_headers')->group($answers);
    Route::domain('platform.bswebsaas.test')->middleware(['web', 'auth', 'auth.session'])->prefix('_headers')->group($answers);
}

it('tells the browser to keep no copy of a page answered to a signed-in person', function (string $base): void {
    plainAnswers();
    $member = blockLibraryUser(1, 'editor');

    $page = $this->actingAs($member)->get($base.'/page')->assertOk();
    $moved = $this->actingAs($member)->get($base.'/moved')->assertStatus(301);
    $file = $this->actingAs($member)->get($base.'/file')->assertOk();

    expect($page->headers->get('Cache-Control'))->toBe('no-store, private')
        // a redirect and a file keep the caching they chose
        ->and($moved->headers->get('Cache-Control'))->toBe('max-age=300, public')
        ->and($file->headers->get('Cache-Control'))->toBe('max-age=60, private');
})->with([
    'the admin' => ['http://a.test/admin/_headers'],
    'the console' => ['http://platform.bswebsaas.test/_headers'],
]);

it('keeps no copy of an admin screen either, and leaves the console\'s public front page as it is', function (): void {
    $front = $this->get('http://platform.bswebsaas.test/')->assertOk();
    $screen = $this->actingAs(blockLibraryUser(1, 'editor'))->get('http://a.test/admin/account')->assertOk();

    expect($front->headers->get('Cache-Control'))->toBe('no-cache, private')
        ->and($screen->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');
});
