<?php

use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Shared\Support\PreviewMode;
use App\Modules\Storefront\Support\PageCsp;
use App\Modules\Storefront\Tracking\AdPixels;
use App\Modules\Storefront\Tracking\Consent\ConsentBanner;
use App\Modules\Storefront\Tracking\GoogleTag;
use App\Modules\Storefront\Tracking\SiteIntegration;
use App\Modules\Storefront\Tracking\TrackingProviders;
use App\Modules\Tenancy\Context\ResolvedHost;
use App\Modules\Tenancy\Context\SiteResolver;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Chrome\StorefrontCsp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
 * Meta Pixel and TikTok Pixel on a website's public pages (AdPixels, theme::partials.consent): the page
 * names their ids in the consent dialog's config only where consent is asked, on the website's own
 * domain, and its policy allows their hosts exactly there. What the browser does with them runs in
 * tests/js/sf-consent.test.mjs.
 */

const AP_META = '123456789012345';
const AP_TIKTOK = 'CABCDEFGHIJ1234567890';

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    enableTrackingIntegrations(1, 2); // both websites may use tracking tools, as a paid plan gives
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    seedHomepage(1, 'Trang chủ Ánh Kim Hà');
    seedHomepage(2, 'Trang chủ Ước Mơ Sứ');
    // website 1 is on its own domain; b.test stays a platform subdomain
    DB::connection('pgsql_admin')->table('domains')->where('hostname', 'a.test')->update(['kind' => 'custom']);
});

/** Switches $provider on for $siteId, with the tracking setting the «Tích hợp» screen saves with it. */
function apOn(int $siteId, string $provider, string $id, ?string $strategy = null, string $mode = 'mode', bool $enabled = true): void
{
    app(Tenancy::class)->enter($siteId, function () use ($provider, $id, $strategy, $mode, $enabled): void {
        SiteIntegration::query()->updateOrCreate(['provider' => $provider], [
            'enabled' => $enabled, 'public_id' => $id, 'load_strategy' => $strategy ?? TrackingProviders::recommendedStrategy($provider),
        ]);
        SiteSetting::query()->updateOrCreate(
            ['group_name' => 'tracking', 'key' => 'config'],
            ['value' => ['consent_mode' => $mode, 'server_side' => false, 'consent_off_at' => $mode === 'off' ? '2026-12-09T03:00:00Z' : null]],
        );
    });
}

/** Each request starts afresh, as Octane starts each one. */
function apGet(object $test, string $url): TestResponse
{
    app()->forgetScopedInstances();

    return $test->get($url);
}

/** @return array<string, mixed>|null the consent dialog's config, or null when the page has no banner */
function apConfig(TestResponse $response): ?array
{
    return preg_match('/ data-sf-consent="([^"]*)"/', (string) $response->getContent(), $m) === 1
        ? json_decode(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5), true, 5, JSON_THROW_ON_ERROR)
        : null;
}

/** @return list<string|null> the enforced policy, the Report-Only one and the caching rules */
function apHeaders(TestResponse $response): array
{
    return [$response->headers->get(PageCsp::HEADER), $response->headers->get(PageCsp::REPORT_ONLY_HEADER), $response->headers->get('Cache-Control')];
}

it('names the switched-on pixels and when each loads, in the consent config only, the same for every visitor', function (): void {
    apOn(1, 'meta', AP_META, 'now');
    apOn(1, 'tiktok', AP_TIKTOK);

    $page = apGet($this, 'http://a.test/')->assertOk();
    $html = (string) $page->getContent();

    expect(apConfig($page)['x'] ?? null)->toBe(['meta' => [AP_META, true], 'tiktok' => [AP_TIKTOK, false]])
        ->and(apConfig($page))->toHaveKey('u')
        ->and(substr_count($html, AP_META))->toBe(1)->and(substr_count($html, AP_TIKTOK))->toBe(1)
        // the page asks the platforms for nothing: no script, no image without JavaScript, no early connection
        ->and($html)->not->toContain('connect.facebook.net')->not->toContain('www.facebook.com')->not->toContain('analytics.tiktok.com')
        ->and((string) $page->headers->get('Link'))->not->toContain('facebook')->not->toContain('tiktok');

    foreach (['v2.111.vi:x', 'v2.000.vi:x'] as $choice) {
        expect(apGet($this->withUnencryptedCookie('__Host-bs_consent', $choice), 'http://a.test/')->getContent())->toBe($html);
    }

    apOn(1, 'meta', AP_META, enabled: false);
    expect(apConfig(apGet($this, 'http://a.test/'))['x'] ?? null)->toBe(['tiktok' => [AP_TIKTOK, false]]);
});

it('names no pixel, and leaves the page’s headers as they were, wherever one may not run', function (Closure $setup, string $url): void {
    apOn(1, 'meta', AP_META);
    apOn(1, 'tiktok', AP_TIKTOK);
    $url = $setup($this) ?? $url;

    $page = apGet($this, $url);

    expect((string) $page->getContent())->not->toContain(AP_META)->not->toContain(AP_TIKTOK)
        ->and(apConfig($page))->not->toHaveKey('x')->not->toHaveKey('u')
        ->and($page->headers->get(PageCsp::HEADER))->toBe(StorefrontCsp::header())
        ->and($page->headers->has(PageCsp::REPORT_ONLY_HEADER))->toBeFalse();
})->with([
    'a platform subdomain' => [function (): void {
        apOn(2, 'meta', AP_META);
        apOn(2, 'tiktok', AP_TIKTOK);
    }, 'http://b.test/'],
    'a plan without the feature' => [function (): void {
        DB::connection('pgsql_admin')->table('site_features')->where('site_id', 1)->where('feature_key', 'tracking.integrations')->update(['value' => 'false']);
    }, 'http://a.test/'],
    'consent never asked' => [fn () => apOn(1, 'meta', AP_META, mode: 'off'), 'http://a.test/'],
    'both switched off' => [function (): void {
        apOn(1, 'meta', AP_META, enabled: false);
        apOn(1, 'tiktok', AP_TIKTOK, enabled: false);
    }, 'http://a.test/'],
    'a session cookie' => [function (object $test): void {
        $test->withCookie((string) config('session.cookie'), 'member');
    }, 'http://a.test/'],
    'a page that does not exist, which has the bar' => [fn () => null, 'http://a.test/khong-co-trang-nay'],
    'a setting that was never saved' => [function (): void {
        app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->where('group_name', 'tracking')->delete());
    }, 'http://a.test/'],
]);

it('still shows the bar on a page that does not exist and on a platform subdomain, without the pixels', function (): void {
    apOn(1, 'meta', AP_META);
    apOn(2, 'meta', AP_META);

    foreach (['http://a.test/khong-co-trang-nay' => 404, 'http://b.test/' => 200] as $url => $status) {
        $page = apGet($this, $url)->assertStatus($status);
        expect(apConfig($page)['g'] ?? null)->toBe(['ads'])
            ->and((string) $page->getContent())->toContain('data-sf-consent-bar')->not->toContain(AP_META);
    }
});

it('marks every page with the dialog as one that clears the pixels’ cookies, only where the website’s own domain has a pixel on', function (): void {
    apOn(1, 'meta', AP_META);
    apOn(2, 'meta', AP_META);
    $marked = fn (string $url): array => array_intersect_key((array) apConfig(apGet($this, $url)), ['t' => 1, 'x' => 1, 'u' => 1]);

    expect($marked('http://a.test/'))->toHaveKeys(['t', 'x', 'u'])->toHaveKey('t', 1)
        ->and($marked('http://a.test/khong-co-trang-nay'))->toBe(['t' => 1])
        ->and($marked('http://a.test/tim-kiem?q=may+bom'))->toBe(['t' => 1])
        ->and($marked('http://b.test/'))->toBe([]);   // a platform subdomain

    $this->withCookie((string) config('session.cookie'), 'member');
    $page = apGet($this, 'http://a.test/');
    expect(apConfig($page)['t'] ?? null)->toBe(1)
        ->and((string) $page->getContent())->not->toContain('data-sf-consent-bar')->not->toContain(AP_META);
});

it('prints a website without a pixel as before: nothing of them in the dialog’s config', function (): void {
    apOn(1, 'gads', 'AW-123456789');
    apOn(1, 'meta', AP_META, enabled: false);

    expect(array_keys((array) apConfig(apGet($this, 'http://a.test/'))))->toBe(['l', 'v', 'p', 'g']);
});

it('names no pixel on a page printed for a search, whose address holds what the visitor typed', function (string $path): void {
    apOn(1, 'meta', AP_META);
    apOn(1, 'tiktok', AP_TIKTOK);

    $page = apGet($this, 'http://a.test'.$path)->assertOk();
    expect(apConfig($page))->not->toHaveKey('x')->not->toHaveKey('u')->toHaveKey('t')
        ->and((string) $page->getContent())->toContain('data-sf-consent-bar')->not->toContain(AP_META)->not->toContain(AP_TIKTOK)
        ->and($page->headers->get(PageCsp::HEADER))->toBe(StorefrontCsp::header());
})->with([
    'the search page' => ['/tim-kiem?q=may+bom'],
    'its next page of results' => ['/tim-kiem?q=may+bom&nhom=tin'],
    'another page searched by its box' => ['/?q=may+bom'],
]);

it('names no pixel on an own domain that shares its registrable name with one of the platform’s hosts', function (string $platformHost, string $host, bool $runs): void {
    config(['tenancy.platform_host' => $platformHost]);
    DB::connection('pgsql_admin')->table('domains')->where('hostname', 'a.test')->update(['hostname' => $host]);
    Cache::flush();
    apOn(1, 'meta', AP_META);

    $config = apConfig(apGet($this, "http://{$host}/")->assertOk());
    expect(isset($config['x']))->toBe($runs)->and(isset($config['t']))->toBe($runs)->and($config['g'] ?? null)->toBe(['ads']);
    app(Tenancy::class)->enter(1, fn () => expect(AdPixels::runsOnMainAddress())->toBe($runs));
})->with([
    'the parent of the console' => ['quanly.khach-hang.vn', 'khach-hang.vn', false],
    'beside the console' => ['quanly.khach-hang.vn', 'shop.khach-hang.vn', false],
    'under the same public ending only' => ['quanly.khach-hang.com.vn', 'shop.cong-ty.com.vn', true],
]);

it('judges a website by its own main address when the request came to another website’s', function (): void {
    $here = fn (string $host) => app(SiteResolver::class)->resolve($host);

    expect($here('b.test')?->siteId)->toBe(2);
    app(Tenancy::class)->enter(1, fn () => expect(AdPixels::runsOnMainAddress($here('b.test')))->toBeTrue()); // its own domain
    app(Tenancy::class)->enter(2, fn () => expect(AdPixels::runsOnMainAddress($here('a.test')))->toBeFalse()); // a platform subdomain
});

it('names only a well-formed id, even from a hand-edited row', function (): void {
    apOn(1, 'meta', '1234567890"><script>');
    apOn(1, 'tiktok', AP_TIKTOK);

    $page = apGet($this, 'http://a.test/')->assertOk();
    expect(apConfig($page)['x'] ?? null)->toBe(['tiktok' => [AP_TIKTOK, false]])
        ->and((string) $page->getContent())->not->toContain('1234567890"')
        ->and((string) $page->headers->get(PageCsp::REPORT_ONLY_HEADER))->not->toContain('facebook');
});

it('gives a session and a page preview no pixel', function (): void {
    apOn(1, 'meta', AP_META);

    $pixels = function (?Closure $shape = null, bool $platform = false): ?array {
        $request = Request::create('https://x.vn/');
        $request->attributes->set(ResolvedHost::class, new ResolvedHost(1, $platform, true, 'x.vn'));
        $shape?->__invoke($request);
        app()->instance('request', $request);
        app()->forgetScopedInstances();

        return app(Tenancy::class)->enter(1, fn () => app(ConsentBanner::class)->forPage('vi'))['pixels'] ?? null;
    };

    expect($pixels())->toBe(['meta' => [AP_META, false]])
        ->and($pixels(platform: true))->toBe([])
        ->and($pixels(fn (Request $r) => $r->cookies->set((string) config('session.cookie'), 'member')))->toBe([])
        ->and($pixels(fn (Request $r) => PreviewMode::enable($r)))->toBeNull();
});

it('allows a printed pixel’s hosts while their list is proved: open beside the exact Report-Only list, then the exact list alone', function (): void {
    $meta = TrackingProviders::cspSources('meta');
    $tiktok = TrackingProviders::cspSources('tiktok');
    $open = ['img-src' => ['https:'], 'connect-src' => ['https:'], 'frame-src' => ['https:']];

    apOn(1, 'meta', AP_META);
    [$enforced, $reported, $cache] = apHeaders(apGet($this, 'http://a.test/')->assertOk());
    expect($enforced)->toBe(StorefrontCsp::header(['script-src' => ['https://connect.facebook.net'], ...$open, 'form-action' => ['https://www.facebook.com']]))
        ->and($reported)->toBe(StorefrontCsp::reporting(StorefrontCsp::header($meta), PageCsp::REPORT_PATH))
        ->and($enforced.$reported)->not->toContain('tiktok')->not->toContain('google-analytics')->not->toContain(GoogleTag::initHash())
        // a browser never shows its copy without asking first, as with a Google tag
        ->and($cache)->toContain('must-revalidate')->not->toContain('stale-while-revalidate');

    // a tool that draws no frame opens none
    apOn(1, 'meta', AP_META, enabled: false);
    apOn(1, 'tiktok', AP_TIKTOK);
    expect(apHeaders(apGet($this, 'http://a.test/')->assertOk())[0])
        ->toBe(StorefrontCsp::header(['script-src' => ['https://analytics.tiktok.com'], 'img-src' => ['https:'], 'connect-src' => ['https:']]));
    apOn(1, 'meta', AP_META);

    // beside a Google tag: both, each host once
    apOn(1, 'ga4', 'G-AAAA1111');
    apOn(1, 'tiktok', AP_TIKTOK);
    $all = array_merge_recursive(['script-src' => [GoogleTag::initHash()]], TrackingProviders::cspSources('ga4'), $meta, $tiktok);
    $page = apGet($this, 'http://a.test/')->assertOk();
    [$enforced, $reported] = apHeaders($page);
    expect($enforced)->toBe(StorefrontCsp::header(['script-src' => $all['script-src'], ...$open, 'form-action' => ['https://www.facebook.com']]))
        ->and($reported)->toBe(StorefrontCsp::reporting(StorefrontCsp::header($all), PageCsp::REPORT_PATH));

    config(['storefront.tracking_csp.enforce_exact' => true]);
    $exact = apGet($this, 'http://a.test/')->assertOk();
    expect(apHeaders($exact)[0])->toBe(StorefrontCsp::header($all))
        ->and(apHeaders($exact)[1])->toBeNull()
        // the policy is part of the page's ETag, and a 304 carries the same one
        ->and($exact->headers->get('ETag'))->not->toBe($page->headers->get('ETag'));
    app()->forgetScopedInstances();
    $kept = $this->get('http://a.test/', ['If-None-Match' => (string) $exact->headers->get('ETag')])->assertStatus(304);
    expect(apHeaders($kept)[0])->toBe(StorefrontCsp::header($all));
});

it('leaves the headers of a page with Google tags alone, or with no tool, byte for byte', function (bool $exact): void {
    config(['storefront.tracking_csp.enforce_exact' => $exact]);
    $asIs = fn (): array => array_slice(apHeaders(apGet($this, 'http://a.test/')->assertOk()), 0, 2);

    expect($asIs())->toBe([StorefrontCsp::header(), null]);

    apOn(1, 'ga4', 'G-AAAA1111');
    apOn(1, 'gads', 'AW-123456789');
    $tags = array_merge_recursive(['script-src' => [GoogleTag::initHash()]], TrackingProviders::cspSources('ga4'), TrackingProviders::cspSources('gads'));
    $open = ['script-src' => $tags['script-src'], 'img-src' => ['https:'], 'connect-src' => ['https:'], 'frame-src' => ['https:']];
    expect($asIs())->toBe($exact
        ? [StorefrontCsp::header($tags), null]
        : [StorefrontCsp::header($open), StorefrontCsp::reporting(StorefrontCsp::header($tags), PageCsp::REPORT_PATH)]);
})->with(['while the list is proved' => [false], 'once it is enforced' => [true]]);

it('keeps nothing between requests: one website’s pixels never reach another’s page or policy', function (): void {
    apOn(1, 'meta', AP_META);
    apOn(2, 'tiktok', AP_TIKTOK);
    DB::connection('pgsql_admin')->table('domains')->where('hostname', 'b.test')->update(['kind' => 'custom']);

    foreach (['http://a.test/' => ['meta' => [AP_META, false]], 'http://b.test/' => ['tiktok' => [AP_TIKTOK, false]]] as $url => $own) {
        $page = apGet($this, $url)->assertOk();
        expect(apConfig($page)['x'] ?? null)->toBe($own)
            ->and((string) $page->headers->get(PageCsp::REPORT_ONLY_HEADER))->not->toContain(isset($own['meta']) ? 'tiktok' : 'facebook');
    }
    app()->forgetScopedInstances();
    expect(app(AdPixels::class)->printed())->toBeFalse()->and(app(AdPixels::class)->sources())->toBe([]);
});

it('reads the pixels with the banner’s tools: no query more than a page that asks for Google Ads alone', function (): void {
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            apGet($this, 'http://a.test/')->assertOk();

            return count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
        }
    };
    apOn(1, 'gads', 'AW-123456789');
    apGet($this, 'http://a.test/')->assertOk();
    $google = $count();
    apOn(1, 'meta', AP_META);
    apOn(1, 'tiktok', AP_TIKTOK);

    expect($count())->toBe($google);
});
