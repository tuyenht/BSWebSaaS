<?php

use App\Modules\Admin\Livewire\IntegrationsSettings;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Storefront\Tracking\SiteIntegration;
use App\Modules\Tenancy\Context\SiteResolver;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * What «Tích hợp & Theo dõi» says of Meta Pixel and TikTok Pixel: whether any visitor gets them (the main
 * address is the website's own domain, and the website asks for consent), and that the data collected and
 * the script weight count only what is loaded.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    enableTrackingIntegrations(1);
});

/** Saves both pixels on website 1, on an own or a platform address, and returns a member who may see them. */
function ipsSaved(bool $ownDomain, string $mode, bool $server = false): User
{
    $admin = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($admin, 'site-admin', ['settings.manage']));
    DB::connection('pgsql_admin')->table('domains')->where('site_id', 1)->update(['kind' => $ownDomain ? 'custom' : 'subdomain']);
    app(SiteResolver::class)->forgetSite(1);
    DB::connection('pgsql_admin')->table('site_features')->upsert(
        [['site_id' => 1, 'feature_key' => 'tracking.server_side', 'value' => 'true', 'created_at' => now(), 'updated_at' => now()]],
        ['site_id', 'feature_key'],
        ['value', 'updated_at'],
    );
    app(Tenancy::class)->enter(1, function () use ($mode, $server): void {
        foreach (['meta' => '123456789012345', 'tiktok' => 'CABCDEFGHIJ1234567890'] as $tool => $id) {
            SiteIntegration::query()->updateOrCreate(['provider' => $tool], ['enabled' => true, 'public_id' => $id, 'load_strategy' => 'idle']);
        }
        SiteSetting::query()->updateOrCreate(['group_name' => 'tracking', 'key' => 'config'], ['value' => ['consent_mode' => $mode, 'server_side' => $server, 'consent_off_at' => null]]);
    });
    app()->forgetScopedInstances();

    return $admin->fresh();
}

/** Runs $with on the page as it opens over those pixels. */
function ipsPage(Closure $with, bool $ownDomain, string $mode, bool $server = false): void
{
    $admin = ipsSaved($ownDomain, $mode, $server);
    app(Tenancy::class)->enter(1, fn () => $with(Livewire::actingAs($admin)->test(IntegrationsSettings::class)));
}

/** The status line of one tool's row. */
function ipsStatus(Testable $page, string $tool): string
{
    expect(preg_match('~data-int-tool="'.$tool.'".*?data-int-status>(.*?)</p>~s', $page->html(), $match))->toBe(1);

    return trim(html_entity_decode(strip_tags($match[1])));
}

it('says whether any visitor gets a saved pixel', function (bool $ownDomain, string $mode, bool $server, string $says): void {
    ipsPage(function (Testable $page) use ($says): void {
        expect([ipsStatus($page, 'meta'), ipsStatus($page, 'tiktok')])->toBe([$says, $says]);
    }, $ownDomain, $mode, $server);
})->with([
    'runs in the browser' => [true, 'mode', false, 'Đã kết nối · chạy phía trình duyệt'],
    'runs beside the server' => [true, 'mode', true, 'Đã kết nối · trình duyệt và máy chủ'],
    'no own domain' => [false, 'mode', false, 'Đã lưu mã · chờ tên miền riêng'],
    'no own domain, server on' => [false, 'mode', true, 'Đã lưu mã · chờ tên miền riêng'],
    'neither own domain nor consent' => [false, 'off', false, 'Đã lưu mã · chờ tên miền riêng'],
    'consent never asked' => [true, 'off', false, 'Đã lưu mã · chờ bật xin phép khách'],
]);

it('counts no weight and no data for a pixel nobody gets, and explains a consent switched off without an alarm', function (): void {
    ipsPage(function (Testable $page): void {
        $board = $page->viewData('board');

        expect([$board['kb'], $board['cats']])->toBe([0, []]);
        $page->assertSee('Website đang tắt hỏi đồng ý cookie nên mã Meta Pixel (Facebook) và TikTok Pixel không chạy với khách nào. Bật hỏi đồng ý để dùng các mã này.')
            ->assertSee(__('admin.int.sec_consent_idle'))->assertDontSee(__('admin.int.sec_consent_on'));

        $page->set('consentMode', 'mode')->assertDontSeeHtml('data-int-pixels-off');
        expect($page->viewData('board')['kb'])->toBeGreaterThan(30)
            ->and($page->viewData('board')['hint'])->toBe(__('admin.int.cwv_over_ads'));
    }, true, 'off');
});

it('counts a pixel in server mode and says it still loads in the browser', function (): void {
    ipsPage(function (Testable $page): void {
        $page->assertSee('Chế độ máy chủ đang bật. Meta Pixel (Facebook) và TikTok Pixel vẫn tải trong trình duyệt khi khách đồng ý.')
            ->assertSee(__('admin.int.load_note.pixel_idle'));
    }, true, 'mode', true);
});

it('names no pixel in the server note where none is loaded', function (): void {
    ipsPage(function (Testable $page): void {
        $page->assertSee(__('admin.int.cwv_note_server'))->assertDontSee('Chế độ máy chủ đang bật. ');
    }, false, 'mode', true);
});

it('asks no query for the website’s address when the request came to it', function (): void {
    $admin = ipsSaved(true, 'off');
    $url = 'http://a.test/admin/settings/integrations';
    $open = function () use ($admin, $url): int {
        $this->actingAs($admin)->get($url)->assertOk(); // the permission and settings caches fill on the first request
        app()->forgetScopedInstances();

        return countQueries(fn () => $this->actingAs($admin)->get($url)->assertOk());
    };
    $with = $open();
    app(Tenancy::class)->enter(1, fn () => SiteIntegration::query()->update(['enabled' => false]));

    // the one more looks for the privacy page a running tool may ask to correct
    expect($with)->toBe($open() + 1);
});

/** The drawing of one admin icon, to tell which icon a line carries. */
function ipsIconPath(string $name): string
{
    expect(preg_match('~ d="([^"]+)"~', Blade::render('<x-bs-admin::icon name="'.$name.'" />'), $match))->toBe(1);

    return $match[1];
}

it('words the consent line and both boxes by what runs for a visitor who was not asked', function (array $tools, bool $planRuns, string $mode, string $icon, string $tone, string $line, bool $red, string $blue): void {
    $admin = ipsSaved(true, $mode);
    app(Tenancy::class)->enter(1, function () use ($tools): void {
        SiteIntegration::query()->delete();
        $ids = ['ga4' => 'G-8XY2AVML7Q', 'gads' => 'AW-123456789', 'meta' => '123456789012345', 'gtm' => 'GTM-ABC1234', 'tiktok' => 'C4ABCDEF1234567890AB'];
        foreach ($tools as $tool) {
            SiteIntegration::query()->create(['provider' => $tool, 'enabled' => true, 'public_id' => $ids[$tool], 'load_strategy' => 'idle']);
        }
    });
    if (! $planRuns) {
        DB::connection('pgsql_admin')->table('site_features')->where('site_id', 1)->where('feature_key', 'tracking.integrations')->update(['value' => 'false']);
        Cache::flush();
    }
    app()->forgetScopedInstances();

    app(Tenancy::class)->enter(1, function () use ($admin, $icon, $tone, $line, $red, $blue): void {
        $html = Livewire::actingAs($admin)->test(IntegrationsSettings::class)->html();
        $page = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $text = __('admin.int.'.$line);
        $items = array_values(array_filter(iterator_to_array($page->querySelectorAll('li')), fn ($li): bool => trim($li->textContent) === $text));

        expect($items)->toHaveCount(1)
            ->and($items[0]->querySelector('svg')->getAttribute('class'))->toContain($tone)
            ->and($items[0]->querySelector('path')->getAttribute('d'))->toBe(ipsIconPath($icon));

        $warn = $page->querySelector('[data-int-consent-warn]');
        expect($warn === null ? null : trim($warn->textContent))->toBe($red ? __('admin.int.consent_ga_unasked') : null);

        $off = $page->querySelector('[data-int-pixels-off]');
        expect($off === null ? null : trim($off->textContent))
            ->toBe($blue === '' ? null : __('admin.int.consent_off_pixels', ['tools' => $blue]));
    });
})->with(function (): array {
    $asks = ['ri-checkbox-circle-fill', 'text-success-text', 'sec_consent_on', false, ''];
    $none = ['ri-checkbox-circle-fill', 'text-success-text', 'sec_consent_none', false, ''];
    $ga = ['ri-error-warning-fill', 'text-danger-text', 'consent_ga_unasked', true];
    $idle = ['ri-information-fill', 'text-info-text', 'sec_consent_idle', false];
    $rows = [
        'no tool' => [[], true, $none],
        'Google Analytics' => [['ga4'], true, [...$ga, '']],
        'Google Ads' => [['gads'], true, [...$idle, 'Google Ads']],
        'Meta Pixel' => [['meta'], true, [...$idle, 'Meta Pixel (Facebook)']],
        'Google Analytics and Meta Pixel' => [['ga4', 'meta'], true, [...$ga, 'Meta Pixel (Facebook)']],
        'three advertising tools' => [['gads', 'meta', 'tiktok'], true, [...$idle, 'Meta Pixel (Facebook), Google Ads và TikTok Pixel']],
        'the tag manager alone' => [['gtm'], true, $none],
        'a plan that pauses the tools' => [['ga4', 'gads', 'meta'], false, $none],
    ];
    $cases = [];
    foreach ($rows as $name => [$tools, $planRuns, $off]) {
        $cases[$name.', asking'] = [$tools, $planRuns, 'mode', ...$asks];
        $cases[$name.', not asking'] = [$tools, $planRuns, 'off', ...$off];
    }

    return $cases;
});

it('says in the row of Google Ads that no visitor gets it while the website does not ask', function (): void {
    $admin = ipsSaved(true, 'mode');

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        $page = Livewire::actingAs($admin)->test(IntegrationsSettings::class)->call('toggle', 'gads')->set('ids.gads', 'AW-123456789');

        expect(ipsStatus($page, 'gads'))->toBe('Đã kết nối · chạy phía trình duyệt')
            ->and(ipsStatus($page->set('consentMode', 'strict'), 'gads'))->toBe('Đã kết nối · chạy phía trình duyệt')
            ->and(ipsStatus($page->set('consentMode', 'off'), 'gads'))->toBe('Đã lưu mã · chờ bật xin phép khách')
            // its id is asked for first
            ->and(ipsStatus($page->set('ids.gads', ''), 'gads'))->toBe(__('admin.int.status_wait'));
    });
});
