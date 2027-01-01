<?php

use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Models\Menu;
use App\Modules\Cms\Models\MenuItem;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Models\SiteModule;
use App\Modules\Tenancy\Models\SiteProfile;
use App\Modules\Tenancy\Models\SiteSetting;
use Illuminate\Foundation\Vite;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Illuminate\Testing\TestResponse;
use Tests\Fixtures\StorefrontCards;

/*
 * The columns beside the home slider: the website's own product categories or one of its menus, read at each
 * draw, and up to two advertising photos. What the block does not ask for, and what the website does not have,
 * is not printed.
 */

beforeEach(function (): void {
    StorefrontCards::reset();
    StorefrontCards::pinMediaConfig();
    // the head names the files it loads, with or without a build
    $this->swap(Vite::class, new class extends Vite
    {
        public function __invoke($entrypoints, $buildDirectory = null): HtmlString
        {
            return new HtmlString(collect((array) $entrypoints)->map(fn (string $entry): string => '<script type="module" src="/'.$entry.'"></script>')->implode(''));
        }
    });
});

/**
 * A website with a product list of $categories first-level categories (the first has two under it; every
 * third has a picture when $pictures) and a page /khoi holding one slider with $props.
 *
 * @param  array<string, mixed>  $props
 */
function sideSite(array $props, int $categories = 3, bool $pictures = false, string $host = 'mau.platform.test', string $name = 'Xưởng Mẫu', string $prefix = 'Nhóm'): int
{
    $siteId = StorefrontCards::site($name, $host);
    app(Tenancy::class)->enter($siteId, function () use ($props, $categories, $pictures, $prefix): void {
        $root = StorefrontCards::category('Sản phẩm', 'san-pham');
        StorefrontCards::catalog($root);
        SiteModule::query()->updateOrCreate(['module_key' => 'catalog'], ['enabled' => true]);
        StorefrontCards::product('Sản phẩm 1', 'sp-1', $root);
        foreach ($categories > 0 ? range(1, $categories) : [] as $n) {
            $category = StorefrontCards::category("{$prefix} {$n}", "nhom-{$n}", $root, null, $n);
            if ($pictures && $n % 3 === 1) {
                $category->update(['cover_media_id' => StorefrontCards::media("nhom-{$n}")->id]);
            }
            if ($n === 1) {
                StorefrontCards::category("{$prefix} con A", 'con-a', $category, null, 0);
                StorefrontCards::category("{$prefix} con B", 'con-b', $category, null, 1);
            }
        }
        StorefrontCards::page('/khoi', 'Khối', [['type' => 'hero_slider', 'props' => $props + ['slides' => [['heading' => 'Một'], ['heading' => 'Hai']]]]]);
    });

    return $siteId;
}

function sidePage(string $host = 'mau.platform.test'): string
{
    /** @var TestResponse $response */
    $response = test()->get("http://{$host}/khoi");

    return (string) $response->assertOk()->getContent();
}

/** The list beside the slider, or '' when the page has none. */
function sideList(string $html): string
{
    return preg_match('~<nav class="sf-hc".*?</nav>~s', $html, $found) === 1 ? $found[0] : '';
}

it('draws the slider alone when the block asks for nothing beside it', function (): void {
    sideSite([]);
    $html = sidePage();

    expect($html)->toContain('<section class="sf-slider"')
        ->not->toContain('sf-hs')->not->toContain('sf-hc')->not->toContain('sf-ha')
        ->not->toContain('sf-hero-side');
});

it('lists the product categories of the website, each with the level under it', function (int $categories, int $shown): void {
    sideSite(['cat_from' => 'cats', 'cat_title' => 'Danh mục'], $categories);
    $html = sidePage();
    $list = sideList($html);

    expect($html)->toContain('class="sf-hs sf-container sf-hs--cats"')
        ->toContain('resources/css/sf-hero-side.css')->toContain('resources/js/sf-hero-side.js')
        ->and($list)->toContain('aria-label="Danh mục"')
        ->and(substr_count($list, 'sf-hc__row"') + substr_count($list, 'sf-hc__row" data-sf-side-row'))->toBeGreaterThanOrEqual($shown)
        ->and(preg_match_all('~class="sf-hc__link" href="/nhom-\d+"~', $list))->toBe($shown)
        ->and($list)->toContain('<a class="sf-hc__sublink" href="/con-a">Nhóm con A</a>')
        ->and($list)->toContain('<a class="sf-hc__name" href="/nhom-1">Nhóm 1</a>')
        ->and(substr_count($list, 'data-sf-side-row'))->toBe(1)
        // no category has a picture: no empty squares
        ->and($list)->not->toContain('sf-hc__pic');
    $categories > $shown
        ? expect($list)->toMatch('~href="/san-pham"><span class="sf-hc__words">Xem tất cả '.$categories.' chuyên mục</span>~')
        : expect($list)->not->toContain('Xem tất cả');
})->with(['three' => [3, 3], 'eight' => [8, 8], 'twenty' => [20, 9]]);

it('holds the number of rows between three and twelve', function (mixed $asked, int $shown): void {
    sideSite(['cat_from' => 'cats', 'cat_max' => $asked], 15);

    expect(preg_match_all('~class="sf-hc__link" href="/nhom-\d+"~', sideList(sidePage())))->toBe($shown);
})->with([[1, 3], [6, 6], [99, 12], ['x', 9]]);

it('shows the pictures of the categories that have one and a tinted square for the others', function (): void {
    sideSite(['cat_from' => 'cats'], 4, true);
    $list = sideList(sidePage());

    expect(substr_count($list, '<span class="sf-hc__pic">'))->toBe(4)
        // a category without a picture shows a sign in the same square, never an empty one
        ->and(preg_match_all('~<span class="sf-hc__pic">\s*<svg~', $list))->toBe(4 - substr_count($list, 'sf-hc__img'))
        ->and($list)->not->toContain('@')
        ->and(substr_count($list, 'class="sf-hc__img"'))->toBe(2)
        ->and($list)->toContain('loading="lazy"');
});

it('leaves the pictures out when the block says so', function (): void {
    sideSite(['cat_from' => 'cats', 'cat_icon' => 'no'], 4, true);

    expect(sideList(sidePage()))->not->toBe('')->not->toContain('sf-hc__pic');
});

it('prints no strip on a wide screen without words of its own, and names the phone button', function (): void {
    sideSite(['cat_from' => 'cats']);
    $list = sideList(sidePage());

    expect($list)->not->toContain('sf-hc__title')
        ->toMatch('~<button type="button" class="sf-hc__toggle" aria-expanded="false" data-sf-side-toggle>.*?Danh mục sản phẩm~s');
});

it('shows visitors no column when the website has no product category', function (): void {
    sideSite(['cat_from' => 'cats', 'cat_title' => 'Danh mục'], 0);
    $html = sidePage();

    expect(sideList($html))->toBe('')
        ->and($html)->toContain('<section class="sf-slider"')->not->toContain('sf-hs');
});

it('lists the rows of the chosen menu and opens the rest of a long one in place', function (): void {
    $siteId = sideSite(['cat_from' => 'none']);
    $ulid = app(Tenancy::class)->enter($siteId, function (): string {
        $menu = Menu::query()->create(['name' => 'Bên cạnh', 'handle' => 'ben-canh']);
        foreach (range(1, 5) as $n) {
            $item = MenuItem::query()->create(['menu_id' => $menu->id, 'position' => $n, 'link_type' => 'url', 'url' => $n === 1 ? '#' : "/muc-{$n}"]);
            $item->translations()->create(['locale' => 'vi', 'label' => "Mục {$n}"]);
            if ($n === 1) {
                $child = MenuItem::query()->create(['menu_id' => $menu->id, 'parent_id' => $item->id, 'position' => 0, 'link_type' => 'url', 'url' => '/muc-con']);
                $child->translations()->create(['locale' => 'vi', 'label' => 'Mục con']);
            }
        }
        DB::table('entry_translations')->where('slug', 'khoi')->update(['body' => json_encode(['blocks' => [['type' => 'hero_slider', 'props' => [
            'slides' => [['heading' => 'Một']], 'cat_from' => 'menu', 'cat_menu' => $menu->ulid, 'cat_max' => 3,
        ]]]])]);

        return $menu->ulid;
    });
    $list = sideList(sidePage());

    expect($ulid)->not->toBe('')
        ->and($list)->toContain('Xem danh mục')
        // a heading with no page of its own is a button, never a dead link
        ->toMatch('~<button class="sf-hc__link" type="button">\s*<span class="sf-hc__words">Mục 1</span>~')
        ->toContain('<p class="sf-hc__name">Mục 1</p>')->toContain('href="/muc-con"')
        ->toContain('data-sf-side-all')->toContain('Xem tất cả 5 mục')
        ->and(substr_count($list, 'sf-hc__row--more'))->toBe(2);
});

it('draws a menu in the page\'s own language, with the rows that call or write and the screens each row is for', function (): void {
    $siteId = sideSite([]);
    app(Tenancy::class)->enter($siteId, function (): void {
        SiteLocale::query()->create(['locale' => 'en', 'is_default' => false, 'enabled' => true, 'is_public' => true]);
        SiteProfile::query()->firstOrCreate([], [])->update(['hotline' => '0915 66 83 83', 'social_links' => ['zalo' => 'https://zalo.me/0915668383']]);
        $menu = Menu::query()->create(['name' => 'Bên cạnh', 'handle' => 'ben-canh']);
        foreach ([
            ['Giới thiệu', 'About us', ['link_type' => 'url', 'url' => '/gioi-thieu', 'meta' => ['device' => 'desktop']]],
            ['Gọi ngay', 'Call us', ['link_type' => 'dynamic', 'dynamic_key' => 'call', 'meta' => ['device' => 'phone']]],
            ['Nhắn Zalo', 'Zalo', ['link_type' => 'dynamic', 'dynamic_key' => 'zalo']],
        ] as $at => [$vi, $en, $link]) {
            $item = MenuItem::query()->create(['menu_id' => $menu->id, 'position' => $at] + $link);
            $item->translations()->create(['locale' => 'vi', 'label' => $vi]);
            $item->translations()->create(['locale' => 'en', 'label' => $en]);
        }
        $body = ['blocks' => [['type' => 'hero_slider', 'props' => ['slides' => [['heading' => 'Một']], 'cat_from' => 'menu', 'cat_menu' => $menu->ulid]]]];
        $page = EntryTranslation::query()->where('slug', 'khoi')->firstOrFail();
        $page->update(['body' => $body]);
        EntryTranslation::query()->create(['entry_id' => $page->entry_id, 'locale' => 'en', 'title' => 'Blocks', 'slug' => 'blocks', 'status' => 'published', 'body' => $body]);
        SiteRoute::query()->create(['locale' => 'en', 'path' => '/blocks', 'entry_id' => $page->entry_id]);
    });
    $vi = sideList(sidePage());
    $en = sideList((string) test()->get('http://mau.platform.test/en/blocks')->assertOk()->getContent());

    expect($vi)->toContain('Gọi ngay')->toContain('href="tel:0915668383"')->toContain('href="https://zalo.me/0915668383"')
        // a row for one kind of screen keeps to it, as in the website's own menus
        ->toMatch('~<li class="sf-hc__row sf-only-desk">\s*<a class="sf-hc__link" href="/gioi-thieu"~')
        ->toMatch('~<li class="sf-hc__row sf-only-mob">\s*<a class="sf-hc__link" href="tel:~')
        ->and($en)->toContain('About us')->toContain('Call us')->toContain('href="tel:0915668383"')->not->toContain('Gọi ngay');
});

it('counts the rows of a long menu as each kind of screen shows them', function (array $devices, array $extra, ?string $button): void {
    $menu = '';
    $siteId = sideSite([]);
    app(Tenancy::class)->enter($siteId, function () use ($devices, &$menu): void {
        $row = Menu::query()->create(['name' => 'Bên cạnh', 'handle' => 'ben-canh']);
        foreach ($devices as $at => $device) {
            MenuItem::query()->create(['menu_id' => $row->id, 'position' => $at, 'link_type' => 'url', 'url' => "/muc-{$at}"] + ($device === 'all' ? [] : ['meta' => ['device' => $device]]))
                ->translations()->create(['locale' => 'vi', 'label' => "Mục {$at}"]);
        }
        EntryTranslation::query()->where('slug', 'khoi')->firstOrFail()
            ->update(['body' => ['blocks' => [['type' => 'hero_slider', 'props' => ['slides' => [['heading' => 'Một']], 'cat_from' => 'menu', 'cat_menu' => $row->ulid, 'cat_max' => '3']]]]]);
    });
    $list = sideList(sidePage());

    expect(preg_match_all('~sf-hc__row--more(?: sf-hc__row--more-(?:mob|desk))?(?=[ "])~', $list, $rows))->toBe(count($extra))
        ->and(array_map(static fn (string $row): string => trim(str_replace('sf-hc__row--more', '', $row)), $rows[0]))->toBe($extra);
    // each class shows its row where the row is not one of those that wait
    expect((string) file_get_contents(resource_path('css/sf-hero-side.css')))
        ->toMatch('~@media \(min-width: 1024px\) \{\s*\.sf-hc__row--more-mob \{\s*display: flex;~')
        ->toMatch('~@media \(max-width: 1023\.98px\) \{\s*\.sf-hc__row--more-desk \{\s*display: flex;~');
    $button === null
        ? expect($list)->not->toContain('data-sf-side-all')
        : expect(preg_replace('~\s+~', ' ', $list))->toContain($button);
})->with([
    'three on each screen' => [['all', 'all', 'desktop', 'phone'], [], null],
    'one more on a phone only' => [['all', 'all', 'all', 'phone'], [''], '<li class="sf-hc__row sf-hc__row--all sf-only-mob"> <button type="button" class="sf-hc__link" data-sf-side-all><span class="sf-hc__words">Xem tất cả</span>'],
    'the same number on both' => [['all', 'all', 'all', 'phone', 'desktop'], ['', ''], '<li class="sf-hc__row sf-hc__row--all"> <button type="button" class="sf-hc__link" data-sf-side-all><span class="sf-hc__words">Xem tất cả 4 mục</span>'],
    'a phone full of its own rows' => [['phone', 'phone', 'phone', 'all', 'all'], ['-mob', '-mob'], '<li class="sf-hc__row sf-hc__row--all sf-only-mob"> <button type="button" class="sf-hc__link" data-sf-side-all><span class="sf-hc__words">Xem tất cả</span>'],
    'a computer full of its own rows' => [['desktop', 'desktop', 'desktop', 'all', 'all'], ['-desk', '-desk'], '<li class="sf-hc__row sf-hc__row--all sf-only-desk"> <button type="button" class="sf-hc__link" data-sf-side-all><span class="sf-hc__words">Xem tất cả</span>'],
]);

it('shows a heading, and the arrow and panel of a row, only on the screens that have a row under it', function (): void {
    $siteId = sideSite([]);
    app(Tenancy::class)->enter($siteId, function (): void {
        $menu = Menu::query()->create(['name' => 'Bên cạnh', 'handle' => 'ben-canh']);
        foreach (['/co-trang', null] as $at => $url) {
            $parent = MenuItem::query()->create(['menu_id' => $menu->id, 'position' => $at, 'link_type' => 'url', 'url' => $url ?? '#']);
            $parent->translations()->create(['locale' => 'vi', 'label' => $url === null ? 'Nhóm' : 'Có trang']);
            MenuItem::query()->create(['menu_id' => $menu->id, 'parent_id' => $parent->id, 'position' => 0, 'link_type' => 'url', 'url' => "/con-{$at}", 'meta' => ['device' => 'phone']])
                ->translations()->create(['locale' => 'vi', 'label' => "Con {$at}"]);
        }
        // a computer's heading over phone links has nothing to show anywhere
        $never = MenuItem::query()->create(['menu_id' => $menu->id, 'position' => 2, 'link_type' => 'url', 'url' => '#', 'meta' => ['device' => 'desktop']]);
        $never->translations()->create(['locale' => 'vi', 'label' => 'Không gặp']);
        MenuItem::query()->create(['menu_id' => $menu->id, 'parent_id' => $never->id, 'position' => 0, 'link_type' => 'url', 'url' => '/con-lac', 'meta' => ['device' => 'phone']])
            ->translations()->create(['locale' => 'vi', 'label' => 'Con lạc']);
        EntryTranslation::query()->where('slug', 'khoi')->firstOrFail()
            ->update(['body' => ['blocks' => [['type' => 'hero_slider', 'props' => ['slides' => [['heading' => 'Một']], 'cat_from' => 'menu', 'cat_menu' => $menu->ulid]]]]]);
    });
    $list = sideList(sidePage());

    expect($list)->not->toContain('Không gặp')->not->toContain('Con lạc');
    expect($list)->toMatch('~<li class="sf-hc__row" data-sf-side-row\s*>\s*<a class="sf-hc__link" href="/co-trang"~')
        ->toMatch('~<li class="sf-hc__row sf-only-mob" data-sf-side-row\s*>\s*<button class="sf-hc__link" type="button"~')
        ->and(substr_count($list, '<div class="sf-hc__sub sf-only-mob">'))->toBe(2)
        ->and(substr_count($list, 'sf-hc__arrow sf-only-mob'))->toBe(2);
});

it('names a linked advertising photo by its own words, else the library\'s, else its number', function (): void {
    $siteId = sideSite([]);
    app(Tenancy::class)->enter($siteId, function (): void {
        $described = StorefrontCards::media('qc-1', 800, 800);
        $described->update(['alt' => ['vi' => 'Tủ bếp gỗ sồi']]);
        DB::table('entry_translations')->where('slug', 'khoi')->update(['body' => json_encode(['blocks' => [['type' => 'hero_slider', 'props' => [
            'slides' => [['heading' => 'Một']],
            'ads' => [['image_url' => $described->id, 'url' => '/a'], ['image_url' => StorefrontCards::media('qc-2', 800, 800)->id, 'url' => 'https://khac.example/b', 'url_target' => '_blank']],
        ]]]])]);
    });

    expect(sidePage())->toMatch('~href="/a">\s*<img class="sf-ha__img"[^>]*alt="Tủ bếp gỗ sồi"~')
        ->toMatch('~<img class="sf-ha__img"[^>]*alt="Ảnh quảng cáo 2"~');
});

it('reads only its own website: another website\'s menu shows nothing', function (): void {
    $other = StorefrontCards::site('Khác', 'khac.platform.test');
    $ulid = app(Tenancy::class)->enter($other, function (): string {
        $menu = Menu::query()->create(['name' => 'Riêng', 'handle' => 'rieng']);
        $item = MenuItem::query()->create(['menu_id' => $menu->id, 'position' => 0, 'link_type' => 'url', 'url' => '/rieng']);
        $item->translations()->create(['locale' => 'vi', 'label' => 'Mục riêng']);

        return $menu->ulid;
    });
    sideSite(['cat_from' => 'menu', 'cat_menu' => $ulid]);

    expect(sidePage())->not->toContain('Mục riêng')->not->toContain('sf-hc');
});

it('draws each website with its own categories, colour and number of rows', function (): void {
    $a = sideSite(['cat_from' => 'cats'], 3, prefix: 'Gỗ');
    $b = sideSite(['cat_from' => 'cats', 'cat_side' => 'right'], 7, host: 'khac.platform.test', name: 'Xưởng Khác', prefix: 'Thép');
    foreach ([$a => '#0a7d3c', $b => '#b3261e'] as $siteId => $colour) {
        app(Tenancy::class)->enter($siteId, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'theme', 'key' => 'tokens'], ['value' => ['primary' => $colour]]));
    }
    $first = sidePage();
    $second = sidePage('khac.platform.test');

    expect(sideList($first))->toContain('Gỗ 3')->not->toContain('Thép')
        ->and(sideList($second))->toContain('Thép 7')->not->toContain('Gỗ')
        ->and($second)->toContain('sf-hs--right')
        ->and(strtolower($first))->toContain('#0a7d3c')->not->toContain('#b3261e')
        ->and(strtolower($second))->toContain('#b3261e')->not->toContain('#0a7d3c');
});

it('puts up to two advertising photos beside the slides, each linked only when it has an address', function (): void {
    $siteId = sideSite([]);
    app(Tenancy::class)->enter($siteId, function (): void {
        $photos = array_map(fn (int $n): int => StorefrontCards::media("qc-{$n}", 800, 800)->id, [1, 2, 3]);
        DB::table('entry_translations')->where('slug', 'khoi')->update(['body' => json_encode(['blocks' => [['type' => 'hero_slider', 'props' => [
            'slides' => [['heading' => 'Một', 'image_url' => StorefrontCards::media('slide')->id]],
            'ads' => [
                ['image_url' => $photos[0], 'alt' => 'Ưu đãi tháng này', 'url' => '/uu-dai'],
                ['image_url' => $photos[1], 'alt' => ''],
                ['image_url' => $photos[2], 'alt' => 'Thừa'],
            ],
        ]]]])]);
    });
    $html = sidePage();

    expect($html)->toContain('class="sf-hs sf-container sf-hs--ads"')->not->toContain('sf-hc__')
        // no list beside the slides: its script is not loaded
        ->not->toContain('resources/js/sf-hero-side.js')
        ->and(substr_count($html, 'class="sf-ha__item"'))->toBe(2)
        ->and($html)->toMatch('~<a class="sf-ha__item" href="/uu-dai">\s*<img class="sf-ha__img"[^>]*alt="Ưu đãi tháng này"[^>]*loading="lazy"~')
        ->toMatch('~<div class="sf-ha__item">\s*<img class="sf-ha__img"[^>]*alt=""~')
        ->not->toContain('Thừa')
        ->toContain('sizes="(min-width: 1280px) 1004px, (min-width: 1024px) calc(100vw - 276px), 100vw"');
});

it('reads the categories once for the page, whatever their number', function (): void {
    $count = function (array $props, int $categories): int {
        StorefrontCards::reset();
        sideSite($props, $categories, true);
        sidePage();
        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });
        sidePage();

        return $queries;
    };
    $plain = $count([], 3);

    // the phone menu reads the same tree already: only the pictures of the categories are one more read
    expect($count(['cat_from' => 'cats', 'cat_max' => 12], 3))->toBeLessThanOrEqual($plain + 2)
        ->and($count(['cat_from' => 'cats', 'cat_max' => 12], 12))->toBeLessThanOrEqual($plain + 2);
});
