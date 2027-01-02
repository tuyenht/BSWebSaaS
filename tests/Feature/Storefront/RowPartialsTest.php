<?php

use App\Modules\Theme\Chrome\Printing\RowItems;
use App\Modules\Theme\Chrome\StorefrontChrome;
use App\Modules\Theme\Rendering\BlockStyles;

/*
 * The items of a header or footer row (theme::partials.rows.*): what the website has is printed, what
 * it does not have leaves nothing behind, and a longer list arranges itself.
 */

/** A partial of the rows as its HTML, line breaks between tags taken out. */
function rowPartial(string $name, array $data): string
{
    return trim((string) preg_replace('~>\s*\n\s*<~', '><', view('theme::partials.rows.'.$name, $data)->render()));
}

/** @return list<array<string, mixed>> the places of a website with $count branches */
function rowPlaces(int $count): array
{
    return RowItems::places(StorefrontChrome::branches(['factories' => array_map(static fn (int $n): array => [
        'title' => 'Chi nhánh '.$n, 'address' => "Số {$n} Đường Thử", 'phone' => '0901 234 5'.str_pad((string) $n, 2, '0', STR_PAD_LEFT), 'map_query' => 'Đường Thử '.$n,
    ], range(1, $count))], 'vi', 'vi'), 'vi');
}

/** @return list<array<string, mixed>> StorefrontChrome::languages() of a website with these languages */
function rowLanguages(string ...$locales): array
{
    return StorefrontChrome::languages([], $locales[0] ?? 'vi', $locales, static fn (string $to): string => '/'.$to);
}

beforeEach(fn () => app()->setLocale('vi'));

it('prints each place with its address, a number that dials and a link to the map', function (): void {
    $html = rowPartial('places', ['rwPlaces' => rowPlaces(2)]);

    expect($html)->toContain('<p class="sf-rw__place-name">Chi nhánh 1</p><p>Số 1 Đường Thử</p>')
        ->toContain('href="tel:0901234501" dir="ltr">0901 234 501</a>')
        ->toContain('aria-label="Xem bản đồ Chi nhánh 2 (mở trang ngoài)"')
        ->toContain('style="--rw-t:2;--rw-d:2"')
        ->not->toContain('<details');
});

it('keeps every place in the page and opens the ones past the first few', function (): void {
    $html = rowPartial('places', ['rwPlaces' => rowPlaces(9)]);

    expect(substr_count($html, 'class="sf-rw__place-name"'))->toBe(9)
        ->and($html)->toContain('Xem cả 9 nơi')->toContain('Thu gọn')->toContain('sf-rw__more--phone sf-rw__more--tablet sf-rw__more--desktop')
        ->and(substr_count($html, 'sf-rw__off--phone'))->toBe(6)
        ->and(substr_count($html, 'sf-rw__off--tablet'))->toBe(3)
        ->and(substr_count($html, 'sf-rw__off--desktop'))->toBe(1);

    $five = rowPartial('places', ['rwPlaces' => rowPlaces(5)]);
    expect($five)->toContain('sf-rw__more sf-rw__more--phone"')->not->toContain('--desktop');
});

it('prints only what a place has', function (): void {
    $places = RowItems::places(StorefrontChrome::branches(['factories' => [
        ['title' => 'Kho', 'locality' => 'Hà Nội'],
        ['title' => 'Xưởng', 'phone' => 'gọi sau', 'lat' => 21.02, 'lng' => 105.8],
    ]], 'vi', 'vi'), 'vi');

    expect($places[0])->toBe(['title' => 'Kho', 'address' => 'Hà Nội', 'phone' => null, 'tel' => null, 'map' => null])
        ->and($places[1]['tel'])->toBeNull()
        ->and($places[1]['map'])->toBe('https://www.google.com/maps/search/?api=1&query=21.02%2C105.8')
        ->and(substr_count(rowPartial('places', ['rwPlaces' => $places]), 'sf-rw__place-links'))->toBe(1);
});

it('links a place to the map page the website gave before any search for it', function (): void {
    $places = RowItems::places([
        ['title' => 'Kho', 'map_url' => 'https://maps.app.goo.gl/kho', 'map_query' => 'Kho', 'lat' => 21.02, 'lng' => 105.8],
    ], 'vi');

    expect($places[0]['map'])->toBe('https://maps.app.goo.gl/kho');
});

it('stacks the places of a cell that shares its row, and draws them as cards or plain lines', function (): void {
    $narrow = rowPartial('places', ['rwPlaces' => rowPlaces(5), 'rwNarrow' => true, 'rwLook' => 'line']);

    expect($narrow)->toContain('class="sf-rw__places sf-rw__places--line sf-rw__places--narrow" style="--rw-t:1;--rw-d:1"')
        ->and(substr_count($narrow, 'sf-rw__off--desktop'))->toBe(2)
        ->and(rowPartial('places', ['rwPlaces' => rowPlaces(5)]))->toContain('class="sf-rw__places sf-rw__places--card"');
});

it('opens a list toward the middle of the page', function (string $partial, array $data): void {
    expect(rowPartial($partial, $data))->toContain('<details class="sf-rw__pop">')
        ->and(rowPartial($partial, [...$data, 'rwEnd' => true]))->toContain('<details class="sf-rw__pop sf-rw__pop--end">');
})->with([
    'phones' => fn (): array => ['phones', ['rwHeader' => true, 'rwPhones' => RowItems::phones(array_map(static fn (int $n): array => ['number' => '0901 234 50'.$n], range(1, 4)))]],
    'languages' => fn (): array => ['languages', ['languages' => rowLanguages('vi', 'en', 'ja', 'zh')]],
]);

it('says which language leads to its home page instead of this page', function (string $spot, string $look): void {
    $languages = StorefrontChrome::languages([['hreflang' => 'vi', 'href' => '/bai'], ['hreflang' => 'ja', 'href' => '/ja/bai']], 'vi', ['vi', 'en', 'ja'], static fn (string $to): string => '/'.$to);
    $html = rowPartial('languages', ['languages' => $languages, 'rwSpot' => $spot, 'rwLook' => $look]);

    expect(substr_count($html, '(trang chủ)'))->toBe(1)
        ->and(preg_match('~hreflang="en"(?:(?!</a>).)*\(trang chủ\)~s', $html))->toBe(1)
        // beside a code or a flag there is no room for the words: they are read out only
        ->and(str_contains($html, '<small lang="vi" class="sr-only">(trang chủ)'))->toBe(in_array($look, ['code', 'flag'], true));
})->with(['codes' => ['header', 'code'], 'names' => ['wide', 'auto'], 'flags' => ['header', 'flag'], 'a list' => ['header', 'list']]);

it('leaves nothing behind for what a website does not have', function (string $partial, array $data): void {
    expect(rowPartial($partial, $data))->toBe('');
})->with([
    'places' => ['places', ['rwPlaces' => []]],
    'phones' => ['phones', ['rwPhones' => []]],
    'languages' => ['languages', ['languages' => []]],
    'social pages' => ['socials', ['rwSocials' => []]],
    'a Facebook card without the page' => ['socials', ['rwSocials' => [['network' => 'zalo', 'label' => 'Zalo', 'url' => 'https://zalo.me/1']], 'rwLook' => 'card']],
    'a logo and a name' => ['logo', ['rwBrand' => null]],
]);

it('makes every phone number a link that dials it, the long list of a header opening from a button', function (): void {
    $phones = RowItems::phones([
        ['label' => 'Kinh doanh', 'number' => '0901 234 501'], ['label' => null, 'number' => '0901 234 502'],
        ['label' => 'Kỹ thuật', 'number' => '0901 234 503'], ['label' => 'Bảo hành', 'number' => '+84 901 234 504'],
        ['label' => 'Sai', 'number' => 'không có số'],
    ]);
    $header = rowPartial('phones', ['rwPhones' => $phones, 'rwHeader' => true]);

    expect($phones)->toHaveCount(4)
        ->and(substr_count($header, 'href="tel:'))->toBe(4)
        ->and($header)->toContain('sf-rw__phones--two')
        ->toContain('<span class="sf-rw__label" aria-hidden="true">&nbsp;</span> <span class="sf-rw__number" dir="ltr">0901 234 502</span>')
        ->toContain('<span class="sf-rw__label">Số khác</span> <span class="sf-rw__number">+2 số</span>')
        ->and(rowPartial('phones', ['rwPhones' => $phones]))->toContain('sf-rw__phones--plain')->not->toContain('<details')
        ->and(rowPartial('phones', ['rwPhones' => $phones, 'rwHeader' => true, 'rwLook' => 'btn']))->toContain('sf-rw__phones--btn')->toContain('<span>Kinh doanh:</span> <span class="sf-rw__number" dir="ltr">0901 234 501</span>');
});

it('shows languages as codes, names, flags or a list, each in its own language', function (): void {
    $three = rowLanguages('vi', 'en', 'ja');

    expect(rowPartial('languages', ['languages' => $three]))
        ->toContain('sf-rw__langs--code')->toContain('hreflang="ja" lang="ja" dir="ltr">JA<span class="sr-only"> – 日本語</span>')
        ->toContain('aria-current="true">VI')
        ->and(rowPartial('languages', ['languages' => $three, 'rwSpot' => 'wide']))->toContain('sf-rw__langs--full')->toContain('>English <small lang="vi">(trang chủ)</small></a>')
        ->and(rowPartial('languages', ['languages' => $three, 'rwLook' => 'flag']))->toContain('src="/images/admin/flags/en.svg" alt="English"')
        ->and(rowPartial('languages', ['languages' => rowLanguages('vi', 'en', 'ko'), 'rwLook' => 'flag']))->toContain('sf-rw__langs--code')->not->toContain('<img')
        ->and(rowPartial('languages', ['languages' => rowLanguages('vi', 'en', 'ja', 'zh')]))->toContain('<details')->toContain('<span lang="vi">Tiếng Việt</span>')
        ->and(rowPartial('languages', ['languages' => $three, 'rwSpot' => 'phone']))->toContain('<summary class="sf-rw__phone sf-rw__icon">')->toContain('<span class="sr-only" lang="vi">Tiếng Việt</span></summary>');
});

it('keeps an icon at the right end in its place when its list opens, and a button with words at its own side', function (): void {
    $css = (string) file_get_contents(resource_path('css/sf-rows.css'));

    expect($css)->toMatch('~\.sf-rw__icon \{[^}]*\n    width: 2\.75rem;~')
        ->toMatch('~\.sf-rw__pop--end > \.sf-rw__icon,\s+\.sf-rw__pop--end > \.sf-rw__icon \+ \.sf-rw__panel \{\s+margin-inline-start: auto;~')
        ->not->toContain('.sf-rw__pop--end > summary')
        ->toMatch('~\.sf-rw__langs--full \.sf-rw__lang \{\s+gap: 0 0\.375rem;~');
});

it('draws the focus ring of a thing with its own fill in the ink of the row behind it', function (): void {
    $css = (string) file_get_contents(resource_path('css/sf-rows.css'));

    foreach (['.sf-rw .sf-rw__page:focus-visible', '.sf-rw__phones--btn .sf-rw__phone:focus-visible'] as $rule) {
        expect($css)->toContain($rule." {\n    outline-color: var(--rw-ink, currentColor);\n}");
    }
});

it('sets a name above its number where its cell stands: at the start, in the middle or at the end', function (): void {
    expect((string) file_get_contents(resource_path('css/sf-rows.css')))
        ->toMatch('~\.sf-rw__phones--two \.sf-rw__phone-text \{[^}]*align-items: var\(--rw-al, flex-start\);~');
});

it('writes the mark of a required field in the ink of its row, not in a red some rows are too close to', function (): void {
    expect((string) file_get_contents(resource_path('css/sf-rows.css')))->toContain(".sf-rw__set .lead-form:not(.lead-form--map) {\n    --lf-req: var(--sch-head);\n}");
});

it('has a picture on disk for every flag it names', function (): void {
    foreach (['vi', 'en', 'ja', 'zh'] as $locale) {
        expect(public_path((string) RowItems::flag($locale)))->toBeFile();
    }
    expect(RowItems::flag('ko'))->toBeNull()->and(RowItems::flag('zh-TW'))->toBeNull()->and(RowItems::flag('en-AU'))->toBeNull();
});

it('prints social pages as icons, names or the Facebook card', function (): void {
    $socials = StorefrontChrome::socials(['facebook' => 'https://facebook.com/mau', 'youtube' => 'https://youtube.com/@mau']);

    expect(rowPartial('socials', ['rwSocials' => $socials, 'rwName' => 'Xưởng Mẫu']))->toContain('aria-label="Facebook của Xưởng Mẫu (mở trang ngoài)"')
        ->and(rowPartial('socials', ['rwSocials' => $socials, 'rwName' => 'Xưởng Mẫu', 'rwLook' => 'name']))->toContain('>YouTube<span class="sr-only">')
        ->and(rowPartial('socials', ['rwSocials' => $socials, 'rwName' => 'Xưởng Mẫu', 'rwLook' => 'card']))
        ->toContain('<strong>Xưởng Mẫu</strong>')->toContain('Theo dõi trang')->not->toContain('youtube');
});

it('uses the logo made for the row’s background, else the other on a plate, else the name', function (): void {
    $light = ['src' => 'https://files.test/a.png', 'width' => 320, 'height' => 80];
    $dark = ['src' => 'https://files.test/b.png', 'width' => null, 'height' => null];
    $both = ['name' => 'Xưởng Mẫu', 'logos' => ['logo' => $light, 'logo_dark' => $dark]];
    $one = ['name' => 'Xưởng Mẫu', 'logos' => ['logo' => $light, 'logo_dark' => null]];

    expect(RowItems::logo($both, false))->toBe(['src' => 'https://files.test/a.png', 'width' => 320, 'height' => 80, 'plate' => null])
        ->and(RowItems::logo($both, true))->toBe(['src' => 'https://files.test/b.png', 'width' => 156, 'height' => 40, 'plate' => null])
        ->and(RowItems::logo($one, true)['plate'] ?? null)->toBe('light')
        ->and(rowPartial('logo', ['rwBrand' => $one, 'rwDark' => true, 'rwSize' => 'l']))->toContain('sf-rw__logo--l sf-rw__logo--on-light')
        ->and(rowPartial('logo', ['rwBrand' => $one, 'rwLazy' => true]))->toContain('width="320" height="80" loading="lazy"')
        ->and(rowPartial('logo', ['rwBrand' => $one]))->not->toContain('loading=')
        ->and(rowPartial('logo', ['rwBrand' => ['name' => 'Xưởng Mẫu'], 'rwDark' => true]))->toBe('<a class="sf-rw__name sf-rw__name--m" href="/">Xưởng Mẫu</a>');
});

it('escapes what a website typed', function (): void {
    $bad = '<script>alert(1)</script>';
    $places = RowItems::places([['title' => $bad, 'address' => $bad]], 'vi');
    $html = rowPartial('places', ['rwPlaces' => $places])
        .rowPartial('phones', ['rwPhones' => [['label' => $bad, 'number' => $bad, 'href' => 'tel:1']]])
        .rowPartial('logo', ['rwBrand' => ['name' => $bad]])
        .rowPartial('socials', ['rwSocials' => [['network' => 'facebook', 'label' => 'Facebook', 'url' => 'https://facebook.com/mau']], 'rwName' => $bad, 'rwLook' => 'card']);

    expect($html)->not->toContain('<script>')->toContain('&lt;script&gt;');
});

it('loads the rows’ stylesheet only on a page that has a row', function (): void {
    expect(BlockStyles::needed('<div class="sf-rw"><a class="sf-rw__name">Tên</a></div>'))->toBe(['resources/css/sf-rows.css'])
        ->and(BlockStyles::needed((string) file_get_contents(__DIR__.'/golden/settings-chrome-full.html')))->not->toContain('resources/css/sf-rows.css');
});
