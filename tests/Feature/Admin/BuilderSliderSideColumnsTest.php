<?php

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Support\Builder\FieldGroups;
use App\Modules\Admin\Support\Builder\LookRows;
use App\Modules\Admin\Support\Builder\PageTemplateLibrary;
use App\Modules\Admin\Support\Builder\SliderListPicker;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Menu;
use App\Modules\Cms\Models\MenuAssignment;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Theme\Components\ComponentRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * «Băng chuyển ảnh»'s two side columns in «Trình dựng» (board 27): where the list comes from, a menu picked
 * by name, the advertising photos, how the list looks, and the two ready-made starts.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    enableCatalog();
    DB::connection('pgsql_admin')->table('site_modules')->insertOrIgnore([
        ['site_id' => 1, 'module_key' => 'menus', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()],
    ]);
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
});

/** @param  list<string>  $extra */
function sideBuilder(array $props, array $extra = []): Testable
{
    $user = User::factory()->create();
    grantRole($user, 'side-editor', ['entries.view', 'entries.create', 'entries.edit.any', ...$extra]);
    $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $user->id, 'meta' => []]);
    $entry->translations()->create(['locale' => 'vi', 'title' => 'Trang', 'slug' => 'trang-'.$entry->id, 'status' => 'draft',
        'body' => ['blocks' => [['type' => 'hero_slider', 'props' => ['slides' => [['heading' => 'Một']]] + $props]]]]);

    return Livewire::actingAs($user->fresh())->test(Editor::class, ['ulid' => $entry->ulid, 'locale' => 'vi'])
        ->call('openBuilder')->assertSet('builderOpen', true);
}

function sideMenu(string $name): Menu
{
    return Menu::query()->create(['handle' => 'm-'.Str::lower((string) Str::ulid()), 'name' => $name, 'locales' => null]);
}

/** @return array<string, array{label: string, summary: string, props: list<string>}> */
function sideGroups(array $props): array
{
    $schema = app(ComponentRegistry::class)->schemaFor('hero_slider');

    return array_column(FieldGroups::build(['type' => 'hero_slider', 'props' => $props], $schema, 'vi'), null, 'key');
}

it('draws the three groups with their summaries, and only the fields the list uses', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $none = sideGroups([]);
        expect(array_keys($none))->toBe(['list', 'cat', 'ads', 'more'])
            ->and(array_column($none, 'label'))->toContain('Các ảnh chạy', 'Danh mục bên cạnh', 'Ảnh quảng cáo bên cạnh')
            ->and($none['cat']['summary'])->toBe('Không hiện')
            ->and($none['cat']['props'])->toBe(['cat_from'])
            ->and($none['ads']['summary'])->toBe('Không có');

        $cats = sideGroups(['cat_from' => 'cats', 'ads' => [[], []]]);
        expect($cats['cat']['summary'])->toBe('Chuyên mục sản phẩm')
            ->and($cats['cat']['props'])->toBe(['cat_from', 'cat_title', 'cat_max'])
            ->and($cats['ads']['summary'])->toBe('2 ảnh');

        $menu = sideMenu('Danh mục bên trang chủ');
        $picked = sideGroups(['cat_from' => 'menu', 'cat_menu' => $menu->ulid]);
        expect($picked['cat']['props'])->toBe(['cat_from', 'cat_menu', 'cat_title', 'cat_max'])
            ->and($picked['cat']['summary'])->toBe('Trình đơn «Danh mục bên trang chủ»');
    });
});

it('offers the side and the small pictures on «Trình bày» only with a list that uses them', function (array $props, array $rows): void {
    $schema = app(ComponentRegistry::class)->schemaFor('hero_slider');

    expect(array_column(LookRows::choices('hero_slider', $schema, $props), 'prop'))->toBe($rows);
})->with([
    'no list' => [[], []],
    'categories' => [['cat_from' => 'cats'], ['cat_side', 'cat_icon']],
    'a menu' => [['cat_from' => 'menu'], ['cat_side']],
]);

it('saves the side and the small pictures chosen on «Trình bày»', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        sideBuilder(['cat_from' => 'cats'])
            ->call('setBlockChoice', 0, 'cat_side', 'right')
            ->assertSet('blocks.0.props.cat_side', 'right')
            ->call('setBlockChoice', 0, 'cat_icon', 'no')
            ->assertSet('blocks.0.props.cat_icon', 'no')
            ->call('setBlockChoice', 0, 'cat_side', 'middle')
            ->assertSet('blocks.0.props.cat_side', 'right')
            ->call('save')->assertHasNoErrors();
    });
});

it('keeps an older slider as it was saved, and shows «Không hiện» as chosen', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $c = sideBuilder([]);
        $c->assertDontSee('Mở Chuyên mục sản phẩm')->call('save')->assertHasNoErrors();
        expect($c->html())->toMatch('/value="none"\s+checked/');

        $block = Entry::query()->latest('id')->firstOrFail()->translations()->where('locale', 'vi')->firstOrFail()->body['blocks'][0];
        expect(array_keys($block['props']))->toBe(['slides']);
    });
});

it('picks a menu of this website by name and saves its ulid', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $menu = sideMenu('Trình đơn chọn');
        $c = sideBuilder(['cat_from' => 'menu']);
        $c->assertSee('Trình đơn chọn')->set('blocks.0.props.cat_menu', $menu->ulid)->call('save')->assertHasNoErrors();

        $block = Entry::query()->latest('id')->firstOrFail()->translations()->where('locale', 'vi')->firstOrFail()->body['blocks'][0];
        expect($block['props'])->toMatchArray(['cat_from' => 'menu', 'cat_menu' => $menu->ulid]);
    });
});

it('tells two menus of the same name apart by their language', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        MenuAssignment::query()->delete();
        $vi = sideMenu('Menu chính');
        $en = sideMenu('Menu chính');
        $langs = static fn (): array => array_column((new SliderListPicker(app(CurrentSite::class), app(Entitlement::class)))->menus(), 'langs', 'key');

        MenuAssignment::query()->create(['region_key' => 'primary', 'locale' => 'vi', 'menu_id' => $vi->id]);
        expect($langs()[$vi->ulid])->toBe([]); // one language: nothing to tell apart

        MenuAssignment::query()->create(['region_key' => 'primary', 'locale' => 'en', 'menu_id' => $en->id]);
        MenuAssignment::query()->create(['region_key' => 'footer', 'locale' => 'en', 'menu_id' => $en->id]);
        expect($langs()[$vi->ulid])->toBe(['Tiếng Việt'])->and($langs()[$en->ulid])->toBe(['Tiếng Anh']);
    });
});

it('says a chosen menu is gone, keeps its value, and never names another website\'s menu', function (): void {
    $theirs = app(Tenancy::class)->enter(2, fn (): string => sideMenu('Menu nhà khác')->ulid);
    app(Tenancy::class)->enter(1, function () use ($theirs): void {
        sideMenu('Menu nhà mình');

        sideBuilder(['cat_from' => 'menu', 'cat_menu' => $theirs])
            ->assertSee(__('entries.pb.slider_menu_gone'))
            ->assertSee('Menu nhà mình')
            ->assertDontSee('Menu nhà khác')
            ->assertSet('blocks.0.props.cat_menu', $theirs);
    });
});

it('refuses a menu value that is no ulid', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        sideBuilder(['cat_from' => 'menu'])->set('blocks.0.props.cat_menu', '15')->call('save')->assertHasErrors();
    });
});

it('says so when the website has no menu yet', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        sideBuilder(['cat_from' => 'menu'], ['menus.manage'])
            ->assertSee(__('entries.pb.slider_menu_empty'))
            ->assertSee('Mở Trình đơn');
    });
});

it('links to the screen of the list only for who may open it', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        sideBuilder(['cat_from' => 'cats'])->assertDontSee('Mở Chuyên mục sản phẩm');
        sideBuilder(['cat_from' => 'cats'], ['catalog.view', 'taxonomies.manage'])
            ->assertSee('Mở Chuyên mục sản phẩm')
            ->assertSeeHtml('href="'.route('admin.taxonomies.index', ['section' => 'catalog']).'" target="_blank"');
        sideBuilder(['cat_from' => 'menu'])->assertDontSee('Mở Trình đơn');
    });
});

it('reads the menus only for a slider whose list is a menu', function (array $props, bool $reads): void {
    app(Tenancy::class)->enter(1, function () use ($props, $reads): void {
        DB::flushQueryLog();
        DB::enableQueryLog();
        sideBuilder($props);
        $log = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        expect(array_filter($log, static fn (string $query): bool => str_contains($query, 'from "menus"')) !== [])->toBe($reads);
    });
})->with([
    'no list' => [[], false],
    'categories' => [['cat_from' => 'cats'], false],
    'a menu' => [['cat_from' => 'menu'], true],
]);

it('advises an empty title, shows 9 rows without writing them, and names the photo\'s link', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $c = sideBuilder(['cat_from' => 'cats', 'ads' => [['url' => '/lien-he']]]);
        $c->assertSee(__('entries.pb.hint_slider_title'))
            ->assertSee(__('entries.pb.hint_slider_ads'))
            ->assertSee('Bấm vào thì mở')
            ->assertSeeHtml('placeholder="9"')
            ->set('blocks.0.props.cat_title', 'Danh mục')
            ->assertDontSee(__('entries.pb.hint_slider_title'));
    });
});

it('has the two ready-made starts with a list beside the photos', function (string $key, string $label, int $ads): void {
    $preset = app(PageTemplateLibrary::class)->preset($key);

    expect($preset['label'])->toBe($label)->and($preset['group'])->toBe('Mở đầu trang');
    $props = $preset['blocks'][0]['props'];
    expect($props['cat_from'])->toBe('cats')->and($props['cat_max'])->toBe(8)->and($props['slides'])->toHaveCount(3)
        ->and(count($props['ads'] ?? []))->toBe($ads);
})->with([
    ['preset:hero-cats', 'Danh mục sản phẩm + băng ảnh', 0],
    ['preset:hero-cats-ads', 'Danh mục + băng ảnh + 2 ảnh quảng cáo', 2],
]);
