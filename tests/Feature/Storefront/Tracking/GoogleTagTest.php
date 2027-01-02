<?php

use App\Http\Middleware\AddSecurityHeaders;
use App\Modules\Admin\Support\Settings\ResetSettingsSection;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Shared\Support\PreviewMode;
use App\Modules\Storefront\EdgeCache\PurgeEdgeLine;
use App\Modules\Storefront\Support\PageCsp;
use App\Modules\Storefront\Tracking\GoogleTag;
use App\Modules\Storefront\Tracking\SiteIntegration;
use App\Modules\Storefront\Tracking\SiteIntegrations;
use App\Modules\Storefront\Tracking\TrackingProviders;
use App\Modules\Tenancy\Context\ResolvedHost;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Chrome\StorefrontChrome;
use App\Modules\Theme\Chrome\StorefrontCsp;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
 * The website's Google measurement tags on its public pages (GoogleTag, partial theme::partials.tracking):
 * Google Analytics 4 and Google Ads through one gtag.js load, Consent Mode v2 denied by default and
 * decided in the browser, nothing printed where outside code may not run, and a policy that adds the
 * tags' sources (exact list Report-Only) only on a page that printed them.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    enableTrackingIntegrations(1, 2); // both websites may use tracking tools, as a paid plan gives
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    seedHomepage(1, 'Trang chủ Ánh Kim Hà');
    seedHomepage(2, 'Trang chủ Ước Mơ Sứ');
});

/** Switches $provider on for $siteId with $id, as the integrations page would store it. */
function gtOn(int $siteId, string $provider, string $id, ?string $strategy = null, bool $enabled = true): void
{
    app(Tenancy::class)->enter($siteId, function () use ($provider, $id, $strategy, $enabled): void {
        SiteIntegration::query()->updateOrCreate(
            ['provider' => $provider],
            ['enabled' => $enabled, 'public_id' => $id, 'load_strategy' => $enabled ? ($strategy ?? TrackingProviders::recommendedStrategy($provider)) : null],
        );
        // the «Tích hợp» screen writes the tracking setting in the same save as the tools
        SiteSetting::query()->firstOrCreate(['group_name' => 'tracking', 'key' => 'config'], ['value' => ['consent_mode' => 'mode', 'server_side' => false, 'consent_off_at' => null]]);
    });
}

function gtConsent(int $siteId, string $mode): void
{
    app(Tenancy::class)->enter($siteId, fn () => SiteSetting::query()->updateOrCreate(
        ['group_name' => 'tracking', 'key' => 'config'],
        ['value' => ['consent_mode' => $mode, 'server_side' => false, 'consent_off_at' => $mode === 'off' ? '2026-12-09T03:00:00Z' : null]],
    ));
}

/** Each request starts afresh, as Octane starts each one (the scoped tag state). */
function gtGet(object $test, string $url): TestResponse
{
    app()->forgetScopedInstances();

    return $test->get($url);
}

/** @return array<string, mixed>|null the printed data-sf-gtag config, or null when no tag was printed */
function gtConfig(string $html): ?array
{
    if (preg_match('/<script data-sf-gtag="([^"]*)">/', $html, $m) !== 1) {
        return null;
    }

    return json_decode(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5), true, 4, JSON_THROW_ON_ERROR);
}

function gtCsp(TestResponse $response): string
{
    return (string) $response->headers->get('Content-Security-Policy', '');
}

it('prints no tag and keeps the strict policy when no Google tool is switched on', function (): void {
    $response = gtGet($this, 'http://a.test/')->assertOk();

    expect((string) $response->getContent())->not->toContain('data-sf-gtag')->not->toContain('googletagmanager')
        ->and(gtCsp($response))->toBe(StorefrontCsp::header())
        ->and($response->headers->has(PageCsp::REPORT_ONLY_HEADER))->toBeFalse();
});

it('prints nothing for a saved Messenger chat, a tool the website no longer offers', function (): void {
    gtOn(1, 'messenger', '100063789074118', 'facade');

    $response = gtGet($this, 'http://a.test/')->assertOk();
    $html = (string) $response->getContent();

    expect($html)->not->toContain('100063789074118')->not->toContain('data-sf-gtag')->not->toContain('connect.facebook.net')
        ->and(gtCsp($response))->toBe(StorefrontCsp::header());
});

it('prints nothing for a tool that is switched off, or one the page does not print yet', function (): void {
    gtOn(1, 'ga4', 'G-AAAA1111', enabled: false);
    gtOn(1, 'meta', '123456789012345');
    gtOn(1, 'clarity', 'abcdef123');

    $response = gtGet($this, 'http://a.test/')->assertOk();

    expect((string) $response->getContent())->not->toContain('data-sf-gtag')->not->toContain('123456789012345')
        ->and(gtCsp($response))->toBe(StorefrontCsp::header());
});

it('prints Google Analytics and Google Ads through one gtag.js load, in the head, with Consent Mode denied', function (): void {
    gtOn(1, 'ga4', 'G-AAAA1111');
    gtOn(1, 'gads', 'AW-123456789');

    $html = (string) gtGet($this, 'http://a.test/')->assertOk()->getContent();

    expect(substr_count($html, '<script data-sf-gtag='))->toBe(1)
        ->and(substr_count($html, 'googletagmanager.com/gtag/js'))->toBe(1)
        ->and(gtConfig($html))->toBe(['ga4' => 'G-AAAA1111', 'ads' => 'AW-123456789', 'a' => false, 'now' => false])
        ->and(strpos($html, '<script data-sf-gtag='))->toBeLessThan(strpos($html, '</head>'))
        // the script is the fixed text the policy hashes: the ids never enter it
        ->and($html)->toContain('>'.GoogleTag::INIT.'</script>')
        ->and(GoogleTag::INIT)->not->toContain('G-AAAA1111')->not->toContain('AW-123456789')
        // all four signals start denied, before any config, and the tags wait for an update
        ->and(GoogleTag::INIT)->toContain("gtag('consent','default',{ad_storage:'denied',ad_user_data:'denied',ad_personalization:'denied',analytics_storage:c.a&&!g?'granted':'denied',wait_for_update:500})")
        ->and(strpos(GoogleTag::INIT, "gtag('consent','default'"))->toBeLessThan(strpos(GoogleTag::INIT, "gtag('config',c.ga4,o)"))
        // Global Privacy Control or Do Not Track: nothing loads, nothing is configured, no grant passes,
        // read again at each update (the behaviour itself runs in tests/js/sf-gtag-init.test.mjs)
        ->and(GoogleTag::INIT)->toContain("function p(){return n.globalPrivacyControl===true||n.doNotTrack==='1'||w.doNotTrack==='1'}")->toContain('g=p()')
        ->toContain('function load(){if(l||g)return')->toContain('if(a||g||!c.ads)return')->toContain("if(c.ga4&&!g){gtag('config',c.ga4,o)")
        ->toContain("if(u&&(g=g||p()))for(var k in u)if(u[k]==='granted')return;")
        // Ads (basic mode) is configured only once a consent update grants ad_storage
        ->and(GoogleTag::INIT)->toContain("if(u&&u.ad_storage==='granted')ads()")
        // both tools keep their cookies on the website's own host, never on a parent domain other
        // websites of the platform share
        ->and(GoogleTag::INIT)->toContain('o={cookie_domain:w.location.hostname}')
        ->toContain("gtag('config',c.ga4,o)")->toContain("gtag('config',c.ads,o)")
        ->and(substr_count(GoogleTag::INIT, "gtag('config',"))->toBe(2);
});

it('loads gtag.js with the page only for the «now» strategy, and names Ads alone when Analytics is off', function (): void {
    gtOn(1, 'ga4', 'G-AAAA1111', 'now');
    gtOn(2, 'gads', 'AW-123456789');

    expect(gtConfig((string) gtGet($this, 'http://a.test/')->getContent()))->toBe(['ga4' => 'G-AAAA1111', 'a' => false, 'now' => true])
        ->and(gtConfig((string) gtGet($this, 'http://b.test/')->getContent()))->toBe(['ads' => 'AW-123456789', 'a' => false, 'now' => false]);
});

it('grants analytics storage by default only where the website chose «Tắt hỏi», never the ad signals', function (string $mode, bool $granted): void {
    gtOn(1, 'ga4', 'G-AAAA1111');
    gtConsent(1, $mode);

    expect(gtConfig((string) gtGet($this, 'http://a.test/')->getContent())['a'])->toBe($granted)
        ->and(GoogleTag::INIT)->toContain("ad_storage:'denied',ad_user_data:'denied',ad_personalization:'denied'");
})->with([
    'Tắt hỏi' => ['off', true],
    'Consent Mode v2' => ['mode', false],
    'Chặt' => ['strict', false],
]);

it('prints nothing for a request carrying a session, signed in or not', function (?string $role): void {
    gtOn(1, 'ga4', 'G-AAAA1111');
    if ($role !== null) {
        $this->actingAs(blockLibraryUser(1, $role));
    }

    $response = gtGet($this->withCookie((string) config('session.cookie'), 'member'), 'http://a.test/')->assertOk();

    expect((string) $response->getContent())->not->toContain('data-sf-gtag')->not->toContain('G-AAAA1111')
        ->and(gtCsp($response))->toBe(StorefrontCsp::header())
        ->and($response->headers->has(PageCsp::REPORT_ONLY_HEADER))->toBeFalse();
})->with(['a signed-in owner' => ['owner'], 'a session cookie with no one signed in (a sent form)' => [null]]);

it('prints nothing on the 404, the maintenance page or the platform console', function (): void {
    gtOn(1, 'ga4', 'G-AAAA1111');

    $missing = gtGet($this, 'http://a.test/khong-co-trang-nay')->assertNotFound();
    expect((string) $missing->getContent())->not->toContain('G-AAAA1111')
        ->and(gtCsp($missing))->toBe(StorefrontCsp::header());

    $platform = gtGet($this, 'http://'.config('tenancy.platform_host').'/');
    expect((string) $platform->getContent())->not->toContain('G-AAAA1111');

    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->create(['group_name' => 'storefront', 'key' => 'maintenance', 'value' => ['on' => true, 'messages' => ['vi' => 'Đang nâng cấp.'], 'reopens_at' => null]]));
    $maintenance = gtGet($this, 'http://a.test/')->assertStatus(503);
    expect((string) $maintenance->getContent())->not->toContain('G-AAAA1111')
        ->and(gtCsp($maintenance))->toBe(StorefrontCsp::header());
});

it('prints nothing in a preview, nor for a request with no website host', function (): void {
    gtOn(1, 'ga4', 'G-AAAA1111');
    $take = function (Closure $shape): string {
        $request = Request::create('http://a.test/');
        $shape($request);
        app()->instance('request', $request);
        app()->forgetScopedInstances();

        return app(Tenancy::class)->enter(1, fn () => app(GoogleTag::class)->take('head'));
    };
    $host = fn (Request $r) => $r->attributes->set(ResolvedHost::class, new ResolvedHost(1, true, false, 'a.test'));

    expect($take($host))->toContain('G-AAAA1111')
        ->and($take(function (Request $r) use ($host): void {
            $host($r);
            PreviewMode::enable($r);
        }))->toBe('')
        ->and($take(fn (Request $r) => null))->toBe('');
});

it('adds the tags’ hosts and the init hash only where a tag was printed, with the exact list Report-Only', function (): void {
    gtOn(1, 'ga4', 'G-AAAA1111');
    gtOn(1, 'gads', 'AW-123456789');

    $response = gtGet($this, 'http://a.test/')->assertOk();
    $enforced = gtCsp($response);
    $report = (string) $response->headers->get(PageCsp::REPORT_ONLY_HEADER);

    // enforced: the scripts exactly (the boot hash, the init hash, the tools' loaders: the Ads hosts too,
    // as the page's consent banner can grant Ads), the rest open to https
    expect($enforced)->toBe(StorefrontCsp::header([
        'script-src' => [GoogleTag::initHash(), 'https://www.googletagmanager.com', 'https://www.googleadservices.com', 'https://www.google.com'],
        'img-src' => ['https:'], 'connect-src' => ['https:'], 'frame-src' => ['https:'],
    ]))
        ->toContain(StorefrontChrome::textSizeBootHash())
        ->not->toContain("'unsafe-inline' https:")->not->toContain('unsafe-eval')->not->toContain('strict-dynamic')->not->toContain('nonce-');

    // Report-Only: every host Google's guide names, regional Google domains one by one, reported to /_csp-report
    expect($report)->toStartWith("default-src 'self'")
        ->toContain("script-src 'self' ".StorefrontChrome::textSizeBootHash().' '.StorefrontChrome::consentBarBootHash().' https://challenges.cloudflare.com https://static.cloudflareinsights.com '.StorefrontChrome::lateHeaderBootHash().' '.GoogleTag::initHash().' https://www.googletagmanager.com https://www.googleadservices.com https://www.google.com;')
        ->toContain("connect-src 'self' https://cloudflareinsights.com https://www.googletagmanager.com https://*.google-analytics.com https://*.g.doubleclick.net https://*.google.com https://*.google.com.vn https://pagead2.googlesyndication.com https://www.googleadservices.com https://googleads.g.doubleclick.net https://www.google.com https://www.google.com.vn https://ad.doubleclick.net;")
        ->toContain('https://googleads.g.doubleclick.net')
        ->toEndWith('; report-uri '.PageCsp::REPORT_PATH)
        ->not->toContain('https:;')->not->toContain('https: ')->not->toContain('strict-dynamic');

    // the hash is the printed script's, and pinned: a change to the script must be a deliberate one here
    expect(GoogleTag::initHash())->toBe("'sha256-".base64_encode(hash('sha256', GoogleTag::INIT, true))."'")
        ->toBe("'sha256-ZML0QmB08s3Mwb4GELnhp32RulMvoQKko5gWrdv1Dz0='");

    // the other website keeps the strict policy, byte for byte
    $other = gtGet($this, 'http://b.test/')->assertOk();
    expect(gtCsp($other))->toBe(StorefrontCsp::header())
        ->and($other->headers->has(PageCsp::REPORT_ONLY_HEADER))->toBeFalse();
});

it('allows no Ads script host in the enforced policy of a website with Ads alone that never asks for consent, and names them Report-Only', function (): void {
    gtOn(1, 'gads', 'AW-123456789');
    // «Tắt hỏi»: no banner on the page, so nothing can grant Ads
    gtConsent(1, 'off');

    $response = gtGet($this, 'http://a.test/')->assertOk();

    expect(gtCsp($response))->toBe(StorefrontCsp::header(['script-src' => [GoogleTag::initHash()], 'img-src' => ['https:'], 'connect-src' => ['https:'], 'frame-src' => ['https:']]))
        ->and((string) $response->headers->get(PageCsp::REPORT_ONLY_HEADER))->toContain(GoogleTag::initHash().' https://www.googletagmanager.com https://www.googleadservices.com https://www.google.com;');
});

it('ends the Report-Only round when the switch says so: the exact list enforced, no Report-Only, a new ETag', function (): void {
    gtOn(1, 'ga4', 'G-AAAA1111');
    gtOn(1, 'gads', 'AW-123456789');
    // a website that never asks: the held Ads hosts stay out of the exact list too
    gtConsent(1, 'off');

    $round = gtGet($this, 'http://a.test/')->assertOk();
    config(['storefront.tracking_csp.enforce_exact' => true]);
    $exact = gtGet($this, 'http://a.test/')->assertOk();

    expect($round->headers->has(PageCsp::REPORT_ONLY_HEADER))->toBeTrue()
        ->and(gtCsp($round))->toContain(' https:;')
        ->and($exact->headers->has(PageCsp::REPORT_ONLY_HEADER))->toBeFalse()
        // Analytics' hosts exactly, per directive; nothing open to any https host; the held Ads hosts nowhere
        ->and(gtCsp($exact))->toBe(StorefrontCsp::header([
            'script-src' => [GoogleTag::initHash(), 'https://www.googletagmanager.com'],
            ...array_diff_key(TrackingProviders::cspSources('ga4'), ['script-src' => true]),
        ]))
        ->toContain("img-src 'self' ")->toContain('https://*.google-analytics.com')
        ->not->toContain('https:;')->not->toContain('https: ')->not->toContain('googleadservices')
        ->and($exact->getContent())->toBe($round->getContent())
        ->and($exact->headers->get('ETag'))->not->toBe($round->headers->get('ETag'));

    // the round's ETag no longer earns a 304 that would keep its policies
    app()->forgetScopedInstances();
    $this->get('http://a.test/', ['If-None-Match' => (string) $round->headers->get('ETag')])->assertOk();

    config(['storefront.tracking_csp.enforce_exact' => false]);
    expect(gtGet($this, 'http://a.test/')->headers->get('ETag'))->toBe($round->headers->get('ETag'));
});

it('keeps printing the tags after «Khôi phục mặc định» on the integrations page, with the choices back to their defaults', function (): void {
    gtOn(1, 'ga4', 'G-AAAA1111');
    gtConsent(1, 'off');
    $admin = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($admin, 'site-admin', ['settings.manage']));
    $this->actingAs($admin);

    $undo = app(Tenancy::class)->enter(1, fn () => app(ResetSettingsSection::class)->reset('verification'));
    $tracking = fn () => app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->where('group_name', 'tracking')->where('key', 'config')->first()?->value);
    expect($tracking())->toEqual(['consent_mode' => 'mode', 'server_side' => false, 'consent_off_at' => null]);

    app('auth')->forgetGuards();
    expect(gtConfig((string) gtGet($this, 'http://a.test/')->assertOk()->getContent()))->toBe(['ga4' => 'G-AAAA1111', 'a' => false, 'now' => false]);

    // «Hoàn tác» brings the website's own choice back
    $this->actingAs($admin);
    app(Tenancy::class)->enter(1, fn () => app(ResetSettingsSection::class)->undo($undo));
    expect($tracking()['consent_mode'])->toBe('off');
});

it('keeps the embed code’s loosened policy as it is, with no hash and no Report-Only, when both print', function (): void {
    gtOn(1, 'ga4', 'G-AAAA1111');
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->create(['group_name' => 'storefront', 'key' => 'embed_code', 'value' => [
        'on' => true, 'code' => ['head' => '', 'body_top' => '', 'body_end' => '', 'foot' => '<script>window.gtEmbed = 1;</script>'], 'acknowledged_at' => '2026-11-22T03:00:00Z', 'acknowledged_by' => null,
    ]]));

    $response = gtGet($this, 'http://a.test/')->assertOk();

    expect(gtConfig((string) $response->getContent()))->not->toBeNull()
        ->and(gtCsp($response))->toBe(StorefrontCsp::withEmbedCode())
        ->and(gtCsp($response))->not->toContain(GoogleTag::initHash())
        ->and($response->headers->has(PageCsp::REPORT_ONLY_HEADER))->toBeFalse();
});

it('keeps the strict policy, and no Report-Only, on an error answered after a tag was printed', function (int $status): void {
    $tag = app(GoogleTag::class);
    (function (): void {
        $this->printed = true;
        $this->tools = ['ga4'];
    })->call($tag);

    $answer = app(AddSecurityHeaders::class)->handle(Request::create('http://a.test/'), fn () => new Response('x', $status));

    $widened = StorefrontCsp::header(['script-src' => [GoogleTag::initHash(), 'https://www.googletagmanager.com'], 'img-src' => ['https:'], 'connect-src' => ['https:'], 'frame-src' => ['https:']]);
    expect((string) $answer->headers->get('Content-Security-Policy'))->toBe($status === 200 ? $widened : StorefrontCsp::header())
        ->and($answer->headers->has(PageCsp::REPORT_ONLY_HEADER))->toBe($status === 200);
})->with([200, 404, 500, 503]);

it('asks the browser to revalidate a page with tags, and answers its 304 with the same policies', function (): void {
    gtOn(1, 'ga4', 'G-AAAA1111');

    $page = gtGet($this, 'http://a.test/')->assertOk();
    expect((string) $page->headers->get('Cache-Control'))->toContain('public')->toContain('must-revalidate')->not->toContain('stale-while-revalidate');

    app()->forgetScopedInstances();
    $same = $this->get('http://a.test/', ['If-None-Match' => (string) $page->headers->get('ETag')])->assertStatus(304);
    expect(gtCsp($same))->toBe(gtCsp($page))
        ->and($same->headers->get(PageCsp::REPORT_ONLY_HEADER))->toBe($page->headers->get(PageCsp::REPORT_ONLY_HEADER));
});

it('changes the page’s ETag when only its policy changes', function (): void {
    $before = gtGet($this, 'http://a.test/')->assertOk();

    config(['media.cloudflare.base' => 'https://anh.example.net']);
    $after = gtGet($this, 'http://a.test/')->assertOk();

    expect($after->getContent())->toBe($before->getContent())
        ->and(gtCsp($after))->not->toBe(gtCsp($before))
        ->and($after->headers->get('ETag'))->not->toBe($before->headers->get('ETag'));

    // and the old tag no longer gets a 304 that would keep the old policy
    app()->forgetScopedInstances();
    $this->get('http://a.test/', ['If-None-Match' => (string) $before->headers->get('ETag')])->assertOk();
});

it('never shows one website’s ids on another’s page, and keeps nothing between requests', function (): void {
    gtOn(1, 'ga4', 'G-AAAA1111');
    gtOn(1, 'gads', 'AW-111111111');
    gtOn(2, 'ga4', 'G-BBBB2222');

    $a = (string) gtGet($this, 'http://a.test/')->getContent();
    $b = (string) gtGet($this, 'http://b.test/')->getContent();
    $a2 = gtGet($this, 'http://a.test/');

    expect(gtConfig($a))->toBe(['ga4' => 'G-AAAA1111', 'ads' => 'AW-111111111', 'a' => false, 'now' => false])
        ->and(gtConfig($b))->toBe(['ga4' => 'G-BBBB2222', 'a' => false, 'now' => false])
        ->and($b)->not->toContain('G-AAAA1111')->not->toContain('AW-111111111')
        ->and(gtConfig((string) $a2->getContent()))->toBe(gtConfig($a))
        // site B printed no Ads, so its policy names no Ads host
        ->and((string) gtGet($this, 'http://b.test/')->headers->get(PageCsp::REPORT_ONLY_HEADER))->not->toContain('googleadservices');

    // the scoped state is the request's own: a fresh one has printed nothing
    app()->forgetScopedInstances();
    expect(app(GoogleTag::class)->printed())->toBeFalse()
        ->and(app(GoogleTag::class)->sources())->toBe([]);
});

it('prints only a well-formed id, even from a hand-edited row', function (): void {
    gtOn(1, 'ga4', 'G-AAAA1111');
    app(Tenancy::class)->enter(1, fn () => SiteIntegration::query()->where('provider', 'ga4')->update(['public_id' => 'G-AB"><img src=x>']));

    $response = gtGet($this, 'http://a.test/')->assertOk();

    expect((string) $response->getContent())->not->toContain('data-sf-gtag')->not->toContain('<img src=x>')
        ->and(gtCsp($response))->toBe(StorefrontCsp::header());
});

it('purges the website’s pages from the edge when a tool is saved', function (): void {
    edgeCacheRecorder();
    countEdgeLine();
    Bus::fake([PurgeEdgeLine::class]);
    $admin = blockLibraryUser(1, 'owner');

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        $this->actingAs($admin);
        app(SiteIntegrations::class)->save('ga4', true, 'G-AAAA1111');
    });

    expect(edgeLineSites())->toBe([1])->and(edgeLineAnnounced())->toBe(1);
});

it('skips the read of tools for a website whose tracking setting was never saved', function (): void {
    // a tool row without the setting the «Tích hợp» screen writes with it (no such writer today)
    app(Tenancy::class)->enter(1, fn () => SiteIntegration::query()->create(['provider' => 'ga4', 'enabled' => true, 'public_id' => 'G-AAAA1111', 'load_strategy' => 'idle']));
    gtGet($this, 'http://a.test/')->assertOk();

    DB::flushQueryLog();
    DB::enableQueryLog();
    $response = gtGet($this, 'http://a.test/')->assertOk();
    $reads = array_filter(DB::getQueryLog(), fn (array $q): bool => str_contains($q['query'], 'site_integrations'));
    DB::disableQueryLog();

    expect($reads)->toBe([])
        ->and((string) $response->getContent())->not->toContain('data-sf-gtag');

    gtConsent(1, 'mode');
    gtGet($this, 'http://a.test/')->assertOk()->assertSee('data-sf-gtag', false);
});

it('reads the website’s Google tools once per page, never for a session, within the home budget plus one', function (): void {
    gtOn(1, 'ga4', 'G-AAAA1111');
    gtOn(1, 'gads', 'AW-123456789');
    gtConsent(1, 'off');
    // the page once first, so what a first visit fills (shared caches) is not counted
    gtGet($this, 'http://a.test/')->assertOk();

    /** @return array{0: int, 1: int} all queries, and those reading site_integrations */
    $count = function (Closure $request): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $request();
            $log = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        return [count($log), count(array_filter($log, fn (array $q): bool => str_contains($q['query'], 'site_integrations')))];
    };

    [$on, $onReads] = $count(fn () => gtGet($this, 'http://a.test/')->assertOk()->assertSee('data-sf-gtag', false));
    // a website that never switched a tool on reads nothing for tags (before the session cookie below sticks)
    gtGet($this, 'http://b.test/')->assertOk();
    [, $neverReads] = $count(fn () => gtGet($this, 'http://b.test/')->assertOk()->assertDontSee('data-sf-gtag', false));
    [, $sessionReads] = $count(fn () => gtGet($this->withCookie((string) config('session.cookie'), 'member'), 'http://a.test/')->assertOk()->assertDontSee('data-sf-gtag', false));

    // one read of the tools; the consent mode rides the one settings read; the home's budget (11) plus that read
    expect($onReads)->toBe(1)
        ->and($sessionReads)->toBe(0)
        ->and($neverReads)->toBe(0)
        ->and($on)->toBeLessThanOrEqual(12);
});
