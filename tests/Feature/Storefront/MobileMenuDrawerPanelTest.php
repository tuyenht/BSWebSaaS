<?php

use App\Modules\Admin\Livewire\CatalogSettings;
use App\Modules\Catalog\Models\Product;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Models\Menu;
use App\Modules\Cms\Models\MenuAssignment;
use App\Modules\Cms\Models\MenuItem;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Routing\RouteSync;
use App\Modules\Cms\Taxonomy\TaxonomyPaths;
use App\Modules\Provisioning\Actions\ProvisionSite;
use App\Modules\Provisioning\Data\ProvisionSiteData;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Models\Permission;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Storefront\Support\DrawerProducts;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Models\SiteModule;
use App\Modules\Tenancy\Models\SiteProfile;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Chrome\StorefrontChrome;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

/*
 * The phone menu's panel beyond the menu rows: the "Menu | Sản phẩm" tabs and the product category tree
 * (read only for a site with a product list and a category under it) and the footer both tabs share:
 * language, the text-size radios, the call and Zalo buttons and the social circles.
 */

beforeEach(function (): void {
    DB::connection('pgsql_admin')->statement(
        'truncate tenant_probes, routes, entry_translations, entries, taxonomy_translations, taxonomies,
         product_translations, products, site_profile_translations, site_profiles, site_settings, site_locales,
         site_modules, content_sections, domains, sites, tenants, tenant_users, users
         restart identity cascade'
    );
    truncateRbac();
});

/**
 * A vi site with a header (text size on), a brand and a page. With $products it also has the catalog
 * module, a products section on "Sản phẩm" (/san-pham) and one published product.
 *
 * @param  array<string, mixed>  $header  overrides of the header setting
 * @param  array<string, mixed>  $profile  columns of the site profile (social_links, business_hours)
 * @param  array<string, mixed>|null  $floating  the floating contact setting, when the site has one
 */
function dpSite(string $host = 'sp.platform.test', bool $products = true, array $header = [], array $profile = [], ?array $floating = null, string $phone = '0901 234 567'): int
{
    app(ProvisionSite::class)->handle(new ProvisionSiteData(
        tenantName: $host, siteName: $host, hostname: $host,
        ownerEmail: 'owner@'.$host, ownerName: 'Owner', ownerPassword: 'a-strong-password',
    ));
    $siteId = Site::query()->firstWhere('name', $host)->id;

    app(Tenancy::class)->enter($siteId, function () use ($products, $header, $profile, $floating, $phone): void {
        SiteSetting::query()->updateOrCreate(['group_name' => 'general', 'key' => 'brand'],
            ['value' => ['name' => 'Xưởng Mẫu', 'phone' => $phone, 'email' => 'lienhe@mau.test']]);
        SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'header'],
            ['value' => $header + ['top_bar' => ['items' => []], 'text_size' => true, 'sticky' => true]]);
        if ($floating !== null) {
            SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'floating_contact'], ['value' => $floating]);
        }
        if ($profile !== []) {
            SiteProfile::query()->firstOrCreate([], [])->update($profile);
        }

        $entry = Entry::query()->create(['type' => 'page', 'status' => 'published', 'published_at' => now()]);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Giới thiệu', 'slug' => 'gioi-thieu', 'status' => 'published',
            'body' => ['blocks' => [['type' => 'richtext', 'props' => ['heading' => 'Giới thiệu', 'paragraphs' => ['x']]]]]]);
        SiteRoute::query()->create(['locale' => 'vi', 'path' => '/gioi-thieu', 'entry_id' => $entry->id]);

        if ($products) {
            SiteModule::query()->updateOrCreate(['module_key' => 'catalog'], ['enabled' => true]);
            $root = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
            $root->translations()->create(['locale' => 'vi', 'name' => 'Sản phẩm', 'slug' => 'san-pham']);
            app(TaxonomyPaths::class)->refreshBranch($root->id);
            ContentSection::query()->updateOrCreate(['key' => 'products'], ['label' => 'Sản phẩm', 'entry_type' => 'post', 'taxonomy_id' => $root->id]);
            app(RouteSync::class)->syncTaxonomy($root, 'vi', 'san-pham');
            $product = Product::query()->create(['status' => 'published', 'published_at' => now()]);
            $product->translations()->create(['locale' => 'vi', 'name' => 'Sản phẩm 1', 'slug' => 'sp-1']);
        }
    });

    return $siteId;
}

/**
 * A category under the site's products section (or under $parent), with its name in vi and its path set.
 *
 * @param  array<string, string>  $names  locale => name; the slug is derived per locale
 */
function dpCategory(int $siteId, array $names, ?int $parent = null, string $slug = '', bool $route = true): int
{
    return app(Tenancy::class)->enter($siteId, function () use ($names, $parent, $slug, $route): int {
        $parent ??= (int) ContentSection::query()->where('key', 'products')->value('taxonomy_id');
        $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'parent_id' => $parent, 'position' => (int) Taxonomy::query()->where('parent_id', $parent)->count()]);
        foreach ($names as $locale => $name) {
            $own = ($slug !== '' ? $slug : 'danh-muc-'.$category->id).($locale === 'vi' ? '' : '-'.$locale);
            $category->translations()->create(['locale' => $locale, 'name' => $name, 'slug' => $own]);
            if ($route) {
                app(RouteSync::class)->syncTaxonomy($category, $locale, $own);   // the address a menu link to it would need
            }
        }
        app(TaxonomyPaths::class)->refreshBranch($category->id);

        return $category->id;
    });
}

/** The product tab's panel of a page: from its tab to the footer. */
function dpProductsPane(string $html): string
{
    $from = (int) strpos($html, 'id="msm-pane-products"');
    $to = (int) strpos($html, 'sf-drawer__foot', $from);

    return substr($html, $from, ($to > $from ? $to : strlen($html)) - $from);
}

it('shows no tabs and no product list on a site without products', function (): void {
    dpSite(products: false);

    $html = $this->get('http://sp.platform.test/gioi-thieu')->assertOk()->getContent();

    expect($html)->toContain('id="mobile-menu"')
        ->not->toContain('role="tablist"')->not->toContain('msm-pane-products')
        ->not->toContain('role="tabpanel"');
});

it('shows no tabs when the products section has no category under it', function (): void {
    dpSite();

    expect($this->get('http://sp.platform.test/gioi-thieu')->assertOk()->getContent())
        ->not->toContain('role="tablist"')->not->toContain('msm-pane-products');
});

it('shows the Menu and Sản phẩm tabs with the category tree and the link to every product', function (): void {
    $siteId = dpSite();
    $jig = dpCategory($siteId, ['vi' => 'Jig & Đồ gá'], slug: 'jig-do-ga');
    dpCategory($siteId, ['vi' => 'Jig hàn'], $jig, 'jig-han');
    dpCategory($siteId, ['vi' => 'Khuôn mẫu'], slug: 'khuon-mau');

    $html = $this->get('http://sp.platform.test/gioi-thieu')->assertOk()->getContent();
    $pane = dpProductsPane($html);

    expect($html)
        ->toContain('<div class="sf-drawer__tabs" role="tablist" aria-label="Nội dung menu" data-drawer-tabs>')
        ->toMatch('#id="msm-tab-menu" aria-controls="msm-pane-menu" aria-selected="true">Menu</button>#')
        ->toMatch('#id="msm-tab-products" aria-controls="msm-pane-products" aria-selected="false" tabindex="-1">Sản phẩm</button>#')
        ->toContain('role="tabpanel" id="msm-pane-products" aria-labelledby="msm-tab-products" hidden');
    expect($pane)
        // no visible caption (the tab names the tree), the list keeps a name for screen readers; no thumbnails or counts
        ->not->toContain('sf-drawer__cap')
        ->not->toContain('>Nhóm sản phẩm<')
        ->toContain('<nav class="sf-nav sf-nav--mob" aria-label="Nhóm sản phẩm">')
        ->not->toContain('<img')
        ->toContain('Jig &amp; Đồ gá')
        ->toContain('Xem tất cả Jig &amp; Đồ gá')           // a top row's own page is its first row inside
        ->toContain('href="/jig-han"')
        ->toContain('href="/khuon-mau"')
        ->toMatch('#<a class="sf-drawer__all" href="/san-pham"><span>Xem tất cả sản phẩm</span><svg class="sf-icon" width="18" height="18"[^>]*><path d="M5 12h14M13 6l6 6-6 6"/></svg>#')
        ->not->toMatch('#/\d+["\#?]#');                      // no raw id in any address
});

it('marks the category the page is on and keeps the group’s own row unmarked', function (): void {
    $siteId = dpSite();
    $jig = dpCategory($siteId, ['vi' => 'Jig & Đồ gá'], slug: 'jig-do-ga');
    $weld = dpCategory($siteId, ['vi' => 'Jig hàn'], $jig, 'jig-han');
    app(Tenancy::class)->enter($siteId, function () use ($weld): void {
        $tree = app(DrawerProducts::class)->tree('vi', 'vi', '/jig-han');
        expect($tree['items'][0]['children'][1])->toMatchArray(['label' => 'Jig hàn', 'url' => '/jig-han', 'active' => true])
            ->and($tree['items'][0]['children'][0]['active'])->toBeFalse()
            ->and($weld)->toBeInt();
    });
});

it('hides the product tab when the header switches it off', function (): void {
    $siteId = dpSite(header: ['drawer_products' => false]);
    dpCategory($siteId, ['vi' => 'Khuôn mẫu'], slug: 'khuon-mau');

    expect($this->get('http://sp.platform.test/gioi-thieu')->assertOk()->getContent())
        ->not->toContain('role="tablist"')->not->toContain('Khuôn mẫu');
});

it('drops the product tab once the product settings page switches it off, and brings it back when switched on', function (): void {
    $siteId = dpSite();
    dpCategory($siteId, ['vi' => 'Khuôn mẫu'], slug: 'khuon-mau');
    $editor = menuEditor($siteId);
    app(Tenancy::class)->enter($siteId, function () use ($editor): void {
        Permission::findOrCreate('settings.manage', PermissionRegistry::GUARD);
        $editor->assignRole(Role::findOrCreate('settings-manager', PermissionRegistry::GUARD)->syncPermissions(['settings.manage']));
    });
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    app(TeamContext::class)->forget();
    $toggle = function (bool $on) use ($siteId, $editor): void {
        app(Tenancy::class)->enter($siteId, function () use ($editor, $on): void {
            Livewire::actingAs($editor->fresh())->test(CatalogSettings::class)
                ->set('drawerProducts', $on)->call('save')->assertHasNoErrors();
        });
    };

    $toggle(false);
    expect($this->get('http://sp.platform.test/gioi-thieu')->assertOk()->getContent())->not->toContain('role="tablist"');

    $toggle(true);
    expect($this->get('http://sp.platform.test/gioi-thieu')->assertOk()->getContent())->toContain('role="tablist"')->toContain('Khuôn mẫu');
});

it('lists twelve or more groups with two child levels and never cuts a long name', function (): void {
    $siteId = dpSite();
    $long = 'Máy tính xách tay, máy tính bảng và thiết bị văn phòng dùng cho doanh nghiệp vừa và nhỏ';
    $top = null;
    foreach (range(1, 13) as $i) {
        $id = dpCategory($siteId, ['vi' => $i === 1 ? $long : "Nhóm {$i}"], slug: "nhom-{$i}");
        $top ??= $id;
    }
    $mid = dpCategory($siteId, ['vi' => 'Máy tính xách tay'], $top, 'may-tinh-xach-tay');
    dpCategory($siteId, ['vi' => 'Laptop đồ họa, dựng phim và chơi game cấu hình cao'], $mid, 'laptop-do-hoa');

    $pane = dpProductsPane($this->get('http://sp.platform.test/gioi-thieu')->assertOk()->getContent());

    foreach (range(2, 13) as $i) {
        expect($pane)->toContain("Nhóm {$i}");
    }
    expect($pane)->toContain($long)->toContain('Máy tính xách tay')->toContain('Laptop đồ họa, dựng phim và chơi game cấu hình cao')
        ->not->toContain('…')->not->toContain('text-overflow');
});

it('reads the whole tree in two queries however many categories there are', function (): void {
    $siteId = dpSite();
    $first = dpCategory($siteId, ['vi' => 'Một'], slug: 'mot');
    foreach (range(2, 30) as $i) {
        dpCategory($siteId, ['vi' => "Nhóm {$i}"], $i % 2 === 0 ? $first : null, "nhom-{$i}");
    }

    $reads = app(Tenancy::class)->enter($siteId, function (): array {
        $tree = app(DrawerProducts::class);
        $sql = [];
        DB::listen(function ($query) use (&$sql): void {
            $sql[] = $query->sql;
        });
        $tree->tree('vi', 'vi', '/');

        // The gate before the tree (section, entitlement, product, list address) is counted by the page budgets;
        // here only the tree's own reads: the categories (the only read that asks for a depth) and their names with routes.
        return array_values(array_filter($sql, fn (string $q): bool => str_contains($q, 'nlevel(') || str_contains($q, 'taxonomy_translations" as "tt"')));
    });

    expect($reads)->toHaveCount(2);
});

it('leaves out a category that has no route or no name, and what is under it', function (): void {
    $siteId = dpSite();
    $bare = dpCategory($siteId, ['vi' => 'Chưa có địa chỉ'], slug: 'chua-co', route: false);
    dpCategory($siteId, ['vi' => 'Con của nó'], $bare, 'con-cua-no');
    $good = dpCategory($siteId, ['vi' => 'Có địa chỉ'], slug: 'co-dia-chi');
    dpCategory($siteId, ['vi' => 'Con không địa chỉ'], $good, 'con-khong', route: false);
    dpCategory($siteId, ['vi' => 'Con có địa chỉ'], $good, 'con-co');

    $pane = dpProductsPane($this->get('http://sp.platform.test/gioi-thieu')->assertOk()->getContent());

    expect($pane)->toContain('Có địa chỉ')->toContain('Con có địa chỉ')
        ->not->toContain('Chưa có địa chỉ')->not->toContain('Con của nó')->not->toContain('Con không địa chỉ');
});

it('shows the default language’s name where the page language’s is empty, and a link that resolves', function (): void {
    $siteId = dpSite();
    app(Tenancy::class)->enter($siteId, function (): void {
        SiteLocale::query()->create(['locale' => 'en', 'is_default' => false, 'enabled' => true, 'is_public' => true]);
        $root = Taxonomy::query()->findOrFail(ContentSection::query()->where('key', 'products')->value('taxonomy_id'));
        $root->translations()->create(['locale' => 'en', 'name' => 'Products', 'slug' => 'products']);
        app(RouteSync::class)->syncTaxonomy($root, 'en', 'products');
    });
    dpCategory($siteId, ['vi' => 'Khuôn mẫu', 'en' => ''], slug: 'khuon-mau');

    app(Tenancy::class)->enter($siteId, function (): void {
        $tree = app(DrawerProducts::class)->tree('en', 'vi', '/');
        expect($tree['items'][0]['label'])->toBe('Khuôn mẫu')->and($tree['items'][0]['url'])->toBe('/khuon-mau');
    });
    $this->get('http://sp.platform.test/khuon-mau')->assertOk();   // the drawer's link opens a page
});

it('never shows another site’s categories', function (): void {
    $a = dpSite('mot.platform.test');
    dpCategory($a, ['vi' => 'Chỉ của xưởng một'], slug: 'chi-mot');
    $b = dpSite('hai.platform.test');
    dpCategory($b, ['vi' => 'Chỉ của xưởng hai'], slug: 'chi-hai');

    $one = $this->get('http://mot.platform.test/gioi-thieu')->assertOk()->getContent();
    $two = $this->get('http://hai.platform.test/gioi-thieu')->assertOk()->getContent();

    expect(dpProductsPane($one))->toContain('Chỉ của xưởng một')->not->toContain('Chỉ của xưởng hai')
        ->and(dpProductsPane($two))->toContain('Chỉ của xưởng hai')->not->toContain('Chỉ của xưởng một');
});

it('writes the tree in the page’s language with the default language where a name is missing', function (): void {
    $siteId = dpSite();
    app(Tenancy::class)->enter($siteId, function (): void {
        SiteLocale::query()->create(['locale' => 'en', 'is_default' => false, 'enabled' => true, 'is_public' => true]);
        $root = Taxonomy::query()->findOrFail(ContentSection::query()->where('key', 'products')->value('taxonomy_id'));
        $root->translations()->create(['locale' => 'en', 'name' => 'Products', 'slug' => 'products']);
        app(RouteSync::class)->syncTaxonomy($root, 'en', 'products');
        $entry = Entry::query()->findOrFail(EntryTranslation::query()->where('slug', 'gioi-thieu')->value('entry_id'));
        $entry->translations()->create(['locale' => 'en', 'title' => 'About', 'slug' => 'about', 'status' => 'published',
            'body' => ['blocks' => [['type' => 'richtext', 'props' => ['heading' => 'About', 'paragraphs' => ['x']]]]]]);
        SiteRoute::query()->create(['locale' => 'en', 'path' => '/about', 'entry_id' => $entry->id]);
        Product::query()->firstOrFail()->translations()->create(['locale' => 'en', 'name' => 'Product 1', 'slug' => 'product-1']);
    });
    dpCategory($siteId, ['vi' => 'Khuôn mẫu', 'en' => 'Moulds'], slug: 'khuon-mau');
    dpCategory($siteId, ['vi' => 'Chi tiết máy'], slug: 'chi-tiet-may');   // no English name

    $pane = dpProductsPane($this->get('http://sp.platform.test/en/about')->assertOk()->getContent());

    expect($pane)
        ->toContain('Moulds')->toContain('href="/en/khuon-mau-en"')
        ->toContain('Chi tiết máy')->toContain('href="/chi-tiet-may"')   // the default language's name and address
        ->toContain('View all products')->toContain('href="/en/products"');
});

it('draws the text size as three boxed letters A, each named for a screen reader and in a tooltip, with no visible size name', function (): void {
    dpSite(products: false);

    $html = $this->get('http://sp.platform.test/gioi-thieu')->assertOk()->getContent();
    $row = substr($html, (int) strpos($html, 'sf-drawer__fs" data-fs-set'), 2000);

    expect($html)
        ->toContain('<div class="sf-drawer__blk sf-drawer__row sf-drawer__fs" data-fs-set>')
        ->toContain('<div class="sf-drawer__fh"><span class="sf-drawer__aa" aria-hidden="true">Aa</span><span id="msm-fs-label">Cỡ chữ</span></div>')
        ->toContain('<div class="sf-seg sf-seg--fs" role="radiogroup" aria-labelledby="msm-fs-label">')
        ->toMatch('#<label class="sf-seg__s" title="Vừa"><input class="sf-drawer__fs-in" type="radio" name="sf-fs" value="m" data-fs-radio aria-label="Vừa" checked><span aria-hidden="true">A</span></label>#')
        ->toMatch('#type="radio" name="sf-fs" value="l" data-fs-radio aria-label="Lớn"#')
        ->toMatch('#type="radio" name="sf-fs" value="xl" data-fs-radio aria-label="Cực lớn"#')
        ->and(substr_count($html, 'data-fs-radio'))->toBe(3)
        ->and(substr_count($row, '<span aria-hidden="true">A</span>'))->toBe(3)
        ->and(strip_tags($row))->not->toContain('Vừa');                  // the size's name is never printed
});

it('draws no text size group when the site did not turn it on', function (): void {
    dpSite(products: false, header: ['text_size' => false]);

    expect($this->get('http://sp.platform.test/gioi-thieu')->assertOk()->getContent())
        ->not->toContain('sf-drawer__fs"')->not->toContain('data-fs-radio');
});

/** A floating contact setting with these channels. @param  list<array<string, mixed>>  $channels */
function dpFloating(array $channels, string $theme = 'horizontal'): array
{
    return ['enabled' => true, 'theme' => $theme, 'position' => 'right', 'channels' => $channels];
}

it('shows the call and Zalo buttons only when the site turned off both the bottom bar and the floating contact', function (): void {
    $zalo = ['zalo' => '0912345678'];
    dpSite('tat.platform.test', products: false, profile: ['social_links' => $zalo]);
    dpSite('bar.platform.test', products: false, profile: ['social_links' => $zalo],
        floating: dpFloating([['key' => 'phone', 'on' => true, 'value' => '0912345678'], ['key' => 'zalo', 'on' => true, 'value' => '0912345678']]));
    dpSite('nut.platform.test', products: false, profile: ['social_links' => $zalo],
        floating: dpFloating([['key' => 'phone', 'on' => true, 'value' => '0912345678'], ['key' => 'zalo', 'on' => true, 'value' => '0912345678']], 'vertical'));

    expect($this->get('http://tat.platform.test/gioi-thieu')->assertOk()->getContent())
        ->toContain('<a class="sf-drawer__call" href="tel:0901234567">')
        ->toMatch('#<a class="sf-drawer__zalo" href="https://zalo\.me/\d+" rel="noopener">#')->toContain('Chat Zalo')
        ->and($this->get('http://bar.platform.test/gioi-thieu')->assertOk()->getContent())
        ->not->toContain('sf-drawer__call')->not->toContain('sf-drawer__zalo')->toContain('href="mailto:lienhe@mau.test"')
        ->and($this->get('http://nut.platform.test/gioi-thieu')->assertOk()->getContent())
        ->not->toContain('sf-drawer__call')->not->toContain('sf-drawer__zalo');
});

it('draws a Zalo circle only for an Official Account or page link, and never beside the Zalo button', function (): void {
    dpSite('sdt.platform.test', products: false, profile: ['social_links' => ['zalo' => '0912345678']],
        floating: dpFloating([['key' => 'phone', 'on' => true, 'value' => '0912345678'], ['key' => 'zalo', 'on' => true, 'value' => '0912345678']]));
    dpSite('oa.platform.test', products: false, profile: ['social_links' => ['zalo' => 'https://zalo.me/ckanvinh']],
        floating: dpFloating([['key' => 'phone', 'on' => true, 'value' => '0912345678'], ['key' => 'zalo', 'on' => true, 'value' => '0912345678']]));
    dpSite('tat.platform.test', products: false, profile: ['social_links' => ['zalo' => 'https://zalo.me/ckanvinh']]);

    expect($this->get('http://sdt.platform.test/gioi-thieu')->assertOk()->getContent())->not->toContain('aria-label="Zalo của Xưởng Mẫu"')
        ->and($this->get('http://oa.platform.test/gioi-thieu')->assertOk()->getContent())
        ->toContain('aria-label="Zalo của Xưởng Mẫu"')->toContain('href="https://zalo.me/ckanvinh"')
        ->and($this->get('http://tat.platform.test/gioi-thieu')->assertOk()->getContent())
        ->not->toContain('aria-label="Zalo của Xưởng Mẫu"')->toContain('<a class="sf-drawer__zalo" href="https://zalo.me/ckanvinh"');
});

it('draws a second-level parent as a disclosure with its own page first and the grandchildren one step in', function (): void {
    $siteId = dpSite();
    $top = dpCategory($siteId, ['vi' => 'Máy tính'], slug: 'may-tinh');
    $mid = dpCategory($siteId, ['vi' => 'Laptop'], $top, 'laptop');
    dpCategory($siteId, ['vi' => 'Laptop mỏng nhẹ'], $mid, 'laptop-mong-nhe');
    dpCategory($siteId, ['vi' => 'Máy in'], $top, 'may-in');                         // a second-level row with no children
    $other = dpCategory($siteId, ['vi' => 'Khuôn mẫu'], slug: 'khuon-mau');
    dpCategory($siteId, ['vi' => 'Khuôn ép'], $other, 'khuon-ep');
    $kids = dpCategory($siteId, ['vi' => 'Khuôn dập'], $other, 'khuon-dap');
    dpCategory($siteId, ['vi' => 'Khuôn dập nguội'], $kids, 'khuon-dap-nguoi');

    $pane = dpProductsPane($this->get('http://sp.platform.test/gioi-thieu')->assertOk()->getContent());
    preg_match_all('#<button type="button" class="[^"]*sf-nav__toggle[^"]*"[^>]*aria-expanded="(true|false)" aria-controls="([^"]+)"#', $pane, $buttons);
    preg_match_all('#<div class="sf-nav__panel" id="([^"]+)"#', $pane, $panels);

    expect($buttons[2])->toHaveCount(4)                                              // 2 groups + 2 second-level parents
        ->and($buttons[2])->toBe(array_values(array_unique($buttons[2])))             // ids unique
        ->and($panels[1])->toBe($buttons[2])                                         // every button points at a panel
        ->and($buttons[1])->each->toBe('false')
        ->and($pane)->toContain('Xem tất cả Laptop')->toContain('href="/laptop"')
        ->toContain('Xem tất cả Khuôn dập')->toContain('href="/khuon-dap"')
        ->toContain('href="/laptop-mong-nhe"')
        ->toMatch('#<a class="sf-nav__sublink" href="/may-in"><span class="sf-nav__t">Máy in</span></a>#');         // a leaf stays a link
    // "Xem tất cả Laptop" comes first inside the Laptop panel
    expect(strpos($pane, 'Xem tất cả Laptop'))->toBeLessThan(strpos($pane, 'Laptop mỏng nhẹ'));
});

it('opens the way to the category the page is on and marks it', function (): void {
    $siteId = dpSite();
    $top = dpCategory($siteId, ['vi' => 'Máy tính'], slug: 'may-tinh');
    $mid = dpCategory($siteId, ['vi' => 'Laptop'], $top, 'laptop');
    $leaf = dpCategory($siteId, ['vi' => 'Laptop mỏng nhẹ'], $mid, 'laptop-mong-nhe');
    dpCategory($siteId, ['vi' => 'Máy in'], $top, 'may-in');
    $far = dpCategory($siteId, ['vi' => 'Khuôn mẫu'], slug: 'khuon-mau');
    dpCategory($siteId, ['vi' => 'Khuôn ép'], $far, 'khuon-ep');
    app(Tenancy::class)->enter($siteId, function () use ($leaf): void {
        app(RouteSync::class)->syncTaxonomy(Taxonomy::query()->findOrFail($leaf), 'vi', 'laptop-mong-nhe');
    });

    $pane = dpProductsPane($this->get('http://sp.platform.test/laptop-mong-nhe')->assertOk()->getContent());

    expect($pane)
        ->toMatch('#<li class="sf-nav__item sf-nav__item--parent is-open" data-disclosure>\s*<button[^>]*is-trail"[^>]*aria-current="true" aria-expanded="true"[^>]*><span class="sf-nav__t">Máy tính#')
        ->toMatch('#<button[^>]*is-trail"[^>]*aria-expanded="true"[^>]*><span class="sf-nav__t">Laptop</span>#')
        ->toMatch('#<a class="sf-nav__sublink" href="/laptop-mong-nhe" aria-current="page"><span class="sf-nav__t">Laptop mỏng nhẹ</span></a>#')
        ->toMatch('#aria-expanded="false" aria-controls="[^"]+"><span class="sf-nav__t">Khuôn mẫu#')            // the other group stays shut
        ->and(substr_count($pane, 'aria-current="page"'))->toBe(1);
});

it('draws the Zalo mark in Zalo blue only when the Zalo button exists', function (): void {
    dpSite('co.platform.test', products: false, profile: ['social_links' => ['zalo' => '0912345678']]);
    dpSite('khong.platform.test', products: false);

    expect($this->get('http://co.platform.test/gioi-thieu')->assertOk()->getContent())
        ->toMatch('#<a class="sf-drawer__zalo"[^>]*><svg class="sf-drawer__zmark" width="20" height="20"[^>]*><path fill="\#0068FF"[^>]*/><path fill="\#fff"[^>]*/></svg><span>Chat Zalo</span>#')
        ->and($this->get('http://khong.platform.test/gioi-thieu')->assertOk()->getContent())
        ->not->toContain('sf-drawer__zmark')->not->toContain('#0068FF');
});

it('leaves the email and the opening hours out of the drawer (the footer keeps them)', function (): void {
    dpSite('gio.platform.test', products: false, profile: ['business_hours' => ['days' => 'mon-sat', 'opens' => '07:30', 'closes' => '17:30']]);

    $drawer = dpDrawer($this->get('http://gio.platform.test/gioi-thieu')->assertOk()->getContent());

    expect($drawer)->toContain('sf-drawer__foot')
        ->not->toContain('07:30')->not->toContain('mailto:')->not->toContain('lienhe@mau.test')->not->toContain('sf-drawer__line');
});

it('draws no social row without profiles and one named link per profile with them', function (): void {
    dpSite('khong.platform.test', products: false);
    dpSite('co.platform.test', products: false, profile: ['social_links' => [
        'facebook' => 'https://facebook.com/comau', 'linkedin' => 'https://www.linkedin.com/company/comau',
        'youtube' => 'https://youtube.com/@comau', 'zalo' => '0912345678', 'tiktok' => 'https://tiktok.com/@comau', 'x' => 'https://x.com/comau',
    ]]);

    $html = $this->get('http://co.platform.test/gioi-thieu')->assertOk()->getContent();
    $row = substr($html, (int) strpos($html, 'sf-drawer__socials'), 9000);
    expect($html)->toContain('<span class="sf-drawer__fh" id="msm-social-label">Mạng xã hội</span>')
        ->toContain('<ul class="sf-drawer__socials" aria-labelledby="msm-social-label">');

    expect($this->get('http://khong.platform.test/gioi-thieu')->assertOk()->getContent())->not->toContain('sf-drawer__socials')
        ->and(substr_count($html, 'class="sf-drawer__social"'))->toBe(5)   // the phone-number Zalo is left to the chat button
        ->and($row)->toContain('aria-label="Facebook của Xưởng Mẫu"')->toContain('aria-label="YouTube của Xưởng Mẫu"')
        ->not->toContain('aria-label="Zalo của Xưởng Mẫu"')->toContain('aria-label="X của Xưởng Mẫu"')
        ->toContain('rel="noopener"');
});

it('keeps the drawer’s order: tabs, both panes, then one footer with text size, the call and the socials last', function (): void {
    $siteId = dpSite('thu.platform.test', profile: ['social_links' => ['facebook' => 'https://facebook.com/comau']]);
    dpCategory($siteId, ['vi' => 'Khuôn mẫu'], slug: 'khuon-mau');

    $html = $this->get('http://thu.platform.test/gioi-thieu')->assertOk()->getContent();
    $at = fn (string $needle): int => (int) strpos($html, $needle);

    expect($at('data-drawer-tabs'))->toBeLessThan($at('class="sf-drawer__scroll"'))
        ->and($at('class="sf-drawer__scroll"'))->toBeLessThan($at('id="msm-pane-menu"'))
        ->and($at('id="msm-pane-menu"'))->toBeLessThan($at('id="msm-pane-products"'))
        ->and($at('id="msm-pane-products"'))->toBeLessThan($at('sf-drawer__foot'))       // one footer after both tabs
        ->and($at('sf-drawer__foot'))->toBeLessThan($at('sf-drawer__fs"'))
        ->and($at('sf-drawer__fs"'))->toBeLessThan($at('sf-drawer__call'))
        ->and($at('sf-drawer__call'))->toBeLessThan($at('sf-drawer__socials'))
        // no search box in the drawer: the only one is the header's search panel
        ->and(substr($html, $at('data-drawer-tabs'), $at('sf-drawer__socials') - $at('data-drawer-tabs')))->not->toContain('type="search"')
        ->and(substr_count($html, 'type="search"'))->toBe(1)
        ->and($at('id="sf-search-panel"'))->toBeLessThan($at('type="search"'));
});

it('puts no tab bar into the page without scripts and shows both panes stacked', function (): void {
    dpSite();

    expect($this->get('http://sp.platform.test/gioi-thieu')->assertOk()->getContent())
        ->toContain('.sf-drawer__pane[hidden]{display:block}.sf-burger,.sf-fs,.sf-drawer__fs,.sf-drawer__tabs{display:none}');
});

/**
 * The main menu (the phone menu follows it): top-level items as label => [url, children as label => url].
 *
 * @param  array<string, array{0: string, 1?: array<string, string>}>  $items
 */
function dpMenu(int $siteId, array $items): void
{
    app(Tenancy::class)->enter($siteId, function () use ($items): void {
        $menu = Menu::query()->create(['name' => 'Chính', 'handle' => 'primary']);
        MenuAssignment::query()->updateOrCreate(['region_key' => 'primary', 'locale' => 'vi'], ['menu_id' => $menu->id, 'same_as_region' => null]);
        $position = 0;
        foreach ($items as $label => [$url, $kids]) {
            $item = MenuItem::query()->create(['menu_id' => $menu->id, 'position' => $position++, 'link_type' => 'url', 'url' => $url]);
            $item->translations()->create(['locale' => 'vi', 'label' => $label]);
            $sub = 0;
            foreach ($kids ?? [] as $childLabel => $childUrl) {
                $child = MenuItem::query()->create(['menu_id' => $menu->id, 'parent_id' => $item->id, 'position' => $sub++, 'link_type' => 'url', 'url' => $childUrl]);
                $child->translations()->create(['locale' => 'vi', 'label' => $childLabel]);
            }
        }
    });
}

/** The Menu tab's panel and the desktop nav of a page. */
function dpMenuPanes(string $html): array
{
    $from = (int) strpos($html, 'id="msm-pane-menu"');
    $to = (int) strpos($html, 'id="msm-pane-products"', $from);
    preg_match('~<nav[^>]*class="sf-nav sf-nav--desk".*?</nav>~s', $html, $desk);

    return [substr($html, $from, ($to > $from ? $to : strlen($html)) - $from), $desk[0] ?? ''];
}

it('does not repeat the product groups in the Menu tab: the Sản phẩm item stays a link without its children', function (): void {
    $siteId = dpSite();
    $jig = dpCategory($siteId, ['vi' => 'Jig & Đồ gá'], slug: 'jig-do-ga');
    dpCategory($siteId, ['vi' => 'Khuôn mẫu'], slug: 'khuon-mau');
    dpMenu($siteId, [
        'Sản phẩm' => ['/san-pham', ['Nhóm jig' => '/jig-do-ga', 'Nhóm khuôn' => '/khuon-mau']],
        'Giới thiệu' => ['/gioi-thieu', ['Lịch sử' => '/lich-su']],
    ]);

    [$pane, $desk] = dpMenuPanes($this->get('http://sp.platform.test/gioi-thieu')->assertOk()->getContent());

    expect($pane)->toMatch('#<a class="sf-nav__link[^"]*" href="/san-pham"[^>]*>\s*(?:<svg class="sf-icon sf-nav__ic"[^>]*>(?:(?!</svg>).)*</svg>)?(?:<span class="sf-nav__t">)?Sản phẩm#su')
        ->not->toContain('Nhóm jig')->not->toContain('Nhóm khuôn')
        ->toContain('Lịch sử')                                    // an unrelated parent keeps its children
        ->and($desk)->toContain('Nhóm jig')->toContain('Nhóm khuôn')->toContain('Lịch sử');   // the desktop menu is untouched
});

it('turns a "#" item whose children are all product groups into a link to the product list', function (): void {
    $siteId = dpSite();
    dpCategory($siteId, ['vi' => 'Jig & Đồ gá'], slug: 'jig-do-ga');
    dpCategory($siteId, ['vi' => 'Khuôn mẫu'], slug: 'khuon-mau');
    dpMenu($siteId, ['Hàng của chúng tôi' => ['#', ['Nhóm jig' => '/jig-do-ga', 'Nhóm khuôn' => '/khuon-mau']]]);

    [$pane, $desk] = dpMenuPanes($this->get('http://sp.platform.test/gioi-thieu')->assertOk()->getContent());

    expect($pane)->toMatch('#<a class="sf-nav__link[^"]*" href="/san-pham"[^>]*>\s*(?:<svg class="sf-icon sf-nav__ic"[^>]*>(?:(?!</svg>).)*</svg>)?(?:<span class="sf-nav__t">)?Hàng của chúng tôi#su')
        ->not->toContain('Nhóm jig')->not->toContain('aria-expanded')
        ->and($desk)->toContain('Nhóm jig');
});

it('keeps a "#" parent whose children are not all product groups', function (): void {
    $siteId = dpSite();
    dpCategory($siteId, ['vi' => 'Jig & Đồ gá'], slug: 'jig-do-ga');
    dpMenu($siteId, ['Dịch vụ' => ['#', ['Nhóm jig' => '/jig-do-ga', 'Bảo hành' => '/bao-hanh']]]);

    [$pane] = dpMenuPanes($this->get('http://sp.platform.test/gioi-thieu')->assertOk()->getContent());

    expect($pane)->toContain('Nhóm jig')->toContain('Bảo hành')->toContain('aria-expanded');
});

it('keeps the menu children and draws no tab bar when the product tab is off', function (): void {
    $siteId = dpSite(header: ['drawer_products' => false]);
    dpCategory($siteId, ['vi' => 'Jig & Đồ gá'], slug: 'jig-do-ga');
    dpMenu($siteId, ['Sản phẩm' => ['/san-pham', ['Nhóm jig' => '/jig-do-ga']]]);

    $html = $this->get('http://sp.platform.test/gioi-thieu')->assertOk()->getContent();
    [$pane] = dpMenuPanes($html);

    expect($html)->not->toContain('role="tablist"')
        ->and($pane)->toContain('Nhóm jig');
});

it('gives every product panel its own id even when two groups both start with a parent', function (): void {
    $siteId = dpSite();
    foreach (['a' => 'Nhóm A', 'b' => 'Nhóm B'] as $key => $name) {
        $top = dpCategory($siteId, ['vi' => $name], slug: "nhom-{$key}");
        $first = dpCategory($siteId, ['vi' => "Con đầu {$name}"], $top, "con-dau-{$key}");
        dpCategory($siteId, ['vi' => "Cháu {$name}"], $first, "chau-{$key}");
    }

    $pane = dpProductsPane($this->get('http://sp.platform.test/gioi-thieu')->assertOk()->getContent());
    preg_match_all('#\sid="([^"]+)"#', $pane, $ids);
    preg_match_all('#aria-controls="([^"]+)"#', $pane, $controls);

    expect($controls[1])->toHaveCount(4)
        ->and($ids[1])->toBe(array_values(array_unique($ids[1])))
        ->and(array_diff($controls[1], $ids[1]))->toBe([]);
});

it('keeps a non-product child under the Sản phẩm item and drops only the product groups', function (): void {
    $siteId = dpSite();
    dpCategory($siteId, ['vi' => 'Jig & Đồ gá'], slug: 'jig-do-ga');
    dpMenu($siteId, ['Sản phẩm' => ['/san-pham', ['Nhóm jig' => '/jig-do-ga', 'Bảng giá' => '/bang-gia']]]);

    [$pane] = dpMenuPanes($this->get('http://sp.platform.test/gioi-thieu')->assertOk()->getContent());

    expect($pane)->toContain('Bảng giá')->toContain('href="/bang-gia"')->toContain('aria-expanded')
        ->not->toContain('Nhóm jig');
});

it('decides the drawer’s call and Zalo buttons per floating-contact channel', function (): void {
    $profile = ['social_links' => ['zalo' => '0912345678']];
    dpSite('mes.platform.test', products: false, profile: $profile,
        floating: dpFloating([['key' => 'messenger', 'on' => true, 'value' => 'xuongmau']]));
    dpSite('sdt.platform.test', products: false, profile: $profile,
        floating: dpFloating([['key' => 'phone', 'on' => true, 'value' => '0912345678']]));
    dpSite('zl.platform.test', products: false, profile: $profile,
        floating: dpFloating([['key' => 'zalo', 'on' => true, 'value' => '0912345678']]));

    expect($this->get('http://mes.platform.test/gioi-thieu')->assertOk()->getContent())
        ->toContain('sf-drawer__call')->toContain('sf-drawer__zalo')
        ->and($this->get('http://sdt.platform.test/gioi-thieu')->assertOk()->getContent())
        ->not->toContain('sf-drawer__call')->toContain('sf-drawer__zalo')
        ->and($this->get('http://zl.platform.test/gioi-thieu')->assertOk()->getContent())
        ->toContain('sf-drawer__call')->not->toContain('sf-drawer__zalo');
});

it('draws the footer only when it has something to show, with no contact caption', function (): void {
    dpSite('co.platform.test', products: false);
    $empty = dpSite('khong.platform.test', products: false, phone: '', header: ['text_size' => false]);
    app(Tenancy::class)->enter($empty, fn () => SiteSetting::query()->where('key', 'brand')->update(['value' => ['name' => 'Xưởng Mẫu']]));

    expect(dpDrawer($this->get('http://co.platform.test/gioi-thieu')->assertOk()->getContent()))
        ->toContain('<div class="sf-drawer__foot">')->not->toContain('Kết nối với chúng tôi')
        ->and(dpDrawer($this->get('http://khong.platform.test/gioi-thieu')->assertOk()->getContent()))
        ->not->toContain('sf-drawer__foot')->not->toContain('sf-drawer__cap');
});

it('keeps the phone menu tone to auto, light or dark, light when the setting is missing or anything else', function (): void {
    $tone = fn (mixed $raw): string => StorefrontChrome::header(['drawer_tone' => $raw], 'vi', 'vi')['drawer_tone'] ?? 'missing';

    expect($tone('auto'))->toBe('auto')->and($tone('light'))->toBe('light')->and($tone('dark'))->toBe('dark')
        ->and($tone(null))->toBe('light')->and($tone('Light'))->toBe('light')->and($tone(''))->toBe('light')
        ->and($tone(1))->toBe('light')->and($tone(['dark']))->toBe('light')
        ->and(StorefrontChrome::header([], 'vi', 'vi')['drawer_tone'] ?? 'missing')->toBe('light')
        // auto follows the header bar, which is dark on every site
        ->and(StorefrontChrome::drawerDark(['drawer_tone' => 'auto']))->toBeTrue()
        ->and(StorefrontChrome::drawerDark(['drawer_tone' => 'dark']))->toBeTrue()
        ->and(StorefrontChrome::drawerDark(['drawer_tone' => 'light']))->toBeFalse()
        ->and(StorefrontChrome::drawerDark([]))->toBeFalse();
});

it('keeps the phone menu accent to neutral or brand, neutral when the setting is missing or anything else', function (): void {
    $accent = fn (mixed $raw): string => StorefrontChrome::header(['drawer_accent' => $raw], 'vi', 'vi')['drawer_accent'] ?? 'missing';

    expect($accent('brand'))->toBe('brand')->and($accent('neutral'))->toBe('neutral')
        ->and($accent(null))->toBe('neutral')->and($accent('Brand'))->toBe('neutral')->and($accent(''))->toBe('neutral')
        ->and($accent(1))->toBe('neutral')->and($accent(['brand']))->toBe('neutral')
        ->and(StorefrontChrome::header([], 'vi', 'vi')['drawer_accent'] ?? 'missing')->toBe('neutral');
});

/** The phone menu's markup in a page: from the drawer to the no-script styles after it. */
function dpDrawer(string $html): string
{
    $from = (int) strpos($html, '<div id="mobile-menu"');

    return substr($html, $from, (int) strpos($html, '<noscript>', $from) - $from);
}

it('starts a parent’s panel with “Tổng quan” for its own page, current when that page is shown, in the drawer only', function (): void {
    $siteId = dpSite('tq.platform.test', products: false);
    dpMenu($siteId, [
        'Giới thiệu' => ['/gioi-thieu', ['Lịch sử' => '/lich-su', 'Đội ngũ' => '/doi-ngu']],
        'Dịch vụ' => ['#', ['Gia công' => '/gia-cong']],                    // no page of its own: no overview
        'Năng lực' => ['/nang-luc', ['Năng lực chung' => '/nang-luc', 'Máy móc' => '/may-moc']],   // a child already links it
    ]);

    $html = $this->get('http://tq.platform.test/gioi-thieu')->assertOk()->getContent();
    $drawer = dpDrawer($html);
    preg_match('#<nav class="sf-nav sf-nav--desk".*?</nav>#s', $html, $desk);

    expect($drawer)
        ->toMatch('#<button type="button" class="sf-nav__link sf-nav__toggle is-trail" aria-current="true" aria-expanded="true" aria-controls="msm-0">(?:<svg class="sf-icon sf-nav__ic"[^>]*>(?:(?!</svg>).)*</svg>)?<span class="sf-nav__t">Giới thiệu</span>#s')
        ->toMatch('#<div class="sf-nav__panel" id="msm-0">\s*<ul class="sf-nav__list sf-nav__nested">\s*<li class="sf-nav__item"><a class="sf-nav__sublink" href="/gioi-thieu" aria-current="page"\s*><span class="sf-nav__t">Tổng quan Giới thiệu</span></a></li>#')
        ->not->toContain('Tổng quan Dịch vụ')->not->toContain('Tổng quan Năng lực')
        ->toMatch('#<button type="button" class="sf-nav__link sf-nav__toggle" aria-expanded="false" aria-controls="msm-1">(?:<svg class="sf-icon sf-nav__ic"[^>]*>(?:(?!</svg>).)*</svg>)?<span class="sf-nav__t">Dịch vụ</span>#s')
        ->and(substr_count($drawer, 'aria-current="page"'))->toBe(1)       // one current row per tab
        ->and($drawer)->not->toContain('sf-nav__chev')                       // no split link + chevron in the drawer
        ->and($desk[0] ?? '')->not->toContain('Tổng quan')->toContain('sf-nav__chev');   // the desktop bar keeps its link and chevron
    expect(StorefrontChrome::drawerOverview(['label' => 'A', 'url' => '#', 'children' => []]))->toBeNull()
        ->and(StorefrontChrome::drawerOverview(['label' => 'A', 'url' => '/a', 'active' => false, 'children' => [['label' => 'B', 'url' => '/b']]]))
        ->toBe(['label' => 'Tổng quan A', 'url' => '/a', 'active' => false, 'attrs' => []]);
});

it('makes a second-level parent one toggle with its own overview row, which keeps the parent’s new-tab link', function (): void {
    $siteId = dpSite('l2.platform.test', products: false);
    dpMenu($siteId, ['Giới thiệu' => ['/gioi-thieu', ['Lịch sử' => '/lich-su', 'Đội ngũ' => '/doi-ngu']]]);
    app(Tenancy::class)->enter($siteId, function (): void {
        $team = MenuItem::query()->where('url', '/doi-ngu')->firstOrFail();
        $team->forceFill(['meta' => ['target' => '_blank']])->save();
        $engineer = MenuItem::query()->create(['menu_id' => $team->menu_id, 'parent_id' => $team->id, 'position' => 0, 'link_type' => 'url', 'url' => '/ky-su']);
        $engineer->translations()->create(['locale' => 'vi', 'label' => 'Kỹ sư']);
    });

    $html = $this->get('http://l2.platform.test/')->assertOk()->getContent();
    $drawer = dpDrawer($html);
    preg_match('#<nav class="sf-nav sf-nav--desk".*?</nav>#s', $html, $desk);

    expect($drawer)
        ->toMatch('#<button type="button" class="sf-nav__sublink sf-nav__toggle" aria-expanded="false" aria-controls="msm-0-1"><span class="sf-nav__t">Đội ngũ</span>#')
        ->toMatch('#<div class="sf-nav__panel" id="msm-0-1">\s*<ul class="sf-nav__list sf-nav__nested">\s*<li class="sf-nav__item"><a class="sf-nav__sublink" href="/doi-ngu"\s+target="_blank"\s+rel="noopener noreferrer"\s*><span class="sf-nav__t">Tổng quan Đội ngũ</span></a></li>#')
        ->toContain('Kỹ sư')
        ->and($desk[0] ?? '')->toMatch('#href="/doi-ngu"[^>]*target="_blank"#')->not->toContain('Tổng quan');
});

it('draws an Instagram disc in the drawer only when the link is filled', function (): void {
    dpSite('khong.platform.test', products: false, profile: ['social_links' => ['facebook' => 'https://facebook.com/comau', 'instagram' => '']]);
    dpSite('co.platform.test', products: false, profile: ['social_links' => ['instagram' => 'https://instagram.com/comau']]);

    $with = $this->get('http://co.platform.test/gioi-thieu')->assertOk()->getContent();
    $without = $this->get('http://khong.platform.test/gioi-thieu')->assertOk()->getContent();

    expect($with)->toContain('href="https://instagram.com/comau"')->toContain('aria-label="Instagram của Xưởng Mẫu"')
        ->and($without)->not->toContain('Instagram');
});

it('drops the overview row when a child links the same page written another way', function (): void {
    $item = ['label' => 'A', 'url' => '/a', 'children' => [['label' => 'Tổng', 'url' => 'https://localhost/a/?x=1']]];

    expect(StorefrontChrome::drawerOverview($item, 'localhost'))->toBeNull()
        ->and(StorefrontChrome::drawerOverview(['label' => 'A', 'url' => '/a', 'children' => [['label' => 'B', 'url' => 'https://other.test/a']]], 'localhost'))->not->toBeNull();
});
