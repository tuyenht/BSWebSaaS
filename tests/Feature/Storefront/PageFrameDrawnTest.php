<?php

declare(strict_types=1);

use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Storefront\Support\TermsPageLink;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Models\SiteProfile;
use App\Modules\Tenancy\Models\SiteSetting;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\StorefrontCards;

/*
 * A page drawn in a frame of its own on a real website: its header and footer come from that website's settings
 * alone, and cost no query more than the website's own.
 */

beforeEach(function (): void {
    StorefrontCards::reset();
    StorefrontCards::pinMediaConfig();
});

/**
 * A website with a page at /rieng and a home page; its header and footer are rows in the colour $bg, or not rows (null).
 *
 * @param  list<array<string, mixed>>  $blocks
 */
function pfdSite(string $host, string $name, ?string $phone, ?string $bg, array $blocks = []): int
{
    $id = StorefrontCards::site($name, $host);
    app(Tenancy::class)->enter($id, function () use ($name, $phone, $bg, $blocks): void {
        SiteRoute::query()->where('path', '/')->delete();
        StorefrontCards::page('/', 'Trang chủ', $blocks);
        StorefrontCards::page('/rieng', 'Trang riêng', $blocks);
        $terms = StorefrontCards::page('/dieu-khoan', 'Điều khoản', []);
        $brand = ['name' => $name] + ($phone === null ? [] : ['phone' => $phone]);
        SiteSetting::query()->updateOrCreate(['group_name' => 'general', 'key' => 'brand'], ['value' => $brand]);
        SiteProfile::query()->first()?->update(['phone' => $phone, 'hotline' => null]);
        SiteSetting::query()->updateOrCreate(['group_name' => TermsPageLink::SETTING_GROUP, 'key' => TermsPageLink::SETTING_KEY], ['value' => ['ulid' => $terms->ulid]]);
        if ($bg !== null) {
            $item = static fn (string $id, string $type): array => ['id' => $id, 't' => $type];
            SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'header'], ['value' => [
                'rows_version' => 1,
                'rows' => [['id' => 'r1', 'bg' => $bg, 'sticky' => true, 'cells' => [[$item('i1', 'logo')], [], [$item('i2', 'nav'), $item('i3', 'search')]]]],
                'phone_row' => ['id' => 'p', 'bg' => $bg, 'cells' => [[$item('i4', 'burger')], [$item('i5', 'logo')], []]],
            ]]);
            SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'footer'], ['value' => [
                'rows_version' => 1, 'rows' => [['id' => 'f1', 'bg' => 'soft', 'cells' => [[$item('f2', 'hours'), $item('f3', 'address')]]]], 'copyright' => ['bg' => $bg],
            ]]);
        }
    });

    return $id;
}

/** @param  array<string, string>|null  $frame */
function pfdFrame(int $site, ?array $frame, string $path = '/rieng'): void
{
    app(Tenancy::class)->enter($site, fn () => SiteRoute::query()->where('path', $path)->firstOrFail()->entry->update(['meta' => $frame === null ? [] : ['frame' => $frame]]));
}

/** @return array{html: string, queries: int} */
function pfdGet(string $host, string $path = '/rieng'): array
{
    test()->get('http://'.$host.$path)->assertOk(); // what is kept between requests is read before the count
    DB::flushQueryLog();
    DB::enableQueryLog();
    $html = (string) test()->get('http://'.$host.$path)->assertOk()->getContent();
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();

    return ['html' => $html, 'queries' => $queries];
}

it('draws the small header and footer of each website in its own name, number and colour, and asks the database no more', function (?string $bg): void {
    $a = pfdSite('mot.platform.test', 'Xưởng Mẫu', '0901 234 567', $bg);
    $b = pfdSite('hai.platform.test', 'Cửa hàng Nhỏ', null, $bg === null ? null : 'light');
    $own = pfdGet('mot.platform.test');
    pfdFrame($a, ['head' => 'mini', 'foot' => 'mini']);
    pfdFrame($b, ['head' => 'mini', 'foot' => 'mini']);
    $one = pfdGet('mot.platform.test');
    $two = pfdGet('hai.platform.test');

    expect($one['html'])->toContain('href="tel:0901234567"')->toContain('© Xưởng Mẫu')->toContain('href="/dieu-khoan"')
        ->toContain('sf-rw--mini')->toContain('sf-rw__mini')
        ->not->toContain('data-menu-toggle')->not->toContain('sf-spanel')->not->toContain('<footer class="site-footer"')->not->toContain('Cửa hàng Nhỏ')
        ->and($one['queries'])->toBeLessThanOrEqual($own['queries'])
        ->and($two['html'])->toContain('© Cửa hàng Nhỏ')->toContain('sf-rw--mini')->not->toContain('tel:')->not->toContain('Xưởng Mẫu');
})->with(['rows' => ['brand'], 'no rows' => [null]]);

it('draws a header that waits for a scroll, and one over the picture, without a query more', function (?string $bg): void {
    $site = pfdSite('mot.platform.test', 'Xưởng Mẫu', '0901 234 567', $bg, [['type' => 'hero', 'props' => ['heading' => 'Mở đầu']]]);
    $own = pfdGet('mot.platform.test');
    pfdFrame($site, ['head' => 'scroll']);
    $late = pfdGet('mot.platform.test');
    pfdFrame($site, ['head' => 'over']);
    $flat = pfdGet('mot.platform.test');

    expect($own['html'])->not->toContain('sf-late')
        ->and($late['html'])->toContain('<div class="sf-late">')->and($late['queries'])->toBeLessThanOrEqual($own['queries'])
        // the page opens with no picture: the website's own header
        ->and($flat['html'])->not->toContain('class="sf-over"')->not->toContain('sf-rw__over')->and($flat['queries'])->toBeLessThanOrEqual($own['queries']);
})->with(['rows' => ['brand'], 'no rows' => [null]]);

it('gives the home page a small footer when it asks for one', function (): void {
    $site = pfdSite('mot.platform.test', 'Xưởng Mẫu', '0901 234 567', 'brand');
    pfdFrame($site, ['foot' => 'mini'], '/');
    $html = pfdGet('mot.platform.test', '/')['html'];

    expect($html)->toContain('sf-rw__mini')->toContain('data-menu-toggle')->not->toContain('sf-rw--mini');
});

it('writes the small footer in the language of the page', function (): void {
    $site = pfdSite('mot.platform.test', 'Xưởng Mẫu', '0901 234 567', 'brand');
    pfdFrame($site, ['head' => 'mini', 'foot' => 'mini']);
    app(Tenancy::class)->enter($site, function (): void {
        SiteLocale::query()->create(['locale' => 'en', 'is_default' => false, 'enabled' => true, 'is_public' => true]);
        $page = SiteRoute::query()->where('path', '/rieng')->firstOrFail()->entry;
        $page->translations()->create(['locale' => 'en', 'title' => 'Own page', 'slug' => 'own', 'status' => 'published', 'body' => ['blocks' => []]]);
        SiteRoute::query()->create(['locale' => 'en', 'path' => '/own', 'entry_id' => $page->id]);
    });

    expect(pfdGet('mot.platform.test', '/en/own')['html'])->toContain('sf-rw--mini')->toContain('sf-rw__mini')->toContain('>Terms of use<')
        ->and(pfdGet('mot.platform.test')['html'])->toContain('>Điều khoản sử dụng<');
});
