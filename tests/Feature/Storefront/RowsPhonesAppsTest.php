<?php

use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Provisioning\Actions\ProvisionSite;
use App\Modules\Provisioning\Data\ProvisionSiteData;
use App\Modules\Storefront\Support\Rows\AppQr;
use App\Modules\Storefront\Support\Rows\RowsData;
use App\Modules\Storefront\Support\Rows\RowsHeader;
use App\Modules\Storefront\Support\Rows\RowsView;
use App\Modules\Tenancy\Context\SiteIdentity;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Models\SiteProfile;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Chrome\Rows\ChromeItem;
use App\Modules\Theme\Chrome\Rows\ChromeRows;
use App\Modules\Theme\Chrome\Rows\ItemType;
use App\Modules\Theme\Chrome\SitePlaces;
use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/*
 * The rows of the header and the footer print every phone number of the website with its name, and the
 * links to its own app. What speaks of the company's one number keeps to the main one.
 */

const RPA_APPS = ['app_store' => 'https://apps.apple.com/vn/app/mau/id1234567890', 'google_play' => 'https://play.google.com/store/apps/details?id=vn.mau.app'];

beforeEach(function (): void {
    app()->setLocale('vi');
    DB::connection('pgsql_admin')->statement(
        'truncate tenant_probes, routes, entry_translations, entries,
         site_profile_translations, site_profiles, site_settings, site_locales,
         site_modules, content_sections, domains, sites, tenants, tenant_users, users
         restart identity cascade'
    );
    truncateRbac();
});

/**
 * A business identity with $count numbers, the first the main one.
 *
 * @return array<string, mixed>
 */
function rpaBrand(int $count, bool $named = false): array
{
    $brand = ['name' => 'Xưởng Mẫu'];
    if ($count > 0) {
        $brand += ['phone' => '0901 000 001', ...($named ? ['phone_label' => 'Tên 1'] : [])];
    }
    if ($count > 1) {
        $brand['more_phones'] = array_map(static fn (int $n): array => ['key' => 'p'.$n, 'number' => '0901 000 00'.$n, 'label' => $named ? 'Tên '.$n : null], range(2, $count));
    }

    return $brand;
}

function rpaItem(ItemType $type, string $pick = '', array $lines = []): ChromeItem
{
    return new ChromeItem('i', $type, 'all', null, null, null, null, null, $pick, [], $lines, false, false);
}

/** @return array<string, mixed>|null what one footer item is drawn from */
function rpaData(array $brand, ChromeItem $item): ?array
{
    return (new RowsView(new RowsData, $brand, [], 'vi'))->item($item, 'light', false, false, false);
}

/** A footer item as its HTML, '' when the website has nothing for it. */
function rpaPrint(array $brand, ChromeItem $item): string
{
    $data = rpaData($brand, $item);

    return $data === null ? '' : trim((string) preg_replace('~>\s*\n\s*<~', '><', view('theme::partials.rows.items.'.$item->type->value, $data)->render()));
}

/** @return list<string> the numbers that are dialled, in the order printed */
function rpaDials(string $html): array
{
    preg_match_all('~href="tel:(\d+)"~', $html, $found);

    return $found[1];
}

/**
 * A header of one row and a phone row, worked out.
 *
 * @return array<string, mixed>
 */
function rpaHeader(array $brand, array $row, array $phoneRow = [], array $drawer = [], bool $barCalls = false, array $floating = []): array
{
    $n = 0;
    $items = static function (array $cell) use (&$n): array {
        return array_map(static function (array $item) use (&$n): array {
            return ['id' => 'i'.++$n, ...$item];
        }, $cell);
    };
    $saved = [
        'rows_version' => 1,
        'rows' => [['id' => 'r', 'cells' => [$items($row), [], []]]],
        'phone_row' => ['id' => 'p', 'bg' => 'light', 'cells' => [$items([['t' => 'logo']]), [], $items($phoneRow)]],
        'drawer' => ['items' => $items($drawer)],
    ];

    return (new RowsHeader(new RowsView(new RowsData, $brand, [], 'vi'), [], floating: $floating, barCalls: $barCalls))->print(ChromeRows::header($saved, 'vi', 'vi'), null);
}

/** @return list<array<string, mixed>> the phone items of the first header row, the phone row or the phone menu */
function rpaPhones(array $printed, string $place): array
{
    $items = match ($place) {
        'row' => array_merge(...array_column($printed['rows'][0]['cells'] ?? [], 'items')),
        'phone' => array_merge(...array_column($printed['phone']['cells'], 'items')),
        default => $printed['drawer'],
    };

    return array_values(array_filter($items, static fn (array $item): bool => isset($item['data']['rwPhones'])));
}

it('prints every number with its name in the footer and the header, the long list of a header opening from a button', function (int $count, bool $named): void {
    $all = array_map(static fn (int $n): string => '090100000'.$n, $count === 0 ? [] : range(1, $count));

    $footer = rpaPrint(rpaBrand($count, $named), rpaItem(ItemType::Phone, 'all'));
    expect(rpaDials($footer))->toBe($all)
        ->and(substr_count($footer, '>Tên '))->toBe($named ? $count : 0)
        ->and($footer)->not->toContain('<details');

    $items = rpaPhones(rpaHeader(rpaBrand($count, $named), [['t' => 'phone', 'pick' => 'all']]), 'row');
    if ($count === 0) {
        expect($items)->toBe([]);

        return;
    }
    $header = view($items[0]['view'], $items[0]['data'])->render();
    expect(rpaDials($header))->toBe($all)
        ->and(str_contains($header, 'sf-rw__phones--two'))->toBe($named && $count > 1)
        ->and(str_contains($header, '<details'))->toBe($count > 3)
        ->and(str_contains($header, '+3 số'))->toBe($count === 5);
})->with([0, 1, 2, 3, 5])->with(['with names' => true, 'without names' => false]);

it('prints a website with no further number and no name exactly as before', function (): void {
    $plain = ['name' => 'Xưởng Mẫu', 'hotline' => '0901 234 567', 'phone' => '0902 000 000'];
    $empty = [...$plain, 'phone_label' => null, 'more_phones' => null, 'apps' => null];
    $expected = '<ul class="sf-rw__phones sf-rw__phones--plain" role="list"><li><a class="sf-rw__phone" href="tel:0901234567"><span class="sf-rw__phone-text"><span class="sf-rw__number" dir="ltr">0901 234 567</span></span></a></li></ul>';

    foreach ([$plain, $empty] as $brand) {
        foreach (['', 'main', 'all'] as $pick) {
            expect(rpaPrint($brand, rpaItem(ItemType::Phone, $pick)))->toBe($expected);
        }
        expect(rpaData($brand, rpaItem(ItemType::Contact, lines: ['phone', 'more']))['rwLines'])
            ->toBe([['name' => false, 'label' => 'Điện thoại', 'text' => '0901 234 567', 'href' => 'tel:0901234567']]);
    }
});

it('shows the picked number, and the main one where that number is gone', function (): void {
    $brand = rpaBrand(3, true);

    expect(rpaDials(rpaPrint($brand, rpaItem(ItemType::Phone, 'p3'))))->toBe(['0901000003'])
        ->and(rpaPrint($brand, rpaItem(ItemType::Phone, 'p3')))->toContain('<span>Tên 3:</span>')
        ->and(rpaDials(rpaPrint($brand, rpaItem(ItemType::Phone, 'gone'))))->toBe(['0901000001'])
        ->and(rpaDials(rpaPrint($brand, rpaItem(ItemType::Phone, 'main'))))->toBe(['0901000001']);
});

it('lists a number once, and leaves out what is no number', function (): void {
    $brand = ['name' => 'Xưởng Mẫu', 'hotline' => 'gọi sau', 'phone' => '0901 000 001', 'phone_label' => 'Chính', 'more_phones' => [
        ['key' => 'a', 'number' => '0901000001', 'label' => 'Trùng số chính'],
        ['key' => 'b', 'number' => 'không có số', 'label' => 'Sai'],
        'rác',
        ['number' => '0901 000 009', 'label' => 'Không khóa'],
        ['key' => 'c', 'number' => '0901 000 002', 'label' => 'Kho'],
        ['key' => 'd', 'number' => '0901-000-002', 'label' => 'Kho lần hai'],
    ]];
    $html = rpaPrint($brand, rpaItem(ItemType::Phone, 'all'));

    expect(rpaDials($html))->toBe(['0901000001', '0901000002'])
        ->and($html)->toContain('<span>Chính:</span>')->toContain('<span>Kho:</span>')->not->toContain('Trùng')->not->toContain('lần hai')
        // left out of the list only: an item that picked the second writing dials that number, never another one
        ->and(rpaDials(rpaPrint($brand, rpaItem(ItemType::Phone, 'd'))))->toBe(['0901000002']);
});

it('gives the head office the main number, and none when the company has only further ones', function (): void {
    $office = static function (array $brand): array {
        $brand += ['address' => 'Số 1 Đường Thử'];
        $item = new ChromeItem('i', ItemType::Branch, 'all', null, null, null, null, null, 'hq', [], [], false, false);

        return array_column((new RowsView(new RowsData, $brand, [], 'vi', SitePlaces::of(null, $brand, 'allhq', 'vi', 'vi')))->item($item, 'light', false, false, false)['rwPlaces'] ?? [], 'phone');
    };
    $further = ['more_phones' => [['key' => 'kho', 'number' => '0901 000 009', 'label' => 'Kho']]];

    expect($office(['phone' => '0901 000 001'] + $further))->toBe(['0901 000 001'])
        ->and($office($further))->toBe([null]);
});

it('splits the contact lines into the main number and the others, and never makes a further one the main one', function (): void {
    $lines = static fn (array $brand, string $kind): array => array_column(rpaData($brand, rpaItem(ItemType::Contact, lines: [$kind]))['rwLines'] ?? [], 'text');
    $brand = rpaBrand(3, true);
    $without = array_diff_key($brand, ['phone' => true]);

    expect($lines($brand, 'phone'))->toBe(['0901 000 001'])
        ->and($lines($brand, 'more'))->toBe(['0901 000 002', '0901 000 003'])
        ->and($lines($without, 'phone'))->toBe([])
        ->and($lines($without, 'more'))->toBe(['0901 000 002', '0901 000 003'])
        ->and(rpaPrint($without, rpaItem(ItemType::Phone, 'main')))->toBe('');
});

it('keeps the one call of the phone row and the phone menu to the main number', function (): void {
    $brand = rpaBrand(3, true);
    $printed = rpaHeader($brand, [['t' => 'phone', 'pick' => 'p2']], [['t' => 'phone', 'pick' => 'p2']], [['t' => 'phone', 'pick' => 'p3']]);

    expect(array_column(rpaPhones($printed, 'row')[0]['data']['rwPhones'], 'key'))->toBe(['p2']);
    foreach (['phone', 'drawer'] as $place) {
        expect(rpaPhones($printed, $place))->toHaveCount(1)
            ->and(rpaPhones($printed, $place)[0]['view'])->toBe('theme::partials.rows.items.call')
            ->and(array_column(rpaPhones($printed, $place)[0]['data']['rwPhones'], 'key'))->toBe(['main']);
    }
    // a menu asked for every number lists them
    $all = rpaPhones(rpaHeader($brand, [['t' => 'nav']], drawer: [['t' => 'phone', 'pick' => 'all']]), 'drawer');
    expect($all[0]['view'])->toBe('theme::partials.rows.items.phone')->and($all[0]['data']['rwPhones'])->toHaveCount(3);
});

it('lets only the main number step aside for the bar that calls it', function (): void {
    $row = static fn (string $pick): bool => rpaPhones(rpaHeader(rpaBrand(2), [['t' => 'phone', 'pick' => $pick]], barCalls: true), 'row')[0]['bar'];

    expect($row('main'))->toBeTrue()->and($row('p2'))->toBeFalse();
});

it('links each store the website has, with a code of exactly that link', function (array $links): void {
    $html = rpaPrint(['name' => 'Xưởng Mẫu', 'apps' => $links ?: null], rpaItem(ItemType::App));
    if ($links === []) {
        expect($html)->toBe('');

        return;
    }
    $names = ['app_store' => 'App Store', 'google_play' => 'Google Play'];
    expect(substr_count($html, '<a '))->toBe(count($links))
        ->and(substr_count($html, '<svg class="sf-rw__qr" aria-hidden="true" focusable="false" '))->toBe(count($links))
        ->and($html)->not->toContain('<?xml');
    foreach ($links as $store => $link) {
        preg_match('~ d="([^"]+)"~', new Writer(new ImageRenderer(new RendererStyle(84), new SvgImageBackEnd))->writeString($link), $drawn);
        expect($html)->toContain('href="'.e($link).'" rel="noopener"')->toContain('<span>'.$names[$store].'</span>')
            ->toContain(' d="'.$drawn[1].'"')->toContain('fill="#ffffff"');
    }
})->with([
    'none' => [[]],
    'one' => [['google_play' => RPA_APPS['google_play']]],
    'both' => [RPA_APPS],
]);

it('escapes the name of a number', function (): void {
    $bad = '<script>alert(1)</script>';
    $html = rpaPrint([...rpaBrand(1), 'phone_label' => $bad, 'more_phones' => [['key' => 'a', 'number' => '0901 000 002', 'label' => $bad]]], rpaItem(ItemType::Phone, 'all'));

    expect($html)->not->toContain('<script>')->and(substr_count($html, '&lt;script&gt;'))->toBe(2);
});

/**
 * A website with a second language and one page, its main number saved.
 *
 * @return array{id: int, host: string}
 */
function rpaSite(string $host): array
{
    app(ProvisionSite::class)->handle(new ProvisionSiteData(
        tenantName: $host, siteName: $host, hostname: $host,
        ownerEmail: 'owner@'.$host, ownerName: 'Owner', ownerPassword: 'a-strong-password',
    ));
    $id = Site::query()->firstWhere('name', $host)->id;
    app(Tenancy::class)->enter($id, function (): void {
        SiteSetting::query()->updateOrCreate(['group_name' => 'general', 'key' => 'brand'], ['value' => ['name' => 'Xưởng Mẫu', 'phone' => '0901 000 001']]);
        SiteLocale::query()->create(['locale' => 'en', 'is_default' => false, 'enabled' => true, 'is_public' => true]);
        $entry = Entry::query()->create(['type' => 'page', 'status' => 'published', 'published_at' => now()]);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Liên hệ', 'slug' => 'lien-he-mau', 'status' => 'published',
            'body' => ['blocks' => [['type' => 'richtext', 'props' => ['heading' => 'Liên hệ', 'paragraphs' => ['Một đoạn.']]]]]]);
        SiteRoute::query()->create(['locale' => 'vi', 'path' => '/lien-he-mau', 'entry_id' => $entry->id]);
    });

    return ['id' => $id, 'host' => $host];
}

/** Saves further numbers (one named in both languages, one in the main language alone) and both app links. */
function rpaFurther(int $siteId): void
{
    app(Tenancy::class)->enter($siteId, function (): void {
        SiteProfile::query()->firstOrFail()->update([
            'more_phones' => [
                ['key' => 'a', 'number' => '0901 000 002', 'label' => ['vi' => 'Bán hàng', 'en' => 'Sales']],
                ['key' => 'b', 'number' => '0901 000 003', 'label' => ['vi' => 'Kho']],
            ],
            'app_store_url' => RPA_APPS['app_store'], 'google_play_url' => RPA_APPS['google_play'],
        ]);
    });
}

it('names a number in the page’s language, else in the main one', function (): void {
    $site = rpaSite('so-hai-tieng.platform.test');
    rpaFurther($site['id']);
    $brand = fn (string $locale): array => app(Tenancy::class)->enter($site['id'], fn (): array => (array) app(SiteIdentity::class)->for($locale));
    $names = static fn (array $identity): array => array_column(rpaData($identity, rpaItem(ItemType::Phone, 'all'))['rwPhones'], 'label');

    expect($names($brand('vi')))->toBe([null, 'Bán hàng', 'Kho'])
        ->and($names($brand('en')))->toBe([null, 'Sales', 'Kho']);
});

it('prints the numbers and the app on a page of the website, with no further query', function (): void {
    $site = rpaSite('so-va-ung-dung.platform.test');
    app(Tenancy::class)->enter($site['id'], function (): void {
        $row = static fn (string $id, array $items): array => ['id' => $id, 'bg' => 'dark', 'cells' => [$items]];
        SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'header'], ['value' => ['rows_version' => 1, 'rows' => [
            $row('h', [['id' => 'a', 't' => 'logo'], ['id' => 'b', 't' => 'phone', 'pick' => 'all'], ['id' => 'c', 't' => 'app']]),
        ]]]);
        SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'footer'], ['value' => ['rows_version' => 1, 'rows' => [
            $row('f', [['id' => 'd', 't' => 'phone', 'pick' => 'all'], ['id' => 'e', 't' => 'app']]),
        ]]]);
    });
    $read = function () use ($site): array {
        $this->get('http://'.$site['host'].'/lien-he-mau')->assertOk();
        DB::enableQueryLog();
        DB::flushQueryLog();
        $html = (string) $this->get('http://'.$site['host'].'/lien-he-mau')->assertOk()->getContent();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();
        preg_match('~<footer .*</footer>~s', $html, $footer);

        return [$queries, $html, $footer[0] ?? ''];
    };

    [$before, , $footer] = $read();
    expect(rpaDials($footer))->toBe(['0901000001'])->and($footer)->not->toContain('sf-rw__apps');

    rpaFurther($site['id']);
    [$after, $html, $footer] = $read();
    expect(rpaDials($footer))->toBe(['0901000001', '0901000002', '0901000003'])
        ->and($footer)->toContain('sf-rw__apps')
        ->and(substr_count($html, 'class="sf-rw__apps'))->toBe(2)
        ->and($html)->toContain('<span class="sf-rw__label">Kho</span>')
        ->and($after)->toBe($before);
});

/** The first item of this kind in a header row, the phone row or the phone menu, as its HTML. */
function rpaPlaced(array $printed, string $place, string $view): string
{
    $items = match ($place) {
        'row' => array_merge(...array_column($printed['rows'][0]['cells'] ?? [], 'items')),
        'phone' => array_merge(...array_column($printed['phone']['cells'] ?? [], 'items')),
        default => $printed['drawer'],
    };
    foreach ($items as $item) {
        if (str_ends_with($item['view'], '.'.$view)) {
            return trim((string) preg_replace('~>\s*\n\s*<~', '><', view($item['view'], $item['data'])->render()));
        }
    }

    return '';
}

it('calls only the main number the hotline, and keeps the line of an unnamed further one empty', function (): void {
    $brand = rpaBrand(3, true);
    $brand['more_phones'][1]['label'] = null;
    $html = rpaPlaced(rpaHeader($brand, [['t' => 'phone', 'pick' => 'all']]), 'row', 'phone');

    expect($html)->not->toContain('Hotline')
        ->toContain('<span class="sf-rw__label" aria-hidden="true">&nbsp;</span> <span class="sf-rw__number" dir="ltr">0901 000 003</span>');

    unset($brand['phone_label']);
    expect(mb_substr_count(rpaPlaced(rpaHeader($brand, [['t' => 'phone', 'pick' => 'all']]), 'row', 'phone'), 'Hotline'))->toBe(1);
});

it('says which way every printed number runs', function (): void {
    $brand = [...rpaBrand(5, true), 'email' => 'a@mau.test'];
    $lines = rpaPrint($brand, rpaItem(ItemType::Contact, lines: ['phone', 'email']));
    $header = rpaPlaced(rpaHeader($brand, [['t' => 'phone', 'pick' => 'all']], drawer: [['t' => 'phone']]), 'row', 'phone');
    $drawer = rpaPlaced(rpaHeader($brand, [['t' => 'nav']], drawer: [['t' => 'phone']]), 'drawer', 'call');

    expect($lines)->toContain('href="tel:0901000001" dir="ltr">')->toContain('href="mailto:a@mau.test">')
        ->and(mb_substr_count($header, '<span class="sf-rw__number" dir="ltr">0901'))->toBe(5)
        ->and($drawer)->toContain('<bdi dir="ltr">0901 000 001</bdi>');
});

it('opens the codes of a header row from a button, and keeps them under the links in a footer', function (): void {
    $brand = ['name' => 'Xưởng Mẫu', 'phone' => '0901 000 001', 'apps' => RPA_APPS];
    $row = rpaPlaced(rpaHeader($brand, [['t' => 'app']]), 'row', 'app');
    [$links, $panel] = explode('<li class="sf-rw__codes">', $row, 2);

    expect($links)->toContain('sf-rw__apps--row')->not->toContain('<svg class="sf-rw__qr"')
        ->and(mb_substr_count($links, '<a '))->toBe(2)
        ->and($panel)->toContain('<details class="sf-rw__pop">')->toContain('<summary class="sf-rw__phone sf-rw__icon">')
        ->toContain('<span class="sr-only">Mã QR tải ứng dụng</span></summary>')->toContain('<span>Google Play</span><svg class="sf-rw__qr"')
        ->and(mb_substr_count($panel, '<svg class="sf-rw__qr"'))->toBe(2);

    $footer = rpaPrint($brand, rpaItem(ItemType::App));
    expect(mb_substr_count($footer, '<svg class="sf-rw__qr"'))->toBe(2)
        ->and($footer)->not->toContain('<details')->not->toContain('sf-rw__apps--row');
});

it('draws the code of a long link larger, so that no square is under two pixels', function (): void {
    $link = RPA_APPS['google_play'].'&referrer='.str_repeat('a', 160);
    $modules = Encoder::encode($link, ErrorCorrectionLevel::L())->getMatrix()->getWidth();
    preg_match('~ width="(\d+)"~', AppQr::svg($link), $wide);
    preg_match('~ width="(\d+)"~', AppQr::svg(RPA_APPS['app_store']), $short);

    expect((int) $wide[1])->toBe(2 * ($modules + 8))->toBeGreaterThan(84)
        ->and((int) $short[1])->toBe(84);
});

it('reads a code drawn before from the cache, and asks the cache once per link for a view', function (): void {
    $link = RPA_APPS['app_store'];
    AppQr::svg($link);
    $key = 'storefront:app-qr:v2:'.hash('sha256', $link);
    expect(Cache::has($key))->toBeTrue();
    Cache::put($key, '<svg>kept</svg>');
    expect(AppQr::svg($link))->toBe('<svg>kept</svg>');

    Cache::shouldReceive('remember')->twice()->andReturn('<svg/>');
    $view = new RowsView(new RowsData, ['name' => 'Xưởng Mẫu', 'apps' => RPA_APPS], [], 'vi');
    foreach (range(1, 3) as $time) {
        expect($view->item(rpaItem(ItemType::App), 'light', false, false, false)['rwApps'])->toHaveCount(2);
    }
});

it('gives the phone row and the phone menu of a website without a main number the numbers the item picks', function (string $pick, array $row, array $menu): void {
    $brand = array_diff_key(rpaBrand(3, true), ['phone' => true, 'phone_label' => true]);
    $printed = rpaHeader($brand, [['t' => 'nav']], [['t' => 'phone', 'pick' => $pick]], [['t' => 'phone', 'pick' => $pick]]);
    $keys = static fn (string $place): array => array_map(static fn (array $item): array => array_column($item['data']['rwPhones'], 'key'), rpaPhones($printed, $place));

    expect($keys('phone'))->toBe($row === [] ? [] : [$row])
        ->and($keys('drawer'))->toBe($menu === [] ? [] : [$menu]);
})->with([
    'all' => ['all', ['p2'], ['p2', 'p3']],
    'one of them' => ['p3', ['p3'], ['p3']],
    'the main one, which it has not' => ['main', [], []],
]);

it('takes a number written with its country code for the same number', function (): void {
    $brand = ['name' => 'Xưởng Mẫu', 'phone' => '0901 000 001', 'more_phones' => [
        ['key' => 'a', 'number' => '0084 901 000 001', 'label' => 'Lại số chính'],
        ['key' => 'b', 'number' => '+84 901 000 002', 'label' => 'Kho'],
        ['key' => 'c', 'number' => '0901 000 002', 'label' => 'Kho lần hai'],
    ]];
    $html = rpaPrint($brand, rpaItem(ItemType::Phone, 'all'));

    expect(substr_count($html, 'href="tel:'))->toBe(2)
        ->and($html)->toContain('href="tel:+84901000002"')->toContain('>+84 901 000 002<')->not->toContain('lần hai')->not->toContain('Lại');
});

it('dials the number an item picks, also when it is a second writing of another', function (array $main, string $pick, string $href): void {
    $brand = ['name' => 'Xưởng Mẫu', ...$main, 'more_phones' => [
        ['key' => 'b', 'number' => '+84 901 000 002', 'label' => 'Kho'],
        ['key' => 'c', 'number' => '0901 000 002', 'label' => 'Kho lần hai'],
        ['key' => 'd', 'number' => '+84 901 000 001', 'label' => 'Lại số chính'],
    ]];

    expect(rpaPrint($brand, rpaItem(ItemType::Phone, $pick)))->toContain('href="tel:'.$href.'"');
})->with([
    'with a main number' => [['phone' => '0901 000 001'], 'c', '0901000002'],
    'without one' => [[], 'c', '0901000002'],
    'the main number once more' => [['phone' => '0901 000 001'], 'd', '+84901000001'],
]);

it('counts for a row what it really shows of the numbers and the app', function (): void {
    $width = static function (ChromeItem $item, array $data): float {
        $header = new RowsHeader(new RowsView(new RowsData, [], [], 'vi'), []);

        return (new ReflectionMethod($header, 'width'))->invoke($header, $item, ['data' => $data]);
    };
    $app = $width(rpaItem(ItemType::App), ['rwApps' => [['name' => 'App Store'], ['name' => 'Google Play']]]);
    // five numbers of 12 letters: two shown, the button «+3 số» beside them, 16px before it
    $phones = array_fill(0, 5, ['label' => null, 'number' => '0901 000 001']);
    $look = static function (string $style) use ($width, &$phones): float {
        return $width(new ChromeItem('i', ItemType::Phone, 'all', $style, null, null, null, null, 'all', [], [], false, false), ['rwPhones' => $phones]);
    };

    // two links of icon and name, the button, and the gaps between the three
    expect($app)->toBe(24 + 9 * 7.5 + 24 + 11 * 7.5 + 16 + 16 + 44)
        ->and($look('plain'))->toBe(2 * (24 + 90.0) + 16 + 24 + 5 * 7.5)
        ->and($look('btn'))->toBe(2 * (34 + 90.0) + 16 + 34 + 24 + 5 * 7.5);

    // beside its number a name ends in «: »; above it, it does not
    $phones = [['label' => 'Kho', 'number' => '0901 000 001']];
    expect($look('plain'))->toBe(24 + 5 * 7.5 + 90.0)->and($look('two'))->toBe(24 + 90.0);

    // above «+2 số» stands «Số khác», the longer of the two
    $phones = array_fill(0, 4, ['label' => 'Kho', 'number' => '0901 000 001']);
    expect($look('two'))->toBe(2 * (24 + 90.0) + 16 + 24 + 7 * 7.5);
});

it('keeps the phone menu’s main number out where a floating button calls it, and lists every number still', function (): void {
    $menu = static fn (string $pick): array => rpaPhones(rpaHeader(rpaBrand(3, true), [['t' => 'nav']], drawer: [['t' => 'phone', 'pick' => $pick]], floating: ['phone']), 'drawer');

    expect($menu('main'))->toBe([])
        ->and($menu('all')[0]['data']['rwPhones'])->toHaveCount(3);
});

it('prints a website with one number and no name in the header, the phone row and the phone menu as before', function (): void {
    $printed = rpaHeader(['name' => 'Xưởng Mẫu', 'phone' => '0901 234 567'], [['t' => 'phone']], [['t' => 'phone']], [['t' => 'phone']]);

    expect(rpaPlaced($printed, 'row', 'phone'))->toStartWith('<ul class="sf-rw__phones sf-rw__phones--plain sf-rw__phones--head" role="list"><li><a class="sf-rw__phone" href="tel:0901234567"><svg ')
        ->toEndWith('</svg><span class="sf-rw__phone-text"><span class="sf-rw__number" dir="ltr">0901 234 567</span></span></a></li></ul>')
        ->and(rpaPlaced($printed, 'phone', 'call'))->toStartWith('<a class="sf-rw__social" href="tel:0901234567" aria-label="Gọi 0901 234 567"><svg ')
        ->and(rpaPlaced($printed, 'drawer', 'call'))->toStartWith('<a class="sf-drawer__call" href="tel:0901234567"><svg ')
        ->toEndWith('<span>Gọi <bdi dir="ltr">0901 234 567</bdi></span></a>');
});

it('names the main number in the page’s language, else in the main one', function (bool $english): void {
    $site = rpaSite('ten-so-chinh.platform.test');
    app(Tenancy::class)->enter($site['id'], function () use ($english): void {
        $profile = SiteProfile::query()->firstOrFail();
        $profile->translations()->updateOrCreate(['locale' => 'vi'], ['phone_label' => 'Tổng đài']);
        if ($english) {
            $profile->translations()->updateOrCreate(['locale' => 'en'], ['phone_label' => 'Switchboard']);
        }
    });
    $brand = app(Tenancy::class)->enter($site['id'], fn (): array => (array) app(SiteIdentity::class)->for('en'));

    expect(rpaData($brand, rpaItem(ItemType::Phone, 'main'))['rwPhones'][0]['label'])->toBe($english ? 'Switchboard' : 'Tổng đài');
})->with(['with its own name' => true, 'without one' => false]);
