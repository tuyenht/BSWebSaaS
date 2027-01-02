<?php

use App\Modules\Cms\Models\ContentBlock;
use App\Modules\Cms\Models\ContentBlockTranslation;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Models\Menu;
use App\Modules\Cms\Models\MenuAssignment;
use App\Modules\Cms\Models\MenuItem;
use App\Modules\Cms\Models\MenuItemTranslation;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormField;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Models\Media;
use App\Modules\Provisioning\Actions\ProvisionSite;
use App\Modules\Provisioning\Data\ProvisionSiteData;
use App\Modules\Storefront\Support\TermsPageLink;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Models\SiteProfile;
use App\Modules\Tenancy\Models\SiteProfileTranslation;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Chrome\Rows\RowTemplates;
use App\Modules\Theme\Chrome\Rows\SiteFacts;
use App\Modules\Theme\Chrome\Rows\TemplateFitter;
use Illuminate\Foundation\Vite;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\HtmlString;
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
        SiteProfile::query()->firstOrFail()->translations()->updateOrCreate(['locale' => 'vi'], ['short_description' => 'Giới thiệu ngắn.']);
        SiteLocale::query()->create(['locale' => 'en', 'is_default' => false, 'enabled' => true, 'is_public' => true]);
        foreach (['a', 'b'] as $slug) {
            $site['pictures'][] = StorefrontCards::media('chung-nhan-'.$slug.$id, 300, 120)->ulid;
        }
        SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'footer'], ['value' => [
            'about' => 'Lời cũ của chân trang.', 'legal' => ['license_issuer' => 'Sở Thử Nghiệm'], 'copyright' => ['start_year' => 2010],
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

    expect($html)->toStartWith('<footer class="sf-rw__foot" role="contentinfo">')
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

it('says the short description in a row, and the old words of the footer only without rows', function (): void {
    $site = rfSite('mo-ta.platform.test');
    expect(rfFooter($site['host']))->toContain('<p class="sf-footer__about">Lời cũ của chân trang.</p>')->not->toContain('Giới thiệu ngắn.');

    rfSave($site['id'], [rfRow([[['t' => 'about']]])]);
    rfFresh();
    expect(rfFooter($site['host']))->toContain('Giới thiệu ngắn.')->not->toContain('Lời cũ của chân trang.');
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
        ->toContain('Điện thoại: <a class="sf-rw__inline" href="tel:0901234567" dir="ltr">0901 234 567</a>')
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
        [['t' => 'branch', 'pick' => 'da-xoa'], ['t' => 'app']],
        [['t' => 'text', 'text' => ['vi' => 'Còn lại']]],
    ], ['w' => 'first'])]);
    $html = rfFooter($site['host']);

    expect(substr_count($html, '<div class="sf-rw__cell'))->toBe(1)
        ->and($html)->toContain('<p>Còn lại</p>')->toContain('--rw-dc:minmax(0,1fr);--rw-tc:minmax(0,1fr);--rw-da:center;--rw-ta:center')
        ->not->toContain('Nút ')->not->toContain('mồ côi')->not->toContain('<img');
});

it('shows the main number where the picked one is gone', function (): void {
    $site = rfSite('so-da-xoa.platform.test');
    rfSave($site['id'], [rfRow([[['t' => 'phone', 'pick' => 'so-la']]])]);

    expect(rfFooter($site['host']))->toContain('href="tel:0901234567"')->toContain('0901 234 567');
});

it('shows every branch, one under another beside other cells', function (): void {
    $site = rfSite('nhieu-noi.platform.test', branches: 9);
    rfSave($site['id'], [rfRow([[['t' => 'branch', 'pick' => 'allhq']]]), rfRow([[['t' => 'branch', 'pick' => 'noi-2']], [['t' => 'text', 'text' => ['vi' => 'Cạnh bên']]]])]);
    $html = rfFooter($site['host']);

    expect(substr_count($html, 'class="sf-rw__place-name"'))->toBe(11)
        ->and($html)->toContain('<p class="sf-rw__place-name">Trụ sở chính</p>')->toContain('Xem cả 10 nơi')
        ->and(substr_count($html, 'sf-rw__places--narrow'))->toBe(1);

    app(Tenancy::class)->enter($site['id'], function (): void {
        $profile = SiteProfile::query()->firstOrFail();
        SiteProfileTranslation::query()->updateOrCreate(['site_profile_id' => $profile->id, 'locale' => 'vi'], ['address_label' => 'Cửa hàng Mẫu']);
    });
    expect(rfFooter($site['host']))->toContain('<p class="sf-rw__place-name">Cửa hàng Mẫu</p>')->not->toContain('Trụ sở chính');
});

it('tells the head office from the branches, and gives it the main number', function (): void {
    $site = rfSite('tru-so.platform.test');
    $card = function (string $pick) use ($site): string {
        rfSave($site['id'], [rfRow([[['t' => 'branch', 'pick' => $pick]]])]);

        return rfFooter($site['host']);
    };

    $office = $card('hq');
    expect(substr_count($office, 'class="sf-rw__place-name"'))->toBe(1)
        ->and($office)->toContain('<p class="sf-rw__place-name">Trụ sở chính</p><p>Số 1 Đường Thử, TP Hà Nội</p>')
        ->toContain('href="tel:0901234567" dir="ltr">0901 234 567</a>');

    $branches = $card('all');
    expect(substr_count($branches, 'class="sf-rw__place-name"'))->toBe(3)
        ->and($branches)->not->toContain('Trụ sở chính')->not->toContain('href="tel:0901234567"');
});

it('offers no map of a head office whose address is a province alone', function (): void {
    $site = rfSite('mot-tinh.platform.test', rich: false);
    app(Tenancy::class)->enter($site['id'], fn () => SiteSetting::query()->where(['group_name' => 'general', 'key' => 'brand'])->firstOrFail()
        ->update(['value' => ['name' => 'Cửa hàng Nhỏ', 'address' => 'Tỉnh Thử', 'province' => 'Tỉnh Thử']]));
    rfSave($site['id'], [rfRow([[['t' => 'branch', 'pick' => 'hq']]]), rfRow([[['t' => 'map', 'pick' => 'hq']]])]);

    expect(rfFooter($site['host']))->toContain('<p>Tỉnh Thử</p>')->not->toContain('sf-rw__map')->not->toContain('Xem bản đồ');
});

it('keeps a footer with two hundred places light enough to send with every page', function (): void {
    $site = rfSite('hai-tram.platform.test');
    // addresses as unlike one another as real ones, since equal texts weigh nothing once packed
    $words = ['An', 'Bình', 'Châu', 'Dương', 'Giang', 'Hòa', 'Khánh', 'Lộc', 'Minh', 'Nghĩa', 'Phú', 'Quang', 'Sơn', 'Thạnh', 'Uyên', 'Vĩnh', 'Xuân', 'Yên', 'Đông', 'Tây'];
    $name = static fn (int $n): string => $words[($n * 7 + 3) % 20].' '.$words[($n * 13 + intdiv($n, 20)) % 20].' '.$words[($n * 3 + intdiv($n, 7)) % 20];
    rfSetting($site['id'], ['factories' => array_map(static function (int $n) use ($name): array {
        $address = ($n * 37 % 499).' Đường '.$name($n + 211).', Phường '.$name($n + 503).', Tỉnh '.$name($n * 5);

        return ['key' => 'noi-'.$n, 'title' => 'Chi nhánh '.$name($n), 'address' => $address, 'map_query' => $address, 'phone' => '09'.str_pad((string) ($n * 7919 % 10 ** 8), 8, '0', STR_PAD_LEFT)];
    }, range(1, 200))]);
    rfSave($site['id'], [rfRow([[['t' => 'branch', 'pick' => 'allhq']]]), rfRow([[['t' => 'map', 'pick' => 'allhq']]])]);
    $footer = rfFooter($site['host']);

    expect(substr_count($footer, '<li class="sf-rw__place'))->toBe(201)
        ->and($footer)->toContain('Xem cả 201 nơi')
        ->and(substr_count($footer, 'class="sf-bmap__tab"'))->toBe(201)
        ->and(strlen((string) gzencode($footer, 6)))->toBeLessThan(40 * 1024);
});

it('writes the name of the head office as plain text, on its own website and in its language', function (): void {
    $site = rfSite('ten-rieng.platform.test');
    $other = rfSite('ten-khac.platform.test');
    foreach ([$site, $other] as $each) {
        rfSave($each['id'], [rfRow([[['t' => 'branch', 'pick' => 'hq']]]), rfRow([[['t' => 'map', 'pick' => 'allhq']]])]);
        rfSetting($each['id'], ['factories' => [['key' => 'noi-1', 'title' => 'Chi nhánh 1', 'address' => 'Lô 1', 'map_query' => 'Lô 1, KCN Thử']]]);
    }
    app(Tenancy::class)->enter($site['id'], function (): void {
        $profile = SiteProfile::query()->firstOrFail();
        foreach (['vi' => ' Cửa hàng <b>"Mẫu"</b> ', 'en' => 'Sample & Co'] as $locale => $name) {
            SiteProfileTranslation::query()->updateOrCreate(['site_profile_id' => $profile->id, 'locale' => $locale], ['address_label' => $name]);
        }
    });

    $vi = rfFooter($site['host']);
    expect($vi)->toContain('<p class="sf-rw__place-name">Cửa hàng &lt;b&gt;&quot;Mẫu&quot;&lt;/b&gt;</p>')
        ->toContain('data-name="Cửa hàng &lt;b&gt;&quot;Mẫu&quot;&lt;/b&gt;"')
        ->not->toContain('<b>"Mẫu"')->not->toContain('Trụ sở chính')
        ->and(rfFooter($site['host'], '/en/contact-sample'))->toContain('<p class="sf-rw__place-name">Sample &amp; Co</p>')->not->toContain('Cửa hàng')
        ->and(rfFooter($other['host']))->toContain('<p class="sf-rw__place-name">Trụ sở chính</p>')->not->toContain('Mẫu&quot;');

    // an English name of spaces alone is none: the name in the website's own language stands in
    app(Tenancy::class)->enter($site['id'], fn () => SiteProfileTranslation::query()->where('locale', 'en')->update(['address_label' => '  ']));
    expect(rfFooter($site['host'], '/en/contact-sample'))->toContain('<p class="sf-rw__place-name">Cửa hàng &lt;b&gt;')->not->toContain('Sample &amp; Co');
});

it('prints the last line alone for a footer saved with no rows', function (): void {
    $site = rfSite('khong-hang.platform.test');
    rfSave($site['id'], []);

    expect(rfFooter($site['host']))->toStartWith('<footer class="sf-rw__foot" role="contentinfo"><div class="sf-rw sf-rw__last"');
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

/** Changes the stored footer setting beside its rows (the last line, the places). */
function rfSetting(int $siteId, array $values): void
{
    app(Tenancy::class)->enter($siteId, function () use ($values): void {
        $setting = SiteSetting::query()->firstOrNew(['group_name' => 'storefront', 'key' => 'footer']);
        $setting->fill(['value' => [...(is_array($setting->value) ? $setting->value : []), ...$values]])->save();
    });
}

/** A shared block of a website holding these blocks; its ulid. */
function rfBlock(int $siteId, string $key, array $blocks, string $status = 'published'): string
{
    return app(Tenancy::class)->enter($siteId, function () use ($key, $blocks, $status): string {
        $block = ContentBlock::query()->create(['key' => $key, 'name' => 'Khối '.$key, 'region' => 'inline', 'status' => $status]);
        ContentBlockTranslation::query()->create(['content_block_id' => $block->id, 'locale' => 'vi', 'body' => ['blocks' => $blocks]]);

        return $block->ulid;
    });
}

/** A form of a website with a name, a phone number and the consent box; its ulid. */
function rfForm(int $siteId, string $key = 'nhan-tin', string $status = 'active'): string
{
    return app(Tenancy::class)->enter($siteId, function () use ($key, $status): string {
        $form = Form::query()->create(['key' => $key, 'name' => ['vi' => 'Nhận tin'], 'status' => $status]);
        $form->fields()->createMany([
            ['key' => 'name', 'label' => ['vi' => 'Họ tên'], 'type' => 'text', 'is_required' => true, 'sort_order' => 1],
            ['key' => 'phone', 'label' => ['vi' => 'Điện thoại'], 'type' => 'tel', 'is_required' => true, 'sort_order' => 2],
            ['key' => 'consent', 'label' => ['vi' => 'Đồng ý'], 'type' => 'checkbox', 'is_required' => true, 'sort_order' => 3],
        ]);

        return $form->ulid;
    });
}

/** Gives the website's page these blocks. */
function rfBody(int $siteId, array $blocks): void
{
    app(Tenancy::class)->enter($siteId, fn () => EntryTranslation::query()->where('slug', 'lien-he-mau')->firstOrFail()->update(['body' => ['blocks' => $blocks]]));
}

/** The next request starts with nothing left of the one before, as a worker's does. */
function rfFresh(): void
{
    app()->forgetScopedInstances();
    foreach (app('router')->getRoutes() as $route) {
        $route->flushController();
    }
}

/** @return list<string> the ids a page prints more than once */
function rfTwice(string $html): array
{
    preg_match_all('~\sid="([^"]+)"~', $html, $found);

    return array_keys(array_filter(array_count_values($found[1]), static fn (int $times): bool => $times > 1));
}

/** The page's styles and scripts as their source files, instead of the built ones. */
function rfSources(): void
{
    test()->swap(Vite::class, new class extends Vite
    {
        public function __invoke($entrypoints, $buildDirectory = null): HtmlString
        {
            return new HtmlString(implode('', array_map(static fn (string $entry): string => '<link href="/'.$entry.'">', (array) $entrypoints)));
        }

        public function asset($asset, $buildDirectory = null): string
        {
            return '/'.$asset;
        }
    });
}

it('sets the last line as it was saved: whom it names, its colour and alignment, the policy links', function (): void {
    $site = rfSite('dong-cuoi.platform.test');
    rfSave($site['id'], [rfRow([[['t' => 'text', 'text' => ['vi' => 'Một dòng chữ']]]])]);
    rfSetting($site['id'], ['copyright' => ['holder' => ['vi' => 'Công ty <Mẫu>'], 'start_year' => 2015, 'align' => 'c', 'bg' => 'light', 'links' => 'g2'], 'credit' => ['label' => 'Nhà Khác']]);

    $last = substr($html = rfFooter($site['host']), (int) strpos($html, '<div class="sf-rw sf-rw__last'));
    expect($last)->toStartWith('<div class="sf-rw sf-rw__last sf-rw__last--center" style="--rw-bg:#ffffff;')
        ->toContain('2015 - '.now()->year.' thuộc về <strong>Công ty &lt;Mẫu&gt;</strong>')->toContain('<strong>Nhà Khác</strong>')->not->toContain('Nhà Thiết Kế')
        ->toContain('<ul class="sf-rw__links sf-rw__links--row" role="list" aria-label="Hỗ trợ">')->not->toContain('<h2')
        ->and(substr_count($last, 'class="sf-rw__to"'))->toBe(3);
    // the company, then the links, then the sentence
    expect(strpos($last, 'Mã số doanh nghiệp'))->toBeLessThan(strpos($last, 'sf-rw__links--row'))
        ->and(strpos($last, 'sf-rw__links--row'))->toBeLessThan(strpos($last, 'thuộc về'));

    rfSetting($site['id'], ['copyright' => ['links' => 'khong-con']]);
    expect($html = rfFooter($site['host']))->not->toContain('sf-rw__links')->toContain('<strong>Xưởng Mẫu</strong>')->toContain('<div class="sf-rw sf-rw__last" style="--rw-bg:')
        ->and($html)->toContain('© '.now()->year.' thuộc về');
});

it('puts on the map the places that can be found on one, and nothing without any', function (): void {
    rfSources();
    $site = rfSite('ban-do.platform.test');
    $map = fn (string $pick, string $bg = 'dark') => rfSave($site['id'], [rfRow([[['t' => 'map', 'pick' => $pick]]], ['bg' => $bg])]);
    rfSetting($site['id'], ['factories' => [
        ['key' => 'noi-1', 'title' => 'Chi nhánh 1', 'address' => 'Lô 1', 'map_query' => 'Lô 1, KCN Thử'],
        ['key' => 'noi-2', 'title' => 'Chi nhánh 2', 'address' => 'Lô 2'],
    ]]);

    $map('allhq');
    $html = rfFooter($site['host']);
    expect($html)->toContain('<div class="sf-rw__map sf-rw__ground">')->toContain('id="ft_map"')->toContain('loading="lazy"')
        ->and(substr_count($html, 'class="sf-bmap__tab"'))->toBe(2)
        ->and($html)->toContain('data-name="Trụ sở chính"')->toContain('data-name="Chi nhánh 1"')->not->toContain('Chi nhánh 2');
    $this->get('http://'.$site['host'].'/lien-he-mau')->assertSee('resources/js/sf-branch-map.js', false)->assertSee('resources/css/sf-form.css', false);

    $map('noi-1', 'light');
    expect(rfFooter($site['host']))->toContain('<div class="sf-rw__map">')->not->toContain('data-sf-bmap-tabs')->not->toContain('Trụ sở');
    $map('noi-2');
    expect(rfFooter($site['host']))->not->toContain('sf-rw__map')->not->toContain('sf-rw__item');
    $this->get('http://'.$site['host'].'/lien-he-mau')->assertDontSee('resources/js/sf-branch-map.js', false);
});

it('leaves the rows, their styles and their scripts out of a page without a footer, and keeps the link to the terms', function (): void {
    rfSources();
    $site = rfSite('khong-chan.platform.test');
    rfSave($site['id'], [rfRow([[['t' => 'map', 'pick' => 'hq']]])]);
    app(Tenancy::class)->enter($site['id'], function () use ($site): void {
        SiteSetting::query()->create(['group_name' => TermsPageLink::SETTING_GROUP, 'key' => TermsPageLink::SETTING_KEY, 'value' => ['ulid' => $site['page']]]);
    });
    $html = fn (): string => (string) $this->get('http://'.$site['host'].'/lien-he-mau')->assertOk()->getContent();
    expect($html())->toContain('sf-rw__map')->toContain('resources/js/sf-branch-map.js')->toContain('resources/css/sf-rows.css');

    app(Tenancy::class)->enter($site['id'], fn () => Entry::query()->where('ulid', $site['page'])->firstOrFail()->update(['meta' => ['frame' => ['foot' => 'none']]]));
    expect($html())->not->toContain('sf-rw')->not->toContain('resources/js/sf-branch-map.js')->not->toContain('resources/css/sf-rows.css')
        ->toMatch('~<footer class="sf-page-end">.*href="/lien-he-mau".*</footer>~s');
});

it('keeps the script a large panel of the menu needs on a page without a footer', function (): void {
    rfSources();
    $site = rfSite('bang-lon.platform.test');
    $gallery = app(Tenancy::class)->enter($site['id'], function () use ($site): array {
        $gallery = ['type' => 'gallery', 'props' => ['images' => [['image' => StorefrontCards::media('anh-xuong')->id, 'caption' => 'Xưởng']]]];
        SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'header'], ['value' => ['sticky' => false]]);
        $panel = ContentBlock::query()->create(['key' => 'bang-anh', 'name' => 'Bảng ảnh', 'region' => 'menu', 'status' => 'published']);
        ContentBlockTranslation::query()->create(['content_block_id' => $panel->id, 'locale' => 'vi', 'body' => ['blocks' => [$gallery]]]);
        $menu = Menu::query()->create(['name' => 'Chính', 'handle' => 'menu-chinh']);
        $item = MenuItem::query()->create(['menu_id' => $menu->id, 'link_type' => 'url', 'url' => 'https://example.com/a', 'position' => 0, 'meta' => ['mega' => ['type' => 'block', 'block' => $panel->ulid]]]);
        $item->translations()->create(['locale' => 'vi', 'label' => 'Mở bảng']);
        MenuAssignment::query()->updateOrCreate(['region_key' => 'primary', 'locale' => 'vi'], ['menu_id' => $menu->id, 'same_as_region' => null]);
        Entry::query()->where('ulid', $site['page'])->firstOrFail()->update(['meta' => ['frame' => ['foot' => 'none']]]);

        return $gallery;
    });
    rfSave($site['id'], [rfRow([[['t' => 'block', 'pick' => rfBlock($site['id'], 'anh-chan', [$gallery])]], [['t' => 'map', 'pick' => 'hq']]])]);

    $html = (string) $this->get('http://'.$site['host'].'/lien-he-mau')->assertOk()->getContent();
    expect($html)->not->toContain('sf-rw')->not->toContain('resources/js/sf-branch-map.js')
        ->and(substr_count($html, 'data-sf-zoom="gallery"'))->toBe(1)
        ->and($html)->toContain('resources/js/sf-viewer.js')->toContain('<template id="sf-viewer">');
});

it('prints the published shared blocks of the website, in the colours of their row, with no second heading of the page', function (): void {
    rfSources();
    $site = rfSite('khoi.platform.test');
    $other = rfSite('khoi-khac.platform.test', rich: false);
    $text = static fn (string $words, array $look = []): array => ['type' => 'richtext', 'props' => ['heading' => $words, 'paragraphs' => ['Đoạn.'], ...$look]];
    $good = rfBlock($site['id'], 'tot', [['type' => 'page_header', 'props' => ['title' => 'Dải tên', 'image_url' => $site['pictures'][0], '_lead' => true]], $text('Khối tốt')]);
    $light = rfBlock($site['id'], 'sang', [$text('Khối sáng', ['bg' => 'scheme', 'scheme' => 'light'])]);
    $film = rfBlock($site['id'], 'phim', [['type' => 'video', 'props' => ['heading' => 'Phim', 'url' => 'https://www.youtube.com/watch?v=aqz-KE-bpKQ']]]);
    $gone = rfBlock($site['id'], 'xoa', [$text('Khối đã xoá')]);
    app(Tenancy::class)->enter($site['id'], fn () => ContentBlock::query()->where('key', 'xoa')->firstOrFail()->delete());
    $rows = static fn (string $bg, string ...$blocks): array => array_map(static fn (string $ulid): array => rfRow([[['t' => 'block', 'pick' => $ulid]]], ['bg' => $bg]), $blocks);

    rfSave($site['id'], $rows('dark', $good, $light, $film));
    $page = (string) $this->get('http://'.$site['host'].'/lien-he-mau')->assertOk()->getContent();
    $html = rfFooter($site['host']);
    expect($html)->toContain('<div class="sf-rw__block sf-s sf-rw__set sf-s--sch-dark">')->toContain('Khối tốt')->toContain('Dải tên')->not->toContain('<h1')->not->toContain('fetchpriority="high"')
        ->and(substr_count($html, '<div class="sf-rw__block sf-rw__ground">'))->toBe(2)
        ->and(substr_count($html, '<img'))->toBe(substr_count($html, 'loading="lazy"'))
        ->and(substr_count($page, '<h1'))->toBe(1)->and(substr_count($page, '<footer'))->toBe(1)
        ->and($page)->toContain('resources/js/sf-video.js')->toContain('resources/css/sf-media.css')->toContain('resources/css/sf-prose.css');

    rfSave($site['id'], $rows('brand', $good));
    expect(rfFooter($site['host']))->toContain('sf-rw__set sf-s--sch-brand');
    rfSave($site['id'], $rows('hot', $good));
    expect(rfFooter($site['host']))->toContain('sf-rw__set sf-s--sch-soft');
    rfSave($site['id'], $rows('light', $good));
    expect(rfFooter($site['host']))->toContain('<div class="sf-rw__block">');

    rfSave($site['id'], $rows('dark', $gone, rfBlock($site['id'], 'nhap', [$text('Khối nháp')], 'draft'), rfBlock($other['id'], 'la', [$text('Khối lạ')])));
    expect(rfFooter($site['host']))->not->toContain('sf-rw__block')->not->toContain('sf-rw__item')->not->toContain('Khối');
});

it('tells a block of the footer from the same block in the page', function (): void {
    $site = rfSite('hai-noi.platform.test');
    app(Tenancy::class)->enter($site['id'], function (): void {
        $category = StorefrontCards::category('Bản tin', 'ban-tin');
        StorefrontCards::post($category, 'Bài một', 'bai-mot');
        StorefrontCards::post($category, 'Bài hai', 'bai-hai');
    });
    $blocks = [
        ['type' => 'entry_grid', 'props' => ['heading' => 'Xen kẽ', 'taxonomy_slug' => 'ban-tin', 'limit' => 4, 'variant' => 'zigzag']],
        ['type' => 'faq', 'props' => ['heading' => 'Hỏi đáp', 'anchor_id' => 'hoi-dap', 'items' => [['q' => 'Hỏi?', 'a' => 'Đáp.']]]],
        ['type' => 'form', 'props' => ['form_key' => 'nhan-tin', 'heading' => 'Gửi']],
    ];
    rfForm($site['id']);
    $ulid = rfBlock($site['id'], 'chung', $blocks);
    rfBody($site['id'], $blocks);
    $before = (string) $this->get('http://'.$site['host'].'/lien-he-mau')->assertOk()->getContent();
    rfSave($site['id'], [rfRow([[['t' => 'block', 'pick' => $ulid]], [['t' => 'block', 'pick' => $ulid]]])]);
    $after = (string) $this->get('http://'.$site['host'].'/lien-he-mau')->assertOk()->getContent();

    expect(substr_count(rfFooter($site['host']), 'Bài một'))->toBeGreaterThanOrEqual(2)->and(rfTwice($after))->toBe([])->and(substr_count($after, 'id="hoi-dap"'))->toBe(1);
    // the page's own part is the one it printed without a footer of rows
    $main = static fn (string $html): string => substr($html, $start = (int) strpos($html, '<main'), strpos($html, '</main>') - $start);
    expect($main($after))->toBe($main($before));
});

it('draws the form of a row beside the same form of the page, and answers on the one that was used', function (): void {
    Notification::fake();
    $site = rfSite('bieu-mau.platform.test');
    $form = rfForm($site['id']);
    rfBody($site['id'], [['type' => 'form', 'props' => ['form_key' => 'nhan-tin', 'heading' => 'Gửi']]]);
    rfSave($site['id'], [rfRow([[['t' => 'form', 'pick' => $form]]], ['bg' => 'brand'])]);
    $page = 'http://'.$site['host'].'/lien-he-mau';
    $read = function () use ($page): array {
        rfFresh();
        $html = (string) $this->withCookie((string) config('session.cookie'), 'visitor')->get($page)->assertOk()->getContent();
        $start = (int) strpos($html, '<footer ');

        return [$html, substr($html, 0, $start), substr($html, $start)];
    };

    [$html, $body, $footer] = $read();
    expect(rfTwice($html))->toBe([])
        ->and($body)->toContain('id="lf-nhan_tin"')->toContain('action="/forms/nhan-tin"')
        ->and($footer)->toContain('<div class="sf-rw__form sf-s sf-rw__set sf-s--sch-brand">')->toContain('id="ft_lf-nhan_tin"')->toContain('for="ft_lf-nhan_tin__name"')->toContain('action="/forms/nhan-tin?_from=ft"')->toContain('name="company_website"');

    $good = ['name' => 'An', 'phone' => '0901234567', 'consent' => '1', 'locale' => 'vi', 'company_website' => ''];
    $send = fn (array $with, string $from = '') => $this->withCookie((string) config('session.cookie'), 'visitor')->from($page)
        ->post('http://'.$site['host'].'/forms/nhan-tin'.($from === '' ? '' : '?_from='.urlencode($from)), [...$good, ...$with])->assertRedirect($page);

    $send(['name' => '', 'phone' => '0907654321'], 'ft');
    [$html, $body, $footer] = $read();
    expect($footer)->toContain('id="ft_lf-nhan_tin__name--error"')->toContain('value="0907654321"')->and($footer)->toMatch('~id="ft_lf-nhan_tin__name"[^>]*autofocus~')
        ->and($body)->not->toContain('--error"')->not->toContain('0907654321')->and(rfTwice($html))->toBe([]);

    $send([], 'ft');
    [, $body, $footer] = $read();
    expect($footer)->toContain('class="lead-form__sent" role="status" tabindex="-1" autofocus')->and($body)->not->toContain('lead-form__sent')->toContain('name="phone"');

    $send(['name' => '']);
    [, $body, $footer] = $read();
    expect($body)->toContain('id="lf-nhan_tin__name--error"')->and($footer)->not->toContain('--error"');

    // a made-up place is the page's own form
    $send([], '"><b>');
    [$html, $body] = $read();
    expect($body)->toContain('lead-form__sent')->and($html)->not->toContain('"><b>');
});

it('answers on the footer’s own copy of a form: the second one, and one whose post was too large to arrive', function (): void {
    Notification::fake();
    $site = rfSite('hai-mau.platform.test');
    $form = rfForm($site['id']);
    rfBody($site['id'], [['type' => 'form', 'props' => ['form_key' => 'nhan-tin', 'heading' => 'Gửi']]]);
    $block = rfBlock($site['id'], 'mau-chung', [['type' => 'form', 'props' => ['form_key' => 'nhan-tin']]]);
    rfSave($site['id'], [rfRow([[['t' => 'block', 'pick' => $block]], [['t' => 'form', 'pick' => $form]]])]);
    $page = 'http://'.$site['host'].'/lien-he-mau';
    $read = function () use ($page): array {
        rfFresh();
        $html = (string) $this->withCookie((string) config('session.cookie'), 'visitor')->get($page)->assertOk()->getContent();
        expect(rfTwice($html))->toBe([]);

        // the page's own form, the footer's first and its second
        return [substr($html, 0, $one = (int) strpos($html, 'id="ft_lf-nhan_tin"')), substr($html, $one, ($two = (int) strpos($html, 'id="ft_lf-nhan_tin--2"')) - $one), substr($html, $two)];
    };
    expect($read()[2])->toContain('action="/forms/nhan-tin?_from=ft2"');

    $this->withCookie((string) config('session.cookie'), 'visitor')->from($page)
        ->post('http://'.$site['host'].'/forms/nhan-tin?_from=ft2', ['name' => 'An', 'phone' => '0901234567', 'consent' => '1', 'locale' => 'vi', 'company_website' => ''])->assertRedirect($page);
    [$body, $first, $second] = $read();
    expect($second)->toContain('lead-form__sent')->and($body.$first)->not->toContain('lead-form__sent');

    // over PHP's limit every field is gone: only the address says where the form stands
    $this->withCookie((string) config('session.cookie'), 'visitor')->from($page)
        ->call('POST', 'http://'.$site['host'].'/forms/nhan-tin?_from=ft', [], [], [], ['CONTENT_LENGTH' => (string) ((int) ini_get('post_max_size') * 1024 * 1024 + 1)])->assertRedirect($page);
    [$body, $first, $second] = $read();
    $said = e(__('forms.err_files_total', ['mb' => (int) ini_get('post_max_size')], 'vi'));
    expect($first)->toContain($said)->and($body.$second)->not->toContain($said);
});

it('draws no form on the page of a website that takes no lead, and a switched-off one in the admin’s preview', function (): void {
    $site = rfSite('tam-dung.platform.test');
    $form = rfForm($site['id']);
    app(Tenancy::class)->enter($site['id'], function (): void {
        // only the header bar opens large panels
        SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'header'], ['value' => ['sticky' => false]]);
        $photo = StorefrontCards::media('nen', 1600, 900)->id;
        $panel = ContentBlock::query()->create(['key' => 'bang-lon', 'name' => 'Bảng lớn', 'region' => 'menu', 'status' => 'published']);
        ContentBlockTranslation::query()->create(['content_block_id' => $panel->id, 'locale' => 'vi', 'body' => ['blocks' => [['type' => 'form', 'props' => ['form_key' => 'nhan-tin', 'bg' => 'image', 'bg_image' => $photo]]]]]);
        $menu = Menu::query()->create(['name' => 'Chính', 'handle' => 'menu-chinh']);
        $item = MenuItem::query()->create(['menu_id' => $menu->id, 'link_type' => 'url', 'url' => 'https://example.com/a', 'position' => 0, 'meta' => ['mega' => ['type' => 'block', 'block' => $panel->ulid]]]);
        $item->translations()->create(['locale' => 'vi', 'label' => 'Mở bảng']);
        MenuAssignment::query()->updateOrCreate(['region_key' => 'primary', 'locale' => 'vi'], ['menu_id' => $menu->id, 'same_as_region' => null]);
    });
    $block = rfBlock($site['id'], 'co-mau', [['type' => 'richtext', 'props' => ['heading' => 'Chữ chung', 'paragraphs' => ['Một dòng.']]], ['type' => 'form', 'props' => ['form_key' => 'nhan-tin']]]);
    rfSave($site['id'], [rfRow([[['t' => 'form', 'pick' => $form]], [['t' => 'block', 'pick' => $block]], [['t' => 'text', 'text' => ['vi' => 'Chữ còn lại']]]])]);

    $preview = (string) $this->actingAs(User::query()->where('email', 'owner@'.$site['host'])->firstOrFail())
        ->get('http://'.$site['host'].'/admin/settings/advanced/preview')->assertOk()->getContent();
    expect(substr_count($preview, 'lead-form__form'))->toBe(3)->and($preview)->not->toContain('action="/forms/');
    auth()->logout();
    rfFresh();

    app(Tenancy::class)->enter($site['id'], fn () => SiteSetting::query()->create(['group_name' => 'storefront', 'key' => 'maintenance', 'value' => ['on' => true, 'messages' => [], 'reopens_at' => null]]));
    expect($this->get('http://'.$site['host'].'/')->assertStatus(503)->getContent())->toContain('action="/forms/nhan-tin?_from=ft"')->toContain('action="/forms/nhan-tin"')->toContain('sf-s__bg');

    DB::connection('pgsql_admin')->table('sites')->where('id', $site['id'])->update(['status' => 'suspended']);
    rfFresh();
    $html = (string) $this->get('http://'.$site['host'].'/')->assertStatus(503)->getContent();
    expect($html)->not->toContain('action="/forms/')->not->toContain('lead-form')->not->toContain('sf-s__bg')->toContain('Mở bảng')->toContain('Chữ chung')->toContain('Chữ còn lại');
});

it('prints no empty band for a row whose items are all for the other kind of screen, and asks for nothing for it', function (): void {
    rfSources();
    $site = rfSite('bang-trong.platform.test');
    $row = fn (string $row, string $item): array => rfRow([[['t' => 'text', 'text' => ['vi' => 'Chữ '.$row.' '.$item], 'dev' => $item]]], ['dev' => $row]);
    rfSave($site['id'], [$row('desk', 'phone'), $row('phone', 'desk'), $row('desk', 'desk'), $row('phone', 'phone'),
        rfRow([[['t' => 'title', 'text' => ['vi' => 'Đường đi']], ['t' => 'map', 'pick' => 'all', 'dev' => 'phone']]], ['dev' => 'desk'])]);

    expect($this->get('http://'.$site['host'].'/lien-he-mau')->getContent())->not->toContain('sf-branch-map.js')->not->toContain('Đường đi');
    expect(rfFooter($site['host']))->toContain('Chữ desk desk')->toContain('Chữ phone phone')->not->toContain('Chữ desk phone')->not->toContain('Chữ phone desk');
});

it('leaves an item no screen shows out of the count, and lets its title take no other with it', function (): void {
    $site = rfSite('khong-man-hinh.platform.test');
    $form = rfForm($site['id']);
    $block = rfBlock($site['id'], 'mau-an', [['type' => 'form', 'props' => ['form_key' => 'nhan-tin']]]);
    rfSave($site['id'], [
        rfRow([[['t' => 'title', 'text' => ['vi' => 'Tên đứng một mình']], ['t' => 'title', 'text' => ['vi' => 'Tên bị ẩn'], 'dev' => 'phone']]], ['dev' => 'desk']),
        rfRow([[['t' => 'block', 'pick' => $block, 'dev' => 'desk']], [['t' => 'form', 'pick' => $form]]], ['dev' => 'phone']),
    ]);

    // the block that no screen shows was not drawn: the form in it has not been counted
    expect(rfFooter($site['host']))->toContain('Tên đứng một mình')->not->toContain('Tên bị ẩn')
        ->toContain('/forms/nhan-tin?_from=ft"')->not->toContain('_from=ft2');
});

it('calls the phone where the hotline is no number', function (): void {
    $site = rfSite('goi-ngay.platform.test');
    app(Tenancy::class)->enter($site['id'], function (): void {
        $brand = SiteSetting::query()->where('group_name', 'general')->where('key', 'brand')->firstOrFail();
        $brand->update(['value' => [...$brand->value, 'hotline' => 'Gọi ngay']]);
    });
    rfSave($site['id'], [rfRow([[['t' => 'phone']]])]);

    expect(rfFooter($site['host']))->toContain('href="tel:0901234567"')->not->toContain('Gọi ngay');
});

it('leaves out a form that is switched off, deleted or of another website', function (): void {
    $site = rfSite('tat-mau.platform.test');
    $other = rfSite('mau-khac.platform.test', rich: false);
    $gone = rfForm($site['id'], 'da-xoa');
    app(Tenancy::class)->enter($site['id'], fn () => Form::query()->where('key', 'da-xoa')->firstOrFail()->delete());
    foreach ([rfForm($site['id'], 'tat', 'disabled'), $gone, rfForm($other['id'])] as $form) {
        rfSave($site['id'], [rfRow([[['t' => 'title', 'text' => ['vi' => 'Nhận tin mới']], ['t' => 'form', 'pick' => $form]]])]);
        expect(rfFooter($site['host']))->not->toContain('sf-rw__form')->not->toContain('lead-form')->not->toContain('Nhận tin mới');
    }
});

it('refreshes the pages when something a footer shows changes', function (Closure $change): void {
    $site = rfSite('lam-moi.platform.test');
    $block = rfBlock($site['id'], 'khoi', [['type' => 'richtext', 'props' => ['heading' => 'Lời cũ', 'paragraphs' => ['Đoạn.']]]]);
    rfSave($site['id'], [rfRow([
        [['t' => 'block', 'pick' => $block]], [['t' => 'form', 'pick' => rfForm($site['id'])]], [['t' => 'menu', 'pick' => 'g2']],
        [['t' => 'branch'], ['t' => 'img', 'pics' => $site['pictures'], 'text' => ['vi' => 'Chứng nhận']]],
    ])]);
    $before = rfFooter($site['host']);
    $edge = edgeCacheRecorder();
    app(Tenancy::class)->enter($site['id'], function () use ($change, $edge): void {
        $change();
        expect($edge->calls)->toBe([]); // still inside the transaction
    });

    expect($edge->calls)->toBe([['hosts', [$site['host']]]]);
    rfFresh();
    expect(rfFooter($site['host']))->not->toBe($before);
})->with([
    'a block is rewritten' => [fn () => ContentBlockTranslation::query()->firstOrFail()->update(['body' => ['blocks' => [['type' => 'richtext', 'props' => ['heading' => 'Lời mới']]]]])],
    'a block is taken back' => [fn () => ContentBlock::query()->firstOrFail()->update(['status' => 'draft'])],
    'a field of the form' => [fn () => FormField::query()->where('key', 'name')->whereRelation('form', 'key', 'nhan-tin')->firstOrFail()->update(['label' => ['vi' => 'Tên của bạn']])],
    'the form is switched off' => [fn () => Form::query()->where('key', 'nhan-tin')->firstOrFail()->update(['status' => 'disabled'])],
    'a picture is deleted' => [fn () => Media::query()->where('ulid', strtoupper((string) Media::query()->latest('id')->value('ulid')))->firstOrFail()->delete()],
    'a link of the group' => [fn () => MenuItemTranslation::query()->where('label', 'Hỗ trợ 1')->firstOrFail()->update(['label' => 'Chính sách mới'])],
    'a branch' => [function (): void {
        $setting = SiteSetting::query()->where('group_name', 'storefront')->where('key', 'footer')->firstOrFail();
        $value = $setting->value;
        $value['factories'][0]['title'] = 'Chi nhánh đổi tên';
        $setting->update(['value' => $value]);
    }],
]);

it('keeps a page no longer than the sale shown in a block of its footer', function (): void {
    $site = rfSite('khuyen-mai.platform.test');
    app(Tenancy::class)->enter($site['id'], function (): void {
        $category = StorefrontCards::category('Sản phẩm', 'san-pham', null, 'grid-product');
        StorefrontCards::catalog($category);
        StorefrontCards::product('Khuôn mẫu', 'khuon-mau', $category)->update(['price' => 1250000, 'sku' => 'KH-001', 'sale_price' => 990000, 'sale_ends_at' => now()->addMinutes(2)]);
        SiteSetting::query()->updateOrCreate(['group_name' => 'catalog', 'key' => 'mode'], ['value' => ['value' => 'commerce']]);
    });
    $kept = function () use ($site): int {
        rfFresh();
        $header = (string) $this->get('http://'.$site['host'].'/lien-he-mau')->assertOk()->headers->get('Cache-Control');
        preg_match('/s-maxage=(\d+)/', $header, $found);

        return (int) ($found[1] ?? 0);
    };
    rfSave($site['id'], [rfRow([[['t' => 'text', 'text' => ['vi' => 'Chữ']]]])]);
    expect($kept())->toBeGreaterThan(120);

    rfSave($site['id'], [rfRow([[['t' => 'block', 'pick' => rfBlock($site['id'], 'hang', [['type' => 'product_grid', 'props' => ['heading' => 'Hàng', 'limit' => 6]]])]]])]);
    expect(rfFooter($site['host']))->toContain("990.000\u{00A0}₫")->and($kept())->toBeGreaterThan(0)->toBeLessThanOrEqual(120);
});

it('draws the fullest footer within its number of queries, and no more for more of a kind', function (): void {
    $site = rfSite('day-nhat.platform.test', branches: 3);
    $form = rfForm($site['id']);
    $blocks = array_map(static fn (int $n): string => rfBlock($site['id'], 'khoi-'.$n, [['type' => 'richtext', 'props' => ['heading' => 'Khối '.$n, 'paragraphs' => ['Đoạn.']]]]), range(1, 3));
    $count = function (?array $rows) use ($site): int {
        if ($rows !== null) {
            rfSave($site['id'], $rows);
        }
        $this->get('http://'.$site['host'].'/lien-he-mau')->assertOk();
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->get('http://'.$site['host'].'/lien-he-mau')->assertOk();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };
    $block = static fn (int $n): array => ['t' => 'block', 'pick' => $blocks[$n]];
    $strip = ['t' => 'img', 'pics' => $site['pictures'], 'text' => ['vi' => 'Chứng nhận']];
    $button = ['t' => 'btn', 'text' => ['vi' => 'Liên hệ'], 'do' => ['k' => 'page', 'page' => $site['page']]];
    $row = static fn (array ...$blocks): array => [
        rfRow([[['t' => 'logo'], ['t' => 'about'], ['t' => 'contact']], [['t' => 'menu', 'pick' => 'g1']], [['t' => 'menu', 'pick' => 'g2']], [$button, $button, ['t' => 'lang'], ['t' => 'social'], ['t' => 'bct']], [['t' => 'form', 'pick' => $form]]]),
        rfRow([[['t' => 'branch']], [['t' => 'map', 'pick' => 'allhq']]], ['id' => 'r2']),
        rfRow([[$strip], [$strip]], ['id' => 'r3']),
        rfRow($blocks, ['id' => 'r4']),
    ];

    $without = $count(null);
    $one = $count($row([$block(0)]));
    $full = $count($row([$block(0)], [$block(1)], [$block(2)]));
    expect(substr_count(rfFooter($site['host']), '<div class="sf-rw__block'))->toBe(3)
        ->and(['without rows' => $without, 'one block' => $one, 'fullest' => $full])->toBe(['without rows' => 13, 'one block' => 17, 'fullest' => 17]);
});
