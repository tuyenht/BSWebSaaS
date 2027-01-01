<?php

use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Menu;
use App\Modules\Cms\Models\MenuAssignment;
use App\Modules\Cms\Models\MenuItem;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Media\Models\Media;
use App\Modules\Provisioning\Actions\ProvisionSite;
use App\Modules\Provisioning\Data\ProvisionSiteData;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Models\SiteProfile;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Chrome\Rows\RowTemplates;
use App\Modules\Theme\Chrome\Rows\SiteFacts;
use App\Modules\Theme\Chrome\Rows\TemplateFitter;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\StorefrontCards;

/*
 * The footer of a website that saved it as rows: each item is drawn from what the website has, and
 * what it does not have leaves no gap. A website without rows is covered by StorefrontChromeTest.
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
 * A website with everything a footer can show ($rich), or with its name alone.
 *
 * @return array{id: int, host: string, page: string, pictures: list<string>}
 */
function rfSite(string $host, bool $rich = true, int $branches = 3): array
{
    app(ProvisionSite::class)->handle(new ProvisionSiteData(
        tenantName: $host, siteName: $host, hostname: $host,
        ownerEmail: 'owner@'.$host, ownerName: 'Owner', ownerPassword: 'a-strong-password',
    ));
    $id = Site::query()->firstWhere('name', $host)->id;

    return app(Tenancy::class)->enter($id, function () use ($id, $host, $rich, $branches): array {
        $brand = $rich
            ? ['name' => 'Xưởng Mẫu', 'license' => '0100000001', 'phone' => '0901 234 567', 'email' => 'lienhe@mau.test', 'address' => 'Số 1 Đường Thử, TP Hà Nội']
            : ['name' => 'Cửa hàng Nhỏ'];
        SiteSetting::query()->updateOrCreate(['group_name' => 'general', 'key' => 'brand'], ['value' => $brand]);
        $entry = Entry::query()->create(['type' => 'page', 'status' => 'published', 'published_at' => now()]);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Liên hệ', 'slug' => 'lien-he-mau', 'status' => 'published',
            'body' => ['blocks' => [['type' => 'richtext', 'props' => ['heading' => 'Liên hệ', 'paragraphs' => ['Một đoạn.']]]]]]);
        SiteRoute::query()->create(['locale' => 'vi', 'path' => '/lien-he-mau', 'entry_id' => $entry->id]);
        $site = ['id' => $id, 'host' => $host, 'page' => $entry->ulid, 'pictures' => []];
        if (! $rich) {
            return $site;
        }

        $entry->translations()->create(['locale' => 'en', 'title' => 'Contact', 'slug' => 'contact-sample', 'status' => 'published',
            'body' => ['blocks' => [['type' => 'richtext', 'props' => ['heading' => 'Contact', 'paragraphs' => ['One paragraph.']]]]]]);
        SiteRoute::query()->create(['locale' => 'en', 'path' => '/contact-sample', 'entry_id' => $entry->id]);
        StorefrontCards::logo('logo-'.$id);
        SiteProfile::query()->firstOrFail()->update([
            'social_links' => ['facebook' => 'https://facebook.com/mau', 'youtube' => 'https://youtube.com/mau'],
            'business_hours' => ['days' => 'mon-sat', 'opens' => '07:30', 'closes' => '17:30'],
            'moit_registered' => true, 'moit_url' => 'http://online.gov.vn/mau', 'license_issued_at' => '2012-03-04',
        ]);
        SiteLocale::query()->create(['locale' => 'en', 'is_default' => false, 'enabled' => true, 'is_public' => true]);
        foreach (['a', 'b'] as $slug) {
            $site['pictures'][] = StorefrontCards::media('chung-nhan-'.$slug.$id, 300, 120)->ulid;
        }
        SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'footer'], ['value' => [
            'about' => 'Giới thiệu ngắn.', 'legal' => ['license_issuer' => 'Sở Thử Nghiệm'], 'copyright' => ['start_year' => 2010],
            'credit' => ['label' => 'Nhà Thiết Kế', 'url' => 'https://designer.example'],
            'factories' => array_map(static fn (int $n): array => ['key' => 'noi-'.$n, 'title' => 'Chi nhánh '.$n, 'address' => "Lô {$n}, KCN Thử", 'phone' => '0901 000 00'.($n % 10)], range(1, $branches)),
        ]]);

        $menu = Menu::query()->create(['name' => 'Chân trang', 'handle' => 'chan-trang']);
        foreach (['Sản phẩm' => 8, 'Hỗ trợ' => 3] as $label => $links) {
            $group = MenuItem::query()->create(['menu_id' => $menu->id, 'link_type' => 'url', 'url' => '#', 'position' => $links === 8 ? 0 : 1]);
            $group->translations()->create(['locale' => 'vi', 'label' => $label]);
            foreach (range(1, $links) as $n) {
                $link = MenuItem::query()->create(['menu_id' => $menu->id, 'parent_id' => $group->id, 'link_type' => 'url', 'url' => 'https://example.com/'.$links.$n, 'position' => $n]);
                $link->translations()->create(['locale' => 'vi', 'label' => $label.' '.$n]);
            }
        }
        MenuAssignment::query()->create(['region_key' => 'footer', 'locale' => 'vi', 'menu_id' => $menu->id]);

        return $site;
    });
}

/** @param list<array<string, mixed>> $rows */
function rfSave(int $siteId, array $rows): void
{
    app(Tenancy::class)->enter($siteId, function () use ($rows): void {
        $setting = SiteSetting::query()->firstOrNew(['group_name' => 'storefront', 'key' => 'footer']);
        $setting->fill(['value' => [...(is_array($setting->value) ? $setting->value : []), 'rows_version' => 1, 'rows' => $rows]])->save();
    });
}

/** One row whose cells hold these items; an item's id is its place. */
function rfRow(array $cells, array $look = []): array
{
    $n = 0;

    return ['id' => 'r'.substr(md5(serialize($cells)), 0, 8), 'bg' => 'dark', ...$look, 'cells' => array_map(static function (array $cell) use (&$n): array {
        return array_map(static function (array $item) use (&$n): array {
            return ['id' => 'i'.++$n, ...$item];
        }, $cell);
    }, $cells)];
}

/** The footer of a website's page, the line breaks between tags taken out. */
function rfFooter(string $host, string $path = '/lien-he-mau'): string
{
    $html = test()->get('http://'.$host.$path)->assertOk()->getContent();
    expect(preg_match('~<footer .*</footer>~s', (string) $html, $found))->toBe(1);

    return (string) preg_replace('~>\s*\n\s*<~', '><', $found[0]);
}

/** @return list<array<string, mixed>> the rows of a template fitted to the website */
function rfTemplate(string $key, array $site, bool $rich): array
{
    $facts = $rich
        ? new SiteFacts(['vi', 'en'], 'vi', tradeSeal: true, headquarters: true, branches: ['noi-1', 'noi-2', 'noi-3'], menus: ['g1', 'g2'], contactPage: $site['page'])
        : new SiteFacts(['vi'], 'vi');

    return TemplateFitter::footer($key, $facts)['rows'];
}

it('prints every ready-made footer on a website that has much to show', function (string $key): void {
    $site = rfSite('day-du.platform.test');
    rfSave($site['id'], rfTemplate($key, $site, true));
    $html = rfFooter($site['host']);

    expect($html)->toStartWith('<footer class="sf-rw-foot" role="contentinfo">')
        ->toContain('sf-rw__last')->toContain('Bản quyền © 2010 - '.now()->year.' thuộc về <strong>Xưởng Mẫu</strong>')
        ->toContain('0100000001')
        ->not->toMatch('~<div class="sf-rw__(cell|item)[^"]*"></div>~')
        ->not->toContain('href=""')->not->toContain('href="#"');
})->with(array_keys(RowTemplates::footers()));

it('prints every ready-made footer without a gap on a website that has only its name', function (string $key): void {
    $site = rfSite('it-oi.platform.test', rich: false);
    rfSave($site['id'], rfTemplate($key, $site, false));
    $html = rfFooter($site['host']);

    expect($html)->toContain('sf-rw__last')->toContain('Cửa hàng Nhỏ')
        ->not->toMatch('~<div class="(sf-container sf-rw__cols|sf-rw__cell|sf-rw__item)[^>]*></div>~')
        ->not->toContain('tel:')->not->toContain('mailto:')->not->toContain('sf-rw__places');
})->with(array_keys(RowTemplates::footers()));

it('prints any saved footer on two very different websites, without a gap', function (string $fixture): void {
    $rows = json_decode((string) file_get_contents(base_path('tests/Fixtures/chrome-rows/'.$fixture.'.json')), true)['stored']['rows'];
    foreach ([rfSite('nhieu.platform.test', branches: 7), rfSite('it.platform.test', rich: false)] as $site) {
        rfSave($site['id'], $rows);
        expect(rfFooter($site['host']))->toContain('sf-rw__last')
            ->not->toMatch('~<div class="(sf-container sf-rw__cols|sf-rw__cell|sf-rw__item)[^>]*></div>~')
            ->not->toMatch('~01JGZZ~');
    }
})->with(['footer-full', 'footer-branches-two-languages', 'footer-empty']);

it('gives the first of three unequal cells the whole line on a tablet, and sets single short items on one line', function (): void {
    $site = rfSite('ba-cot.platform.test');
    $text = static fn (string $words): array => [['t' => 'text', 'text' => ['vi' => $words]]];
    rfSave($site['id'], [rfRow([$text('Một'), $text('Hai'), $text('Ba')], ['w' => 'last']), rfRow([$text('Bốn'), $text('Năm'), $text('Sáu')])]);
    $html = rfFooter($site['host']);

    expect($html)->toContain('--rw-dc:repeat(2,minmax(0,1fr)) minmax(0,2fr);--rw-tc:repeat(2,minmax(0,1fr))')
        ->toContain('<div class="sf-rw__cell sf-rw__cell--span"><div class="sf-rw__item"><p>Một</p>')
        ->toContain('sf-rw__cols--bar" style="--rw-dc:repeat(3,minmax(0,1fr));--rw-tc:repeat(3,minmax(0,1fr))')
        ->and(substr_count($html, 'sf-rw__cell--span'))->toBe(1)
        ->and(substr_count($html, 'sf-rw__cols--bar'))->toBe(1);
});

it('draws each item from what the website has', function (): void {
    $site = rfSite('tung-mon.platform.test');
    rfSave($site['id'], [rfRow([
        [['t' => 'logo', 'sz' => 's'], ['t' => 'about'], ['t' => 'contact', 'show' => ['name', 'no', 'lic', 'address', 'phone', 'email', 'hours']]],
        [['t' => 'menu', 'pick' => 'g1'], ['t' => 'menu', 'pick' => 'g2', 'sty' => 'arrow']],
        [['t' => 'title', 'text' => ['vi' => 'Liên hệ <b>']], ['t' => 'phone'], ['t' => 'email'], ['t' => 'address'], ['t' => 'hours'], ['t' => 'social', 'sty' => 'card']],
        [['t' => 'btn', 'text' => ['vi' => 'Nhắn Zalo'], 'do' => ['k' => 'zalo']], ['t' => 'btn', 'sty' => 'line', 'text' => ['vi' => 'Trang liên hệ'], 'do' => ['k' => 'page', 'page' => $site['page']]],
            ['t' => 'link', 'ico' => 'map', 'text' => ['vi' => 'Trang ngoài'], 'do' => ['k' => 'url', 'url' => 'https://example.com/x']], ['t' => 'link', 'text' => ['vi' => 'Gửi thư'], 'do' => ['k' => 'mail']], ['t' => 'lang'], ['t' => 'bct']],
    ], ['w' => 'first', 'ts' => 'caps', 'h' => 'l']), rfRow([
        [['t' => 'img', 'pics' => $site['pictures'], 'text' => ['vi' => 'Các chứng nhận']]],
        [['t' => 'img', 'sz' => 'l', 'pics' => [$site['pictures'][0]], 'text' => ['vi' => 'Chứng nhận A'], 'do' => ['k' => 'tel']]],
    ], ['bg' => 'light'])]);
    $html = rfFooter($site['host']);

    expect($html)
        ->toContain('sf-rw--l sf-rw--titles-caps')
        ->toContain('--rw-dc:minmax(0,2fr) repeat(3,minmax(0,1fr));--rw-tc:repeat(2,minmax(0,1fr));--rw-da:start;--rw-ta:start')
        ->toContain('sf-rw__logo--s')->toContain('Giới thiệu ngắn.')
        ->toContain('Mã số doanh nghiệp: 0100000001 do Sở Thử Nghiệm cấp ngày')
        ->toContain('Điện thoại: <a class="sf-rw__inline" href="tel:0901234567">0901 234 567</a>')
        ->toContain('Sản phẩm</span></h2><ul class="sf-rw__links sf-rw__links--two"')
        ->toContain('sf-rw__links--arrow')
        ->toContain('Liên hệ &lt;b&gt;')
        ->toContain('href="https://zalo.me/0901234567"')->toContain('href="/lien-he-mau"')
        ->toContain('href="mailto:lienhe@mau.test"')->toContain('sf-rw__page')
        ->toContain('role="img" aria-label="Các chứng nhận"')->toContain('alt="Chứng nhận A"')
        ->toMatch('~<a class="sf-rw__link sf-rw__link--icon" href="https://example.com/x" target="_blank"\s+rel="noopener"~')
        ->and(substr_count($html, '0100000001'))->toBe(1)
        ->and(substr_count($html, 'online.gov.vn'))->toBe(1)
        ->and($html)->not->toContain('<p>Xưởng Mẫu · ');
});

it('keeps the company and its seal in the last line when a phone does not see the item that shows them', function (): void {
    $site = rfSite('dong-cuoi.platform.test');
    rfSave($site['id'], [rfRow([[['t' => 'contact', 'dev' => 'desk', 'show' => ['name', 'no']], ['t' => 'bct', 'dev' => 'desk']]])]);
    $html = rfFooter($site['host']);

    expect($html)->toContain('<p>Xưởng Mẫu · Mã số doanh nghiệp: 0100000001</p>')
        ->toContain('sf-rw__cell sf-rw__dev--desk')
        ->and(substr_count($html, 'online.gov.vn'))->toBe(2);
});

it('leaves out what is deleted, not published, of another website or not known', function (): void {
    $other = rfSite('khac.platform.test');
    $site = rfSite('mat-do.platform.test');
    $draft = app(Tenancy::class)->enter($site['id'], function () use ($site): string {
        Media::query()->where('ulid', $site['pictures'][0])->firstOrFail()->delete();
        $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft']);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Nháp', 'slug' => 'nhap', 'status' => 'draft', 'body' => ['blocks' => []]]);
        SiteRoute::query()->create(['locale' => 'vi', 'path' => '/nhap', 'entry_id' => $entry->id]);

        return $entry->ulid;
    });
    $open = static fn (string $page, string $words): array => ['t' => 'btn', 'text' => ['vi' => $words], 'do' => ['k' => 'page', 'page' => $page]];
    rfSave($site['id'], [rfRow([
        [['t' => 'img', 'pics' => [$site['pictures'][0], $other['pictures'][0]]], $open($draft, 'Nút nháp'), $open($other['page'], 'Nút lạ'), $open('01JGZZZZZZZZZZZZZZZZZZZZZZ', 'Nút mất')],
        [['t' => 'title', 'text' => ['vi' => 'Tên cột mồ côi']], ['t' => 'menu', 'pick' => 'g9']],
        [['t' => 'branch', 'pick' => 'da-xoa'], ['t' => 'phone', 'pick' => 'so-la'], ['t' => 'app']],
        [['t' => 'text', 'text' => ['vi' => 'Còn lại']]],
    ], ['w' => 'first'])]);
    $html = rfFooter($site['host']);

    expect(substr_count($html, '<div class="sf-rw__cell'))->toBe(1)
        ->and($html)->toContain('<p>Còn lại</p>')->toContain('--rw-dc:minmax(0,1fr);--rw-tc:minmax(0,1fr);--rw-da:center;--rw-ta:center')
        ->not->toContain('Nút ')->not->toContain('mồ côi')->not->toContain('<img');
});

it('shows every branch, one under another beside other cells', function (): void {
    $site = rfSite('nhieu-noi.platform.test', branches: 9);
    rfSave($site['id'], [rfRow([[['t' => 'branch', 'pick' => 'allhq']]]), rfRow([[['t' => 'branch', 'pick' => 'noi-2']], [['t' => 'text', 'text' => ['vi' => 'Cạnh bên']]]])]);
    $html = rfFooter($site['host']);

    expect(substr_count($html, 'class="sf-rw__place-name"'))->toBe(11)
        ->and($html)->toContain('<p class="sf-rw__place-name">Trụ sở</p>')->toContain('Xem cả 10 nơi')
        ->and(substr_count($html, 'sf-rw__places--narrow'))->toBe(1);
});

it('prints the last line alone for a footer saved with no rows', function (): void {
    $site = rfSite('khong-hang.platform.test');
    rfSave($site['id'], []);

    expect(rfFooter($site['host']))->toStartWith('<footer class="sf-rw-foot" role="contentinfo"><div class="sf-rw sf-rw__last"');
});

it('speaks the page’s language, and each website its own', function (): void {
    $one = rfSite('mot.platform.test');
    $two = rfSite('hai.platform.test', rich: false);
    foreach ([$one, $two] as $site) {
        rfSave($site['id'], [rfRow([[['t' => 'title', 'text' => ['vi' => 'Liên hệ', 'en' => 'Contact us']], ['t' => 'text', 'text' => ['vi' => 'Của '.$site['host']]]]])]);
    }

    expect(rfFooter($one['host'], '/en/contact-sample'))->toContain('Contact us')->toContain('Của mot.platform.test')
        ->and(rfFooter($two['host']))->toContain('Liên hệ')->not->toContain('mot.platform.test')->not->toContain('Xưởng Mẫu');
});

it('reads each kind of thing once, however many items point at it', function (): void {
    $site = rfSite('truy-van.platform.test');
    $count = function (array $rows) use ($site): int {
        rfSave($site['id'], $rows);
        $this->get('http://'.$site['host'].'/lien-he-mau')->assertOk();
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->get('http://'.$site['host'].'/lien-he-mau')->assertOk();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };
    $text = ['t' => 'text', 'text' => ['vi' => 'Chữ']];
    $page = ['t' => 'btn', 'text' => ['vi' => 'Nút'], 'do' => ['k' => 'page', 'page' => $site['page']]];
    $picture = static fn (int $n): array => ['t' => 'img', 'pics' => [$site['pictures'][$n]], 'text' => ['vi' => 'Ảnh']];

    $plain = $count([rfRow([[$text]])]);
    expect($count([rfRow([[$page, $page, $picture(0), $picture(1)], [['t' => 'contact'], ['t' => 'social'], ['t' => 'branch'], ['t' => 'lang']]])]))->toBe($plain + 2);
    expect($count([rfRow([[$page, $picture(0)], [['t' => 'menu', 'pick' => 'g1']], [['t' => 'menu', 'pick' => 'g2']]])]))->toBe($plain + 2);
});
