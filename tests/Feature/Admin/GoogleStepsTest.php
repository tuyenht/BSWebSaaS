<?php

use App\Modules\Admin\Livewire\Dashboard;
use App\Modules\Admin\Livewire\SeoSettings;
use App\Modules\Admin\Support\GoogleSteps;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * «Đưa website lên Google» on «Tổng quan» and at the top of «Google & mạng xã hội» (one partial,
 * GoogleSteps + ManagesGoogleSteps). Verifying with Google and adding Bing are done once their codes
 * are saved in «Tích hợp & Theo dõi»; sending the sitemap and seeing the website on Google are marked
 * by hand (seo / google_steps); the list may be put away only once the three main tasks are done.
 * Only whoever runs the website's settings sees it or changes it.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
});

afterEach(function (): void {
    Livewire::flushState();
});

/** A member of site 1 holding $permissions, with the «Bắt đầu» list put away (so the dashboard shows the Google list). */
function ggMember(array $permissions = ['settings.manage', 'entries.view']): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'role-'.md5(implode(',', $permissions)), $permissions));
    $user->forceFill(['preferences' => ['dashboard' => ['start_hidden' => ['SITEA000000000000000000001' => true]]]])->save();

    return $user->fresh() ?? $user;
}

/** Site 1 gets its own domain as the primary one (the platform's address stays). */
function ggOwnDomain(string $host = 'anvinh.test'): void
{
    $admin = DB::connection('pgsql_admin');
    $admin->table('domains')->where('site_id', 1)->update(['is_primary' => false]);
    $admin->table('domains')->insert(['site_id' => 1, 'hostname' => $host, 'kind' => 'custom', 'is_primary' => true, 'verified_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
}

/** @param array<string, mixed> $value */
function ggSetting(string $group, string $key, array $value): void
{
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->updateOrCreate(['group_name' => $group, 'key' => $key], ['value' => $value]));
}

/** @return array<string, mixed>|null */
function ggStored(): ?array
{
    return app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->where('group_name', 'seo')->where('key', 'google_steps')->first()?->value);
}

it('asks for an own domain first while the website runs only on the platform address', function (): void {
    $admin = ggMember(['settings.manage', 'entries.view', 'domains.view', 'domains.manage']);

    $this->actingAs($admin)->get('http://a.test/admin')->assertOk()
        ->assertSee('Đưa website lên Google')
        ->assertSee('Cần tên miền riêng trước.')
        ->assertSee('Gắn tên miền')
        ->assertDontSee('Gửi sitemap cho Google');

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(SeoSettings::class)
            ->assertSee('Cần tên miền riêng trước.')
            ->assertDontSee('Gửi sitemap cho Google');
    });
});

it('lists the four tasks on the primary domain, verify and Bing done from the saved codes', function (): void {
    $admin = ggMember();
    ggOwnDomain();

    $page = $this->actingAs($admin)->get('http://a.test/admin')->assertOk()
        ->assertSee('Đã xong 0/3 việc chính.')
        ->assertSee('https://anvinh.test/sitemap.xml')
        ->assertSee('Nhập mã xác minh')
        ->assertSee('Nhập mã Bing')
        ->assertSeeHtml('href="https://www.google.com/search?q=site:anvinh.test"')
        ->assertSeeHtml('href="https://search.google.com/search-console/sitemaps?resource_id=sc-domain%3Aanvinh.test"')
        ->assertDontSee('Ẩn danh sách này');
    expect(substr_count($page->getContent(), 'Đánh dấu đã xong:'))->toBe(2)
        ->and(preg_match_all('~<a href="https://(www\.google\.com|search\.google\.com)/[^"]*"[^>]*target="_blank" rel="noopener"~', $page->getContent()))->toBe(2);

    // a code switched off, or one of the wrong shape, does not count
    ggSetting('storefront', 'verification', ['google' => ['on' => false, 'token' => str_repeat('a', 24)], 'bing' => ['on' => true, 'token' => 'short']]);
    $this->actingAs($admin)->get('http://a.test/admin')->assertSee('Đã xong 0/3 việc chính.')->assertDontSee('Xem mã');

    ggSetting('storefront', 'verification', ['google' => ['on' => true, 'token' => str_repeat('a', 24)], 'bing' => ['on' => true, 'token' => str_repeat('b', 16)]]);
    $html = $this->actingAs($admin)->get('http://a.test/admin')->assertOk()
        ->assertSee('Đã xong 1/3 việc chính.')
        ->assertSee('Xem mã')
        ->assertDontSee('Nhập mã xác minh')
        ->assertDontSee('Nhập mã Bing')
        // verified by the code: Google knows the website by its address, not as a whole domain
        ->assertSeeHtml('href="https://search.google.com/search-console/sitemaps?resource_id=https%3A%2F%2Fanvinh.test%2F"')
        ->getContent();
    expect($html)->toContain('data-google-step="v" data-done="true"')
        ->and($html)->toContain('data-google-step="b" data-done="true"')
        ->and($html)->toContain('data-google-step="s" data-done="false"');
});

it('opens the property of the domain without www, and of the address with it', function (): void {
    expect(GoogleSteps::searchConsoleUrl('www.anvinh.test', false))->toBe('https://search.google.com/search-console/sitemaps?resource_id=sc-domain%3Aanvinh.test')
        ->and(GoogleSteps::searchConsoleUrl('www.anvinh.test', true))->toBe('https://search.google.com/search-console/sitemaps?resource_id=https%3A%2F%2Fwww.anvinh.test%2F');
});

it('marks and unmarks the sitemap and see-on-Google tasks, for this website only', function (): void {
    $admin = ggMember();
    ggOwnDomain();

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(Dashboard::class)
            ->call('markGoogleStep', 's', true)
            ->assertSee('Đã xong 1/3 việc chính.')
            ->assertSee('Bỏ đánh dấu: Gửi sitemap cho Google')
            ->call('markGoogleStep', 'g', true)
            ->assertSee('Đã xong 2/3 việc chính.')
            ->call('markGoogleStep', 's', false)
            ->assertSee('Đã xong 1/3 việc chính.')
            // verify and Bing follow the saved codes, never a mark
            ->call('markGoogleStep', 'v', true)
            ->assertNotFound();
    });

    expect(ggStored())->toEqual(['marks' => ['s' => false, 'g' => true], 'hidden' => false])
        ->and(app(Tenancy::class)->enter(2, fn () => SiteSetting::query()->where('key', 'google_steps')->exists()))->toBeFalse();

    // the settings page reads the same marks
    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(SeoSettings::class)
            ->assertSee('Đã xong 1/3 việc chính.')
            ->assertSee('Bỏ đánh dấu: Xem website đã lên Google chưa');
    });
});

it('lets the list be put away only once the three main tasks are done, and brings it back', function (): void {
    $admin = ggMember();
    ggOwnDomain();
    ggSetting('seo', 'google_steps', ['marks' => ['s' => true, 'g' => true]]);

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        // two of three: no «Ẩn danh sách này», and a forged call puts nothing away
        Livewire::actingAs($admin)->test(Dashboard::class)
            ->assertSee('Đã xong 2/3 việc chính.')
            ->assertDontSee('Ẩn danh sách này')
            ->call('hideGoogleSteps')
            ->assertSee('Gửi sitemap cho Google');
    });
    expect(ggStored()['hidden'] ?? false)->toBeFalse();

    ggSetting('storefront', 'verification', ['google' => ['on' => true, 'token' => str_repeat('a', 24)]]);
    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(Dashboard::class)
            ->assertSee('Đã xong cả 3 việc chính.')
            ->assertSee('Google sẽ tự cập nhật khi bạn đăng bài mới.')
            ->assertSee('Ẩn danh sách này')
            ->call('hideGoogleSteps')
            ->assertDontSee('Gửi sitemap cho Google')
            ->assertSee('Đã ẩn danh sách. Mở lại ở thẻ "Cần giúp?".')
            ->assertSet('toastUndoAction', 'showGoogleSteps')
            ->assertSee('Hiện lại “Đưa website lên Google”');

        Livewire::actingAs($admin)->test(SeoSettings::class)
            ->assertDontSee('Gửi sitemap cho Google')
            ->assertSee('Hiện lại “Đưa website lên Google”')
            ->call('showGoogleSteps')
            ->assertSee('Gửi sitemap cho Google');
    });
    expect(ggStored()['hidden'])->toBeFalse();
});

it('says the website is hidden from Google, the settings page following its switch before saving', function (): void {
    $admin = ggMember();
    ggOwnDomain();
    ggSetting('seo', 'config', ['indexable' => false]);

    $this->actingAs($admin)->get('http://a.test/admin')->assertOk()
        ->assertSee('Website đang ẩn với Google.')
        ->assertSee('Mở cài đặt Google')
        ->assertDontSee('Gửi sitemap cho Google');

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(SeoSettings::class)
            ->assertSee('Bật lại công tắc “Cho Google tìm thấy website” ở nhóm “Cho Google tìm thấy” bên dưới rồi làm tiếp các việc còn lại.', false)
            ->assertDontSee('Mở cài đặt Google')
            ->call('toggleIndexable')
            ->assertSee('Gửi sitemap cho Google');
    });
});

it('shows «Thử lại» when the list cannot be read, and keeps the page up', function (): void {
    $admin = ggMember();
    ggOwnDomain();

    $broken = true;
    DB::listen(function ($query) use (&$broken): void {
        if ($broken && in_array('google_steps', $query->bindings, true)) {
            throw new QueryException('pgsql', $query->sql, [], new RuntimeException('connection lost'));
        }
    });

    $this->actingAs($admin)->get('http://a.test/admin')->assertOk()
        ->assertSee('Chưa tải được danh sách việc.')
        ->assertSee('Thử lại')
        ->assertSee(__('dash.help_title'));

    app(Tenancy::class)->enter(1, function () use ($admin, &$broken): void {
        $page = Livewire::actingAs($admin)->test(Dashboard::class)->assertSee('Chưa tải được danh sách việc.');
        $broken = false;
        $page->call('retryGoogleSteps')
            ->assertDontSee('Chưa tải được danh sách việc.')
            ->assertSee('Gửi sitemap cho Google');
    });
});

it('keeps the list from a member who does not run the settings', function (): void {
    $member = ggMember(['entries.view']);
    ggOwnDomain();

    $this->actingAs($member)->get('http://a.test/admin')->assertOk()->assertDontSee('Đưa website lên Google');

    app(Tenancy::class)->enter(1, function () use ($member): void {
        foreach ([['markGoogleStep', 's', true], ['hideGoogleSteps'], ['showGoogleSteps'], ['retryGoogleSteps'], ['sitemapCopied', true]] as $call) {
            Livewire::actingAs($member)->test(Dashboard::class)->call(...$call)->assertForbidden();
        }
    });
    expect(ggStored())->toBeNull();
});

it('waits while the «Bắt đầu» list shows, then reads in two statements', function (): void {
    $fresh = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($fresh, 'role-fresh', ['settings.manage', 'entries.view']));
    ggOwnDomain();

    $read = 0;
    DB::listen(function ($query) use (&$read): void {
        $read += in_array('google_steps', $query->bindings, true) || str_contains($query->sql, 'select "hostname", "kind" from "domains"') ? 1 : 0;
    });
    $this->actingAs($fresh)->get('http://a.test/admin')->assertOk()
        ->assertSee(__('dash.start_title'))
        ->assertDontSee('Đưa website lên Google');
    expect($read)->toBe(0); // nothing is read for a card that does not show

    $admin = ggMember();
    $this->actingAs($admin)->get('http://a.test/admin')->assertOk(); // the permission and settings caches fill
    $settings = 0;
    $domains = 0;
    DB::listen(function ($query) use (&$settings, &$domains): void {
        $settings += in_array('google_steps', $query->bindings, true) ? 1 : 0;
        $domains += str_contains($query->sql, 'from "domains"') && str_contains($query->sql, '"failing_since" is null') && str_contains($query->sql, 'select "hostname", "kind" from "domains"') ? 1 : 0;
    });
    $this->actingAs($admin)->get('http://a.test/admin')->assertOk()->assertSee('Đưa website lên Google');

    expect($settings)->toBe(1)->and($domains)->toBe(1);
});

it('tells the member when the sitemap address is copied, and gives it to copy by hand when it is not', function (): void {
    $admin = ggMember();
    ggOwnDomain();

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(SeoSettings::class)
            ->call('sitemapCopied', true)
            ->assertSee('Đã sao chép địa chỉ sitemap.')
            ->call('sitemapCopied', false)
            ->assertSee('Chưa sao chép được — bôi đen rồi chép tay: https://anvinh.test/sitemap.xml')
            ->assertSet('toastTone', 'error');
    });
});

/** The markup of the sitemap task alone. */
function ggSitemapRow(string $html): string
{
    expect(preg_match('~data-google-step="s".*?(?=data-google-step="g")~s', $html, $row))->toBe(1);

    return $row[0];
}

it('asks for the sitemap switch instead of an address while «Tạo sitemap.xml tự động» is off, on both screens', function (): void {
    $admin = ggMember();
    ggOwnDomain();
    ggSetting('seo', 'config', ['sitemap' => false]);

    $dashboard = $this->actingAs($admin)->get('http://a.test/admin')->assertOk()->getContent();
    $settings = app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($admin)->test(SeoSettings::class)->html());

    foreach ([$dashboard, $settings] as $html) {
        $row = ggSitemapRow($html);
        expect($row)->toContain('Gửi sitemap cho Google')
            ->toContain('Sitemap đang tắt nên chưa có địa chỉ để gửi cho Google. Bật “Tạo sitemap.xml tự động” trước, rồi quay lại làm việc này.')
            ->toContain('Chờ bật sitemap')
            ->toContain('text-warning-text')
            ->toContain('aria-label="Bật sitemap: mở công tắc “Tạo sitemap.xml tự động”"')
            ->not->toContain('Chưa làm')
            ->not->toContain('sitemap.xml</p>')
            ->not->toContain('sitemapCopied')
            ->not->toContain('search.google.com')
            ->not->toContain('markGoogleStep');
    }
    expect(ggSitemapRow($dashboard))->toContain('href="http://a.test/admin/settings/seo#sitemap"')
        ->and(ggSitemapRow($settings))->toContain("\$dispatch('seo-show-sitemap')")
        ->and($settings)->toContain('x-on:seo-show-sitemap="showSitemap()"')
        ->toContain('id="seo-sitemap"');
});

it('leads each task of the list to the field or switch it is about', function (): void {
    $admin = ggMember();
    ggOwnDomain();

    $dashboard = $this->actingAs($admin)->get('http://a.test/admin')->assertOk()->getContent();

    expect($dashboard)->toContain('href="http://a.test/admin/settings/integrations#google-search-console"')
        ->toContain('href="http://a.test/admin/settings/integrations#bing-webmaster"');

    $this->actingAs($admin)->get('http://a.test/admin/settings/integrations')->assertOk()
        ->assertSeeHtml('data-jump="google-search-console"')->assertSeeHtml('data-jump="bing-webmaster"')
        ->assertSeeHtml('data-jump="site-verification"')->assertSeeHtml('data-jump="ga4"');
});

it('opens the settings page at its first group, with the sitemap switch marked as a place', function (): void {
    $admin = ggMember();
    ggOwnDomain();
    ggSetting('seo', 'config', ['sitemap' => false]);

    $this->actingAs($admin)->get('http://a.test/admin/settings/seo?open=sitemap')->assertOk()
        ->assertSeeHtml("open: 'google'")
        ->assertDontSeeHtml('x-init="showSitemap()"')
        ->assertSeeHtml('data-jump="sitemap"')
        ->assertSeeHtml('data-jump="google-indexing"')
        ->assertSeeHtml('data-jump="share-image"');
});

it('counts a marked sitemap task as not done while the sitemap is off, and keeps the mark', function (): void {
    $admin = ggMember();
    ggOwnDomain();
    ggSetting('storefront', 'verification', ['google' => ['on' => true, 'token' => str_repeat('a', 24)]]);
    ggSetting('seo', 'google_steps', ['marks' => ['s' => true, 'g' => true], 'hidden' => true]);
    ggSetting('seo', 'config', ['sitemap' => false]);

    $html = $this->actingAs($admin)->get('http://a.test/admin')->assertOk()
        ->assertSee('Đã xong 2/3 việc chính.')
        ->assertDontSee('Đã xong cả 3 việc chính.')
        ->assertDontSee('Ẩn danh sách này')
        ->getContent();
    expect($html)->toContain('data-google-step="s" data-done="false"'); // put away before, shown again

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(Dashboard::class)
            ->call('markGoogleStep', 's', false)
            ->call('hideGoogleSteps')
            ->assertSee('Chờ bật sitemap');
    });
    expect(ggStored())->toEqual(['marks' => ['s' => true, 'g' => true], 'hidden' => true]);

    ggSetting('seo', 'config', ['sitemap' => true]);
    $this->actingAs($admin)->get('http://a.test/admin')->assertOk()
        ->assertDontSee('Gửi sitemap cho Google')
        ->assertDontSee('Chờ bật sitemap'); // done again, so put away again
});

it('follows the sitemap switch of the draft, and marks nothing while the row shows it off', function (): void {
    $admin = ggMember();
    ggOwnDomain();
    ggSetting('seo', 'google_steps', ['marks' => ['s' => true]]);

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(SeoSettings::class)
            ->assertSee('Đã xong 1/3 việc chính.')
            ->assertSee('https://anvinh.test/sitemap.xml')
            ->call('toggleSitemap')
            ->assertSee('Chờ bật sitemap')
            ->assertSee('Đã xong 0/3 việc chính.')
            ->assertDontSee('https://anvinh.test/sitemap.xml')
            ->call('markGoogleStep', 's', false)
            ->call('toggleSitemap')
            ->assertDontSee('Chờ bật sitemap')
            ->assertSee('Đã xong 1/3 việc chính.')
            ->assertSee('Bỏ đánh dấu: Gửi sitemap cho Google');
    });
    expect(ggStored()['marks']['s'])->toBeTrue();

    // stored off, on in the draft: the row is back at once, with its mark
    ggSetting('seo', 'config', ['sitemap' => false]);
    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(SeoSettings::class)
            ->assertSee('Đã xong 0/3 việc chính.')
            ->call('toggleSitemap')
            ->assertSee('Đã xong 1/3 việc chính.')
            ->assertSee('Bỏ đánh dấu: Gửi sitemap cho Google');
    });
});

it('purges nothing at the edge when the list is marked, put away or brought back', function (): void {
    $admin = ggMember();
    ggOwnDomain();
    ggSetting('storefront', 'verification', ['google' => ['on' => true, 'token' => str_repeat('a', 24)]]);
    $edge = edgeCacheRecorder();

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(Dashboard::class)
            ->call('markGoogleStep', 's', true)
            ->call('markGoogleStep', 'g', true)
            ->call('hideGoogleSteps')
            ->call('showGoogleSteps')
            ->call('markGoogleStep', 'g', false);
    });

    expect(ggStored())->toEqual(['marks' => ['s' => true, 'g' => false], 'hidden' => false])
        ->and($edge->calls)->toBe([]);

    // the recorder does see a write a visitor's page reads
    ggSetting('seo', 'config', ['template' => '%tieu-de%']);
    expect($edge->calls)->toHaveCount(1)->and($edge->calls[0][0])->toBe('hosts');
});

it('puts the list away from the settings page as its draft shows it, and moves the focus after each action', function (): void {
    $admin = ggMember();
    ggOwnDomain();
    ggSetting('seo', 'config', ['indexable' => false]);
    ggSetting('seo', 'google_steps', ['marks' => ['s' => true, 'g' => true]]);
    ggSetting('storefront', 'verification', ['google' => ['on' => true, 'token' => str_repeat('a', 24)]]);

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        // stored: hidden from Google; the draft turns it back on, so the list is done and «Ẩn danh sách này» acts
        Livewire::actingAs($admin)->test(SeoSettings::class)
            ->assertDontSee('Ẩn danh sách này')
            ->call('toggleIndexable')
            ->assertSee('Ẩn danh sách này')
            ->call('hideGoogleSteps')
            ->assertDispatched('seo-gg-focus', id: 'asf-h-gg-show')
            ->assertSeeHtml('id="asf-h-gg-show"')
            ->call('showGoogleSteps')
            ->assertDispatched('seo-gg-focus', id: 'asf-h-gg')
            ->call('retryGoogleSteps')
            ->assertDispatched('seo-gg-focus', id: 'asf-h-gg');
    });
    expect(ggStored()['hidden'])->toBeFalse();

    ggSetting('seo', 'config', ['indexable' => true]);
    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(Dashboard::class)
            ->call('hideGoogleSteps')
            ->assertDispatched('dash-focus', id: 'tq-gg-show')
            ->assertSeeHtml('id="tq-gg-show"')
            ->call('showGoogleSteps')
            ->assertDispatched('dash-focus', id: 'tq-h-gg')
            ->call('retryGoogleSteps')
            ->assertDispatched('dash-focus', id: 'tq-h-gg');
    });
});
