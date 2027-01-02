<?php

use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Provisioning\Actions\ProvisionSite;
use App\Modules\Provisioning\Data\ProvisionSiteData;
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
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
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
function rpaHeader(array $brand, array $row, array $phoneRow = [], array $drawer = [], bool $barCalls = false): array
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

    return (new RowsHeader(new RowsView(new RowsData, $brand, [], 'vi'), [], barCalls: $barCalls))->print(ChromeRows::header($saved, 'vi', 'vi'), null);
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
    $expected = '<ul class="sf-rw__phones sf-rw__phones--plain" role="list"><li><a class="sf-rw__phone" href="tel:0901234567"><span class="sf-rw__phone-text"><span class="sf-rw__number">0901 234 567</span></span></a></li></ul>';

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
        // the key of a number listed once already is gone: the main one stands in
        ->and(rpaDials(rpaPrint($brand, rpaItem(ItemType::Phone, 'd'))))->toBe(['0901000001']);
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
        ->and(substr_count($html, 'class="sf-rw__apps"'))->toBe(2)
        ->and($html)->toContain('<span class="sf-rw__label">Kho</span>')
        ->and($after)->toBe($before);
});
