<?php

use App\Modules\Tenancy\Context\SiteResolver;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\Domain;
use App\Modules\Tenancy\Models\SiteSetting;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\StorefrontCards;

/*
 * A link pasted with one of the website's own verified hostnames is printed as a path on the page the
 * visitor gets; the stored body is never changed, and another website's address stays absolute.
 */

beforeEach(function (): void {
    StorefrontCards::reset();
    StorefrontCards::pinMediaConfig();
    $this->siteId = StorefrontCards::site();
    Domain::query()->where('site_id', $this->siteId)->update(['is_primary' => false]);
    Domain::query()->create(['site_id' => $this->siteId, 'hostname' => 'mau.example.vn', 'kind' => 'custom', 'is_primary' => true, 'verified_at' => now()]);
    app(SiteResolver::class)->forgetSite($this->siteId);
    $this->body = '<p><a href="https://mau.platform.test/tin-tuc/abc?x=1#f">own subdomain</a> '
        .'<a href="https://other-site.example.com/tin-tuc/abc">another site</a></p>';
});

it('prints a link to the platform subdomain as a path while the custom domain is primary', function (): void {
    app(Tenancy::class)->enter($this->siteId, fn () => StorefrontCards::page('/gioi-thieu', 'Giới thiệu', [
        ['type' => 'richtext_html', 'props' => ['html' => $this->body]],
    ]));

    $html = $this->get('https://mau.example.vn/gioi-thieu')->assertOk()->getContent();

    expect($html)->toContain('href="/tin-tuc/abc?x=1#f"')
        ->and($html)->not->toContain('https://mau.platform.test/tin-tuc/abc');
});

it('keeps a link to another website absolute and the canonical address in full', function (): void {
    app(Tenancy::class)->enter($this->siteId, fn () => StorefrontCards::page('/gioi-thieu', 'Giới thiệu', [
        ['type' => 'richtext_html', 'props' => ['html' => $this->body]],
    ]));

    $html = $this->get('https://mau.example.vn/gioi-thieu')->assertOk()->getContent();

    expect($html)->toContain('href="https://other-site.example.com/tin-tuc/abc"')
        ->and($html)->toContain('<link rel="canonical" href="https://mau.example.vn/gioi-thieu"');
});

it('prints a button link that names the platform subdomain as a path', function (): void {
    app(Tenancy::class)->enter($this->siteId, fn () => StorefrontCards::page('/gioi-thieu', 'Giới thiệu', [
        ['type' => 'cta', 'props' => [
            'heading' => 'Liên hệ', 'button_label' => 'Xem',
            'button_url_do' => ['k' => 'url', 'url' => 'https://mau.platform.test/lien-he?a=1#form', 'blank' => false],
        ]],
    ]));

    $html = $this->get('https://mau.example.vn/gioi-thieu')->assertOk()->getContent();

    expect($html)->toContain('href="/lien-he?a=1#form"')
        ->and($html)->not->toContain('https://mau.platform.test/lien-he');
});

it('costs no host lookup on a page with no absolute link of its own', function (): void {
    app(Tenancy::class)->enter($this->siteId, fn () => StorefrontCards::page('/gioi-thieu', 'Giới thiệu', [
        ['type' => 'richtext_html', 'props' => ['html' => '<p><a href="/lien-he">x</a></p>']],
    ]));
    app(SiteResolver::class)->forgetSite($this->siteId);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->get('https://mau.example.vn/gioi-thieu')->assertOk();
    $listings = collect(DB::getQueryLog())->filter(fn (array $q): bool => str_contains((string) $q['query'], '"verified_at" is not null') && str_contains((string) $q['query'], 'order by "id"'))->count();

    expect($listings)->toBe(0);
});

it('looks the hosts up once per request, never once per link', function (): void {
    $links = implode('', array_map(fn (int $i): string => '<a href="https://mau.platform.test/p'.$i.'">x</a>', range(1, 20)));
    app(Tenancy::class)->enter($this->siteId, fn () => StorefrontCards::page('/gioi-thieu', 'Giới thiệu', [
        ['type' => 'richtext_html', 'props' => ['html' => '<p>'.$links.'</p>']],
    ]));
    $this->get('https://mau.example.vn/gioi-thieu')->assertOk(); // warm the host cache

    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->get('https://mau.example.vn/gioi-thieu')->assertOk();
    $domainQueries = collect(DB::getQueryLog())->filter(fn (array $q): bool => str_contains((string) $q['query'], '"domains"'))->count();

    expect($domainQueries)->toBeLessThanOrEqual(2);
});

/** @param  array<string, mixed>  $value */
function ownHostSetting(int $siteId, string $group, string $key, array $value): void
{
    app(Tenancy::class)->enter($siteId, fn () => SiteSetting::query()->updateOrCreate(
        ['group_name' => $group, 'key' => $key],
        ['value' => $value],
    ));
}

it('prints a "view all" link on the own host as a path and leaves another host absolute', function (string $url, string $expected): void {
    app(Tenancy::class)->enter($this->siteId, function () use ($url): void {
        $services = StorefrontCards::category('Dịch vụ', 'dich-vu');
        StorefrontCards::post($services, 'Gia công CNC', 'gia-cong-cnc', CarbonImmutable::parse('2026-10-01 08:00', 'UTC'), [], 'Phay, tiện.');
        StorefrontCards::page('/gioi-thieu', 'Giới thiệu', [
            ['type' => 'entry_grid', 'props' => ['taxonomy_slug' => 'dich-vu', 'variant' => 'icon-cards', 'view_all_label' => 'Xem tất cả', 'view_all_url' => $url]],
        ]);
    });

    $html = $this->get('https://mau.example.vn/gioi-thieu')->assertOk()->getContent();

    expect($html)->toContain('<a class="sf-view-all__link" href="'.$expected.'">Xem tất cả</a>');
})->with([
    'own host' => ['https://mau.platform.test/dich-vu?p=2#top', '/dich-vu?p=2#top'],
    'other host' => ['https://other-site.example.com/dich-vu', 'https://other-site.example.com/dich-vu'],
]);

it('prints a top-bar link on the own host as a path and leaves another host absolute', function (string $url, string $expected): void {
    app(Tenancy::class)->enter($this->siteId, fn () => StorefrontCards::page('/gioi-thieu', 'Giới thiệu', [
        ['type' => 'richtext_html', 'props' => ['html' => '<p>x</p>']],
    ]));
    ownHostSetting($this->siteId, 'storefront', 'header', ['top_bar' => ['items' => [['kind' => 'link', 'text' => 'Liên kết nhanh', 'url' => $url]]]]);

    $html = $this->get('https://mau.example.vn/gioi-thieu')->assertOk()->getContent();

    expect($html)->toContain('href="'.$expected.'"')
        ->and($html)->toContain('Liên kết nhanh');
})->with([
    'own host' => ['https://mau.platform.test/lien-he?a=1', '/lien-he?a=1'],
    'other host' => ['https://other-site.example.com/lien-he', 'https://other-site.example.com/lien-he'],
]);

it('prints floating-contact links on the own host as paths and leaves other hosts and channels alone', function (): void {
    app(Tenancy::class)->enter($this->siteId, fn () => StorefrontCards::page('/gioi-thieu', 'Giới thiệu', [
        ['type' => 'richtext_html', 'props' => ['html' => '<p>x</p>']],
    ]));
    ownHostSetting($this->siteId, 'storefront', 'floating_contact', [
        'enabled' => true, 'theme' => 'vertical', 'position' => 'right', 'offset_x' => 20, 'offset_y' => 24,
        'channels' => [
            ['key' => 'c1', 'on' => true, 'value' => 'https://mau.platform.test/bao-gia?x=1', 'name' => 'Báo giá', 'icon' => 'ri-global-line'],
            ['key' => 'c2', 'on' => true, 'value' => 'https://other-site.example.com/bao-gia', 'name' => 'Khác', 'icon' => 'ri-global-line'],
            ['key' => 'phone', 'on' => true, 'value' => '0912345678'],
            ['key' => 'zalo', 'on' => true, 'value' => '0912345678'],
        ],
    ]);

    $html = $this->get('https://mau.example.vn/gioi-thieu')->assertOk()->getContent();

    expect($html)->toContain('href="/bao-gia?x=1"')
        ->and($html)->not->toContain('https://mau.platform.test/bao-gia')
        ->and($html)->toContain('href="https://other-site.example.com/bao-gia"')
        ->and($html)->toContain('href="tel:')
        ->and($html)->toContain('href="https://zalo.me/');
});
