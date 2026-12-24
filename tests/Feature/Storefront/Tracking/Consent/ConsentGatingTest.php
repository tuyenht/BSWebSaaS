<?php

use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Shared\Support\PreviewMode;
use App\Modules\Storefront\Support\PageCsp;
use App\Modules\Storefront\Tracking\Consent\ConsentBanner;
use App\Modules\Storefront\Tracking\Consent\ConsentNotices;
use App\Modules\Storefront\Tracking\GoogleTag;
use App\Modules\Storefront\Tracking\SiteIntegration;
use App\Modules\Storefront\Tracking\TrackingProviders;
use App\Modules\Tenancy\Context\ResolvedHost;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Chrome\StorefrontChrome;
use App\Modules\Theme\Chrome\StorefrontCsp;
use App\Modules\Theme\Theming\StorefrontSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;

/*
 * The consent banner on a website's public pages (ConsentBanner, theme::partials.consent and
 * consent-links, resources/js/sf-consent.js): printed only where the website asks for consent for a
 * tool it switched on, the same bytes for every visitor (the browser decides, as the edge keeps one
 * copy), and the Ads tag held until the visitor allows it. A visitor with a session gets no bar and no
 * tags, but the dialog and the footer link, so they can withdraw. What the browser does with a choice (no
 * choice, accept, refusal, GPC) runs in tests/js/sf-consent.test.mjs with the Google tag's own init
 * script.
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

/** Switches $provider on for $siteId, with the tracking setting the «Tích hợp» screen saves with it. */
function cgOn(int $siteId, string $provider, string $id, string $mode = 'mode'): void
{
    app(Tenancy::class)->enter($siteId, function () use ($provider, $id, $mode): void {
        SiteIntegration::query()->updateOrCreate(
            ['provider' => $provider],
            ['enabled' => true, 'public_id' => $id, 'load_strategy' => TrackingProviders::recommendedStrategy($provider)],
        );
        SiteSetting::query()->updateOrCreate(
            ['group_name' => 'tracking', 'key' => 'config'],
            ['value' => ['consent_mode' => $mode, 'server_side' => false, 'consent_off_at' => $mode === 'off' ? '2026-12-09T03:00:00Z' : null]],
        );
    });
}

/** Each request starts afresh, as Octane starts each one. */
function cgGet(object $test, string $url, array $headers = []): TestResponse
{
    app()->forgetScopedInstances();

    return $test->get($url, $headers);
}

it('prints the bar, the dialog and the footer link where the website asks for consent for a tool it uses', function (string $mode): void {
    cgOn(1, 'ga4', 'G-AAAA1111', $mode);
    cgOn(1, 'gads', 'AW-123456789', $mode);

    $html = (string) cgGet($this, 'http://a.test/')->assertOk()->getContent();
    // the words and the tools in use make the notice
    $version = ConsentNotices::defaultVersion('vi', ['analytics' => ['Google Analytics 4'], 'ads' => ['Google Ads']]);

    expect(substr_count($html, 'data-sf-consent='))->toBe(1)
        ->and(substr_count($html, 'data-sf-consent-bar hidden>'))->toBe(1)
        ->and(substr_count($html, 'data-sf-consent-failed hidden>'))->toBe(2)
        // the dialog's line stands with the title and the switches, in the part that scrolls
        ->and($html)->toMatch('/data-sf-consent-scroll>.*sf-cookie-dlg__title.*sf-cookie-dlg__body">\s*<div class="sf-cookie__alert" role="alert">.*sf-cookie-dlg__intro/s')
        // the bar's line stands with its words, in the part that scrolls when large text leaves little room
        ->and($html)->toMatch('/<div class="sf-cookie__text">\s*<p class="sf-cookie__title">[^\n]*\n\s*<p class="sf-cookie__body">[^\n]*\n\s*<div class="sf-cookie__alert" role="alert">[^\n]*\n\s*<\/div>\s*<div class="sf-cookie__actions">/')
        // both sentences of a failure, and the notice for one that comes after the dialog was closed
        ->toContain('data-mixed="Chưa lưu được. Nhóm bạn vừa tắt đã tắt; nhóm vừa bật thì chưa. Bấm lưu lại để thử lần nữa."')
        ->toContain('data-sf-consent-lost hidden>')->toContain('aria-label="Đóng thông báo"')
        ->toContain('data-mixed="Chưa lưu được lựa chọn cookie. Nhóm bạn vừa tắt đã tắt; nhóm vừa bật thì chưa. Mở «Cài đặt cookie» cuối trang để thử lại."')
        ->and($html)->toContain('data-sf-consent="'.e(json_encode(['l' => 'vi', 'v' => $version, 'p' => '/_consent', 'g' => ['analytics', 'ads'], 's' => 1], JSON_UNESCAPED_SLASHES)).'">')
        // the board's words, the three buttons, the dialog and its groups with the tools in use
        ->toContain('Website dùng cookie')->toContain('>Từ chối</button>')->toContain('>Tùy chọn</button>')->toContain('>Đồng ý</button>')->toContain('>Đồng ý tất cả</button>')
        ->toContain('<dialog class="sf-cookie-dlg"')->toContain('Cài đặt cookie')
        ->toContain('Đang dùng: Google Analytics 4')->toContain('Đang dùng: Google Ads')
        ->toContain('aria-label="Đóng, không đổi lựa chọn"')
        // what the island shows later: the waiting button's words, the line for a choice not saved (bar and
        // dialog) and the one for a browser that keeps no cookie
        ->toContain('<template data-sf-consent-busy>')->toContain('<span>Đang lưu…</span>')
        ->toContain('Chưa lưu được lựa chọn, chưa có gì thay đổi. Kiểm tra kết nối mạng rồi bấm lại.')
        ->toContain('Đã áp dụng cho trang này. Trình duyệt đang chặn cookie nên lần sau website sẽ hỏi lại.')
        // the footer's link that opens the dialog again
        ->toContain('data-sf-consent-open');

    // the buttons in Tab order, with their kinds: a text link, an outlined button, the filled one
    preg_match_all('~<button type="button" class="(sf-cookie__btn[^"]*)" data-sf-consent-do="([a-z]+)"[^>]*>([^<]+)</button>~', $html, $buttons, PREG_SET_ORDER);
    expect(array_map(fn (array $b): array => array_slice($b, 1), $buttons))->toBe([
        ['sf-cookie__btn sf-cookie__btn--link', 'options', 'Tùy chọn'],
        ['sf-cookie__btn sf-cookie__btn--line', 'reject', 'Từ chối'],
        ['sf-cookie__btn', 'accept', 'Đồng ý'],
        ['sf-cookie__btn sf-cookie__btn--link', 'reject', 'Từ chối'],
        ['sf-cookie__btn sf-cookie__btn--line', 'save', 'Lưu lựa chọn'],
        ['sf-cookie__btn', 'accept', 'Đồng ý tất cả'],
    ])
        // the line that says what was saved carries its three wordings
        ->and($html)->toContain('<span data-all="Đã lưu: cho phép mọi loại cookie." data-choice="Đã lưu lựa chọn: :groups.">Đã lưu: chỉ dùng cookie cần thiết.</span>');

    // nothing pre-checked: only «Cần thiết» is on, and it cannot be switched
    preg_match_all('~role="switch" aria-checked="(true|false)"[^>]*>~', $html, $switches);
    expect($switches[1])->toBe(['true', 'false', 'false'])
        ->and($switches[0][0])->toContain(' disabled');

    // the dialog comes after the content; the bar before it, right after the skip link (the next stop for Tab)
    expect(strpos($html, 'data-sf-consent='))->toBeGreaterThan(strpos($html, 'Trang chủ Ánh Kim Hà'))
        ->and(strpos($html, 'data-sf-consent-bar'))->toBeLessThan(strpos($html, '<main'));
})->with(['mode', 'strict']);

it('prints the bar hidden right after the skip link, then the fixed script that shows it early, allowed by its CSP hash', function (): void {
    cgOn(1, 'gads', 'AW-123456789');

    $response = cgGet($this, 'http://a.test/')->assertOk();
    $html = (string) $response->getContent();
    $version = ConsentNotices::defaultVersion('vi', ['ads' => ['Google Ads']]);
    // the page's notice and the platform-subdomain mark ride attributes, so the script's bytes never change
    $boot = '<script data-sf-consent-boot="vi:'.$version.'" data-s>'.StorefrontChrome::CONSENT_BAR_BOOT.'</script>';

    expect($html)->toMatch('#<a class="sf-skip" href="\#noi-dung"[^>]*>[^<]*</a>\n<div class="sf-cookie" role="region" aria-label="Thông báo cookie" data-sf-consent-bar hidden>\n.*?</div>\n</div>\n'.preg_quote($boot, '#').'\n#s')
        ->and(substr_count($html, 'data-sf-consent-bar'))->toBe(1)
        ->and(substr_count($html, 'data-sf-consent-boot='))->toBe(1)
        // the rest of the banner still follows the footer
        ->and(strpos($html, '<div class="sf-cookie-room" hidden></div>'))->toBeGreaterThan(strpos($html, '</footer>'))
        ->and(strpos($html, '<dialog class="sf-cookie-dlg"'))->toBeGreaterThan(strpos($html, '</footer>'));

    // its hash is the sha256 of the constant, and the policy lists it
    $hash = "'sha256-".base64_encode(hash('sha256', StorefrontChrome::CONSENT_BAR_BOOT, true))."'";
    $csp = (string) $response->headers->get('Content-Security-Policy');
    expect(StorefrontChrome::consentBarBootHash())->toBe($hash)
        ->and($csp)->toContain("script-src 'self' ".StorefrontChrome::textSizeBootHash().' '.$hash.' ')
        ->and($csp)->not->toMatch("/script-src[^;]*'unsafe-inline'/");

    // every inline script on the page runs under the policy: an edit to a script that forgets its hash fails here
    preg_match_all('/<script(?![^>]*\ssrc=)(?![^>]*\stype="application\/ld\+json")[^>]*>(.*?)<\/script>/s', $html, $inline);
    expect($inline[1])->toContain(StorefrontChrome::CONSENT_BAR_BOOT);
    foreach ($inline[1] as $code) {
        expect($csp)->toContain("'sha256-".base64_encode(hash('sha256', $code, true))."'");
    }
});

it('marks a platform subdomain on the bar’s script, never a customer’s own domain', function (): void {
    cgOn(1, 'ga4', 'G-AAAA1111');
    $bar = function (string $host, bool $platform): string {
        $request = Request::create("https://{$host}/");
        $request->attributes->set(ResolvedHost::class, new ResolvedHost(1, $platform, true, $host));
        app()->instance('request', $request);
        app()->forgetScopedInstances();

        return app(Tenancy::class)->enter(1, fn () => view('theme::partials.consent-bar', ['lang' => 'vi'])->render());
    };
    $version = ConsentNotices::defaultVersion('vi', ['analytics' => ['Google Analytics 4']]);

    expect($bar('av1.baoson.net', true))->toContain('<script data-sf-consent-boot="vi:'.$version.'" data-s>'.StorefrontChrome::CONSENT_BAR_BOOT.'</script>')
        ->and($bar('www.x.vn', false))->toContain('<script data-sf-consent-boot="vi:'.$version.'">'.StorefrontChrome::CONSENT_BAR_BOOT.'</script>');
});

it('has every storefront layout print the bar right after its skip link, through the one shared partial', function (): void {
    $views = [...glob(base_path('themes/*/layouts/*.blade.php')), ...glob(base_path('themes/*/partials/*.blade.php'))];
    $skips = 0;
    foreach ($views as $view) {
        $lines = file($view, FILE_IGNORE_NEW_LINES);
        foreach ($lines as $i => $line) {
            if (str_contains($line, 'class="sf-skip"')) {
                $skips++;
                expect($lines[$i + 1] ?? null)->toBe("@include('theme::partials.consent-bar')", $view);
            }
        }
        // the bar's markup lives in that partial alone
        if (! str_ends_with($view, 'consent-bar.blade.php')) {
            expect(file_get_contents($view))->not->toContain('data-sf-consent-bar', $view);
        }
    }
    expect($skips)->toBe(10);
});

it('names only the groups the website’s tools need, with no Advertising line or GPC note for Analytics alone', function (): void {
    cgOn(1, 'clarity', 'abcdef1234');

    $html = (string) cgGet($this, 'http://a.test/')->assertOk()->getContent();

    expect($html)->toContain('Đang dùng: Microsoft Clarity')->toContain('&quot;g&quot;:[&quot;analytics&quot;]')
        ->not->toContain('data-sf-consent-group="ads"')->not->toContain('data-sf-consent-gpc')
        ->not->toContain('data-sf-consent-group="functional"');
});

it('prints nothing of it, and keeps the page as it was, where nothing needs consent', function (Closure $setup): void {
    $before = (string) cgGet($this, 'http://a.test/')->assertOk()->getContent();
    $setup();
    $response = cgGet($this, 'http://a.test/')->assertOk();
    $html = (string) $response->getContent();

    expect($html)->not->toContain('sf-cookie')->not->toContain('data-sf-consent')->not->toContain('sf-consent-')
        // the Google tag of «Tắt hỏi» aside, byte for byte
        ->and(preg_replace('~<script data-sf-gtag=.*?</script>\s*~s', '', $html))->toBe(preg_replace('~<script data-sf-gtag=.*?</script>\s*~s', '', $before));
})->with([
    'no tool switched on' => [fn () => null],
    'the website chose «Tắt hỏi»' => [fn () => cgOn(1, 'ga4', 'G-AAAA1111', 'off')],
    'a switched-on row with a malformed id' => [fn () => cgOn(1, 'ga4', 'not-an-id')],
    'a leftover row of the retired Messenger chat' => [fn () => app(Tenancy::class)->enter(1, fn () => SiteIntegration::query()->updateOrCreate(
        ['provider' => 'messenger'],
        ['enabled' => true, 'public_id' => '100063789074118', 'load_strategy' => 'facade'],
    ))],
]);

it('asks nothing for a live chat alone, whose own sentence comes at its button', function (): void {
    cgOn(1, 'tawk', str_repeat('a', 24).'/default');

    expect((string) cgGet($this, 'http://a.test/')->assertOk()->getContent())->toContain('data-sf-chat=')
        ->not->toContain('sf-cookie')->not->toContain('data-sf-consent')->not->toContain('sf-consent-');
});

it('gives a visitor with a session the dialog and the footer link, never the bar or the tags, and keeps that page private', function (): void {
    cgOn(1, 'ga4', 'G-AAAA1111');

    // the shared copy every visitor without a session gets carries the bar and the link alike
    $public = cgGet($this, 'http://a.test/')->assertOk();
    expect((string) $public->getContent())->toContain('data-sf-consent-bar')->toContain('data-sf-consent-open')
        ->and((string) $public->headers->get('Cache-Control'))->toContain('public');

    $session = cgGet($this->withCookie((string) config('session.cookie'), 'member'), 'http://a.test/')->assertOk();
    $html = (string) $session->getContent();
    expect($html)->toContain('<dialog class="sf-cookie-dlg"')->toContain('data-sf-consent="')->toContain('data-sf-consent-open')
        ->not->toContain('data-sf-consent-bar')->not->toContain('data-sf-consent-boot')->not->toContain('data-sf-gtag')
        // the notice of a save that failed names that link: the end of the page can make room for it here too
        ->toContain('data-sf-consent-lost hidden>')->toContain('<div class="sf-cookie-room" hidden></div>')
        // its own copy: the edge never keeps it, so no visitor gets a page without the bar from it
        ->and((string) $session->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');
});

it('prints nothing in a preview or for a request with no website host, and no bar for a session cookie', function (): void {
    cgOn(1, 'ga4', 'G-AAAA1111');

    $banner = function (Closure $shape): ?array {
        $request = Request::create('http://a.test/');
        $shape($request);
        app()->instance('request', $request);
        app()->forgetScopedInstances();

        return app(Tenancy::class)->enter(1, fn () => app(ConsentBanner::class)->forPage('vi'));
    };
    $host = fn (Request $r) => $r->attributes->set(ResolvedHost::class, new ResolvedHost(1, true, false, 'a.test'));

    expect($banner($host)['bar'] ?? null)->toBeTrue()
        ->and($banner(function (Request $r) use ($host): void {
            $host($r);
            $r->cookies->set((string) config('session.cookie'), 'member');
        })['bar'] ?? null)->toBeFalse()
        ->and($banner(function (Request $r) use ($host): void {
            $host($r);
            PreviewMode::enable($r);
        }))->toBeNull()
        ->and($banner(fn (Request $r) => null))->toBeNull();
});

it('names a parent domain for a refusal to clear Google’s older cookies only when it is provably the website’s own', function (): void {
    cgOn(1, 'ga4', 'G-AAAA1111');
    config([
        'tenancy.base_domains' => ['baoson.net', 'web.baoson.vn'], 'tenancy.primary_base' => 'baoson.net',
        'tenancy.platform_host' => 'www.console.vn', 'media.cloudflare.base' => 'https://files.media.vn',
    ]);
    $at = now();
    DB::connection('pgsql_admin')->table('domains')->insert(array_map(fn (array $row): array => [
        'kind' => 'custom', 'is_primary' => false, 'created_at' => $at, 'updated_at' => $at, ...$row,
    ], [
        ['site_id' => 1, 'hostname' => 'x.vn', 'verified_at' => $at],
        ['site_id' => 1, 'hostname' => 'wait.vn', 'verified_at' => null],
        ['site_id' => 2, 'hostname' => 'other.vn', 'verified_at' => $at],
        ['site_id' => 1, 'hostname' => 'baoson.vn', 'verified_at' => $at],
        ['site_id' => 1, 'hostname' => 'media.vn', 'verified_at' => $at],
        ['site_id' => 1, 'hostname' => 'console.vn', 'verified_at' => $at],
    ]));

    $page = function (string $host, bool $platform = false, string $what = 'cleanup', ?string $primary = null): mixed {
        $request = Request::create("https://{$host}/");
        $request->attributes->set(ResolvedHost::class, new ResolvedHost(1, $platform, true, $primary ?? $host));
        app()->instance('request', $request);
        app()->forgetScopedInstances();

        return app(Tenancy::class)->enter(1, fn () => $what === 'cleanup'
            ? app(ConsentBanner::class)->forPage('vi')['cleanup']
            : view('theme::partials.consent', ['lang' => 'vi'])->render());
    };

    // `www.` + a verified domain of the same website: Google's `auto` wrote there before the tag kept to the host
    expect($page('www.x.vn'))->toBe(['x.vn'])
        // the primary domain is known without asking
        ->and($page('www.p.vn', primary: 'p.vn'))->toBe(['p.vn'])
        // not `www.` + it: a parent shared with other websites (a province's schools, an agency's customers)
        ->and($page('thpt-a.hanoi.edu.vn'))->toBe([])
        ->and($page('shop.x.vn'))->toBe([])
        ->and($page('x.vn'))->toBe([])
        // the name without `www.` is not this website's: nobody's, waiting to be verified, or another website's
        ->and($page('www.y.vn'))->toBe([])
        ->and($page('www.wait.vn'))->toBe([])
        ->and($page('www.other.vn'))->toBe([])
        // a name with no dot after `www.`: never a domain to name, even as the primary
        ->and($page('www.localhost', primary: 'localhost'))->toBe([])
        // a platform subdomain, however the names line up: its parent is every website's
        ->and($page('www.x.vn', true))->toBe([])
        ->and($page('www.av1.baoson.net'))->toBe([])
        // a name holding a platform base domain or service host, or one of those hosts itself
        ->and($page('www.baoson.vn'))->toBe([])
        ->and($page('www.media.vn'))->toBe([])
        ->and($page('www.console.vn'))->toBe([]);

    // an IP address after `www.` never reaches the page: such a host is refused with the request
    expect(fn () => (new Request(server: ['HTTP_HOST' => 'www.203.0.113.5']))->getHost())->toThrow(SuspiciousOperationException::class);

    // the page hands it to the island, and only where there is one
    expect($page('www.x.vn', what: 'html'))->toContain(e('"c":["x.vn"]'))
        ->and($page('av1.baoson.net', true, 'html'))->toContain('data-sf-consent="')->not->toContain(e('"c":'));

    // a platform subdomain is marked, so the island never keeps or reads the plain name there; a
    // customer's own domain is not
    expect($page('av1.baoson.net', true, 'html'))->toContain(e(',"s":1}'))
        ->and($page('www.x.vn', what: 'html'))->not->toContain(e('"s":'));
});

it('sends every visitor the same page, whatever their choice or privacy signal: the browser decides, and the server never loads Ads', function (): void {
    cgOn(1, 'ga4', 'G-AAAA1111');
    cgOn(1, 'gads', 'AW-123456789');

    $none = cgGet($this, 'http://a.test/')->assertOk();
    $version = ConsentNotices::defaultVersion('vi', ['analytics' => ['Google Analytics 4'], 'ads' => ['Google Ads']]);
    $accepted = cgGet($this->withUnencryptedCookie('__Host-bs_consent', 'v2.111.vi:'.$version), 'http://a.test/')->assertOk();
    $refused = cgGet($this->withUnencryptedCookie('__Host-bs_consent', 'v2.000.vi:'.$version), 'http://a.test/')->assertOk();
    $gpc = cgGet($this, 'http://a.test/', ['Sec-GPC' => '1'])->assertOk();

    foreach ([$accepted, $refused, $gpc] as $other) {
        expect($other->getContent())->toBe($none->getContent())
            ->and($other->headers->get('ETag'))->toBe($none->headers->get('ETag'));
    }
    // Ads rides the held init script only: no Ads script, pixel or conversion in the bytes
    expect((string) $none->getContent())->not->toContain('googleadservices')->not->toContain('googleads.g.doubleclick')
        ->toContain('>'.GoogleTag::INIT.'</script>');
});

it('allows the Ads hosts in the enforced policy exactly where the banner can grant them, and keeps Ads held', function (): void {
    cgOn(1, 'gads', 'AW-123456789');
    $status = fn (): ?string => app(Tenancy::class)->enter(1, fn () => GoogleTag::visitorStatus('gads', app(StorefrontSettings::class)));

    // asks for consent: the banner can grant Ads, so its loader may run once granted
    $asks = cgGet($this, 'http://a.test/')->assertOk();
    expect((string) $asks->getContent())->toContain('data-sf-consent-group="ads"')
        ->and((string) $asks->headers->get('Content-Security-Policy'))->toContain('https://www.googleadservices.com')
        ->and($status())->toBe('held');

    config(['storefront.tracking_csp.enforce_exact' => true]);
    $exact = cgGet($this, 'http://a.test/')->assertOk();
    $gads = TrackingProviders::cspSources('gads');
    expect((string) $exact->headers->get('Content-Security-Policy'))->toBe(StorefrontCsp::header([
        ...$gads, 'script-src' => [GoogleTag::initHash(), ...$gads['script-src']],
    ]));
    config(['storefront.tracking_csp.enforce_exact' => false]);

    // «Tắt hỏi»: no banner, nothing can grant Ads, so no Ads host is enforced (Report-Only names them)
    cgOn(1, 'gads', 'AW-123456789', 'off');
    $off = cgGet($this, 'http://a.test/')->assertOk();
    expect((string) $off->getContent())->not->toContain('data-sf-consent')
        ->and((string) $off->headers->get('Content-Security-Policy'))->not->toContain('googleadservices')
        ->and((string) $off->headers->get(PageCsp::REPORT_ONLY_HEADER))->toContain('https://www.googleadservices.com')
        ->and($status())->toBe('held');
});

it('shows the website’s newest own words over the defaults, and the language of the page', function (): void {
    cgOn(1, 'ga4', 'G-AAAA1111');
    DB::connection('pgsql_admin')->table('consent_notices')->insert([
        'site_id' => 1, 'locale' => 'vi', 'version' => '2026-12-13',
        'text' => json_encode(['title' => 'Cookie của Ánh Kim Hà', 'body' => '', 'tools' => ['analytics' => ['Google Analytics 4']]], JSON_THROW_ON_ERROR),
    ]);

    $html = (string) cgGet($this, 'http://a.test/')->assertOk()->getContent();
    expect($html)->toContain('Cookie của Ánh Kim Hà')->toContain('&quot;v&quot;:&quot;2026-12-13&quot;')
        // a blank part keeps the default
        ->toContain('Cookie cần thiết giúp website chạy.')
        ->not->toContain('Website dùng cookie');

    // a tool switched on since: the same words under a new version, so every visitor is asked again
    cgOn(1, 'gads', 'AW-123456789');
    $html = (string) cgGet($this, 'http://a.test/')->assertOk()->getContent();
    preg_match('~&quot;v&quot;:&quot;([^&]+)&quot;~', $html, $version);
    expect($html)->toContain('Cookie của Ánh Kim Hà')->toContain('Đang dùng: Google Ads')
        ->and($version[1] ?? null)->toStartWith(ConsentNotices::DEFAULT_PREFIX);

    // another website keeps the defaults (and asks nothing: no tools)
    expect((string) cgGet($this, 'http://b.test/')->getContent())->not->toContain('data-sf-consent');
});

it('links the website’s privacy page in the bar and the footer when it has one', function (): void {
    cgOn(1, 'ga4', 'G-AAAA1111');
    $html = (string) cgGet($this, 'http://a.test/')->assertOk()->getContent();
    // none yet: the sentence and the footer show no link
    expect($html)->not->toContain('Chính sách bảo vệ dữ liệu cá nhân')->not->toContain('Chính sách dữ liệu cá nhân');

    app(Tenancy::class)->enter(1, function (): void {
        $entry = Entry::query()->create(['type' => 'page', 'status' => 'published', 'published_at' => now()]);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Chính sách', 'slug' => 'chinh-sach-bao-mat', 'status' => 'published', 'body' => ['blocks' => []]]);
        SiteRoute::query()->create(['locale' => 'vi', 'path' => '/chinh-sach-bao-mat', 'entry_id' => $entry->id]);
    });
    $html = (string) cgGet($this, 'http://a.test/')->assertOk()->getContent();

    // the bar's short name right after its sentence, the footer's full one
    expect($html)->toContain('«Cài đặt cookie» cuối trang. <a href="/chinh-sach-bao-mat">Chính sách dữ liệu cá nhân</a></p>')
        ->and(substr_count($html, 'chinh-sach-bao-mat">Chính sách bảo vệ dữ liệu cá nhân</a>'))->toBe(1);

    // a notice published with words around the link keeps them
    DB::connection('pgsql_admin')->table('consent_notices')->insert([
        'site_id' => 1, 'locale' => 'vi', 'version' => '2',
        'text' => json_encode(['body' => 'Câu riêng.', 'policy_before' => 'Xem', 'policy' => 'Chính sách của chúng tôi', 'policy_after' => '.', 'tools' => ['analytics' => ['Google Analytics 4']]], JSON_THROW_ON_ERROR),
        'created_at' => now(),
    ]);
    expect((string) cgGet($this, 'http://a.test/')->assertOk()->getContent())
        ->toContain('Câu riêng. Xem <a href="/chinh-sach-bao-mat">Chính sách của chúng tôi</a>.</p>');
});

it('stands the bar, the saved line and the failed one on the phone’s bottom contact strip exactly where the page prints one', function (?string $layout, bool $docked): void {
    cgOn(1, 'ga4', 'G-AAAA1111');
    if ($layout !== null) {
        app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->create(['group_name' => 'storefront', 'key' => 'floating_contact', 'value' => [
            'enabled' => true, 'theme' => $layout, 'layout' => $layout, 'position' => 'right', 'offset_x' => 20, 'offset_y' => 24,
            'channels' => [['key' => 'phone', 'on' => true, 'value' => '0901234567'], ['key' => 'zalo', 'on' => true, 'value' => '0901234567']],
        ]]));
    }
    $html = (string) cgGet($this, 'http://a.test/')->assertOk()->getContent();

    expect(str_contains($html, '<nav class="sf-fc-bar '))->toBe($docked)
        ->and(str_contains($html, '<div class="sf-cookie sf-cookie--dock" role="region"'))->toBe($docked)
        ->and(str_contains($html, '<div class="sf-cookie-toast sf-cookie-toast--dock" role="status">'))->toBe($docked)
        ->and(str_contains($html, '<div class="sf-cookie-toast sf-cookie-toast--dock" role="alert">'))->toBe($docked)
        ->and(substr_count($html, '--dock'))->toBe($docked ? 3 : 0);
})->with(['no floating contact' => [null, false], 'round buttons' => ['vertical', false], 'round buttons and the strip' => ['combo', true], 'the strip alone' => ['horizontal', true]]);

it('reads the tools, the words and the privacy page once per page, and nothing for a website without tools', function (): void {
    cgOn(1, 'ga4', 'G-AAAA1111');
    cgOn(1, 'gads', 'AW-123456789');
    cgGet($this, 'http://a.test/')->assertOk();
    cgGet($this, 'http://b.test/')->assertOk();

    $count = function (string $url): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            cgGet($this, $url)->assertOk();
            $log = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        return [
            count($log),
            count(array_filter($log, fn (array $q): bool => str_contains($q['query'], 'consent_notices'))),
            count(array_filter($log, fn (array $q): bool => str_contains($q['query'], 'site_integrations'))),
        ];
    };

    [$with, $notices, $tools] = $count('http://a.test/');
    [$without, $noNotices, $noTools] = $count('http://b.test/');
    // the same page of a website that does not ask: its Google tags, no banner
    cgOn(1, 'gads', 'AW-123456789', 'off');
    [$tagsOnly] = $count('http://a.test/');

    // the banner adds three reads: its tools (the Google tags read theirs), its words, the privacy page
    // (none here: one query); the consent mode rides the one settings read
    expect($tools)->toBe(2)->and($notices)->toBe(1)
        ->and($with - $tagsOnly)->toBe(3)
        // a website without the setting reads nothing for it: the home budget stays as it was
        ->and($noNotices)->toBe(0)->and($noTools)->toBe(0)
        ->and($without)->toBeLessThanOrEqual(11);
});
