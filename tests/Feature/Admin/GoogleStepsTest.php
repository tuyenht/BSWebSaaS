<?php

use App\Modules\Admin\Livewire\Dashboard;
use App\Modules\Admin\Livewire\SeoSettings;
use App\Modules\Admin\Support\GoogleSteps;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Actions\SetPrimaryDomain;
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
 * A website that moved from one domain of its own to another has one main task more, the first: to tell
 * Google about the new address.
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

    expect(ggStored())->toEqual(['marks' => ['s' => false, 'g' => true], 'hidden' => false, 'for' => 'anvinh.test'])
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
        $read += in_array('google_steps', $query->bindings, true) || str_contains($query->sql, 'select "hostname", "is_primary", "failing_since" from "domains"') ? 1 : 0;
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
        $domains += str_contains($query->sql, '"site_id" = ?') && str_contains($query->sql, 'select "hostname", "is_primary", "failing_since" from "domains"') ? 1 : 0;
    });
    $this->actingAs($admin)->get('http://a.test/admin')->assertOk()->assertSee('Đưa website lên Google');

    expect($settings)->toBe(1)->and($domains)->toBe(1);

    // a website that moved: the old address comes in the same two
    ggMoved();
    [$settings, $domains] = [0, 0];
    $this->actingAs($admin)->get('http://a.test/admin')->assertOk()->assertSee('Báo Google website đã đổi địa chỉ');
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

    expect(ggStored())->toEqual(['marks' => ['s' => true, 'g' => false], 'hidden' => false, 'for' => 'anvinh.test'])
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

/** More verified domains of site 1, HTTPS on, none of them the primary one. */
function ggAttach(string ...$hosts): void
{
    foreach ($hosts as $host) {
        DB::connection('pgsql_admin')->table('domains')->insert(['site_id' => 1, 'hostname' => $host, 'kind' => 'custom', 'is_primary' => false, 'verified_at' => now(), 'ssl_status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    }
}

/** Site 1's primary domain is changed the way every screen and command changes it. */
function ggMakePrimary(string $host): void
{
    app(Tenancy::class)->enter(1, fn () => app(SetPrimaryDomain::class)->handle($host));
}

/** Site 1, on anvinhgroup.test beside anvinh.test (its primary one), moved from the first to the second. */
function ggMoved(): void
{
    $admin = DB::connection('pgsql_admin');
    $admin->table('domains')->where('site_id', 1)->where('kind', 'custom')->delete();
    ggOwnDomain('anvinhgroup.test');
    $admin->table('domains')->where('hostname', 'anvinhgroup.test')->update(['ssl_status' => 'active']);
    ggAttach('anvinh.test');
    ggMakePrimary('anvinh.test');
}

/** «Đánh dấu đã xong» on the tell-Google task of site 1. */
function ggTellGoogle(bool $done = true): void
{
    app(Tenancy::class)->enter(1, fn () => app(GoogleSteps::class)->mark('m', $done));
}

/** The markup of the tell-Google task alone. */
function ggMoveRow(string $html): string
{
    expect(preg_match('~data-google-step="m".*?(?=data-google-step="v")~s', $html, $row))->toBe(1);

    return $row[0];
}

it('asks first to tell Google about the new address of a website that moved, on both screens', function (): void {
    $admin = ggMember();
    ggMoved();

    $dashboard = $this->actingAs($admin)->get('http://a.test/admin')->assertOk()->getContent();
    $settings = app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($admin)->test(SeoSettings::class)->html());

    foreach ([$dashboard, $settings] as $html) {
        expect($html)->toContain('Đã xong 0/4 việc chính.');
        preg_match_all('~data-google-step="(\w)"~', $html, $tasks);
        expect($tasks[1])->toBe(['m', 'v', 's', 'g', 'b']);

        $row = ggMoveRow($html);
        expect($row)->toContain('data-done="false"')
            ->toContain('Báo Google website đã đổi địa chỉ')
            ->toContain('Website đã chuyển sang tên miền mới. Báo cho Google để kết quả tìm kiếm trỏ về địa chỉ mới. Google cần khoảng vài tuần để đổi hết kết quả.')
            ->toContain('Chưa làm')
            ->toContain('>anvinhgroup.test → anvinh.test</p>')
            ->toContain('Cả hai địa chỉ phải cùng một tài khoản Google.')
            ->toContain('Mở Search Console')
            ->toContain('Đánh dấu đã xong: Báo Google website đã đổi địa chỉ')
            // the press names the address it was made on
            ->toMatch("~wire:click=\"markGoogleStep\\('m', true, 'anvinh\\.test'\\)\"~")
            ->and(preg_match('~<a href="https://search\.google\.com/search-console"[^>]*target="_blank" rel="noopener"~', $row))->toBe(1)
            ->and(preg_match('~<ol[^>]*>(.*?)</ol>~s', $row, $list))->toBe(1);
        preg_match_all('~<li>(.*?)</li>~s', $list[1], $steps);
        expect($steps[1])->toBe([
            'Trong Search Console, chọn địa chỉ cũ anvinhgroup.test.',
            'Mở Cài đặt › Thay đổi địa chỉ.',
            'Chọn địa chỉ mới anvinh.test rồi bấm xác nhận.',
        ]);
    }
});

it('marks the tell-Google task done and undone, and shows its steps only while it is to be done', function (string $screen): void {
    $admin = ggMember();
    ggMoved();

    app(Tenancy::class)->enter(1, function () use ($admin, $screen): void {
        $page = Livewire::actingAs($admin)->test($screen)
            ->call('markGoogleStep', 'm', true)
            ->assertSee('Đã xong 1/4 việc chính.')
            ->assertSee('Bỏ đánh dấu: Báo Google website đã đổi địa chỉ')
            ->assertSee('anvinhgroup.test → anvinh.test')
            ->assertDontSee('Mở Cài đặt › Thay đổi địa chỉ.')
            ->assertDontSee('Cả hai địa chỉ phải cùng một tài khoản Google.');
        expect(ggMoveRow($page->html()))->toContain('data-done="true"')->toContain('Mở Search Console')->not->toContain('<ol');
    });
    expect(ggStored()['moved'])->toMatchArray(['from' => 'anvinhgroup.test', 'told' => 'anvinh.test']);

    app(Tenancy::class)->enter(1, function () use ($admin, $screen): void {
        Livewire::actingAs($admin)->test($screen)
            ->call('markGoogleStep', 'm', false)
            ->assertSee('Đã xong 0/4 việc chính.')
            ->assertSee('Mở Cài đặt › Thay đổi địa chỉ.');
    });
    expect(ggStored()['moved'])->not->toHaveKey('told')
        ->and(ggStored()['moved']['from'])->toBe('anvinhgroup.test');
})->with(['dashboard' => Dashboard::class, 'settings' => SeoSettings::class]);

it('lets the list of a website that moved be put away only once the tell-Google task is done too', function (string $screen): void {
    $admin = ggMember();
    ggMoved();
    ggSetting('storefront', 'verification', ['google' => ['on' => true, 'token' => str_repeat('a', 24)]]);

    app(Tenancy::class)->enter(1, function () use ($admin, $screen): void {
        Livewire::actingAs($admin)->test($screen)
            ->call('markGoogleStep', 's', true)
            ->call('markGoogleStep', 'g', true)
            ->assertSee('Đã xong 3/4 việc chính.')
            ->assertDontSee('Ẩn danh sách này')
            ->call('hideGoogleSteps')
            ->assertSee('Gửi sitemap cho Google')
            ->call('markGoogleStep', 'm', true)
            ->assertSee('Đã xong cả 4 việc chính.')
            ->assertSee('Ẩn danh sách này')
            ->call('hideGoogleSteps')
            ->assertDontSee('Gửi sitemap cho Google')
            ->assertSee('Hiện lại “Đưa website lên Google”');
    });
    expect(ggStored()['hidden'])->toBeTrue();
})->with(['dashboard' => Dashboard::class, 'settings' => SeoSettings::class]);

it('starts the sitemap and see-on-Google tasks again after a move, and brings a list put away back', function (): void {
    $this->travelTo('2026-12-25 03:04:05');
    $admin = ggMember();
    ggOwnDomain('anvinhgroup.test');
    ggAttach('anvinh.test');
    ggSetting('storefront', 'verification', ['google' => ['on' => true, 'token' => str_repeat('a', 24)]]);
    ggSetting('seo', 'google_steps', ['marks' => ['s' => true, 'g' => true], 'hidden' => true]);

    ggMakePrimary('anvinh.test');

    expect(ggStored())->toEqual(['marks' => ['s' => false, 'g' => false], 'hidden' => false, 'moved' => ['from' => 'anvinhgroup.test', 'at' => '2026-12-25T03:04:05Z']])
        // another website is never touched
        ->and(app(Tenancy::class)->enter(2, fn () => SiteSetting::query()->where('key', 'google_steps')->exists()))->toBeFalse();
    $this->actingAs($admin)->get('http://a.test/admin')->assertOk()->assertSee('Đã xong 1/4 việc chính.');
});

it('keeps the address a move not yet told to Google started from, while it is the website\'s', function (): void {
    ggMoved();
    ggAttach('anvinh-moi.test', 'anvinh-nua.test');

    ggMakePrimary('anvinh-moi.test');
    expect(ggStored()['moved']['from'])->toBe('anvinhgroup.test'); // its results are the ones on Google

    // the first address is gone: the one left just now is the old one
    DB::connection('pgsql_admin')->table('domains')->where('hostname', 'anvinhgroup.test')->delete();
    ggMakePrimary('anvinh-nua.test');
    expect(ggStored()['moved']['from'])->toBe('anvinh-moi.test');
});

it('starts from the address just left once the earlier move is marked done', function (): void {
    ggMoved();
    ggTellGoogle();
    ggAttach('anvinh-moi.test');

    ggMakePrimary('anvinh-moi.test');
    expect(ggStored()['moved']['from'])->toBe('anvinh.test')
        ->and(ggStored()['moved'])->not->toHaveKey('told');

    // told, then back to where that move started: Google is to be told of that too
    ggTellGoogle();
    ggMakePrimary('anvinh.test');
    expect(ggStored()['moved']['from'])->toBe('anvinh-moi.test');
});

it('asks again when the website goes on to another domain by way of the platform\'s address', function (): void {
    $admin = ggMember();
    ggMoved();
    ggTellGoogle();
    ggAttach('anvinh-moi.test');
    ggMakePrimary('a.test');
    ggMakePrimary('anvinh-moi.test');

    // Google knows the address it was told of, so that one is the old address now
    $html = $this->actingAs($admin)->get('http://a.test/admin')->assertOk()->getContent();
    expect(ggMoveRow($html))->toContain('data-done="false"')->toContain('>anvinh.test → anvinh-moi.test</p>');

    ggTellGoogle(false); // nothing marked for this address: what Google was told is kept
    expect(ggStored()['moved'])->toMatchArray(['from' => 'anvinhgroup.test', 'told' => 'anvinh.test']);

    ggTellGoogle();
    expect(ggStored()['moved'])->toMatchArray(['from' => 'anvinh.test', 'told' => 'anvinh-moi.test']);
    $html = $this->actingAs($admin)->get('http://a.test/admin')->assertOk()->getContent();
    expect(ggMoveRow($html))->toContain('data-done="true"')->toContain('>anvinh.test → anvinh-moi.test</p>');
});

it('starts every hand-marked task again on an address reached by way of the platform\'s address', function (string $screen): void {
    $admin = ggMember();
    ggMoved();
    ggSetting('storefront', 'verification', ['google' => ['on' => true, 'token' => str_repeat('a', 24)]]);
    app(Tenancy::class)->enter(1, function () use ($admin, $screen): void {
        Livewire::actingAs($admin)->test($screen)
            ->call('markGoogleStep', 'm', true, 'anvinh.test')
            ->call('markGoogleStep', 's', true, 'anvinh.test')
            ->call('markGoogleStep', 'g', true, 'anvinh.test')
            ->call('hideGoogleSteps')
            ->assertDontSee('Gửi sitemap cho Google');
    });
    ggAttach('anvinh-moi.test');
    ggMakePrimary('a.test');
    ggMakePrimary('anvinh-moi.test');

    app(Tenancy::class)->enter(1, function () use ($admin, $screen): void {
        Livewire::actingAs($admin)->test($screen)
            ->assertSee('Đã xong 1/4 việc chính.')
            ->call('markGoogleStep', 'm', true, 'anvinh-moi.test')
            ->assertSee('Đã xong 2/4 việc chính.')
            ->call('markGoogleStep', 's', true, 'anvinh-moi.test')
            ->call('markGoogleStep', 'g', true, 'anvinh-moi.test')
            // all done here too, yet it was put away on the earlier address, not on this one
            ->assertSee('Đã xong cả 4 việc chính.')
            ->assertSee('Gửi sitemap cho Google');
    });
    expect(ggStored()['hidden'])->toBeFalse();
})->with(['dashboard' => Dashboard::class, 'settings' => SeoSettings::class]);

it('counts the marks again once the website is back on the address they were set for', function (): void {
    $admin = ggMember();
    ggMoved();
    ggSetting('storefront', 'verification', ['google' => ['on' => true, 'token' => str_repeat('a', 24)]]);
    ggAttach('anvinh-moi.test');
    $mark = fn (string $step, string $shown) => app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($admin)->test(Dashboard::class)->call('markGoogleStep', $step, true, $shown));
    $mark('m', 'anvinh.test');
    $mark('s', 'anvinh.test');
    $mark('g', 'anvinh.test');

    ggMakePrimary('a.test');
    ggMakePrimary('anvinh-moi.test');
    $mark('m', 'anvinh-moi.test'); // nothing else is marked there, so the earlier marks are still kept
    ggMakePrimary('a.test');
    ggMakePrimary('anvinh.test');

    $this->actingAs($admin)->get('http://a.test/admin')->assertOk()->assertSee('Đã xong 3/4 việc chính.');
});

it('marks nothing from a page that still shows the address the website went by before', function (): void {
    $admin = ggMember();
    ggMoved();
    ggAttach('anvinh-moi.test');
    ggMakePrimary('anvinh-moi.test');
    $before = ggStored();

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        $page = Livewire::actingAs($admin)->test(Dashboard::class);
        foreach (['m', 's', 'g'] as $step) {
            $page->call('markGoogleStep', $step, true, 'anvinh.test')->assertSee('anvinhgroup.test → anvinh-moi.test')->assertSee('Đã xong 0/4 việc chính.');
        }
    });
    expect(ggStored())->toEqual($before);
});

it('writes a domain name with diacritics the way people read it', function (): void {
    $admin = ggMember();
    ggOwnDomain('xn--bo-sn-xob2903c.vn');
    DB::connection('pgsql_admin')->table('domains')->where('hostname', 'xn--bo-sn-xob2903c.vn')->update(['ssl_status' => 'active']);
    ggAttach('anvinh.test');
    ggMakePrimary('anvinh.test');

    $html = $this->actingAs($admin)->get('http://a.test/admin')->assertOk()->getContent();
    expect(ggMoveRow($html))->toContain('bảo-sơn.vn → anvinh.test')->not->toContain('xn--');

    ggMakePrimary('xn--bo-sn-xob2903c.vn');
    $this->actingAs($admin)->get('http://a.test/admin')->assertOk()->assertSee(__('admin.gsteps.g_open_aria', ['domain' => 'bảo-sơn.vn']));
});

it('keeps the mark when only the spelling of the new address changes', function (): void {
    $admin = ggMember();
    ggMoved();
    ggTellGoogle();
    ggAttach('www.anvinh.test');
    ggMakePrimary('www.anvinh.test');

    $html = $this->actingAs($admin)->get('http://a.test/admin')->assertOk()->getContent();
    expect(ggMoveRow($html))->toContain('data-done="true"')->toContain('>anvinhgroup.test → www.anvinh.test</p>');
});

it('has nothing to tell Google when the website goes back before the move was marked done', function (string $back): void {
    $admin = ggMember();
    ggMoved();
    if ($back !== 'anvinhgroup.test') {
        ggAttach($back);
    }
    ggSetting('seo', 'google_steps', ['marks' => ['s' => true] + ggStored()['marks']] + ggStored());

    ggMakePrimary($back);

    expect(ggStored())->toEqual(['marks' => ['s' => false, 'g' => false], 'hidden' => false]);
    $this->actingAs($admin)->get('http://a.test/admin')->assertOk()
        ->assertSee('Đã xong 0/3 việc chính.')
        ->assertDontSee('Báo Google website đã đổi địa chỉ');
})->with(['the same spelling' => 'anvinhgroup.test', 'its www spelling' => 'www.anvinhgroup.test']);

it('notes nothing for a move from or to the platform\'s subdomain, or between the two spellings of a name', function (): void {
    ggAttach('anvinh.test', 'www.anvinh.test');

    foreach (['anvinh.test', 'www.anvinh.test', 'a.test'] as $host) {
        ggMakePrimary($host);
        expect(ggStored())->toBeNull();
    }
});

it('shows the list as for any other website, and refuses the mark, while the tell-Google task has no use', function (Closure $change, string $says, string $screen): void {
    $admin = ggMember();
    ggMoved();
    $change();
    $before = ggStored();

    app(Tenancy::class)->enter(1, function () use ($admin, $says, $screen): void {
        Livewire::actingAs($admin)->test($screen)
            ->assertSee($says)
            ->assertDontSee('Báo Google website đã đổi địa chỉ')
            ->call('markGoogleStep', 'm', true)
            ->assertSee($says);
    });
    expect(ggStored())->toEqual($before);
})->with([
    'the old name was removed' => [fn () => DB::connection('pgsql_admin')->table('domains')->where('hostname', 'anvinhgroup.test')->delete(), 'Đã xong 0/3 việc chính.'],
    'the old name is no longer verified' => [fn () => DB::connection('pgsql_admin')->table('domains')->where('hostname', 'anvinhgroup.test')->update(['verified_at' => null]), 'Đã xong 0/3 việc chính.'],
    'the old name is another website\'s now' => [fn () => DB::connection('pgsql_admin')->table('domains')->where('hostname', 'anvinhgroup.test')->update(['site_id' => 2]), 'Đã xong 0/3 việc chính.'],
    'the primary is the old name in its www spelling' => [function (): void {
        DB::connection('pgsql_admin')->table('domains')->where('hostname', 'anvinh.test')->update(['hostname' => 'www.anvinhgroup.test']);
    }, 'Đã xong 0/3 việc chính.'],
    'the website never moved' => [fn () => ggSetting('seo', 'google_steps', ['marks' => ['s' => false, 'g' => false], 'hidden' => false]), 'Đã xong 0/3 việc chính.'],
    'the website is back on the platform\'s address' => [fn () => ggMakePrimary('a.test'), 'Cần tên miền riêng trước.'],
    'the website is hidden from Google' => [fn () => ggSetting('seo', 'config', ['indexable' => false]), 'Website đang ẩn với Google.'],
])->with(['dashboard' => Dashboard::class, 'settings' => SeoSettings::class]);

it('keeps the tell-Google mark from a member who does not run the settings', function (): void {
    $member = ggMember(['entries.view']);
    ggMoved();

    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($member)->test(Dashboard::class)->call('markGoogleStep', 'm', true)->assertForbidden());
    expect(ggStored()['moved'])->not->toHaveKey('told');
});

it('writes an odd stored address as text', function (): void {
    $admin = ggMember();
    ggOwnDomain();
    ggAttach('<b>x</b>.test');
    ggSetting('seo', 'google_steps', ['moved' => ['from' => '<b>x</b>.test']]);

    $this->actingAs($admin)->get('http://a.test/admin')->assertOk()
        ->assertSee('<b>x</b>.test → anvinh.test')
        ->assertDontSeeHtml('<b>x</b>');

    ggSetting('seo', 'google_steps', ['moved' => ['from' => ['x'], 'told' => 'anvinh.test']]);
    $this->actingAs($admin)->get('http://a.test/admin')->assertOk()->assertSee('Đã xong 0/3 việc chính.');
});

it('notes and marks a move without a purge for the note itself, the site\'s row locked before the marks', function (): void {
    $admin = ggMember();
    ggOwnDomain('anvinhgroup.test');
    ggAttach('anvinh.test');
    $edge = edgeCacheRecorder();
    ggMakePrimary('anvinh.test');
    $moved = count($edge->calls); // the change of the primary domain purges, once

    $locks = [];
    DB::listen(function ($query) use (&$locks): void {
        if (preg_match('~from "(sites|site_settings)".* for (key share|update)$~', $query->sql, $m) === 1) {
            $locks[] = $m[1];
        }
    });
    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($admin)->test(Dashboard::class)->call('markGoogleStep', 'm', true));

    expect($moved)->toBe(1)
        ->and($edge->calls)->toHaveCount(1)
        ->and($locks)->toBe(['sites', 'site_settings']);
});
