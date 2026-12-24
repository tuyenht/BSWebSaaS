<?php

use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Shared\Support\PreviewMode;
use App\Modules\Storefront\Support\PageCsp;
use App\Modules\Storefront\Tracking\ChatWidget;
use App\Modules\Storefront\Tracking\GoogleTag;
use App\Modules\Storefront\Tracking\SiteIntegration;
use App\Modules\Storefront\Tracking\TestEvent;
use App\Modules\Storefront\Tracking\TestEventOutcome;
use App\Modules\Storefront\Tracking\TrackingProviders;
use App\Modules\Tenancy\Context\ResolvedHost;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Chrome\StorefrontCsp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
 * The «Chat» button of a website's public pages (ChatWidget, theme::partials.chat): printed only where the
 * website switched on a live chat and outside code may run, with the provider's hosts in that page's policy
 * alone. What a press does runs in tests/js/sf-chat.test.mjs.
 */

const CW_TAWK = '64f1a2b3c4d5e6f7a8b9c0d1/1habcde';
const CW_ZALO = '3388776655';

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    enableTrackingIntegrations(1, 2);
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    seedHomepage(1, 'Trang chủ Ánh Kim Hà');
    seedHomepage(2, 'Trang chủ Ước Mơ Sứ');
});

/** Switches $provider on for $siteId, with the tracking setting the «Tích hợp» screen saves with it. */
function cwOn(int $siteId, string $provider, string $id, string $mode = 'mode', bool $enabled = true): void
{
    app(Tenancy::class)->enter($siteId, function () use ($provider, $id, $mode, $enabled): void {
        SiteIntegration::query()->updateOrCreate(['provider' => $provider], ['enabled' => $enabled, 'public_id' => $id, 'load_strategy' => TrackingProviders::recommendedStrategy($provider)]);
        SiteSetting::query()->updateOrCreate(['group_name' => 'tracking', 'key' => 'config'], ['value' => ['consent_mode' => $mode, 'server_side' => false, 'consent_off_at' => null]]);
    });
}

/** @param array<string, mixed> $extra */
function cwContact(int $siteId, string $phone, string $layout = 'vertical', bool $enabled = true, array $extra = []): void
{
    app(Tenancy::class)->enter($siteId, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'floating_contact'], ['value' => [
        'enabled' => $enabled, 'layout' => $layout, 'position' => 'right',
        'channels' => [['key' => 'zalo', 'on' => true, 'value' => '0912345678'], ['key' => 'phone', 'on' => true, 'value' => $phone]],
    ] + $extra]));
}

/** Each request starts afresh, as Octane starts each one. */
function cwGet(object $test, string $url): TestResponse
{
    app()->forgetScopedInstances();

    return $test->get($url);
}

function cwBody(TestResponse $response): string
{
    return html_entity_decode((string) $response->assertOk()->getContent(), ENT_QUOTES | ENT_HTML5);
}

/** @return array<string, mixed>|null the button's config, or null when the page has none */
function cwConfig(TestResponse $response): ?array
{
    return preg_match('/ data-sf-chat="([^"]*)"/', (string) $response->getContent(), $m) === 1
        ? json_decode(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5), true, 5, JSON_THROW_ON_ERROR)
        : null;
}

it('prints the button alone in its corner, hidden until its script runs, and asks for nothing of the provider', function (): void {
    $before = cwGet($this, 'http://a.test/');
    cwOn(1, 'tawk', CW_TAWK);
    $page = cwGet($this, 'http://a.test/');
    $html = (string) $page->assertOk()->getContent();

    expect(cwConfig($page))->toBe(['t' => 'tawk', 's' => 'https://embed.tawk.to/'.CW_TAWK])
        ->and(substr_count($html, 'class="sf-chat"'))->toBe(1)
        ->and($html)->toMatch('/<div class="sf-chat" data-sf-chat="[^"]*" hidden>/')
        ->toContain('aria-label="Mở khung chat"')->toContain('sf-chat-room--alone')
        // each panel has its own «Đóng», shown on a very low screen only (sf-chat.css)
        ->and(substr_count($html, 'class="sf-chat__x" data-sf-chat-do="close" aria-label="Đóng"'))->toBe(2)
        ->and($html)
        ->toContain('<b>Tawk.to</b> cung cấp và sẽ lưu cookie của Tawk.to trên máy bạn.')
        // the provider is named in the button's own attribute alone: no script, frame, hint or picture
        ->and(substr_count($html, 'tawk.to'))->toBe(1)
        ->and($html)->not->toContain('tel:')->not->toContain('Gọi điện thay')
        // the same page for every visitor, and none of it on a website without a chat
        ->and((string) cwGet($this, 'http://a.test/')->getContent())->toBe($html)
        ->and((string) $before->getContent())->not->toContain('sf-chat')
        ->and((string) cwGet($this, 'http://b.test/')->getContent())->not->toContain('sf-chat');
});

it('is the top button of the floating contact group, one group in every layout, with the group’s own number', function (string $layout): void {
    cwOn(1, 'zalo_oa', CW_ZALO);
    cwContact(1, '0987 654 321', $layout);
    $page = cwGet($this, 'http://a.test/');
    $html = (string) $page->assertOk()->getContent();
    $box = strpos($html, '<div class="sf-chat"');

    expect(cwConfig($page))->toBe(['t' => 'zalo_oa', 's' => 'https://sp.zalo.me/plugins/sdk.js', 'o' => CW_ZALO])
        ->and(substr_count($html, 'class="sf-chat"'))->toBe(1)
        ->and(substr_count($html, 'class="sf-fc sf-fc--'.$layout.' sf-chat__group"'))->toBe(1)
        ->and($box)->toBeGreaterThan(strpos($html, 'class="sf-fc__float'))
        ->toBeLessThan(strpos($html, $layout === 'horizontal' ? '<nav class="sf-fc-bar' : '<ul class="sf-fc__list'))
        ->and($html)->toContain('href="tel:0987654321">')->toContain('Gọi 0987 654 321')->toContain('Gọi điện thay')
        ->toContain('<b>Zalo OA</b>')->not->toContain('sf-chat-room--alone');
})->with(['vertical', 'combo', 'horizontal']);

it('keeps the call number of a group that is switched off, and leaves the call out when there is none to call', function (): void {
    cwOn(1, 'tawk', CW_TAWK);
    cwContact(1, '0987654321', enabled: false);
    expect((string) cwGet($this, 'http://a.test/')->getContent())->toContain('Gọi 0987 654 321')->toContain('sf-chat-room--alone');

    cwContact(1, 'gọi em nhé"><script>', enabled: false);
    expect((string) cwGet($this, 'http://a.test/')->getContent())->toContain('data-sf-chat-do="retry"')
        ->not->toContain('tel:')->not->toContain('gọi em nhé')->not->toContain('Gọi điện thay');
});

it('shows Tawk.to when both chats are switched on, and the other’s hosts stay out', function (): void {
    cwOn(1, 'zalo_oa', CW_ZALO);
    cwOn(1, 'tawk', CW_TAWK);
    $page = cwGet($this, 'http://a.test/');

    expect(cwConfig($page)['t'])->toBe('tawk')
        ->and((string) $page->headers->get(PageCsp::HEADER))->toContain('tawk.to')->not->toContain('zalo');
});

it('allows the provider’s own hosts on that website’s pages alone, and nothing wider', function (string $tool, string $id, array $added): void {
    cwOn(1, $tool, $id);
    $page = cwGet($this, 'http://a.test/');
    $policy = (string) $page->headers->get(PageCsp::HEADER);

    expect($policy)->toBe(StorefrontCsp::header($added))
        ->not->toContain('unsafe-eval')->not->toContain('https: ')->not->toContain('https:;')->not->toContain('*.zalo')
        ->and($page->headers->has(PageCsp::REPORT_ONLY_HEADER))->toBeFalse()
        // a browser asks before it shows a kept copy, as for the other tools
        ->and((string) $page->headers->get('Cache-Control'))->toContain('must-revalidate')->toContain('public')
        ->and(cwGet($this, 'http://b.test/')->headers->get(PageCsp::HEADER))->toBe(StorefrontCsp::header())
        ->and(cwGet($this, 'http://a.test/khong-co-trang-nay')->headers->get(PageCsp::HEADER))->toBe(StorefrontCsp::header());
})->with([
    'Tawk.to' => ['tawk', CW_TAWK, [
        'script-src' => ['https://embed.tawk.to'], 'style-src' => ['https://embed.tawk.to'], 'font-src' => ['https://embed.tawk.to'], 'media-src' => ['https://embed.tawk.to'],
        'img-src' => ['https://*.tawk.to'], 'connect-src' => ['https://*.tawk.to', 'wss://*.tawk.to'], 'frame-src' => ['https://*.tawk.to'],
    ]],
    'Zalo OA' => ['zalo_oa', CW_ZALO, [
        'script-src' => ['https://sp.zalo.me/plugins/sdk.js'], 'frame-src' => ['https://page.widget.zalo.me'],
    ]],
]);

it('allows Zalo its script and its one frame, and not its pictures, its reports or its statistics', function (): void {
    cwOn(1, 'zalo_oa', CW_ZALO);
    $rules = [];
    foreach (explode(';', (string) cwGet($this, 'http://a.test/')->headers->get(PageCsp::HEADER)) as $rule) {
        [$name, $sources] = [...explode(' ', trim($rule), 2), ''];
        $rules[$name] = $sources;
    }
    $zalo = array_filter($rules, static fn (string $sources): bool => str_contains($sources, 'zalo') || str_contains($sources, 'zdn.vn'));

    expect(array_keys($zalo))->toEqualCanonicalizing(['script-src', 'frame-src'])
        ->and($rules['script-src'])->toContain('https://sp.zalo.me/plugins/sdk.js')->not->toContain('widget.zalo.me')->not->toContain('zdn.vn')
        ->and($rules['frame-src'])->toContain('https://page.widget.zalo.me')->not->toContain('sp.zalo.me');
});

it('joins the policies of a page with a Google tag: the enforced one, the reported one and the exact one', function (): void {
    cwOn(1, 'ga4', 'G-ABCDEF1234');
    cwOn(1, 'tawk', CW_TAWK);
    $page = cwGet($this, 'http://a.test/');
    foreach ([PageCsp::HEADER, PageCsp::REPORT_ONLY_HEADER] as $name) {
        expect((string) $page->headers->get($name))->toContain('https://embed.tawk.to')->toContain('wss://*.tawk.to')->toContain('www.googletagmanager.com');
    }

    config(['storefront.tracking_csp.enforce_exact' => true]);
    $page = cwGet($this, 'http://a.test/');
    expect($page->headers->has(PageCsp::REPORT_ONLY_HEADER))->toBeFalse()
        ->and((string) $page->headers->get(PageCsp::HEADER))->toContain('wss://*.tawk.to')->toContain('www.googletagmanager.com')->not->toContain('https: ');
});

it('prints no button and leaves the policy as it was wherever it may not run', function (Closure $setup, string $url): void {
    cwOn(1, 'tawk', CW_TAWK);
    $setup($this);
    $page = cwGet($this, $url);

    expect((string) $page->getContent())->not->toContain('sf-chat')->not->toContain(CW_TAWK)
        ->and($page->headers->get(PageCsp::HEADER))->toBe(StorefrontCsp::header());
})->with([
    'switched off' => [fn () => cwOn(1, 'tawk', CW_TAWK, enabled: false), 'http://a.test/'],
    'a plan without the tools' => [function (): void {
        DB::connection('pgsql_admin')->table('site_features')->where('site_id', 1)->where('feature_key', 'tracking.integrations')->update(['value' => 'false']);
    }, 'http://a.test/'],
    'a session cookie' => [fn (object $test) => $test->withCookie((string) config('session.cookie'), 'member'), 'http://a.test/'],
    'a page that does not exist' => [fn () => null, 'http://a.test/khong-co-trang-nay'],
    'a setting that was never saved' => [fn () => app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->where('group_name', 'tracking')->delete()), 'http://a.test/'],
]);

it('gives a preview no chat, and keeps nothing between requests', function (): void {
    cwOn(1, 'tawk', CW_TAWK);
    $take = function (int $siteId, ?Closure $shape = null): ?array {
        $request = Request::create('https://x.vn/');
        $request->attributes->set(ResolvedHost::class, new ResolvedHost($siteId, false, true, 'x.vn'));
        $shape?->__invoke($request);
        app()->instance('request', $request);
        app()->forgetScopedInstances();

        return app(Tenancy::class)->enter($siteId, function (): ?array {
            expect(app(ChatWidget::class)->take())->toBeNull(); // a page that takes no tags has no chat either
            app(GoogleTag::class)->take('head');

            return app(ChatWidget::class)->take();
        });
    };

    expect($take(1)['name'] ?? null)->toBe('Tawk.to')
        ->and($take(1, fn (Request $r) => PreviewMode::enable($r)))->toBeNull()
        ->and($take(2))->toBeNull()
        ->and(app(ChatWidget::class)->printed())->toBeFalse();
});

it('prints only a well-formed id, even from a hand-edited row', function (string $tool, string $bad): void {
    cwOn(1, $tool, $tool === 'tawk' ? CW_TAWK : CW_ZALO);
    DB::connection('pgsql_admin')->table('site_integrations')->where('site_id', 1)->where('provider', $tool)->update(['public_id' => $bad]);

    expect((string) cwGet($this, 'http://a.test/')->getContent())->not->toContain('sf-chat')->not->toContain(e($bad))->not->toContain($bad);
})->with([
    ['tawk', '64f1a2b3c4d5e6f7a8b9c0d1/1h"><script>alert(1)</script>'],
    ['tawk', '../64f1a2b3c4d5e6f7a8b9c0d1/1habcde'],
    ['tawk', '64f1a2b3c4d5e6f7a8b9c0d1/1h?x=//evil.test'],
    ['tawk', '@evil.test/64f1a2b3c4d5e6f7a8b9c0d1/1h'],
    ['zalo_oa', '3388776655" onload="alert(1)'],
    ['zalo_oa', "3388'776655"],
]);

it('reads the chat with the website’s tags and settings: no query more than the same website without one', function (string $mode): void {
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            cwGet($this, 'http://a.test/')->assertOk();

            return count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
        }
    };
    cwContact(1, '0987654321');
    cwOn(1, 'ga4', 'G-ABCDEF1234', $mode);
    cwGet($this, 'http://a.test/')->assertOk();
    $without = $count();
    cwOn(1, 'tawk', CW_TAWK, $mode);
    cwOn(1, 'zalo_oa', CW_ZALO, $mode);

    expect($count())->toBe($without);
})->with(['mode', 'off']);

it('tells the team that a chat visitors get is on the website', function (): void {
    cwOn(1, 'tawk', CW_TAWK);
    cwOn(1, 'zalo_oa', CW_ZALO);
    $run = function (string $tool): TestEventOutcome {
        app()->forgetScopedInstances();

        return app(Tenancy::class)->enter(1, fn () => app(TestEvent::class)->run($tool)['outcome']);
    };

    expect($run('tawk'))->toBe(TestEventOutcome::TagPrinted)
        ->and($run('zalo_oa'))->toBe(TestEventOutcome::TagMissing);
    cwOn(1, 'tawk', CW_TAWK, enabled: false);
    expect($run('zalo_oa'))->toBe(TestEventOutcome::TagPrinted);
});

it('gives a paused website’s page and the Markdown copy of a page no chat', function (): void {
    cwOn(1, 'tawk', CW_TAWK);
    $copy = cwGet($this, 'http://a.test/?format=markdown')->assertOk();
    expect((string) $copy->headers->get('Content-Type'))->toContain('text/markdown')
        ->and((string) $copy->getContent())->not->toContain('sf-chat')->not->toContain('tawk')->not->toContain('Mở khung chat');

    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => 'suspended']);
    $page = cwGet($this, 'http://a.test/');
    expect((string) $page->getContent())->not->toContain('sf-chat')->not->toContain('tawk')
        ->and((string) $page->headers->get(PageCsp::HEADER))->not->toContain('tawk');
});

it('speaks the language of the page', function (string $locale, string $button, string $retry): void {
    app()->setLocale($locale);
    $html = html_entity_decode(view('theme::partials.chat', ['sfChat' => ['name' => 'Tawk.to', 'config' => '{}', 'phone' => null]])->render(), ENT_QUOTES | ENT_HTML5);

    expect($html)->toContain('aria-label="'.$button.'"')->toContain($retry)->not->toContain('storefront.chat.');
})->with([
    'vi' => ['vi', 'Mở khung chat', 'Thử lại'],
    'en' => ['en', 'Open chat', 'Try again'],
    'ja' => ['ja', 'チャットを開く', 'もう一度試す'],
    'zh' => ['zh', '打开聊天窗口', '重试'],
]);
