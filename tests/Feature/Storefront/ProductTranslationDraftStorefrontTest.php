<?php

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductTranslationDraft;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Routing\RouteSync;
use App\Modules\Provisioning\Actions\ProvisionSite;
use App\Modules\Provisioning\Data\ProvisionSiteData;
use App\Modules\Storefront\Search\SearchText;
use App\Modules\Storefront\Search\SiteSearch;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Models\SiteLocale;
use Illuminate\Support\Facades\DB;

/*
 * A product's language draft (what «Dịch bằng AI» writes, product_translation_drafts) is never on the
 * website: a published product whose English exists only as a draft has no English page, no English
 * hreflang, no English line in the sitemap and no English search hit. Once the same words are the
 * visible version with its address (what «Đăng» writes), each of them appears: the checks can see it.
 */

beforeEach(function (): void {
    DB::connection('pgsql_admin')->statement(
        'truncate tenant_probes, routes, entry_translations, entries, product_translations, products,
         site_profile_translations, site_profiles, site_settings, site_locales,
         site_modules, content_sections, domains, sites, tenants, tenant_users, users
         restart identity cascade'
    );
    truncateRbac();
});

/** An Vinh in Vietnamese and English (public), with a published product in Vietnamese (/do-ga-kiem) and only a draft in English. */
function ptdSite(): array
{
    app(ProvisionSite::class)->handle(new ProvisionSiteData(
        tenantName: 'An Vinh', siteName: 'An Vinh', hostname: 'anvinh.platform.test',
        ownerEmail: 'owner@anvinh.test', ownerName: 'Owner', ownerPassword: 'a-strong-password',
    ));
    $site = Site::query()->firstWhere('name', 'An Vinh');

    $product = app(Tenancy::class)->enter($site->id, function (): Product {
        SiteLocale::query()->create(['locale' => 'en', 'is_default' => false, 'enabled' => true, 'is_public' => true]);
        $product = Product::query()->create(['status' => 'published', 'published_at' => now()]);
        $product->translations()->create(['locale' => 'vi', 'name' => 'Đồ gá kiểm', 'slug' => 'do-ga-kiem', 'summary' => 'Đồ gá kiểm tra', 'description' => '<p>Đồ gá.</p>']);
        app(RouteSync::class)->syncProduct($product->id, null, 'vi', 'do-ga-kiem');
        ProductTranslationDraft::query()->create(['product_id' => $product->id, 'locale' => 'en', 'name' => 'Inspection jig', 'slug' => 'inspection-jig',
            'summary' => 'Inspection jig for parts', 'description' => '<p>Jig.</p>']);

        return $product;
    });

    return [$site, $product];
}

/** How many English search hits the word finds on the website. */
function ptdSearchHits(Site $site, string $words): int
{
    return app(Tenancy::class)->enter($site->id, fn (): int => app(SiteSearch::class)->overview(SearchText::from($words), 'en')->total());
}

it('shows a product\'s English draft nowhere on the website: no page, hreflang, sitemap line or search hit', function (): void {
    [$site, $product] = ptdSite();

    $this->get('http://anvinh.platform.test/en/inspection-jig')->assertNotFound();
    expect($this->get('http://anvinh.platform.test/do-ga-kiem')->assertOk()->getContent())
        ->toContain('hreflang="vi" href="http://anvinh.platform.test/do-ga-kiem"')
        ->not->toContain('hreflang="en"')
        ->not->toContain('inspection-jig');
    expect($this->get('http://anvinh.platform.test/sitemap.xml')->assertOk()->getContent())
        ->toContain('http://anvinh.platform.test/do-ga-kiem')
        ->not->toContain('inspection-jig');
    expect(ptdSearchHits($site, 'Inspection jig'))->toBe(0)
        ->and(app(Tenancy::class)->enter($site->id, fn (): int => SiteRoute::query()->where('product_id', $product->id)->where('locale', 'en')->count()))->toBe(0);

    // the same words as the visible version with its address (what «Đăng» writes): every check sees them
    app(Tenancy::class)->enter($site->id, function () use ($product): void {
        $product->translations()->create(['locale' => 'en', 'name' => 'Inspection jig', 'slug' => 'inspection-jig', 'summary' => 'Inspection jig for parts', 'description' => '<p>Jig.</p>']);
        app(RouteSync::class)->syncProduct($product->id, null, 'en', 'inspection-jig');
        ProductTranslationDraft::query()->where('product_id', $product->id)->delete();
    });

    $this->get('http://anvinh.platform.test/en/inspection-jig')->assertOk();
    expect($this->get('http://anvinh.platform.test/do-ga-kiem')->assertOk()->getContent())
        ->toContain('<link rel="alternate" hreflang="en" href="http://anvinh.platform.test/en/inspection-jig">');
    expect($this->get('http://anvinh.platform.test/sitemap.xml')->assertOk()->getContent())
        ->toContain('http://anvinh.platform.test/en/inspection-jig');
    expect(ptdSearchHits($site, 'Inspection jig'))->toBeGreaterThan(0);
});
