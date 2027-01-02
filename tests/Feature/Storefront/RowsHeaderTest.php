<?php

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Support\ProductIndexLink;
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
use App\Modules\Storefront\EdgeCache\PageEndTime;
use App\Modules\Storefront\Support\DrawerProducts;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Models\SiteModule;
use App\Modules\Tenancy\Models\SiteProfile;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Chrome\Rows\RowTemplates;
use App\Modules\Theme\Chrome\Rows\SiteFacts;
use App\Modules\Theme\Chrome\Rows\TemplateFitter;
use App\Modules\Theme\Chrome\StorefrontChrome;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\StorefrontCards;

/*
 * The header of a website that saved it as rows: the rows of a desktop, the phone row, the phone menu
 * and the notice above them. A website without rows is covered by StorefrontChromeTest.
 */

beforeEach(function (): void {
    DB::connection('pgsql_admin')->statement(
        'truncate tenant_probes, routes, entry_translations, entries,
         site_profile_translations, site_profiles, site_settings, site_locales,
         site_modules, content_sections, domains, sites, tenants, tenant_users, users
         restart identity cascade'
    );
    truncateRbac();
});

/**
 * A website with everything a header can show ($rich), or with its name alone.
 *
 * @return array{id: int, host: string, page: string, pictures: list<string>}
 */
function rhSite(string $host, bool $rich = true, int $links = 4): array
{
    app(ProvisionSite::class)->handle(new ProvisionSiteData(
        tenantName: $host, siteName: $host, hostname: $host,
        ownerEmail: 'owner@'.$host, ownerName: 'Owner', ownerPassword: 'a-strong-password',
    ));
    $id = Site::query()->firstWhere('name', $host)->id;

    return app(Tenancy::class)->enter($id, function () use ($id, $host, $rich, $links): array {
        // a new website comes with a main menu: each website here has the one it is given, or none
        MenuAssignment::query()->delete();
        $brand = $rich
            ? ['name' => 'Xưởng Mẫu', 'phone' => '0901 234 567', 'email' => 'lienhe@mau.test', 'address' => 'Số 1 Đường Thử, TP Hà Nội']
            : ['name' => 'Cửa hàng Nhỏ'];
        rhSetting('general', 'brand', $brand);
        $entry = Entry::query()->create(['type' => 'page', 'status' => 'published', 'published_at' => now()]);
        foreach (['vi' => ['Liên hệ', 'lien-he-mau'], 'en' => ['Contact', 'contact-sample']] as $locale => [$title, $slug]) {
            $entry->translations()->create(['locale' => $locale, 'title' => $title, 'slug' => $slug, 'status' => 'published',
                'body' => ['blocks' => [['type' => 'richtext', 'props' => ['heading' => $title, 'paragraphs' => ['Một đoạn.']]]]]]);
            SiteRoute::query()->create(['locale' => $locale, 'path' => '/'.$slug, 'entry_id' => $entry->id]);
        }
        $site = ['id' => $id, 'host' => $host, 'page' => $entry->ulid, 'pictures' => []];
        if (! $rich) {
            return $site;
        }

        StorefrontCards::logo('logo-'.$id);
        $site['pictures'][] = StorefrontCards::media('chung-nhan-'.$id, 300, 120)->ulid;
        SiteProfile::query()->firstOrFail()->update([
            'social_links' => ['facebook' => 'https://facebook.com/mau', 'youtube' => 'https://youtube.com/mau'],
            'business_hours' => ['days' => 'mon-sat', 'opens' => '07:30', 'closes' => '17:30'],
        ]);
        SiteLocale::query()->create(['locale' => 'en', 'is_default' => false, 'enabled' => true, 'is_public' => true]);
        $main = Menu::query()->create(['name' => 'Chính', 'handle' => 'chinh']);
        foreach (range(1, $links) as $n) {
            MenuItem::query()->create(['menu_id' => $main->id, 'link_type' => 'url', 'url' => 'https://example.com/muc-'.$n, 'position' => $n])
                ->translations()->create(['locale' => 'vi', 'label' => 'Trang mục '.$n]);
        }
        MenuAssignment::query()->create(['region_key' => 'primary', 'locale' => 'vi', 'menu_id' => $main->id]);
        $foot = Menu::query()->create(['name' => 'Chân trang', 'handle' => 'chan-trang']);
        $group = MenuItem::query()->create(['menu_id' => $foot->id, 'link_type' => 'url', 'url' => '#', 'position' => 0]);
        $group->translations()->create(['locale' => 'vi', 'label' => 'Hỗ trợ']);
        MenuItem::query()->create(['menu_id' => $foot->id, 'parent_id' => $group->id, 'link_type' => 'url', 'url' => 'https://example.com/bao-hanh', 'position' => 1])
            ->translations()->create(['locale' => 'vi', 'label' => 'Bảo hành']);
        MenuAssignment::query()->create(['region_key' => 'footer', 'locale' => 'vi', 'menu_id' => $foot->id]);

        return $site;
    });
}

function rhSetting(string $group, string $key, array $value): void
{
    SiteSetting::query()->updateOrCreate(['group_name' => $group, 'key' => $key], ['value' => $value]);
}

/** Gives a website a product list with two groups. */
function rhProducts(int $siteId): void
{
    app(Tenancy::class)->enter($siteId, function (): void {
        SiteModule::query()->updateOrCreate(['module_key' => 'catalog'], ['enabled' => true]);
        $root = null;
        foreach (['san-pham' => 'Sản phẩm', 'may-cua' => 'Máy cưa', 'may-tien' => 'Máy tiện'] as $slug => $name) {
            $group = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'parent_id' => $root?->id, 'position' => 0]);
            $group->translations()->create(['locale' => 'vi', 'name' => $name, 'slug' => $slug]);
            app(TaxonomyPaths::class)->refreshBranch($group->id);
            app(RouteSync::class)->syncTaxonomy($group, 'vi', $slug);
            $root ??= $group;
        }
        ContentSection::query()->updateOrCreate(['key' => 'products'], ['label' => 'Sản phẩm', 'entry_type' => 'post', 'taxonomy_id' => $root->id]);
        Product::query()->create(['status' => 'published', 'published_at' => now()])
            ->translations()->create(['locale' => 'vi', 'name' => 'Sản phẩm 1', 'slug' => 'sp-1']);
    });
}

/** Puts a group under «Máy cưa», and gives the product list and «Máy tiện» a page in English. @return string the path of the new group's page */
function rhMoreGroups(int $siteId): string
{
    return app(Tenancy::class)->enter($siteId, function (): string {
        $group = static fn (string $path): Taxonomy => Taxonomy::query()->whereKey(SiteRoute::query()->where('path', 'like', '%'.$path)->firstOrFail()->taxonomy_id)->firstOrFail();
        foreach (['/san-pham' => ['Products', 'products'], '/may-tien' => ['Lathes', 'lathes']] as $path => [$name, $slug]) {
            $one = $group($path);
            $one->translations()->create(['locale' => 'en', 'name' => $name, 'slug' => $slug]);
            app(RouteSync::class)->syncTaxonomy($one, 'en', $slug);
        }
        $below = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'parent_id' => $group('/may-cua')->id, 'position' => 0]);
        $below->translations()->create(['locale' => 'vi', 'name' => 'Cưa lọng', 'slug' => 'cua-long']);
        app(TaxonomyPaths::class)->refreshBranch($below->id);
        app(RouteSync::class)->syncTaxonomy($below, 'vi', 'cua-long');

        return rhPath($below->id);
    });
}

/** The next page reads the product groups itself, as on a running site: they are worked out once per visit. */
function rhNewVisit(): void
{
    app()->forgetInstance(DrawerProducts::class);
    app()->forgetInstance(ProductIndexLink::class);
}

/** The path of a group's page, by its id or its name. */
function rhPath(int|string $group, string $locale = 'vi'): string
{
    $id = is_int($group) ? $group : Taxonomy::query()->whereHas('translations', fn ($q) => $q->where('name', $group))->firstOrFail()->id;

    return SiteRoute::query()->where('taxonomy_id', $id)->where('locale', $locale)->firstOrFail()->path;
}

/** @param array<string, mixed> $settings the storefront settings by key */
function rhSave(int $siteId, array $settings): void
{
    app(Tenancy::class)->enter($siteId, function () use ($settings): void {
        foreach ($settings as $key => $value) {
            rhSetting('storefront', $key, $value);
        }
    });
}

/** A saved header: rows of cells, a phone row and the items of the phone menu; an item's id is its place. */
function rhHeader(array $rows, array $phone = [[['t' => 'burger']], [['t' => 'logo']], []], array $drawer = [], array $more = []): array
{
    $n = 0;
    $cells = static function (array $cells) use (&$n): array {
        return array_map(static function (array $cell) use (&$n): array {
            return array_map(static function (array $item) use (&$n): array {
                return ['id' => 'i'.++$n, ...$item];
            }, $cell);
        }, $cells);
    };

    return [
        ...$more, 'rows_version' => 1,
        'rows' => array_map(static fn (array $row, int $i): array => ['id' => 'r'.$i, ...$row, 'cells' => $cells($row['cells'])], $rows, array_keys($rows)),
        'phone_row' => ['id' => 'p', 'bg' => 'light', 'cells' => $cells($phone)],
        'drawer' => ['items' => $cells([$drawer])[0]],
    ];
}

/** What a page prints before its body: the notice and the header, the line breaks between tags taken out. */
function rhTop(string $host, string $path = '/lien-he-mau'): string
{
    $html = (string) test()->get('http://'.$host.$path)->assertOk()->getContent();
    expect(substr_count($html, '<header'))->toBe(1)->and(substr_count($html, '<h1'))->toBe(1)
        ->and(preg_match('~(<div class="sf-rw sf-rw__notice".*?)?<header .*</header>~s', $html, $found))->toBe(1);
    preg_match_all('~ id="([^"]+)"~', $html, $ids);
    expect(array_diff_assoc($ids[1], array_unique($ids[1])))->toBe([]);

    return (string) preg_replace('~>\s*\n\s*<~', '><', $found[0]);
}

const RH_GAP = '~<div class="(sf-container sf-rw__line|sf-rw__side|sf-rw__it|sf-drawer__blk)[^>]*></div>~';

it('prints every ready-made header on a full website and, without a gap, on one that has only its name', function (string $key): void {
    $full = rhSite('day-du.platform.test');
    $bare = rhSite('it-oi.platform.test', rich: false);
    rhSave($full['id'], ['header' => TemplateFitter::header($key, new SiteFacts(['vi', 'en'], 'vi', headquarters: true, menus: ['g1'], contactPage: $full['page']))]);
    rhSave($bare['id'], ['header' => TemplateFitter::header($key, new SiteFacts(['vi'], 'vi'))]);

    $html = rhTop($full['host']);
    expect($html)->toContain('sf-rw__main')->toContain('sf-rw__mob')->toContain('data-menu-toggle')
        ->toContain('sf-rw__logo')->toContain('https://example.com/muc-4')->toContain('id="mobile-menu"')
        ->not->toMatch(RH_GAP)->not->toContain('href=""')->not->toContain('loading="lazy"')
        ->and(rhTop($bare['host']))->toContain('Cửa hàng Nhỏ')->not->toMatch(RH_GAP)->not->toContain('tel:')->not->toContain('data-menu-toggle');
})->with(array_keys(RowTemplates::headers()));

it('prints any saved header on two very different websites, without a gap', function (string $fixture): void {
    $stored = json_decode((string) file_get_contents(base_path('tests/Fixtures/chrome-rows/'.$fixture.'.json')), true)['stored'];
    foreach ([rhSite('nhieu.platform.test', links: 11), rhSite('it.platform.test', rich: false)] as $site) {
        rhSave($site['id'], ['header' => $stored]);
        expect(rhTop($site['host']))->toContain('sf-rw__head')->not->toMatch(RH_GAP)->not->toMatch('~01JGZZ~');
    }
})->with(['header-one-language', 'header-shop-three-languages', 'header-over-picture', 'header-damaged']);

it('leaves a website without rows its plain header and its own notice', function (): void {
    $site = rhSite('chua-co-hang.platform.test');
    rhSave($site['id'], ['header' => ['sticky' => true], 'notice' => ['on' => true, 'texts' => ['vi' => 'Nghỉ lễ'], 'until' => '2020-01-01']]);
    $html = (string) $this->get('http://'.$site['host'].'/lien-he-mau')->assertOk()->getContent();

    expect($html)->toContain('<div class="sf-notice">')->toContain('sf-bar__inner')->not->toContain('sf-rw__head');
});

it('puts each item in its cell, and the middle in the true middle when both sides leave it room', function (): void {
    $site = rhSite('o-giua.platform.test');
    $row = static fn (array $left, array $middle, array $right): array => ['cells' => [$left, $middle, $right]];
    $text = static fn (int $n): array => ['t' => 'text', 'text' => ['vi' => trim(str_repeat('chữ ', $n))]];
    rhSave($site['id'], ['header' => rhHeader([
        $row([$text(5)], [$text(6)], [['t' => 'email']]),
        $row([$text(60)], [['t' => 'hours']], []),
        $row([], [], [['t' => 'social']]),
    ])]);
    $html = rhTop($site['host']);

    expect($html)->toMatch('~sf-rw__line--lg"><div class="sf-rw__side sf-rw__side--l">.*?chữ.*?sf-rw__side--m.*?sf-rw__side--r.*?lienhe@mau.test~s')
        ->toMatch('~<div class="sf-container sf-rw__line"><div class="sf-rw__side sf-rw__side--l">~')
        ->toMatch('~<div class="sf-container sf-rw__line"><div class="sf-rw__side sf-rw__side--r">~');
});

it('keeps the marked row and the phone row at the top of the page', function (): void {
    $site = rhSite('dung-yen.platform.test');
    $rows = static fn (bool $sticky): array => rhHeader([['cells' => [[['t' => 'email']], [], []]], ['sticky' => $sticky, 'cells' => [[['t' => 'logo']], [], [['t' => 'nav']]]]]);
    rhSave($site['id'], ['header' => $rows(true)]);
    expect(rhTop($site['host']))->toContain(' sf-header--sticky')
        ->toMatch('~sf-rw--m sf-rw__mob sf-rw__stick"~')->toMatch('~sf-rw--m sf-rw__main sf-rw__stick"~')
        ->and(substr_count(rhTop($site['host']), 'sf-rw__stick'))->toBe(2);
    rhSave($site['id'], ['header' => $rows(false)]);
    expect(rhTop($site['host']))->not->toContain('sf-rw__stick')->not->toContain('sf-header--sticky');
});

it('keeps the phone row up to a wide screen when a laptop has no room for the first links', function (): void {
    $short = rhSite('ngan.platform.test', links: 3);
    $tight = rhSite('chat.platform.test', links: 11);
    rhSave($short['id'], ['header' => rhHeader([['cells' => [[['t' => 'logo']], [], [['t' => 'nav']]]]])]);
    rhSave($tight['id'], ['header' => rhHeader([['cells' => [[['t' => 'logo']], [['t' => 'text', 'text' => ['vi' => str_repeat('Một câu dài ', 4)]]], [['t' => 'nav']]]]])]);

    expect(rhTop($short['host']))->not->toContain('sf-header--menu-xl')->not->toContain('sf-rw__rest')->toContain('max-width:1023.98px')
        ->and(rhTop($tight['host']))->toContain('sf-header--menu-xl')->not->toContain('sf-rw__head--mob')->toContain('sf-rw__rest')->toContain('max-width:1279.98px');
});

it('draws the menu in its look, the home page as a house that is still read out', function (): void {
    $site = rhSite('ngoi-nha.platform.test');
    rhSave($site['id'], ['header' => rhHeader([['cells' => [[['t' => 'nav', 'sty' => 'sep', 'home' => true]], [], []]]])]);
    $html = rhTop($site['host']);

    expect($html)->toContain('sf-rw__nav--sep sf-rw__nav--home')
        ->toMatch('~sf-rw__nav--home".*?<a class="sf-nav__link" href="[^"]*/"[^>]*><svg.*?</svg><span>Trang chủ</span></a>~s')
        ->toContain('https://example.com/muc-1');
});

it('draws the search button with its panel, or the box alone, and neither with the search off', function (): void {
    $site = rhSite('tim-kiem.platform.test');
    $with = static fn (array $item, array $more = []): array => rhHeader([['cells' => [[['t' => 'logo']], [$item], []]]], more: $more);
    rhSave($site['id'], ['header' => $with(['t' => 'search'])]);
    expect(rhTop($site['host']))->toContain('data-search-open')->toContain('id="sf-search-panel"');
    rhSave($site['id'], ['header' => $with(['t' => 'sbox', 'sz' => 'l'])]);
    expect(rhTop($site['host']))->toContain('sf-rw__sbox--l')->toContain('id="sf-search-header"')->not->toContain('id="sf-search-panel"');
    rhSave($site['id'], ['header' => $with(['t' => 'search'], ['search' => false])]);
    expect(rhTop($site['host']))->not->toContain('data-search-open')->not->toContain('id="sf-search-panel"');
});

it('shows a group of links along the row, a button, a picture and the text size', function (): void {
    $site = rhSite('cac-muc.platform.test');
    rhSave($site['id'], ['header' => rhHeader([['cells' => [
        [['t' => 'menu', 'pick' => 'g1'], ['t' => 'img', 'pics' => $site['pictures'], 'text' => ['vi' => 'Chứng nhận']]], [],
        [['t' => 'btn', 'text' => ['vi' => 'Nhận báo giá'], 'do' => ['k' => 'page', 'page' => $site['page']]], ['t' => 'size']],
    ]]])]);

    expect(rhTop($site['host']))->toMatch('~sf-rw__links--row".*?Bảo hành~s')->toContain('alt="Chứng nhận"')
        ->toMatch('~<a class="sf-rw__btn sf-rw__btn--solid" href="[^"]*/lien-he-mau" *>~')->toContain('data-fs-toggle');
    // a page opens in the size the visitor chose, where the header offers one
    expect((string) $this->get('http://'.$site['host'].'/lien-he-mau')->getContent())->toContain(StorefrontChrome::TEXT_SIZE_BOOT);
    rhSave($site['id'], ['header' => rhHeader([['cells' => [[['t' => 'logo']], [], []]]])]);
    expect((string) $this->get('http://'.$site['host'].'/lien-he-mau')->getContent())->not->toContain(StorefrontChrome::TEXT_SIZE_BOOT);
});

it('puts the saved items under the links of the phone menu, in their order', function (): void {
    $site = rhSite('menu-di-dong.platform.test');
    rhSave($site['id'], ['header' => rhHeader([['cells' => [[['t' => 'logo']], [], [['t' => 'nav']]]]], drawer: [['t' => 'phone'], ['t' => 'email'], ['t' => 'lang'], ['t' => 'size']])]);
    $html = rhTop($site['host']);
    $foot = substr($html, (int) strpos($html, 'sf-drawer__foot'));

    expect($foot)->toMatch('~sf-drawer__call.*?0901 234 567.*?lienhe@mau\.test.*?sf-drawer__langs.*?sf-drawer__fs~s')
        ->and(substr($html, (int) strpos($html, 'id="mobile-menu"')))->toContain('https://example.com/muc-1')->toContain('https://example.com/muc-4');
});

it('offers the call once where the bar at the foot of a phone has it', function (): void {
    $site = rhSite('thanh-goi.platform.test');
    $header = rhHeader([['cells' => [[['t' => 'phone']], [], []]]], [[['t' => 'burger']], [['t' => 'logo']], [['t' => 'phone']]], [['t' => 'phone'], ['t' => 'email']]);
    rhSave($site['id'], ['header' => $header]);
    expect(rhTop($site['host']))->toContain('sf-drawer__call')->not->toContain('sf-rw__calls');
    rhSave($site['id'], ['floating_contact' => ['enabled' => true, 'theme' => 'horizontal', 'position' => 'right', 'channels' => [['key' => 'phone', 'on' => true, 'value' => '0901234567']]]]);
    expect(rhTop($site['host']))->toContain('sf-rw__calls')->not->toContain('sf-drawer__call');
});

it('offers the call and the contact page where a website has no menu', function (): void {
    $site = rhSite('khong-menu.platform.test');
    app(Tenancy::class)->enter($site['id'], fn () => MenuAssignment::query()->where('region_key', 'primary')->delete());
    rhSave($site['id'], ['header' => rhHeader([['cells' => [[['t' => 'logo']], [], [['t' => 'nav']]]]])]);

    expect(rhTop($site['host']))->toMatch('~sf-rw__side--r.*?href="tel:.*?sf-rw__btn~s')->not->toContain('sf-nav--desk')->not->toContain('data-menu-toggle');
});

it('shows the notice up to the end of its last day where the website is, and keeps the page no longer', function (): void {
    $site = rhSite('thong-bao.platform.test');
    rhSave($site['id'], ['header' => rhHeader([['cells' => [[['t' => 'logo']], [], []]]]), 'notice' => [
        'on' => true, 'texts' => ['vi' => 'Nghỉ lễ đến hết tuần'], 'until' => '2027-02-20', 'do' => ['k' => 'page', 'page' => $site['page']], 'bg' => 'soft',
    ]]);
    $left = [];
    foreach (['day before' => '2027-02-19 10:00', 'last minute' => '2027-02-20 23:59', 'next day' => '2027-02-21 00:00'] as $when => $at) {
        $this->travelTo(CarbonImmutable::parse($at, 'Asia/Ho_Chi_Minh'));
        app()->forgetInstance(PageEndTime::class);
        $html = rhTop($site['host']);
        $left[$when] = [str_contains($html, 'Nghỉ lễ đến hết tuần'), app(PageEndTime::class)->secondsLeft()];
    }
    expect($left)->toBe(['day before' => [true, 38 * 3600], 'last minute' => [true, 60], 'next day' => [false, null]]);

    $this->travelTo(CarbonImmutable::parse('2027-02-20 08:00', 'Asia/Ho_Chi_Minh'));
    expect(rhTop($site['host']))->toMatch('~sf-rw__notice.*?<p><a class="sf-rw__link" href="[^"]*/lien-he-mau" *>Nghỉ lễ đến hết tuần</a></p>.*?<header ~s')
        ->and(rhTop($site['host'], '/en/contact-sample'))->toContain('Nghỉ lễ đến hết tuần');
});

it('shows the words of a notice alone when its page is gone', function (): void {
    $site = rhSite('mat-trang.platform.test');
    rhSave($site['id'], ['header' => rhHeader([['cells' => [[['t' => 'logo']], [], []]]]), 'notice' => ['on' => true, 'texts' => ['vi' => 'Nghỉ lễ'], 'do' => ['k' => 'page', 'page' => '01JGZZZZZZZZZZZZZZZZZZZZZC']]]);

    expect(rhTop($site['host']))->toContain('<p>Nghỉ lễ</p>');
});

it('reads what header and footer point at once for both', function (): void {
    $site = rhSite('truy-van.platform.test');
    $count = function () use ($site): int {
        $this->get('http://'.$site['host'].'/lien-he-mau')->assertOk();
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->get('http://'.$site['host'].'/lien-he-mau')->assertOk();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };
    $button = ['t' => 'btn', 'text' => ['vi' => 'Liên hệ'], 'do' => ['k' => 'page', 'page' => $site['page']]];
    $strip = ['t' => 'img', 'pics' => $site['pictures'], 'text' => ['vi' => 'Chứng nhận']];
    rhSave($site['id'], ['header' => ['sticky' => true], 'footer' => ['about' => 'Giới thiệu.']]);
    $plain = $count();
    rhSave($site['id'], ['header' => rhHeader([
        ['cells' => [[['t' => 'address'], ['t' => 'email']], [], [['t' => 'menu', 'pick' => 'g1'], ['t' => 'lang']]]],
        ['sticky' => true, 'cells' => [[['t' => 'logo'], $strip], [['t' => 'nav']], [['t' => 'search'], ['t' => 'phone'], $button]]],
    ], drawer: [$button, ['t' => 'social'], ['t' => 'lang']])]);
    $header = $count();
    rhSave($site['id'], ['footer' => ['rows_version' => 1, 'rows' => [['id' => 'f1', 'cells' => [[['id' => 'f2', ...$button], ['id' => 'f3', ...$strip]], [['id' => 'f4', 't' => 'menu', 'pick' => 'g1']]]]]]]);

    expect(['header' => $header - $plain, 'with footer' => $count() - $plain])->toBe(['header' => 2, 'with footer' => 2]);
});

it('lists the product groups from one button, and looks them up only for an item some screen shows', function (): void {
    $site = rhSite('nhom-hang.platform.test');
    rhProducts($site['id']);
    $header = static fn (string $dev): array => rhHeader([
        ['cells' => [[['t' => 'logo']], [], [['t' => 'nav']]]],
        ['dev' => 'desk', 'cells' => [[['t' => 'cats', 'dev' => $dev], ['t' => 'email']], [], []]],
    ], more: ['drawer_products' => false]);
    $read = function () use ($site): array {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $html = rhTop($site['host']);
        $queries = implode("\n", array_column(DB::getQueryLog(), 'query'));
        DB::disableQueryLog();

        return [$html, $queries];
    };
    rhSave($site['id'], ['header' => $header('all')]);
    [$html, $queries] = $read();
    expect($html)->toMatch('~<summary class="sf-rw__btn">.*?Máy cưa.*?Máy tiện~s')->and($queries)->toContain('nlevel(root.path)');
    rhSave($site['id'], ['header' => $header('phone')]);
    [$html, $queries] = $read();
    expect($html)->not->toContain('Máy cưa')->toContain('lienhe@mau.test')->and($queries)->not->toContain('nlevel(root.path)');
});

it('does not count an item no screen shows: the call and the quote button keep their place', function (): void {
    $site = rhSite('khong-hien.platform.test');
    app(Tenancy::class)->enter($site['id'], fn () => MenuAssignment::query()->where('region_key', 'primary')->delete());
    $button = ['t' => 'btn', 'dev' => 'phone', 'text' => ['vi' => 'Nút bị ẩn'], 'do' => ['k' => 'page', 'page' => $site['page']]];
    rhSave($site['id'], ['header' => rhHeader([['cells' => [[['t' => 'logo']], [['t' => 'phone', 'dev' => 'phone'], $button], [['t' => 'nav']]]]])]);

    expect(rhTop($site['host']))->not->toContain('Nút bị ẩn')
        ->toMatch('~sf-rw__side--r.*?href="tel:.*?sf-rw__btn~s');
});

/** The links of the main menu as they stand in the row: what a screen of 1280px shows, or a laptop ($laptop). */
function rhShown(string $html, bool $laptop): array
{
    expect(preg_match('~<nav class="sf-nav sf-nav--desk sf-rw__nav[^>]*>(.*?)</nav>~s', $html, $nav))->toBe(1);
    $dom = new DOMDocument;
    @$dom->loadHTML('<?xml encoding="utf-8"?><div>'.$nav[1].'</div>');
    $row = $rest = [];
    foreach ((new DOMXPath($dom))->query('//div/ul/li') as $li) {
        $classes = explode(' ', $li->getAttribute('class'));
        if ($li->parentNode->parentNode->getAttribute('class') !== '' || in_array($laptop ? 'sf-rw__xl' : 'sf-rw__lg', $classes, true)) {
            continue;
        }
        if (in_array('sf-rw__rest', $classes, true)) {
            foreach ((new DOMXPath($dom))->query('.//a', $li) as $a) {
                $rest[] = $a->getAttribute('href');
            }
        } else {
            $row[] = $li->getElementsByTagName('a')->item(0)?->getAttribute('href');
        }
    }

    return [$row, $rest];
}

it('keeps the menu on one line: what has no room goes under «Thêm», each link once on every screen', function (string $host, int $links, array $cells): void {
    $site = rhSite($host, links: $links);
    rhSave($site['id'], ['header' => rhHeader([['cells' => $cells]])]);
    $html = rhTop($site['host']);
    $all = array_map(static fn (int $n): string => 'https://example.com/muc-'.$n, range(1, $links));

    $kept = [];
    foreach ([true, false] as $laptop) {
        [$row, $rest] = rhShown($html, $laptop);
        expect([...$row, ...$rest])->toBe($all)->and(count($row))->toBeGreaterThanOrEqual(3);
        $kept[] = count($row);
    }
    expect($kept[1])->toBeGreaterThanOrEqual($kept[0])->and($kept[0])->toBeLessThan($links)
        ->and($html)->toContain('<span>'.__('storefront.fc_more').'</span>');
})->with([
    'eleven links beside a logo' => ['dai-mot.platform.test', 11, [[['t' => 'logo']], [], [['t' => 'nav']]]],
    'fourteen beside a logo and a number' => ['dai-hai.platform.test', 14, [[['t' => 'logo']], [], [['t' => 'nav'], ['t' => 'search'], ['t' => 'phone']]]],
]);

it('gives each side of a centred logo half of the row, and the phone row to a menu with no room for three links', function (): void {
    $site = rhSite('giua.platform.test', links: 7);
    $long = ['t' => 'text', 'text' => ['vi' => str_repeat('Một câu rất dài ', 7)]];
    rhSave($site['id'], ['header' => rhHeader([['cells' => [[['t' => 'logo']], [], [['t' => 'nav']]]]])]);
    $free = count(rhShown(rhTop($site['host']), false)[0]);
    rhSave($site['id'], ['header' => rhHeader([['cells' => [[['t' => 'nav']], [['t' => 'logo']], []]]])]);
    $halved = count(rhShown(rhTop($site['host']), false)[0]);
    rhSave($site['id'], ['header' => rhHeader([['cells' => [[['t' => 'logo']], [$long], [['t' => 'nav']]]]])]);
    $crowded = rhTop($site['host']);

    expect($halved)->toBeLessThan($free)
        ->and($crowded)->toContain('sf-rw__head--mob')->toContain('max-width:99999px')->not->toContain('sf-rw__rest')
        ->and(substr_count($crowded, 'https://example.com/muc-7'))->toBe(2);
});

/** Gives the sample page another body. */
function rhBody(int $siteId, array $blocks): void
{
    app(Tenancy::class)->enter($siteId, fn () => EntryTranslation::query()->where('slug', 'lien-he-mau')->firstOrFail()->update(['body' => ['blocks' => $blocks]]));
}

it('lays the last row and the phone row over the picture a page opens with, and only over a picture', function (): void {
    $site = rhSite('tren-hinh.platform.test');
    $header = rhHeader([['cells' => [[['t' => 'address']], [], []]], ['bg' => 'light', 'sticky' => true, 'over' => true, 'cells' => [[['t' => 'logo']], [], [['t' => 'nav']]]]]);
    rhSave($site['id'], ['header' => $header]);
    $picture = app(Tenancy::class)->enter($site['id'], fn () => StorefrontCards::media('bia', 1600, 900)->id);
    $text = ['type' => 'richtext', 'props' => ['heading' => 'Chữ', 'paragraphs' => ['Một đoạn.']]];

    foreach ([['type' => 'hero', 'props' => ['heading' => 'Một', 'image_url' => $picture]], ['type' => 'page_header', 'props' => ['title' => 'Một', 'image_url' => $picture]]] as $lead) {
        rhBody($site['id'], [$lead, $text]);
        $page = (string) $this->get('http://'.$site['host'].'/lien-he-mau')->assertOk()->getContent();
        $html = rhTop($site['host']);
        expect(substr_count($html, 'sf-rw__over'))->toBe(2)->and(substr_count($html, '--rw-bg:linear-gradient('))->toBe(2)
            ->and($html)->toMatch('~sf-rw__main sf-rw__stick sf-rw__over" style="--rw-bg:linear-gradient~')
            ->toMatch('~sf-rw__mob[^"]* sf-rw__over" style="--rw-bg:linear-gradient~')
            // the picture keeps its own first paint: asked for at once, and the only one with the high priority
            ->and(substr_count($page, 'fetchpriority="high"'))->toBe(1)
            ->and($page)->toMatch('~<img[^>]*loading="eager" fetchpriority="high"~');
    }
    // the menu in the row over the picture is cut for its own logo, and never left whole on two lines
    rhSave($site['id'], ['header' => rhHeader([['bg' => 'light', 'over' => true, 'cells' => [[['t' => 'nav', 'sty' => 'caps']], [['t' => 'logo', 'sz' => 'l']], [['t' => 'search']]]]])]);
    $menu = rhShown(rhTop($site['host']), false);
    expect($menu[1] !== [] || str_contains(rhTop($site['host']), 'sf-rw__head--mob'))->toBeTrue();
    rhSave($site['id'], ['header' => $header]);

    foreach ([[['type' => 'hero', 'props' => ['heading' => 'Một']], $text], [$text, ['type' => 'hero', 'props' => ['heading' => 'Một', 'image_url' => $picture]]]] as $blocks) {
        rhBody($site['id'], $blocks);
        expect(rhTop($site['host']))->not->toContain('sf-rw__over')->not->toContain('linear-gradient')->toContain('sf-rw__stick');
    }
});

it('lies over nothing on a list of cards or beside the columns of a slider', function (): void {
    $site = rhSite('danh-sach.platform.test');
    rhProducts($site['id']);
    rhSave($site['id'], ['header' => rhHeader([['sticky' => true, 'over' => true, 'cells' => [[['t' => 'logo']], [], [['t' => 'nav']]]]])]);
    $picture = app(Tenancy::class)->enter($site['id'], function (): int {
        Taxonomy::query()->whereNull('parent_id')->whereHas('translations', fn ($q) => $q->where('name', 'Sản phẩm'))->firstOrFail()->update(['list_template' => 'grid-project']);

        return StorefrontCards::media('bia', 1600, 900)->id;
    });
    expect((string) $this->get('http://'.$site['host'].'/san-pham')->assertOk()->getContent())
        ->toContain('sf-rw__head')->toContain('sf-list--')->not->toContain('sf-rw__over');

    $slider = ['slides' => [['heading' => 'Một', 'image_url' => $picture], ['heading' => 'Hai', 'image_url' => $picture]]];
    rhBody($site['id'], [['type' => 'hero_slider', 'props' => $slider]]);
    expect(rhTop($site['host']))->toContain('sf-rw__over');
    rhBody($site['id'], [['type' => 'hero_slider', 'props' => ['cat_from' => 'cats', ...$slider]]]);
    expect((string) $this->get('http://'.$site['host'].'/lien-he-mau')->getContent())->toContain('<div class="sf-hs ')->not->toContain('sf-rw__over');
});

it('follows the frame of a page: over the photo above a side column, never over a bar of links, and gone with its styles', function (): void {
    $site = rhSite('khung.platform.test');
    rhSave($site['id'], ['header' => rhHeader([['sticky' => true, 'over' => true, 'cells' => [[['t' => 'logo']], [], [['t' => 'nav']]]]])]);
    $picture = app(Tenancy::class)->enter($site['id'], fn () => StorefrontCards::media('bia', 1600, 900)->id);
    $frame = fn (array $frame) => app(Tenancy::class)->enter($site['id'], fn () => Entry::query()->where('ulid', $site['page'])->firstOrFail()->update(['meta' => ['frame' => $frame]]));
    rhBody($site['id'], [
        ['type' => 'hero', 'props' => ['heading' => 'Một', 'image_url' => $picture]],
        ...array_map(static fn (string $heading): array => ['type' => 'faq', 'props' => ['heading' => $heading, 'items' => [['q' => 'Hỏi?', 'a' => 'Đáp.']]]], ['Hai', 'Ba', 'Bốn']),
    ]);
    rhSave($site['id'], ['layout_blocks' => ['post_aside' => ['vi' => ['blocks' => [['type' => 'faq', 'props' => ['heading' => 'Bên', 'items' => [['q' => 'Gì?', 'a' => 'Đó.']]]]]]]]]);
    $page = fn (): string => (string) $this->get('http://'.$site['host'].'/lien-he-mau')->assertOk()->getContent();

    $frame(['side' => 'right', 'side_from' => 'shared']);
    expect($page())->toContain('sf-beside--right')->toContain('sf-rw__over');

    $frame(['toc' => true]);
    expect($page())->toContain('class="sf-ptoc')->toContain('sf-rw__head')->not->toContain('sf-rw__over');

    $frame(['head' => 'none']);
    expect($page())->not->toContain('<header')->not->toContain('sf-rw');
});

it('names the search box of the panel by what it is, also beside the text size', function (): void {
    $site = rhSite('co-chu.platform.test', rich: false);
    // the plain header: the text size and the search on, no menu
    rhSave($site['id'], ['header' => ['top_bar' => true, 'text_size' => true, 'search' => true]]);
    $plain = rhTop($site['host']);
    preg_match('~id="sf-search-panel".*?</form>~s', $plain, $panel);

    expect($plain)->toContain('data-fs-toggle')
        ->and($panel[0] ?? '')->toContain('aria-label="'.__('storefront.search.field').'"')
        ->not->toContain(__('storefront.text_size_xl'))->not->toContain('sf-sform__label');
});

it('prints the fullest header and footer within the page\'s number of queries', function (): void {
    $site = rhSite('day-nhat.platform.test', links: 14);
    rhProducts($site['id']);
    $count = function () use ($site): int {
        $this->get('http://'.$site['host'].'/lien-he-mau')->assertOk();
        rhNewVisit();
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->get('http://'.$site['host'].'/lien-he-mau')->assertOk();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };
    $plain = $count();
    rhSave($site['id'], [
        'header' => rhHeader([
            ['cells' => [[['t' => 'phone'], ['t' => 'email']], [['t' => 'sbox', 'cat' => true]], [['t' => 'lang'], ['t' => 'social'], ['t' => 'size']]]],
            ['over' => true, 'sticky' => true, 'cells' => [[['t' => 'logo']], [], [['t' => 'nav'], ['t' => 'cats'], ['t' => 'search']]]],
        ], drawer: [['t' => 'btn', 'text' => ['vi' => 'Liên hệ'], 'do' => ['k' => 'page', 'page' => $site['page']]], ['t' => 'phone', 'pick' => 'all'], ['t' => 'social'], ['t' => 'lang']]),
        'footer' => ['rows_version' => 1, 'rows' => [['id' => 'f', 'bg' => 'dark', 'cells' => [[['id' => 'a', 't' => 'logo']], [['id' => 'b', 't' => 'menu', 'pick' => 'g1']], [['id' => 'c', 't' => 'img', 'pics' => $site['pictures']]]]]]],
    ]);

    // what an item points at is looked up once for both: five reads for the product groups (the phone menu's own
    // tab needs the same five), one for the pages and one for the pictures
    expect($count() - $plain)->toBe(7);
});

it('links a product group to its own page, also when it has groups under it', function (): void {
    $site = rhSite('nhom-con.platform.test');
    rhProducts($site['id']);
    rhMoreGroups($site['id']);
    rhSave($site['id'], ['header' => rhHeader([['cells' => [[['t' => 'logo']], [], [['t' => 'nav'], ['t' => 'cats']]]]])]);
    $own = app(Tenancy::class)->enter($site['id'], fn (): string => rhPath('Máy cưa'));
    $html = rhTop($site['host']);

    expect(preg_match('~<ul class="sf-rw__panel".*?</ul>~s', $html, $list))->toBe(1)
        ->and($list[0])->toContain('href="'.$own.'">Máy cưa</a>')->toContain('>Máy tiện</a>')->not->toContain('href="#"');
    // the group being read is marked
    expect((string) $this->get('http://'.$site['host'].$own)->assertOk()->getContent())->toContain('href="'.$own.'" aria-current="page">Máy cưa</a>');
});

it('marks the section a page sits in, and the home page, in the menu of a row', function (): void {
    $site = rhSite('dang-o-dau.platform.test', links: 2);
    rhProducts($site['id']);
    [$list, $group] = app(Tenancy::class)->enter($site['id'], function (): array {
        $item = MenuItem::query()->create(['menu_id' => Menu::query()->where('handle', 'chinh')->firstOrFail()->id, 'link_type' => 'url', 'url' => rhPath('Sản phẩm'), 'position' => 9]);
        $item->translations()->create(['locale' => 'vi', 'label' => 'Sản phẩm']);

        return [rhPath('Sản phẩm'), rhPath('Máy cưa')];
    });
    rhSave($site['id'], ['header' => rhHeader([['cells' => [[['t' => 'logo']], [], [['t' => 'nav', 'home' => true]]]]])]);
    $nav = function (string $path) use ($site): string {
        preg_match('~<nav class="sf-nav sf-nav--desk sf-rw__nav.*?</nav>~s', (string) $this->get('http://'.$site['host'].$path)->assertOk()->getContent(), $found);

        return $found[0] ?? '';
    };
    $section = '~<a class="sf-nav__link is-trail" href="'.$list.'" +aria-current="true"~';
    $house = '~<a class="sf-nav__link" href="/" +aria-current="page"~';

    expect($nav($group))->toMatch($section)->not->toMatch($house)
        ->and($nav('/lien-he-mau'))->not->toMatch($section)->not->toMatch($house)
        ->and($nav('/'))->toMatch($house);
});

/** The product groups a page's search box offers: the address's word => the name, and the one chosen; null = no choice. */
function rhChoice(string $host, string $path): ?array
{
    rhNewVisit();
    $html = (string) test()->get('http://'.$host.$path)->assertOk()->getContent();
    if (preg_match('~<select class="sf-rw__cat" name="danh-muc" aria-label="[^"]+">(.*?)</select>~s', $html, $select) !== 1) {
        expect($html)->not->toContain('sf-rw__cat')->not->toContain('sf-rw__sbox--cat');

        return null;
    }
    expect($html)->toMatch('~sf-rw__sbox--cat">\\s*<form[^>]*action="[^"]*/tim-kiem".*?<select.*?</select>\\s*<input~s');
    preg_match_all('~<option value="([^"]*)"( selected)? *>([^<]*)</option>~', $select[1], $options);

    return ['groups' => array_combine($options[1], $options[3]), 'chosen' => array_values(array_filter($options[1], static fn (string $value, int $i): bool => $options[2][$i] !== '', ARRAY_FILTER_USE_BOTH))];
}

it('lets a visitor keep the search to a product group, and holds that choice on the results page', function (): void {
    $site = rhSite('chon-nhom.platform.test');
    $box = static fn (bool $choice): array => ['header' => rhHeader([['cells' => [[['t' => 'logo']], [['t' => 'sbox', 'cat' => $choice]], []]]])];
    rhSave($site['id'], $box(true));
    // a website without product groups: the box alone
    expect(rhChoice($site['host'], '/lien-he-mau'))->toBeNull()->and(rhTop($site['host']))->toContain('id="sf-search-header"');

    rhProducts($site['id']);
    $below = ltrim(rhMoreGroups($site['id']), '/');
    [$saws, $lathes, $english] = app(Tenancy::class)->enter($site['id'], fn (): array => array_map(static fn (string $path): string => ltrim($path, '/'), [rhPath('Máy cưa'), rhPath('Máy tiện'), rhPath('Máy tiện', 'en')]));
    $all = ['' => __('storefront.all', [], 'vi'), $saws => 'Máy cưa', $lathes => 'Máy tiện'];
    expect(rhChoice($site['host'], '/lien-he-mau'))->toBe(['groups' => $all, 'chosen' => []])
        ->and(rhChoice($site['host'], '/tim-kiem?q=may&danh-muc='.$lathes))->toBe(['groups' => $all, 'chosen' => [$lathes]])
        // a group further down is offered only while the search is kept to it
        ->and(rhChoice($site['host'], '/tim-kiem?q=may&danh-muc='.$below))->toBe(['groups' => [...$all, $below => 'Cưa lọng'], 'chosen' => [$below]])
        ->and(rhChoice($site['host'], '/tim-kiem?q=may&danh-muc=khong-co'))->toBe(['groups' => $all, 'chosen' => []])
        // in English only the group that has an English page
        ->and(rhChoice($site['host'], '/en/contact-sample'))->toBe(['groups' => ['' => __('storefront.all', [], 'en'), $english => 'Lathes'], 'chosen' => []]);

    rhSave($site['id'], $box(false));
    expect(rhChoice($site['host'], '/lien-he-mau'))->toBeNull();

    // the phone menu is too narrow for it: the box alone
    rhSave($site['id'], ['header' => rhHeader([['cells' => [[['t' => 'logo']], [], []]]], drawer: [['t' => 'sbox', 'cat' => true]])]);
    expect(rhChoice($site['host'], '/lien-he-mau'))->toBeNull()->and(rhTop($site['host']))->toContain('id="sf-search-drawer"');
});

it('reads the product groups once for the phone menu, the list and the search box', function (): void {
    $site = rhSite('mot-lan-doc.platform.test');
    rhProducts($site['id']);
    $reads = function (array $items, bool $tab) use ($site): int {
        rhSave($site['id'], ['header' => rhHeader([['cells' => [[['t' => 'logo']], $items, [['t' => 'nav']]]]], more: ['drawer_products' => $tab])]);
        rhNewVisit();
        DB::enableQueryLog();
        DB::flushQueryLog();
        rhTop($site['host']);
        $queries = implode("\n", array_column(DB::getQueryLog(), 'query'));
        DB::disableQueryLog();

        return substr_count($queries, 'taxonomies.path <@ root.path');
    };
    $box = ['t' => 'sbox', 'cat' => true];

    expect([$reads([$box], false), $reads([$box, ['t' => 'cats']], false), $reads([$box, ['t' => 'cats']], true), $reads([['t' => 'sbox']], false)])->toBe([1, 1, 1, 0]);
});
