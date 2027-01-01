<?php

use App\Modules\Admin\Livewire\IntegrationsSettings;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Shared\Contracts\SecretBox;
use App\Modules\Storefront\Tracking\AdPixels;
use App\Modules\Storefront\Tracking\GoogleTag;
use App\Modules\Storefront\Tracking\Leads\LeadDestinations;
use App\Modules\Storefront\Tracking\SiteIntegration;
use App\Modules\Storefront\Tracking\TestEvent;
use App\Modules\Storefront\Tracking\TestEventOutcome;
use App\Modules\Tenancy\Context\SiteResolver;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteFeature;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Theming\StorefrontSettings;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Lang;
use Livewire\Attributes\Authorize;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Fixtures\LastPlaceTaken;

/*
 * «Gửi sự kiện thử» on «Tích hợp & Theo dõi»: on a connected tool it checks the SAVED tool without
 * writing into the customer's account — the tag a never-consented visitor gets (printed, held until
 * ads are allowed, absent, or not printed by the website yet) and, where the token can be used from
 * the server under the lead sender's rule, GA4's validation server or a Graph read of the Meta pixel.
 * settings.manage, a known connected tool read from the server, a per-member-and-website limit,
 * plain-language toasts, and the token never in the page, the snapshot or the logs.
 */

const ITE_GA4 = 'G-ABC123XYZ';
const ITE_META = '123456789012345';
const ITE_TIKTOK = 'CABCDEFGHIJK12345';
const ITE_GADS = 'AW-11223344';
const ITE_TAWK = '64f1a2b3c4d5e6f7a8b9c0d1/1habcde';
const ITE_TOKEN = 'EAAG-meta-secret-token-ite-0001';
const ITE_SECRET = 'ga4-api-secret-ite-0001';
const ITE_TIKTOK_TOKEN = 'tiktok-access-token-ite-0001';
const ITE_DEBUG = 'https://www.google-analytics.com/debug/mp/collect';
const ITE_PIXEL = 'https://graph.facebook.com/v25.0/'.ITE_META;
// what each server check really proves: GA4's validation server never checks the api_secret
const ITE_GA4_OK = 'Google Analytics 4 đã nhận sự kiện gửi thử đúng định dạng. Lần thử này không kiểm tra mã đo lượt xem có thuộc đúng tài khoản của bạn không, cũng không kiểm tra khóa gửi từ máy chủ (API Secret): nếu một trong hai sai, bạn chỉ nhận ra khi có khách thật để lại thông tin mà số liệu không về Google Analytics 4.';
const ITE_META_OK = 'Meta Pixel (Facebook) đã nhận khóa gửi từ máy chủ và mã theo dõi quảng cáo đã lưu.';

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    enableTrackingIntegrations(1, 2); // both websites may use tracking tools, as a paid plan gives
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    config(['services.meta.graph_version' => 'v25.0']);
    Http::preventStrayRequests();
});

function iteAdmin(int $siteId = 1): User
{
    $admin = User::factory()->create();
    app(Tenancy::class)->enter($siteId, fn () => grantRole($admin, 'site-admin', ['settings.manage']));

    return $admin->fresh();
}

/** Saves $provider for site 1 as the screen would store it (with its token), and the tracking setting. */
function iteTool(string $provider, ?string $id, ?string $token = null, bool $enabled = true): void
{
    app(Tenancy::class)->enter(1, function () use ($provider, $id, $token, $enabled): void {
        SiteIntegration::query()->updateOrCreate(['provider' => $provider], [
            'enabled' => $enabled, 'public_id' => $id,
            'secret_enc' => $token === null ? null : app(SecretBox::class)->encrypt($token),
            'secret_last4' => $token === null ? null : substr($token, -4),
        ]);
        SiteSetting::query()->firstOrCreate(['group_name' => 'tracking', 'key' => 'config'], ['value' => ['consent_mode' => 'mode', 'server_side' => false, 'consent_off_at' => null]]);
    });
}

/** The website's server-side switch and its plan's feature. */
function iteServer(bool $switch, bool $plan): void
{
    app(Tenancy::class)->enter(1, function () use ($switch, $plan): void {
        SiteSetting::query()->updateOrCreate(['group_name' => 'tracking', 'key' => 'config'], ['value' => ['consent_mode' => 'mode', 'server_side' => $switch, 'consent_off_at' => null]]);
        SiteFeature::query()->updateOrCreate(['feature_key' => 'tracking.server_side'], ['value' => $plan]);
    });
}

/** Opens the screen as a settings admin of site 1, runs $steps on it, and returns what $steps returns. */
function itePage(Closure $steps, ?User $admin = null): mixed
{
    $admin ??= iteAdmin();

    return app(Tenancy::class)->enter(1, fn () => $steps(Livewire::actingAs($admin)->test(IntegrationsSettings::class)));
}

/** Presses «Gửi sự kiện thử» on $tool and returns the toast and its tone. */
function iteTest(string $tool, int $times = 1): array
{
    return itePage(function (Testable $page) use ($tool, $times): array {
        for ($i = 0; $i < $times; $i++) {
            $page->call('sendTest', $tool);
        }

        return [$page->get('toast'), $page->get('toastTone')];
    });
}

/** @return list<string> every log line written while $run runs, with its context */
function iteLogs(Closure $run): array
{
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$logged): void {
        $logged[] = $log->message.json_encode($log->context);
    });
    $run();

    return $logged;
}

it('is an endpoint that needs settings.manage', function (): void {
    $attributes = (new ReflectionMethod(IntegrationsSettings::class, 'sendTest'))->getAttributes(Authorize::class);

    expect($attributes)->toHaveCount(1)
        ->and($attributes[0]->getArguments())->toBe(['settings.manage']);

    // a member without it cannot open the component to call it
    $member = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($member, 'plain-member', ['entries.view']));
    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($member->fresh())->test(IntegrationsSettings::class)->assertForbidden());
});

it('ignores a tool it does not know, and an ownership code', function (string $tool): void {
    iteTool('ga4', ITE_GA4);

    expect(iteTest($tool))->toBe(['', 'success']);
    Http::assertNothingSent();
})->with(['nope', 'google', 'ga4.x']);

it('says a saved tool that is off, or has no id, is not connected', function (bool $enabled, ?string $id): void {
    iteTool('meta', $id, ITE_TOKEN, enabled: $enabled);

    [$toast, $tone] = iteTest('meta');

    expect($toast)->toBe('Meta Pixel (Facebook) chưa được bật và lưu với mã hợp lệ. Hãy bật, nhập mã, bấm Lưu rồi gửi thử lại.')
        ->and($tone)->toBe('error');
    Http::assertNothingSent();
})->with([
    'switched off' => [false, ITE_META],
    'no id' => [true, null],
    'an id the rules refuse' => [true, 'not-a-pixel'],
]);

it('asks to save first when the tool, its token or the server switch changed in the draft', function (Closure $change): void {
    iteTool('meta', ITE_META, ITE_TOKEN);

    $toast = itePage(fn (Testable $page) => $change($page)->call('sendTest', 'meta')->get('toast'));

    expect($toast)->toBe('Bạn vừa đổi Meta Pixel (Facebook) mà chưa lưu. Hãy bấm Lưu rồi gửi thử.');
    Http::assertNothingSent();
})->with([
    'another id' => [fn (Testable $page) => $page->set('ids.meta', '999999999999999')],
    'a new token' => [fn (Testable $page) => $page->call('replaceSecret', 'meta')->set('secrets.meta', 'EAAG-another-token-typed-0002')],
    'switched off' => [fn (Testable $page) => $page->call('toggle', 'meta')],
]);

it('tests nothing when another press at the same moment took the last of the minute', function (): void {
    iteTool('meta', ITE_META, ITE_TOKEN);
    $admin = iteAdmin();
    LastPlaceTaken::on('tracking-test:1:'.$admin->id, IntegrationsSettings::TESTS_PER_MINUTE, 60);

    expect(itePage(fn (Testable $page) => $page->call('sendTest', 'meta')->get('toast'), $admin))->toContain('Bạn vừa gửi thử nhiều lần.');
    Http::assertNothingSent();
});

it('allows five tests a minute per member and website', function (): void {
    iteTool('meta', ITE_META, ITE_TOKEN);
    iteAsks('mode');
    Http::fake([ITE_PIXEL.'*' => Http::response(['id' => ITE_META])]);
    $admin = iteAdmin();

    $first = itePage(fn (Testable $page) => $page->call('sendTest', 'meta')->call('sendTest', 'meta')->call('sendTest', 'meta')
        ->call('sendTest', 'meta')->call('sendTest', 'meta')->get('toast'), $admin);
    [$toast, $tone] = itePage(fn (Testable $page) => [$page->call('sendTest', 'meta')->get('toast'), $page->get('toastTone')], $admin);

    expect($first)->toBe(ITE_META_OK)
        ->and($toast)->toMatch('/^Bạn vừa gửi thử nhiều lần\. Hãy đợi \d+ giây rồi thử lại\.$/')
        ->and($tone)->toBe('error');
    Http::assertSentCount(5);

    // another member of the website has their own minute
    expect(itePage(fn (Testable $page) => $page->call('sendTest', 'meta')->get('toast')))->toBe(ITE_META_OK);
    Http::assertSentCount(6);
});

it('checks a GA4 tool with its api_secret on the validation server, never the collection address', function (): void {
    iteTool('ga4', ITE_GA4, ITE_SECRET);
    iteServer(true, true);
    Http::fake([ITE_DEBUG.'*' => Http::response(['validationMessages' => []])]);

    expect(iteTest('ga4'))->toBe([ITE_GA4_OK, 'success']);

    Http::assertSentCount(1);
    Http::assertSent(function (HttpRequest $request): bool {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return $request->method() === 'POST'
            && str_starts_with($request->url(), ITE_DEBUG.'?')
            && $query === ['measurement_id' => ITE_GA4, 'api_secret' => ITE_SECRET]
            && $request['events'][0]['name'] === LeadDestinations::GA4_EVENT
            && is_string($request['client_id']);
    });
});

it('says in plain words what GA4 validation found', function (array $messages, string $toast): void {
    iteTool('ga4', ITE_GA4, ITE_SECRET);
    iteServer(true, true);
    Http::fake([ITE_DEBUG.'*' => Http::response(['validationMessages' => $messages])]);

    [$shown, $tone] = iteTest('ga4');

    expect($shown)->toBe($toast)->and($tone)->toBe('error')
        ->and($shown)->not->toContain('Event at index');
})->with([
    'a bad value and a missing one' => [[
        ['fieldPath' => 'events[0].params.x', 'description' => 'Event at index: [0] has invalid value', 'validationCode' => 'VALUE_INVALID'],
        ['fieldPath' => 'client_id', 'description' => 'Event at index: [0] requires client_id', 'validationCode' => 'VALUE_REQUIRED'],
        ['fieldPath' => 'events[0].name', 'description' => 'Event at index: [0] something new', 'validationCode' => 'SOMETHING_NEW'],
    ], 'Google Analytics 4 chưa nhận sự kiện thử: có giá trị không hợp lệ; thiếu thông tin bắt buộc; lỗi khác. Lỗi này nằm ở phía hệ thống, không phải ở thông tin bạn nhập; hãy báo bộ phận hỗ trợ.'],
    'the measurement id' => [[
        ['fieldPath' => 'measurement_id', 'description' => 'Measurement ID is invalid', 'validationCode' => 'VALUE_INVALID'],
    ], 'Google Analytics 4 không tìm thấy mã đo lượt xem đã lưu, hoặc khóa đã lưu không xem được nó. Hãy kiểm tra lại mã đo lượt xem, bấm Lưu rồi gửi thử lại.'],
]);

it('says when a platform cannot be reached', function (string $tool, Closure $answer): void {
    iteTool($tool, $tool === 'ga4' ? ITE_GA4 : ITE_META, $tool === 'ga4' ? ITE_SECRET : ITE_TOKEN);
    iteServer(true, true);
    Http::fake(['*' => $answer]);

    $name = $tool === 'ga4' ? 'Google Analytics 4' : 'Meta Pixel (Facebook)';
    expect(iteTest($tool))->toBe(["Chưa kết nối được tới {$name}. Hãy thử lại sau ít phút.", 'error']);
})->with([
    'GA4 timeout' => ['ga4', fn () => throw new ConnectionException('cURL error 28 for '.ITE_DEBUG.'?api_secret='.ITE_SECRET)],
    'GA4 server error' => ['ga4', fn () => Http::response('', 503)],
    'Meta timeout' => ['meta', fn () => throw new ConnectionException('cURL error 28')],
    'Meta server error' => ['meta', fn () => Http::response(['error' => ['code' => 2]], 500)],
]);

it('says GA4 refused the test on a client error, and to try later when it is too busy', function (int $status, string $toast): void {
    iteTool('ga4', ITE_GA4, ITE_SECRET);
    iteServer(true, true);
    Http::fake([ITE_DEBUG.'*' => Http::response('', $status)]);

    expect(iteTest('ga4'))->toBe([$toast, 'error']);
})->with([
    'bad request' => [400, 'Google Analytics 4 từ chối yêu cầu thử. Hãy kiểm tra lại mã và khóa đã lưu rồi gửi thử lại.'],
    'forbidden' => [403, 'Google Analytics 4 từ chối yêu cầu thử. Hãy kiểm tra lại mã và khóa đã lưu rồi gửi thử lại.'],
    'not found' => [404, 'Google Analytics 4 từ chối yêu cầu thử. Hãy kiểm tra lại mã và khóa đã lưu rồi gửi thử lại.'],
    'too many requests' => [429, 'Chưa kết nối được tới Google Analytics 4. Hãy thử lại sau ít phút.'],
]);

it('checks a Meta token by reading its pixel, with the token in the header only', function (): void {
    iteTool('meta', ITE_META, ITE_TOKEN);
    iteAsks('mode');
    Http::fake([ITE_PIXEL.'*' => Http::response(['id' => ITE_META])]);

    expect(iteTest('meta'))->toBe([ITE_META_OK, 'success']);

    Http::assertSentCount(1);
    Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'GET'
        && $request->url() === ITE_PIXEL.'?fields=id'
        && $request->header('Authorization') === ['Bearer '.ITE_TOKEN]);
});

it('says what is wrong with a Meta token or pixel', function (int $status, array $body, string $toast): void {
    iteTool('meta', ITE_META, ITE_TOKEN);
    Http::fake([ITE_PIXEL.'*' => Http::response($body, $status)]);

    expect(iteTest('meta'))->toBe([$toast, 'error']);
})->with([
    'a bad token' => [400, ['error' => ['code' => 190, 'message' => 'Invalid OAuth access token']],
        'Meta Pixel (Facebook) không nhận khóa gửi từ máy chủ đã lưu. Hãy tạo khóa mới trên trang quản trị của Meta Pixel (Facebook), bấm Thay, dán khóa mới, bấm Lưu rồi gửi thử lại.'],
    'an unknown pixel' => [400, ['error' => ['code' => 100, 'error_subcode' => 33, 'message' => 'Unsupported get request']],
        'Meta Pixel (Facebook) không tìm thấy mã theo dõi quảng cáo đã lưu, hoặc khóa đã lưu không xem được nó. Hãy kiểm tra lại mã theo dõi quảng cáo, bấm Lưu rồi gửi thử lại.'],
    'another pixel answered' => [200, ['id' => '999999999999999'],
        'Meta Pixel (Facebook) không tìm thấy mã theo dõi quảng cáo đã lưu, hoặc khóa đã lưu không xem được nó. Hãy kiểm tra lại mã theo dõi quảng cáo, bấm Lưu rồi gửi thử lại.'],
    'no access' => [403, ['error' => ['code' => 200, 'message' => 'Permissions error']],
        'Khóa đã lưu không được phép dùng với mã Meta Pixel (Facebook) đã nhập. Hãy tạo khóa từ đúng mã đó trên trang quản trị của Meta Pixel (Facebook), bấm Thay, dán khóa, bấm Lưu rồi gửi thử lại.'],
    'another refusal' => [400, ['error' => ['code' => 1, 'message' => 'Unknown']],
        'Meta Pixel (Facebook) từ chối yêu cầu thử. Hãy kiểm tra lại mã và khóa đã lưu rồi gửi thử lại.'],
]);

it('asks to try later when Meta is throttling, never to check the id and key', function (int $status, int $code): void {
    iteTool('meta', ITE_META, ITE_TOKEN);
    Http::fake([ITE_PIXEL.'*' => Http::response(['error' => ['code' => $code, 'message' => 'limit reached']], $status)]);

    expect(iteTest('meta'))->toBe(['Chưa kết nối được tới Meta Pixel (Facebook). Hãy thử lại sau ít phút.', 'error']);
})->with([
    'app limit' => [400, 4],
    'user limit' => [400, 17],
    'page limit' => [403, 32],
    'method limit' => [400, 613],
    'HTTP 429, whatever the code' => [429, 190],
]);

/** Saves website 1's consent mode and server switch, and puts it on its own domain or on its platform subdomain. */
function iteAsks(string $mode, bool $ownDomain = true, bool $server = false): void
{
    DB::connection('pgsql_admin')->table('domains')->where('site_id', 1)->update(['kind' => $ownDomain ? 'custom' : 'subdomain']);
    app(SiteResolver::class)->forgetSite(1);   // as a change of its domains does
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->where('group_name', 'tracking')->update(['value' => json_encode(['consent_mode' => $mode, 'server_side' => $server, 'consent_off_at' => null])]));
}

it('sends nothing to TikTok and says its tag runs only on the website’s own domain', function (): void {
    iteTool('tiktok', ITE_TIKTOK, ITE_TIKTOK_TOKEN);
    iteServer(true, true);

    $html = itePage(fn (Testable $page): string => $page->call('sendTest', 'tiktok')->assertSet('toast', '')->html());

    expect($html)->toContain('data-int-needs-domain')
        ->toContain('Mã TikTok Pixel chỉ chạy khi địa chỉ chính của website là tên miền riêng. Kết nối tên miền riêng và đặt làm địa chỉ chính để dùng công cụ này.');
    Http::assertNothingSent();
});

it('says the own domain is missing though Meta takes the key, and a refused key first', function (): void {
    iteTool('meta', ITE_META, ITE_TOKEN);
    iteAsks('mode', ownDomain: false);
    Http::fakeSequence(ITE_PIXEL.'*')->push(['id' => ITE_META])->push(['error' => ['code' => 190, 'message' => 'Invalid OAuth access token']], 400);

    $html = itePage(fn (Testable $page): string => $page->call('sendTest', 'meta')->assertSet('toast', '')->html());
    expect($html)->toContain('data-int-needs-domain')
        ->and(iteTest('meta')[1])->toBe('error');
});

it('says asking for consent is off though Meta takes the key', function (): void {
    iteTool('meta', ITE_META, ITE_TOKEN);
    iteAsks('off');
    Http::fake([ITE_PIXEL.'*' => Http::response(['id' => ITE_META])]);

    expect(iteTest('meta'))->toBe(['Website đang tắt hỏi đồng ý cookie nên mã Meta Pixel (Facebook) không chạy với khách nào. Bật hỏi đồng ý để dùng công cụ này.', 'info']);
});

it('says what a tag that needs the visitor’s consent is waiting for, as it is on that website', function (string $tool, string $id, string $mode, bool $ownDomain, TestEventOutcome $outcome, string $says): void {
    iteTool($tool, $id);
    iteAsks($mode, $ownDomain);

    // a missing own domain is said under the tool and stays there; the other two are passing notices
    if ($outcome === TestEventOutcome::NeedsOwnDomain) {
        $html = itePage(fn (Testable $page): string => $page->call('sendTest', $tool)->assertSet('toast', '')->html());
        expect($html)->toContain('data-int-needs-domain')->toContain($says);
    } else {
        expect(iteTest($tool))->toBe([$says, 'info']);
    }
    expect(app(Tenancy::class)->enter(1, fn () => app(TestEvent::class)->run($tool)['outcome']))->toBe($outcome);
    Http::assertNothingSent();
})->with([
    'Meta, asked' => ['meta', ITE_META, 'mode', true, TestEventOutcome::WaitingConsent, 'Mã Meta Pixel (Facebook) đã có trên website và chỉ chạy khi khách đồng ý cookie quảng cáo. Vì vậy bài thử này không gửi được sự kiện.'],
    'TikTok, asked strictly' => ['tiktok', ITE_TIKTOK, 'strict', true, TestEventOutcome::WaitingConsent, 'Mã TikTok Pixel đã có trên website và chỉ chạy khi khách đồng ý cookie quảng cáo. Vì vậy bài thử này không gửi được sự kiện.'],
    'Google Ads, asked, a platform subdomain too' => ['gads', ITE_GADS, 'mode', false, TestEventOutcome::WaitingConsent, 'Mã Google Ads đã có trên website và chỉ chạy khi khách đồng ý cookie quảng cáo. Vì vậy bài thử này không gửi được sự kiện.'],
    'Meta, never asked' => ['meta', ITE_META, 'off', true, TestEventOutcome::ConsentOff, 'Website đang tắt hỏi đồng ý cookie nên mã Meta Pixel (Facebook) không chạy với khách nào. Bật hỏi đồng ý để dùng công cụ này.'],
    'Google Ads, never asked' => ['gads', ITE_GADS, 'off', false, TestEventOutcome::ConsentOff, 'Website đang tắt hỏi đồng ý cookie nên mã Google Ads không chạy với khách nào. Bật hỏi đồng ý để dùng công cụ này.'],
    'Meta, a platform subdomain' => ['meta', ITE_META, 'mode', false, TestEventOutcome::NeedsOwnDomain, 'Mã Meta Pixel (Facebook) chỉ chạy khi địa chỉ chính của website là tên miền riêng. Kết nối tên miền riêng và đặt làm địa chỉ chính để dùng công cụ này.'],
]);

it('finds on the public page what each sentence says: the pixel’s id beside a notice that asks, or no id at all', function (string $mode, bool $ownDomain, bool $dialog, bool $pixel): void {
    iteTool('meta', ITE_META);
    iteAsks($mode, $ownDomain);
    seedHomepage(1, 'Trang chủ');
    app()->forgetScopedInstances();

    $html = (string) $this->get('http://a.test/')->assertOk()->getContent();
    expect([str_contains($html, 'data-sf-consent-bar'), str_contains($html, ITE_META)])->toBe([$dialog, $pixel]);
})->with([
    'asked on its own domain' => ['mode', true, true, true],
    'never asked' => ['off', true, false, false],
    'a platform subdomain' => ['mode', false, true, false],
]);

it('says the three sentences in each of the admin’s languages, none the same as another', function (): void {
    foreach (['vi', 'en', 'ja', 'zh'] as $locale) {
        $said = array_map(
            fn (TestEventOutcome $outcome): string => (string) __('admin.int.test_'.$outcome->value, ['name' => 'Meta Pixel'], $locale),
            [TestEventOutcome::WaitingConsent, TestEventOutcome::ConsentOff, TestEventOutcome::NeedsOwnDomain, TestEventOutcome::NotPrinted],
        );
        expect(array_unique($said))->toHaveCount(4);
        foreach ($said as $sentence) {
            expect($sentence)->toContain('Meta Pixel')->not->toContain('admin.int');
        }
    }
});

it('tells what a pixel gets from the website’s settings and address, and asks for the address only for a pixel', function (): void {
    iteTool('meta', ITE_META);
    iteTool('zalo', '1234567890');
    $on = fn (bool $runs): ?string => AdPixels::visitorStatus('meta', app(StorefrontSettings::class), fn (): bool => $runs);

    app(Tenancy::class)->enter(1, function () use ($on): void {
        expect(app(TestEvent::class)->run('zalo')['outcome'])->toBe(TestEventOutcome::NotPrinted)
            ->and($on(false))->toBe(AdPixels::NEEDS_OWN_DOMAIN)
            ->and($on(true))->toBe('held')
            ->and(AdPixels::visitorStatus('zalo', app(StorefrontSettings::class), fn (): bool => throw new RuntimeException('the address is not asked for')))->toBeNull();
        SiteSetting::query()->where('group_name', 'tracking')->delete();
        app(StorefrontSettings::class)->forget();
        expect($on(true))->toBe('absent');
    });
});

it('counts no data collected for a pixel without its id on a platform subdomain', function (): void {
    iteAsks('mode', ownDomain: false);

    $cats = fn (): array => itePage(fn (Testable $page): array => $page->call('toggle', 'meta')->viewData('board')['cats']);
    expect($cats())->toBe([]);
    iteAsks('mode');
    app()->forgetScopedInstances();
    expect($cats())->toBe(['marketing']);
});

it('counts a pixel the pages carry in the browser’s total, the server switch on or off, and one they do not carry never', function (): void {
    iteTool('meta', ITE_META);
    iteTool('tiktok', ITE_TIKTOK);
    iteTool('ga4', ITE_GA4);
    $board = function (bool $server, string $mode = 'mode', bool $ownDomain = true): array {
        iteAsks($mode, $ownDomain, $server);
        app()->forgetScopedInstances();

        return itePage(fn (Testable $page): array => $page->viewData('board'));
    };
    iteServer(true, true);   // the plan has the server switch
    $pixels = 41 + 38;   // 116 and 109 KB, at the share counted for a tag that waits until the page is idle

    expect($board(true)['kb'])->toBe($pixels + 8)   // + the server switch's own small script; Google Analytics is off the browser
        ->and($board(true)['origins'])->toBe(['connect.facebook.net', 'analytics.tiktok.com'])
        ->and($board(false)['kb'])->toBe($pixels + 10)   // + Google Analytics
        // the pixels alone take it over budget: said as such, with no promise the server switch would fix it
        ->and($board(false)['hint'])->toBe(__('admin.int.cwv_over_ads'))
        ->and($board(true, 'off')['kb'])->toBe(8)
        ->and($board(true, ownDomain: false)['kb'])->toBe(8)
        ->and($board(false, ownDomain: false)['kb'])->toBe(10);
});

it('checks the tag a visitor who never consented gets: printed, waiting for their consent, or missing', function (): void {
    iteTool('ga4', ITE_GA4);
    iteTool('gads', ITE_GADS);

    expect(iteTest('ga4'))->toBe(['Mã Google Analytics 4 đã có trên website. Số liệu sẽ về khi có khách vào trang.', 'success'])
        // nothing runs before the visitor allows ads: an info, not a success
        ->and(iteTest('gads'))->toBe(['Mã Google Ads đã có trên website và chỉ chạy khi khách đồng ý cookie quảng cáo. Vì vậy bài thử này không gửi được sự kiện.', 'info']);

    // the tracking setting is what the page's printer reads first: without it no tag is printed
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->where('group_name', 'tracking')->delete());
    app(StorefrontSettings::class)->forget();   // a new request reads the settings afresh
    expect(iteTest('ga4'))->toBe(['Không thấy mã Google Analytics 4 trên trang của website. Hãy bấm Lưu lại rồi gửi thử; nếu vẫn vậy, hãy báo bộ phận hỗ trợ.', 'error']);
    Http::assertNothingSent();
});

it('runs the server check of a server-only token only with the server switch and the plan', function (bool $switch, bool $plan, int $calls): void {
    iteTool('ga4', ITE_GA4, ITE_SECRET);
    iteServer($switch, $plan);
    Http::fake([ITE_DEBUG.'*' => Http::response(['validationMessages' => []])]);

    $toast = iteTest('ga4')[0];

    Http::assertSentCount($calls);
    expect($toast)->toBe($calls === 1 ? ITE_GA4_OK : 'Mã Google Analytics 4 đã có trên website. Số liệu sẽ về khi có khách vào trang.');
})->with([
    'switch and plan' => [true, true, 1],
    'switch, no plan' => [true, false, 0],
    'plan, no switch' => [false, true, 0],
]);

it('checks a Meta token without the server switch, as a lead is sent', function (): void {
    iteTool('meta', ITE_META, ITE_TOKEN);
    iteAsks('mode');
    iteServer(false, false);
    Http::fake([ITE_PIXEL.'*' => Http::response(['id' => ITE_META])]);

    expect(iteTest('meta')[0])->toBe(ITE_META_OK);
    Http::assertSentCount(1);
});

it('never puts a token into the page, its snapshot or the logs', function (string $tool, Closure $answer): void {
    $token = $tool === 'ga4' ? ITE_SECRET : ITE_TOKEN;
    iteTool($tool, $tool === 'ga4' ? ITE_GA4 : ITE_META, $token);
    iteServer(true, true);
    Http::fake(['*' => $answer]);

    $seen = [];
    $logs = iteLogs(function () use ($tool, &$seen): void {
        $seen = itePage(fn (Testable $page) => [$page->call('sendTest', $tool)->html(), json_encode($page->getData(), JSON_UNESCAPED_SLASHES), json_encode($page->snapshot, JSON_UNESCAPED_SLASHES)]);
    });

    expect($logs)->not->toBe([])
        ->and(implode("\n", [...$seen, ...$logs]))->not->toContain($token)->not->toContain(substr($token, 0, 12));
})->with([
    'GA4 unreachable (its address holds the secret)' => ['ga4', fn () => throw new ConnectionException('cURL error 28 for '.ITE_DEBUG.'?api_secret='.ITE_SECRET)],
    'GA4 refused' => ['ga4', fn () => Http::response(['validationMessages' => [['fieldPath' => 'x', 'description' => ITE_SECRET, 'validationCode' => 'VALUE_INVALID']]])],
    'Meta bad token' => ['meta', fn () => Http::response(['error' => ['code' => 190, 'message' => 'bad '.ITE_TOKEN]], 400)],
    'Meta unreachable' => ['meta', fn () => throw new ConnectionException('cURL error 28 '.ITE_TOKEN)],
]);

it('shows «Gửi sự kiện thử» on a connected tool only, as the board does', function (): void {
    iteTool('ga4', ITE_GA4);
    iteTool('meta', null);
    iteTool('clarity', 'abcdefghij', enabled: false);
    $button = fn (string $tool): string => 'wire:click="sendTest(\''.$tool.'\')"';

    itePage(function (Testable $page) use ($button): void {
        $html = $page->html();
        expect($html)->toContain($button('ga4'))->toContain('Gửi sự kiện thử tới Google Analytics 4')
            ->not->toContain($button('meta'))
            ->not->toContain($button('clarity'));

        // the draft decides, as on the board: an accepted id typed on a switched-on tool shows it
        $html = $page->set('ids.meta', ITE_META)->call('toggle', 'clarity')->set('ids.ga4', 'bad')->html();
        expect($html)->toContain($button('meta'))->toContain($button('clarity'))->not->toContain($button('ga4'));
    });
});

it('leaves the request\'s own tag printer untouched: it still prints nothing', function (string $tool): void {
    iteTool('ga4', ITE_GA4, ITE_SECRET);
    iteTool('gads', ITE_GADS);
    iteServer(true, true);
    Http::fake([ITE_DEBUG.'*' => Http::response(['validationMessages' => []])]);

    itePage(function (Testable $page) use ($tool): void {
        expect($page->call('sendTest', $tool)->get('toastTone'))->not->toBe('error');

        $printer = app(GoogleTag::class);
        expect($printer->printed())->toBeFalse()
            ->and($printer->sources())->toBe([])
            ->and($printer->sources(enforced: true))->toBe([]);
    });
})->with(['ga4', 'gads']);

it('reads the database only before it calls the platform, never while or after', function (string $tool, string $url, array $body): void {
    iteTool($tool, $tool === 'ga4' ? ITE_GA4 : ITE_META, $tool === 'ga4' ? ITE_SECRET : ITE_TOKEN);
    iteAsks('mode');
    iteServer(true, true);
    $running = false;
    $called = false;
    $before = 0;
    $after = [];
    Http::fake([$url.'*' => function () use (&$called, $body) {
        $called = true;

        return Http::response($body);
    }]);
    DB::listen(function (QueryExecuted $query) use (&$running, &$called, &$before, &$after): void {
        if ($running) {
            $called ? $after[] = $query->sql : $before++;
        }
    });

    $outcome = app(Tenancy::class)->enter(1, function () use ($tool, &$running): TestEventOutcome {
        $running = true;
        $outcome = app(TestEvent::class)->run($tool)['outcome'];
        $running = false;

        return $outcome;
    });

    expect($outcome)->toBe(TestEventOutcome::Accepted)
        ->and($called)->toBeTrue()
        ->and($before)->toBeGreaterThan(0)
        ->and($after)->toBe([]);
})->with([
    'GA4' => ['ga4', ITE_DEBUG, ['validationMessages' => []]],
    'Meta' => ['meta', ITE_PIXEL, ['id' => ITE_META]],
]);

it('keeps every token argument out of stack traces', function (): void {
    $checked = 0;
    foreach ([LeadDestinations::class, TestEvent::class] as $class) {
        foreach ((new ReflectionClass($class))->getMethods() as $method) {
            foreach ($method->getParameters() as $parameter) {
                if (in_array($parameter->getName(), ['token', 'secret', 'credentials'], true)) {
                    $checked++;
                    expect($parameter->getAttributes(SensitiveParameter::class))
                        ->toHaveCount(1, "{$class}::{$method->getName()}(\${$parameter->getName()})");
                }
            }
        }
    }

    expect($checked)->toBeGreaterThanOrEqual(9);
});

it('offers a chat no way to load but the visitor’s press, and counts it in neither the weight nor its hint', function (): void {
    iteTool('tawk', ITE_TAWK);
    // a row saved while the page still offered the choice
    DB::connection('pgsql_admin')->table('site_integrations')->where('provider', 'tawk')->update(['load_strategy' => 'now']);

    itePage(function (Testable $page): void {
        $html = $page->assertSet('strategy.tawk', 'facade')->set('strategy.tawk', 'now')->assertSet('strategy.tawk', 'facade')->html();
        expect($html)->toContain('Widget chỉ tải khi khách bấm nút chat')->toContain('Tải khi bấm')
            ->not->toContain('int-load-tawk')->not->toContain('>Nặng<')
            ->and($page->viewData('board'))->toMatchArray(['kb' => 0, 'hint' => null, 'origins' => ['*.tawk.to']]);
        // saving something else does not list the chat as changed
        $page->set('consentMode', 'strict')->call('save')->assertHasNoErrors();
    });
    $trail = DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'settings.integrations.changed')->latest('id')->value('meta');
    expect(json_decode((string) $trail, true)['tools'])->toBe([]);
});

it('says in the chat’s own row that its button is on the website, until something about it changes', function (): void {
    iteTool('tawk', ITE_TAWK);
    $ready = 'Nút «Chat» đã có trên website. Mở website và bấm thử để xem khung chat.';

    itePage(function (Testable $page) use ($ready): void {
        $page->assertDontSee($ready)->assertDontSeeHtml('data-int-chat')
            ->call('sendTest', 'tawk')->assertSet('toast', '')->assertSee($ready)->assertSeeHtml('data-int-chat="ready"')
            ->call('toggle', 'tawk')->call('toggle', 'tawk')->assertDontSee($ready);
    });
    Http::assertNothingSent();
});

it('says that only one chat shows for as long as both are switched on, before and after the test', function (): void {
    iteTool('tawk', ITE_TAWK);
    iteTool('zalo_oa', '1234567890');
    $both = 'Website chỉ hiện một khung chat. Tawk.to đang bật nên Zalo OA chưa hiện. Tắt Tawk.to nếu muốn dùng Zalo OA.';

    itePage(function (Testable $page) use ($both): void {
        expect($page->assertSee($both)->html())->toContain('data-int-chat="both"')
            ->and($page->viewData('board')['tools']['tawk']['chat'])->toBe('')
            ->and($page->viewData('board')['origins'])->toBe(['*.tawk.to']);
        $page->call('sendTest', 'zalo_oa')->assertSet('toast', '')->assertSee($both)
            ->call('toggle', 'tawk')->assertDontSee($both)
            // switched off here but not saved yet: the website still shows Tawk.to
            ->call('sendTest', 'zalo_oa')->assertSet('toast', '')->assertSee($both);
    });
});

it('says that a chat visitors see is there though the other one is switched on and not saved yet', function (): void {
    iteTool('zalo_oa', '1234567890');

    itePage(function (Testable $page): void {
        $page->call('toggle', 'tawk')->set('ids.tawk', ITE_TAWK)->assertSeeHtml('data-int-chat="both"')
            ->call('sendTest', 'zalo_oa')->assertSeeHtml('data-int-chat="ready"')
            ->call('save')->assertHasNoErrors()->assertSeeHtml('data-int-chat="both"');
    });
});

it('has the chat rows’ words in all four languages', function (string $locale): void {
    foreach (['chat_click', 'chat_ready', 'chat_both'] as $key) {
        expect(Lang::has('admin.int.'.$key, $locale, false))->toBeTrue("{$locale}: admin.int.{$key}");
    }
})->with(['vi', 'en', 'ja', 'zh']);
