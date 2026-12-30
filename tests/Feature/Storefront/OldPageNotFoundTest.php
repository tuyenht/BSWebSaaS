<?php

use App\Modules\Provisioning\Actions\ProvisionSite;
use App\Modules\Provisioning\Data\ProvisionSiteData;
use App\Modules\Tenancy\Actions\ChangeDefaultSiteLocale;
use App\Modules\Tenancy\Context\SiteLocale as SiteLocaleContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Models\SiteFeature;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Models\SiteProfile;
use Illuminate\Support\Facades\DB;

/*
 * A path with a dot and no stored redirect. The address of a page of the website this one replaced
 * (`/gioi-thieu.html`) is a visitor's old link: it gets the site's own 404 page, in the site's
 * header and footer and in its language, still a 404 and with no more queries than any other
 * missing page. A scanner's path (`/wp-login.php`) keeps the plain 404, read before any of the
 * site's data, now in the language resolved for the address instead of always Vietnamese, and always
 * without motion, as it cannot know whether the site has its motion switched off.
 */

beforeEach(function (): void {
    DB::connection('pgsql_admin')->statement(
        'truncate tenant_probes, redirects, routes, product_translations, product_images, products,
         entry_translations, entries,
         site_profile_translations, site_profiles, site_settings, site_locales, site_features,
         site_modules, content_sections, domains, sites, tenants, tenant_users, users
         restart identity cascade'
    );
    truncateRbac();
});

const OPN_HOST = 'http://trangcu.platform.test';

/** A provisioned site with vi and en, its default switched to $default. */
function opnSite(string $default): int
{
    app(ProvisionSite::class)->handle(new ProvisionSiteData(
        tenantName: 'Xưởng Trang Cũ', siteName: 'Xưởng Trang Cũ', hostname: 'trangcu.platform.test',
        ownerEmail: 'owner@trangcu.test', ownerName: 'Owner', ownerPassword: 'a-strong-password',
    ));
    $site = Site::query()->firstWhere('name', 'Xưởng Trang Cũ')->id;

    app(Tenancy::class)->enter($site, function (): void {
        SiteFeature::query()->create(['feature_key' => 'locales.max', 'value' => 3]);
        SiteLocale::query()->create(['locale' => 'en', 'is_default' => false, 'enabled' => true, 'is_public' => true]);
        SiteProfile::query()->firstOrCreate([])->update(['brand_name' => 'Xưởng Trang Cũ']);
    });
    if ($default !== 'vi') {
        app(Tenancy::class)->enter($site, fn () => app(ChangeDefaultSiteLocale::class)->handle($default));
        app(SiteLocaleContext::class)->forget();
    }

    return $site;
}

/** @return list<string> the queries a GET ran */
function opnQueries(Closure $get): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    try {
        $get();

        return array_column(DB::getQueryLog(), 'query');
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
}

it('answers an old page address on an English site with the site’s own 404 page, in English', function (string $path): void {
    opnSite('en');

    $res = $this->get(OPN_HOST.$path)->assertNotFound();
    $html = (string) $res->getContent();

    expect($res->headers->get('Location'))->toBeNull()
        ->and($html)->toContain('class="sf-404"')
        ->toContain('<html lang="en">')
        ->toContain(__('storefront.not_found.heading', [], 'en'))
        ->toContain('Xưởng Trang Cũ')
        ->not->toContain(__('storefront.not_found.heading', [], 'vi'))
        ->not->toContain('class="error-page"');
})->with(['/old.html', '/san-pham/may-cu.HTM', '/about.aspx', '/en/old.html']);

it('reads no more for an old page address than for any other missing page', function (): void {
    opnSite('en');
    $this->get(OPN_HOST.'/khong-co-trang-nay')->assertNotFound(); // warm what both share

    $clean = opnQueries(fn () => $this->get(OPN_HOST.'/khong-co-trang-nay')->assertNotFound());
    $old = opnQueries(fn () => $this->get(OPN_HOST.'/khong-co-trang-nay.html')->assertNotFound());

    expect(count($old))->toBeLessThanOrEqual(count($clean));
});

it('keeps the plain 404 for a scanner’s path, read before any setting, in the address’s language', function (string $path, string $lang): void {
    opnSite('en');
    $this->get(OPN_HOST.$path)->assertNotFound(); // warm the site lookup every request shares

    $queries = opnQueries(function () use ($path, &$html): void {
        $html = (string) $this->get(OPN_HOST.$path)->assertNotFound()->getContent();
    });
    $sql = implode("\n", $queries);

    expect($html)->toContain('class="error-page"')->not->toContain('sf-404')
        // no setting is read, so the page stands still whether or not the site has its motion on
        ->toContain('<html lang="'.$lang.'" data-motion="off">')
        ->toContain(__('storefront.not_found.title', [], $lang).' — Xưởng Trang Cũ')
        ->toContain(__('storefront.not_found.message', [], $lang))
        ->toContain(__('storefront.rights', ['year' => now()->year, 'name' => 'Xưởng Trang Cũ'], $lang))
        ->not->toContain('style=')
        ->and($sql)->not->toContain('"site_settings"')
        ->and($sql)->not->toContain('"menu_assignments"');
})->with([
    'unprefixed on an English site' => ['/wp-login.php', 'en'],
    'a hidden file' => ['/.env', 'en'],
    'a dot inside a folder name' => ['/a.b/trang.html', 'en'],
    'two dots' => ['/trang.cu.html', 'en'],
    'the default prefix before a dotted host' => ['/en//evil.example/x', 'en'],
]);

it('keeps the plain 404 of a Vietnamese site in Vietnamese', function (): void {
    opnSite('vi');

    $html = (string) $this->get(OPN_HOST.'/wp-login.php')->assertNotFound()->getContent();

    expect($html)->toContain('<html lang="vi" data-motion="off">')->toContain('Không tìm thấy trang — Xưởng Trang Cũ')
        ->toContain('Trang bạn tìm có thể đã đổi địa chỉ hoặc không còn.');
});
