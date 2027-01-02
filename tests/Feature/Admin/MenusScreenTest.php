<?php

use App\Modules\Admin\Livewire\Menus\Index as MenusIndex;
use App\Modules\Admin\Support\Menus\MenuScreen;
use App\Modules\Admin\Support\Menus\MenuSelfCheck;
use App\Modules\Admin\Support\Menus\MenuSourceSearch;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Support\ProductIndexLink;
use App\Modules\Cms\Actions\Menus\ApplyMenuDraft;
use App\Modules\Cms\Actions\Menus\SaveMenu;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Menu;
use App\Modules\Cms\Models\MenuAssignment;
use App\Modules\Cms\Models\MenuItem;
use App\Modules\Cms\Models\Redirect;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Navigation\MenuIconGuess;
use App\Modules\Cms\Navigation\MenuItemOptions;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Models\Permission;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Models\SiteModule;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Chrome\StorefrontIcons;
use App\Modules\Theme\Theming\MenuAreas;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * The Trình đơn screen's endpoints: every one checks the editor may manage menus, validates its
 * arguments, names menus and items by ulid only (another site's are never found), and answers
 * {ok: true, …} or {ok: false, reason, message}. Loading the screen and the self-check cost the
 * same number of queries for a menu of 10 items as for one of 200.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy(); // sites 1 (a.test) / 2 (b.test), Vietnamese default
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity');
    $this->editor = menuEditor(1);
});

function msIn(int $site, Closure $callback): mixed
{
    return app(Tenancy::class)->enter($site, $callback);
}

/** Calls one endpoint of the screen as $user in site 1 and returns what it answered. */
function msCall(User $user, string $method, mixed ...$arguments): array
{
    $out = null;
    msIn(1, function () use ($user, $method, $arguments, &$out): void {
        Livewire::actingAs($user->fresh())->test(MenusIndex::class)
            ->call($method, ...$arguments)
            ->assertReturned(function (mixed $returned) use (&$out): bool {
                $out = $returned;

                return true;
            });
    });

    return is_array($out) ? $out : [];
}

function msPage(string $title, string $status = 'published', string $type = 'page'): Entry
{
    $entry = Entry::query()->create(['type' => $type, 'status' => $status, 'published_at' => now()]);
    $entry->translations()->create(['locale' => 'vi', 'title' => $title, 'slug' => 'ms-'.$entry->id, 'status' => 'published']);

    return $entry;
}

function msCategory(string $name): Taxonomy
{
    $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
    $category->translations()->create(['locale' => 'vi', 'name' => $name, 'slug' => 'ms-cat-'.$category->id]);

    return $category->fresh() ?? $category;
}

function msProduct(string $name, string $status = 'published'): Product
{
    $product = Product::query()->create(['status' => $status, 'published_at' => now()]);
    $product->translations()->create(['locale' => 'vi', 'name' => $name, 'slug' => 'ms-sp-'.$product->id]);

    return $product;
}

function msLink(Menu $menu, string $type, int $id, ?MenuItem $parent = null, string $label = ''): MenuItem
{
    $position = MenuItem::query()->where('menu_id', $menu->id)->where('parent_id', $parent?->id)->count();
    $item = MenuItem::query()->create(['menu_id' => $menu->id, 'parent_id' => $parent?->id, 'position' => $position,
        'link_type' => $type, 'routable_type' => $type, 'routable_id' => $id]);
    if ($label !== '') {
        $item->translations()->create(['locale' => 'vi', 'label' => $label]);
    }

    return $item;
}

/** A menu shown in the main area with $count items: a mix of pages, categories and products, some nested. */
function msBigMenu(int $count): Menu
{
    $menu = app(SaveMenu::class)->handle(null, 'Menu '.$count);
    MenuAssignment::query()->updateOrCreate(['region_key' => 'primary', 'locale' => 'vi'], ['menu_id' => $menu->id, 'same_as_region' => null]);
    $parent = null;
    for ($i = 0; $i < $count; $i++) {
        $item = match ($i % 4) {
            0 => msLink($menu, 'entry', msPage('Trang '.$i)->id, null, 'Mục '.$i),
            1 => msLink($menu, 'taxonomy', msCategory('Chuyên mục '.$i)->id, $parent),
            2 => msLink($menu, 'product', msProduct('Sản phẩm '.$i, $i % 8 === 2 ? 'draft' : 'published')->id, $parent),
            default => msLink($menu, 'entry', msPage('Bài '.$i, 'published', 'post')->id, $parent, 'Bài '.$i),
        };
        $parent = $i % 4 === 0 ? $item : $parent;
    }
    MenuItem::query()->where('menu_id', $menu->id)->orderByDesc('id')->limit(max(1, intdiv($count, 20)))->get()->each->delete();

    return $menu;
}

/** Every key used anywhere in $value. */
function msKeys(mixed $value): array
{
    if (! is_array($value)) {
        return [];
    }
    $keys = [];
    foreach ($value as $key => $child) {
        $keys[] = (string) $key;
        array_push($keys, ...msKeys($child));
    }

    return array_values(array_unique($keys));
}

it('loads the same number of queries for a menu of 10 items as for one of 200', function (): void {
    [$small, $large] = msIn(1, fn (): array => [msBigMenu(10), msBigMenu(200)]);

    $counts = msIn(1, function () use ($small, $large): array {
        $screen = app(MenuScreen::class);
        $check = app(MenuSelfCheck::class);
        // both shown in an area, so neither check has to look for a block that shows its menu
        MenuAssignment::query()->create(['region_key' => 'footer', 'locale' => 'vi', 'menu_id' => $small->id]);
        $screen->load($small);   // warm the per-request caches (site locales, settings)

        return [
            'load' => [countQueries(fn () => $screen->load($small)), countQueries(fn () => $screen->load($large))],
            'check' => [countQueries(fn () => $check->check($small)), countQueries(fn () => $check->check($large))],
        ];
    });

    expect($counts['load'][0])->toBe($counts['load'][1])
        ->and($counts['check'][0])->toBe($counts['check'][1])
        ->and($counts['load'][1])->toBeLessThanOrEqual(25)
        ->and($counts['check'][1])->toBeLessThanOrEqual(15);

    $loaded = msCall($this->editor, 'load', $large->ulid);
    expect($loaded['ok'])->toBeTrue()
        ->and($loaded['menu']['items'])->toHaveCount(190)
        ->and($loaded['menu']['trash'])->not->toBe([])
        ->and(msKeys($loaded))->not->toContain('id')->not->toContain('menu_id')->not->toContain('parent_id')->not->toContain('routable_id');
});

it('answers load, the self-check and search without drawing the screen again', function (): void {
    // the screen keeps its state in the browser; a redraw costs the whole first paint again for nothing
    msIn(1, function (): void {
        $screen = Livewire::actingAs($this->editor->fresh())->test(MenusIndex::class);
        foreach ([['load'], ['selfCheck'], ['search', 'gioi']] as $call) {
            $screen->call(...$call);
            expect($screen->effects)->not->toHaveKey('html', $call[0]);
        }
        $screen->call('createMenu', 'Menu thử'); // a write still answers with the redraw, as before
        expect($screen->effects)->toHaveKey('html');
    });
});

it('tells what the website hides by itself, naming sources by slug and ulid, never an id', function (): void {
    [$menu, $draft, $product] = msIn(1, function (): array {
        $menu = app(SaveMenu::class)->handle(null, 'Menu chính');
        $draft = msPage('ồ Bản nháp ộ', 'draft');
        $product = msProduct('Máy phay');
        $deep = msLink($menu, 'entry', $draft->id, null, 'ồ Nháp ộ');
        $mid = msLink($menu, 'product', $product->id, $deep);
        $low = msLink($menu, 'entry', msPage('Tầng 3')->id, $mid);
        msLink($menu, 'entry', msPage('Tầng 4')->id, $low);
        msLink($menu, 'entry', msPage('Đã xoá')->id)->update(['routable_id' => 999999]);
        $product->delete();

        return [$menu, $draft, $product];
    });

    $answer = msCall($this->editor, 'selfCheck', $menu->ulid);
    $issues = collect($answer['issues'])->keyBy('code');

    expect($answer['ok'])->toBeTrue()
        ->and($issues->keys()->all())->toContain('source_unpublished', 'source_trashed', 'source_gone', 'too_deep', 'menu_unplaced', 'area_empty')
        ->and($issues['source_unpublished']['source'])->toBe(['kind' => 'page', 'slug' => 'ms-'.$draft->id, 'ref' => $draft->ulid])
        ->and($issues['source_unpublished']['label'])->toBe('ồ Nháp ộ')
        ->and($issues['source_unpublished']['message'])->toContain('ồ Nháp ộ')
        ->and($issues['source_trashed']['source']['ref'])->toBe($product->ulid)
        ->and($issues['too_deep'])->toMatchArray(['count' => 1, 'depth' => 3, 'area' => null])
        ->and($issues['menu_unplaced']['menu'])->toBe($menu->ulid)
        ->and(msKeys($answer))->not->toContain('id')->not->toContain('routable_id');
});

it('says a menu beside a home slider is in use there, and never that visitors do not see it', function (): void {
    $slider = fn (Menu $menu): array => ['blocks' => [['type' => 'hero_slider', 'props' => ['slides' => [['heading' => 'Một']], 'cat_from' => 'menu', 'cat_menu' => $menu->ulid]]]];
    [$menu, $many] = msIn(1, function () use ($slider): array {
        $menu = Menu::query()->create(['handle' => 'ben-canh', 'name' => 'Bên cạnh', 'locales' => null]);
        $many = Menu::query()->create(['handle' => 'nhieu-noi', 'name' => 'Nhiều nơi', 'locales' => null]);
        msPage('Trang chủ')->translations()->where('locale', 'vi')->firstOrFail()->update(['body' => $slider($menu)]);
        foreach (range(1, 5) as $n) {
            msPage("Trang {$n}")->translations()->where('locale', 'vi')->firstOrFail()->update(['body' => $slider($many)]);
        }

        return [$menu, $many];
    });
    // another website names the same menu: nothing of it shows here
    msIn(2, fn () => msPage('Trang nhà khác')->translations()->where('locale', 'vi')->firstOrFail()->update(['body' => $slider($menu)]));

    $menus = array_column(msCall($this->editor, 'load', $menu->ulid)['menus'], 'blocks', 'key');
    expect($menus[$menu->ulid])->toBe([__('menus.place_page', ['name' => 'Trang chủ'])])
        ->and($menus[$many->ulid])->toHaveCount(4)
        ->and($menus[$many->ulid][3])->toBe(__('menus.place_more', ['count' => 2]))
        ->and(array_column(msCall($this->editor, 'selfCheck', $menu->ulid)['issues'], 'code'))->not->toContain('menu_unplaced')
        ->and(msCall($this->editor, 'deleteMenu', $menu->ulid))->toMatchArray(['ok' => false, 'reason' => 'menu_in_use']);
});

it('asks before a menu only a post shows is deleted, with words the screen has for it', function (): void {
    [$menu] = msIn(1, function (): array {
        Menu::query()->create(['handle' => 'menu-chinh', 'name' => 'Menu chính', 'locales' => null]); // the last menu is never deleted
        $menu = Menu::query()->create(['handle' => 'trong-bai', 'name' => 'Trong bài', 'locales' => null]);
        $post = msPage('Bài viết');
        $post->update(['type' => 'post']);
        $post->translations()->where('locale', 'vi')->firstOrFail()->update(['body' => ['blocks' => [['type' => 'hero_slider', 'props' => ['slides' => [['heading' => 'Một']], 'cat_from' => 'menu', 'cat_menu' => $menu->ulid]]]]]);

        return [$menu];
    });

    $refused = msCall($this->editor, 'deleteMenu', $menu->ulid);
    expect($refused)->toMatchArray(['ok' => false, 'reason' => 'menu_in_post', 'message' => __('menus.reason_menu_in_post')])
        ->and(msCall($this->editor, 'deleteMenu', $menu->ulid, true))->toMatchArray(['ok' => true]);
});

it('says «Chưa đăng» of a live page none of whose versions visitors can open, in the menu, its self-check and the add panel', function (): void {
    [$menu, $shut, $closed] = msIn(1, function (): array {
        SiteLocale::query()->updateOrCreate(['locale' => 'en'], ['is_default' => false, 'enabled' => true, 'is_public' => false]);
        $menu = app(SaveMenu::class)->handle(null, 'Menu chính');
        $shut = msPage('Trang chưa mở được');
        $shut->translations()->update(['status' => 'draft']);
        $closed = msPage('Trang chưa mở tiếng Anh');
        $closed->translations()->update(['status' => 'draft']);
        $closed->translations()->create(['locale' => 'en', 'title' => 'Closed', 'slug' => 'ms-closed', 'status' => 'published']);
        $open = msPage('Trang mở được');
        msLink($menu, 'entry', $shut->id, null, 'Mục chưa mở');
        msLink($menu, 'entry', $closed->id, null, 'Mục chưa mở tiếng Anh');
        msLink($menu, 'entry', $open->id, null, 'Mục mở');

        return [$menu, $shut, $closed];
    });

    $issues = collect(msCall($this->editor, 'selfCheck', $menu->ulid)['issues'])->where('code', 'source_unpublished');
    $found = collect(msCall($this->editor, 'search', 'trang', 'page', $menu->ulid)['results'])->pluck('published', 'title');
    expect($issues->pluck('source.ref')->all())->toEqualCanonicalizing([$shut->ulid, $closed->ulid])
        ->and($found->sortKeys()->all())->toBe(collect(['Trang chưa mở được' => false, 'Trang chưa mở tiếng Anh' => false, 'Trang mở được' => true])->sortKeys()->all())
        ->and($shut->status)->toBe('published')->and($closed->status)->toBe('published');
});

it('finds pages, categories and products ignoring accents, without paging, and says what is already in the menu', function (): void {
    [$menu, $page] = msIn(1, function (): array {
        $menu = app(SaveMenu::class)->handle(null, 'Menu chính');
        $page = msPage('Dịch vụ gia công');
        msPage('ồ Dịch vụ bảo trì ộ');
        msCategory('Dịch Vụ khác');
        msProduct('Máy phay');
        msLink($menu, 'entry', $page->id);
        for ($i = 0; $i < 25; $i++) {
            msPage('Dịch vụ '.$i);
        }

        return [$menu, $page];
    });
    msIn(2, fn () => msPage('Dịch vụ của site B'));

    $all = msCall($this->editor, 'search', 'dich vu', null, $menu->ulid)['results'];
    $titles = array_column($all, 'title');

    expect(array_count_values(array_column($all, 'kind')))->toBe(['page' => 20, 'category' => 1])
        ->and($titles)->toContain('Dịch Vụ khác')
        ->and($titles)->not->toContain('Dịch vụ của site B')
        ->and(msKeys($all))->not->toContain('id');

    $pages = msCall($this->editor, 'search', 'ồ DỊCH VỤ BẢO', 'page', $menu->ulid)['results'];
    expect($pages)->toHaveCount(1)
        ->and($pages[0])->toMatchArray(['title' => 'ồ Dịch vụ bảo trì ộ', 'kind' => 'page', 'published' => true, 'inMenu' => false]);

    $linked = msCall($this->editor, 'search', 'gia cong', 'page', $menu->ulid)['results'];
    expect($linked)->toHaveCount(1)
        ->and($linked[0])->toMatchArray(['key' => 'entry:'.$page->ulid, 'link' => ['type' => 'entry', 'ref' => $page->ulid], 'inMenu' => true]);

    $sql = msIn(1, fn () => DB::pretend(fn () => app(MenuSourceSearch::class)->search('x', 'page', null, 'vi')));
    expect(strtolower($sql[0]['query']))->toContain('limit 20')->not->toContain('offset');
});

it('saves a draft, copies, renames, assigns and restores through the screen', function (): void {
    $menu = msIn(1, fn () => app(SaveMenu::class)->handle(null, 'Menu chính'));

    $created = msCall($this->editor, 'createMenu', 'ồ Menu phụ ộ');
    expect($created['ok'])->toBeTrue()->and($created['menu'])->toBeString();

    $loaded = msCall($this->editor, 'load', $menu->ulid);
    $saved = msCall($this->editor, 'saveDraft', $menu->ulid, [
        'version' => $loaded['menu']['version'],
        'tree' => [['key' => 'new:1', 'parent' => null], ['key' => 'new:2', 'parent' => 'new:1']],
        'creates' => [
            ['key' => 'new:1', 'link' => ['type' => 'special', 'key' => 'home'], 'labels' => ['vi' => 'ồ Trang chủ ộ']],
            ['key' => 'new:2', 'link' => ['type' => 'url', 'url' => 'https://example.com'], 'labels' => ['vi' => 'Ngoài']],
        ],
    ]);
    expect($saved['ok'])->toBeTrue()->and(array_keys($saved['keys']))->toBe(['new:1', 'new:2']);

    $stale = msCall($this->editor, 'saveDraft', $menu->ulid, ['version' => $loaded['menu']['version'], 'tree' => []]);
    expect($stale)->toMatchArray(['ok' => false, 'reason' => 'draft_stale'])->and($stale['message'])->toBeString()->not->toBe('menus.reason_draft_stale');

    $copy = msCall($this->editor, 'copyItem', $menu->ulid, $saved['keys']['new:1'], $saved['version']);
    expect($copy['ok'])->toBeTrue();

    expect(msCall($this->editor, 'renameMenu', $menu->ulid, 'ồ Menu đầu trang ộ'))->toMatchArray(['ok' => true])
        ->and(msCall($this->editor, 'assign', 'primary', 'vi', $menu->ulid))->toMatchArray(['ok' => true])
        ->and(msCall($this->editor, 'follow', 'handheld', 'vi'))->toMatchArray(['ok' => true])
        ->and(msCall($this->editor, 'follow', 'footer', 'vi'))->toMatchArray(['ok' => false, 'reason' => 'same_invalid'])
        ->and(msCall($this->editor, 'setAutoAdd', $menu->ulid, true))->toMatchArray(['ok' => true])
        ->and(msCall($this->editor, 'deleteMenu', $menu->ulid))->toMatchArray(['ok' => false, 'reason' => 'menu_in_use']);

    $state = msCall($this->editor, 'load', $menu->ulid)['menu'];
    $removed = msCall($this->editor, 'saveDraft', $menu->ulid, [
        'version' => $state['version'],
        'tree' => array_values(array_map(fn (array $item): array => ['key' => $item['key'], 'parent' => $item['parent']],
            array_filter($state['items'], fn (array $item): bool => $item['key'] !== $copy['item'] && $item['parent'] !== $copy['item']))),
        'removes' => array_values(array_column(array_filter($state['items'], fn (array $item): bool => $item['key'] === $copy['item'] || $item['parent'] === $copy['item']), 'key')),
    ]);
    expect($removed['removed'])->toBe(2);

    $trash = msCall($this->editor, 'load', $menu->ulid)['menu']['trash'];
    expect($trash)->toHaveCount(1)->and($trash[0]['count'])->toBe(2)
        ->and(msCall($this->editor, 'restore', $menu->ulid, $trash[0]['key']))->toMatchArray(['ok' => true, 'restored' => 2]);

    msIn(1, fn () => expect(Menu::query()->where('ulid', $menu->ulid)->value('name'))->toBe('ồ Menu đầu trang ộ')
        ->and(MenuAssignment::query()->where('region_key', 'handheld')->value('same_as_region'))->toBe('primary'));
});

it('ignores a group code or a next number the browser sends', function (): void {
    $menu = msIn(1, fn () => app(SaveMenu::class)->handle(null, 'Menu chính'));
    $version = msCall($this->editor, 'load', $menu->ulid)['menu']['version'];

    $smuggled = ['code' => 'g9', 'meta' => ['code' => 'g9'], 'next_group' => 90];
    $saved = msCall($this->editor, 'saveDraft', $menu->ulid, [
        ...$smuggled, 'version' => $version, 'tree' => [['key' => 'new:1', 'parent' => null, ...$smuggled]],
        'creates' => [['key' => 'new:1', 'link' => ['type' => 'special', 'key' => 'home'], 'options' => $smuggled, ...$smuggled]],
    ]);
    expect($saved['ok'])->toBeTrue();

    $row = $saved['keys']['new:1'];
    $again = msCall($this->editor, 'saveDraft', $menu->ulid, [
        'version' => $saved['version'], 'tree' => [['key' => $row, 'parent' => null]],
        'updates' => [['key' => $row, 'options' => [...$smuggled, 'cta' => true], ...$smuggled]],
    ]);
    expect($again['ok'])->toBeTrue();

    msIn(1, fn () => expect(MenuItem::query()->where('ulid', $row)->firstOrFail()->meta)->toEqual(['code' => 'g1', 'cta' => true])
        ->and($menu->fresh()?->meta)->toBe(['next_group' => 2]));
});

it('refuses a rename or an auto-add switch made on a draft older than the menu, and opens the first menu again after a delete', function (): void {
    [$menu, $other] = msIn(1, fn (): array => [app(SaveMenu::class)->handle(null, 'ồ Menu chính ạ'), app(SaveMenu::class)->handle(null, 'ồ Menu phụ ạ')]);
    $held = msCall($this->editor, 'load', $menu->ulid)['menu']['version'];

    $renamed = msCall($this->editor, 'renameMenu', $menu->ulid, 'ồ Menu đầu trang ạ', $held);
    expect($renamed['ok'])->toBeTrue()->and($renamed['version'])->toBeString()->not->toBe($held);

    expect(msCall($this->editor, 'renameMenu', $menu->ulid, 'ồ Tên khác ạ', $held))->toMatchArray(['ok' => false, 'reason' => 'draft_stale'])
        ->and(msCall($this->editor, 'setAutoAdd', $menu->ulid, true, $held))->toMatchArray(['ok' => false, 'reason' => 'draft_stale'])
        ->and(msCall($this->editor, 'setAutoAdd', $menu->ulid, true, $renamed['version']))->toMatchArray(['ok' => true])
        ->and(msCall($this->editor, 'renameMenu', $other->ulid, 'ồ Menu cuối trang ạ'))->toMatchArray(['ok' => true])
        ->and(msCall($this->editor, 'renameMenu', $menu->ulid, 'ồ X ạ', ['v']))->toMatchArray(['ok' => false, 'reason' => 'input_invalid']);

    msIn(1, fn () => expect(Menu::query()->where('ulid', $menu->ulid)->value('name'))->toBe('ồ Menu đầu trang ạ'));

    expect(msCall($this->editor, 'deleteMenu', $menu->ulid))->toMatchArray(['ok' => true])
        ->and(msCall($this->editor, 'load', null)['menu']['key'])->toBe($other->ulid);
});

it('refuses bad arguments and never finds another site\'s menu', function (): void {
    $foreign = msIn(2, fn () => app(SaveMenu::class)->handle(null, 'Menu B'));
    msIn(1, fn () => app(SaveMenu::class)->handle(null, 'Menu chính'));

    foreach ([['load', 'not-a-ulid'], ['assign', 'sidebar', 'vi', $foreign->ulid], ['search', ['x']], ['search', 'x', 'tag'],
        ['setAutoAdd', $foreign->ulid, 'yes'], ['createMenu', ['name']]] as $call) {
        expect(msCall($this->editor, ...$call))->toMatchArray(['ok' => false, 'reason' => 'input_invalid']);
    }
    foreach ([['load', $foreign->ulid], ['copyMenu', $foreign->ulid], ['deleteMenu', $foreign->ulid], ['assign', 'primary', 'vi', $foreign->ulid]] as $call) {
        expect(msCall($this->editor, ...$call))->toMatchArray(['ok' => false, 'reason' => 'item_invalid']);
    }

    msIn(2, fn () => expect(Menu::query()->where('ulid', $foreign->ulid)->exists())->toBeTrue());
});

it('is closed to someone who may not manage menus, on the page and on every call', function (): void {
    $member = User::factory()->create();
    msIn(1, fn () => grantRole($member, 'plain-member', ['entries.view']));

    $this->actingAs($this->editor->fresh())->get('http://a.test/admin/menus')->assertOk()->assertSee(__('menus.title'));
    $this->actingAs($member->fresh())->get('http://a.test/admin/menus')->assertForbidden();

    msIn(1, function () use ($member): void {
        Livewire::actingAs($member->fresh())->test(MenusIndex::class)->assertForbidden();
    });
});

/** Site 1 gets the catalog module and a products section, so the phone menu's product tab can be offered. */
/** The editor also gets the site-settings permission, which saving a storefront setting needs. */
function msSettingsRole(User $user): void
{
    msIn(1, function () use ($user): void {
        Permission::findOrCreate('settings.manage', PermissionRegistry::GUARD);
        $user->assignRole(Role::findOrCreate('settings-manager', PermissionRegistry::GUARD)->syncPermissions(['settings.manage']));
    });
    app(TeamContext::class)->forget();
}

function msShop(): void
{
    msIn(1, function (): void {
        SiteModule::query()->updateOrCreate(['module_key' => 'catalog'], ['enabled' => true]);
        $root = msCategory('Sản phẩm');
        ContentSection::query()->updateOrCreate(['key' => 'products'], ['label' => 'Sản phẩm', 'entry_type' => 'post', 'taxonomy_id' => $root->id]);
    });
    // What a request reads once (modules, the products section) is read again by the next request, not by this test's next call.
    app()->forgetInstance(Entitlement::class);
    app()->forgetInstance(ProductIndexLink::class);
}

function msHeader(): ?array
{
    return msIn(1, fn (): ?array => SiteSetting::query()->where('group_name', 'storefront')->where('key', 'header')->first()?->value);
}

it('says whether the phone menu shows the products tab, and links to the product settings only for who may change them', function (): void {
    msShop();
    expect(msCall($this->editor, 'load')['productsTab'])->toBe(['note' => false, 'link' => false]);   // no header setting: no tab

    msIn(1, fn () => SiteSetting::query()->create(['group_name' => 'storefront', 'key' => 'header', 'value' => ['sticky' => false]]));
    expect(msCall($this->editor, 'load')['productsTab'])->toBe(['note' => true, 'link' => false]);    // on, but no settings permission

    msSettingsRole($this->editor);
    expect(msCall($this->editor, 'load')['productsTab'])->toBe(['note' => true, 'link' => true]);

    msIn(1, fn () => SiteSetting::query()->where('key', 'header')->firstOrFail()->update(['value' => ['drawer_products' => false]]));
    expect(msCall($this->editor, 'load')['productsTab'])->toBe(['note' => false, 'link' => false]);

    $page = $this->actingAs($this->editor->fresh())->get('http://a.test/admin/menus')->assertOk()->getContent();
    expect($page)->toContain('productsTab')->toContain(__('menus.ui_ptab_note'))->toContain(route('admin.settings.catalog'));
});

it('shows no products tab note for a site without the catalog or a products section', function (): void {
    msSettingsRole($this->editor);
    msIn(1, fn () => SiteSetting::query()->create(['group_name' => 'storefront', 'key' => 'header', 'value' => ['sticky' => false]]));

    expect(msCall($this->editor, 'load')['productsTab'])->toBe(['note' => false, 'link' => false]);
});

it('no longer saves the products tab switch from the menus screen', function (): void {
    msSettingsRole($this->editor);
    msShop();
    msIn(1, fn () => SiteSetting::query()->create(['group_name' => 'storefront', 'key' => 'header', 'value' => ['sticky' => false]]));

    expect(method_exists(MenusIndex::class, 'setProductsTab'))->toBeFalse();
    expect(msHeader())->toBe(['sticky' => false]);
});

it('words the empty choice of the phone menu area as using the main menu, and of the other areas as leaving empty', function (): void {
    $script = (string) file_get_contents(resource_path('js/admin-menus.js'));
    expect($script)->toContain("a.key === 'handheld' ? t.areaMainMenu : t.areaNone");

    $page = $this->actingAs($this->editor->fresh())->get('http://a.test/admin/menus')->assertOk()->getContent();
    expect($page)->toContain('areaMainMenu')->toContain('areaNone')
        ->and(__('menus.ui_areaMainMenu'))->not->toBe(__('menus.ui_areaNone'));
});

it('draws each area with the icon its theme declares, its depth in the hint and a mark when it shows no menu', function (): void {
    $page = $this->actingAs($this->editor->fresh())->get('http://a.test/admin/menus')->assertOk()->getContent();

    // one icon per declared icon name, picked by the row from the area's own declaration
    foreach (array_unique(array_column(MenuAreas::all(), 'icon')) as $icon) {
        expect($page)->toContain('x-if="a.icon === \''.$icon.'\'"');
    }
    expect($page)->toContain('x-show="a.empty"')
        ->toContain(e(__('menus.ui_area_empty')))
        ->toContain(e(__('menus.ui_dev_foot')))
        ->toContain('areaTip')->toContain('codeTip');

    $script = (string) file_get_contents(resource_path('js/admin-menus.js'));
    expect($script)->toContain('fill(t.areaTip, { help: a.help, n: a.depth })')
        ->toContain('fill(t.codeTip, { code: a.key })')
        ->toContain('empty: areaEmptyOf(all, a, cfg.main)');

    expect(__('menus.ui_areaTip', ['help' => 'H', 'n' => 3]))->toContain('H')->toContain('3')
        ->and(__('menus.ui_codeTip', ['code' => 'primary']))->toContain('primary')
        ->and(__('menus.ui_adv_show'))->toContain(':n');
});

it('marks a menu no area shows with a warning sign, and keeps its words readable on the chosen row', function (): void {
    // read in the view itself: the page draws a repeated icon once and points at it
    $view = (string) file_get_contents(app_path('Modules/Admin/resources/views/livewire/menus/index.blade.php'));
    expect($view)->toContain('x-show="m.use.length"><x-bs-admin::icon name="ri-checkbox-circle"')
        ->toContain('x-show="! m.use.length"><x-bs-admin::icon name="ri-error-warning"');

    $page = (string) $this->actingAs($this->editor->fresh())->get('http://a.test/admin/menus')->assertOk()->getContent();
    expect($page)->toContain('<span :class="m.on && ! m.use.length && \'text-text\'" x-text="m.use.length ?');
});

it('asks for the pages to add when the panel comes into view, and never blames a search nobody made', function (): void {
    $page = html_entity_decode((string) $this->actingAs($this->editor->fresh())->get('http://a.test/admin/menus')->assertOk()->getContent(), ENT_QUOTES);

    expect($page)->toContain('x-intersect.once="listed || find()"')
        ->toMatch('/x-show="listed && !srcRows\(\)\.length && !searching"[^>]*x-text="search\.trim\(\) \? /');
});

it('refuses the product tab switch to someone who may not manage menus', function (): void {
    msShop();
    $member = User::factory()->create();
    msIn(1, fn () => grantRole($member, 'plain-member', ['entries.view']));

    msIn(1, fn () => Livewire::actingAs($member->fresh())->test(MenusIndex::class)->assertForbidden());
    expect(msHeader())->toBeNull();
});

it('shows a live row whose parent is in the trash at the top level, so the menu can still be saved', function (): void {
    msIn(1, function (): void {
        $menu = app(SaveMenu::class)->handle(null, 'ồ Menu chính ộ');
        $parent = MenuItem::query()->create(['menu_id' => $menu->id, 'parent_id' => null, 'position' => 0, 'link_type' => 'dynamic', 'dynamic_key' => 'home', 'meta' => []]);
        $child = MenuItem::query()->create(['menu_id' => $menu->id, 'parent_id' => $parent->id, 'position' => 0, 'link_type' => 'url', 'url' => '/lien-he', 'meta' => []]);
        MenuItem::query()->whereKey($parent->id)->delete();   // older data: only the parent went to the trash

        $loaded = app(MenuScreen::class)->load($menu)['menu'];
        expect(array_map(fn (array $row): array => [$row['key'], $row['parent']], $loaded['items']))->toBe([[$child->ulid, null]]);

        $saved = app(ApplyMenuDraft::class)->handle(test()->editor, $menu, [
            'version' => $loaded['version'], 'tree' => [['key' => $child->ulid, 'parent' => null]], 'creates' => [], 'updates' => [], 'removes' => [],
        ]);
        expect($saved['version'])->toBeString()
            ->and(MenuItem::query()->whereKey($child->id)->value('parent_id'))->toBeNull();
    });
});

/** What the page's first paint carries (render()'s 'initial'), as $user in site 1. */
function msInitial(User $user): array
{
    $out = [];
    msIn(1, function () use ($user, &$out): void {
        $out = Livewire::actingAs($user->fresh())->test(MenusIndex::class)->viewData('initial');
    });

    return is_array($out) ? $out : [];
}

it('draws the screen with the menu it opens on, its labels as text only and no raw ids', function (): void {
    $menu = msIn(1, function (): Menu {
        $menu = msBigMenu(6);
        $first = MenuItem::query()->where('menu_id', $menu->id)->orderBy('id')->firstOrFail();
        $first->translations()->where('locale', 'vi')->update(['label' => '<b>ồ Giới thiệu ạ</b>']);

        return $menu;
    });

    $html = $this->actingAs($this->editor->fresh())->get('http://a.test/admin/menus')->assertOk()
        ->assertSee(__('menus.ui_intro'))->assertSee(__('menus.ui_add'))->assertSee(__('menus.ui_preview'))
        ->assertSee($menu->ulid)
        ->assertDontSee('<b>ồ Giới thiệu ạ</b>', false)
        // The screen's part downloads on this screen only: the root waits for it, the loading card shows meanwhile and a
        // lost download has its own "Thử lại" message that works before any Alpine runs.
        ->assertSee('x-ignore wire:ignore.self data-bs-lazy="bsMenus"', false)
        ->assertSee('data-bs-lazy-wait', false)
        ->assertSee('data-bs-lazy-retry', false)
        ->getContent();
    expect((string) file_get_contents(resource_path('js/app.js')))->not->toContain('admin-menus.js')
        ->and((string) file_get_contents(resource_path('js/admin-lazy.js')))->toContain("bsMenus: () => import('./admin-menus.js')");
    // The label reaches the page only inside the screen's data, with its markup escaped.
    expect($html)->toContain('u003Cb')
        ->and($html)->not->toContain('x-html');
    // A field and the «no label» filter name the language as every other screen does ("Việt"), not by its code.
    expect($html)->toContain('\u0022shorts\u0022:{\u0022vi\u0022:', 'x-text="locShort(loc)"')
        ->and($html)->not->toContain('loc.toUpperCase()');

    $initial = msInitial($this->editor);
    expect($initial['ok'])->toBeTrue()
        ->and($initial['menu']['key'])->toBe($menu->ulid)
        ->and(count($initial['menu']['items']))->toBe(5)
        ->and(msKeys($initial))->not->toContain('id')->not->toContain('menu_id')->not->toContain('parent_id');
});

it('opens on the menu the first area shows, else the oldest menu, else on no menu', function (): void {
    expect(msInitial($this->editor)['menu'])->toBeNull()
        ->and(msInitial($this->editor)['menus'])->toBe([]);

    [$old, $shown] = msIn(1, function (): array {
        $old = app(SaveMenu::class)->handle(null, 'ồ Menu cũ ạ');
        $shown = app(SaveMenu::class)->handle(null, 'ồ Menu đầu trang ạ');

        return [$old, $shown];
    });
    expect(msInitial($this->editor)['menu']['key'])->toBe($old->ulid);

    msIn(1, fn () => MenuAssignment::query()->create(['region_key' => 'footer', 'locale' => 'vi', 'menu_id' => $old->id]));
    msIn(1, fn () => MenuAssignment::query()->create(['region_key' => 'primary', 'locale' => 'vi', 'menu_id' => $shown->id]));
    expect(msInitial($this->editor)['menu']['key'])->toBe($shown->ulid);

    $this->actingAs($this->editor->fresh())->get('http://a.test/admin/menus')->assertOk()
        ->assertSee(__('menus.ui_no_menu_title'))->assertSee('ồ Menu đầu trang ạ');
});

it('carries each source\'s own short text per language as plain text within the description ceiling', function (): void {
    [$menu, $page, $category, $product] = msIn(1, function (): array {
        $menu = app(SaveMenu::class)->handle(null, 'Menu chính');
        $page = msPage('Năng lực');
        $page->translations()->where('locale', 'vi')->update(['excerpt' => "<p>Dây chuyền <b>CNC</b>\n 5 trục &amp; hơn</p>", 'seo_description' => 'Mô tả Google']);
        $category = msCategory('Gia công');
        $category->translations()->where('locale', 'vi')->update(['description' => str_repeat('ạ', 600)]);
        $product = msProduct('Máy phay');
        $product->translations()->where('locale', 'vi')->update(['seo_description' => 'Máy phay đứng']);
        foreach ([['entry', $page->id], ['taxonomy', $category->id], ['product', $product->id]] as [$type, $id]) {
            msLink($menu, $type, $id);
        }
        msLink($menu, 'entry', msPage('Không mô tả')->id);

        return [$menu, $page, $category, $product];
    });

    $sources = collect(msCall($this->editor, 'load', $menu->ulid)['menu']['items'])->pluck('source')->keyBy('ref');

    expect($sources[$page->ulid]['summary'])->toBe(['vi' => 'Dây chuyền CNC 5 trục & hơn'])
        ->and($sources[$category->ulid]['summary']['vi'])->toBe(str_repeat('ạ', MenuItemOptions::DESCRIPTION_MAX))
        ->and($sources[$product->ulid]['summary'])->toBe(['vi' => 'Máy phay đứng'])
        ->and($sources->firstWhere('title', 'Không mô tả')['summary'])->toBe([]);

    $found = msCall($this->editor, 'search', 'nang luc', 'page', $menu->ulid)['results'];
    expect($found[0]['summary'])->toBe('Dây chuyền CNC 5 trục & hơn')
        ->and(msCall($this->editor, 'search', 'may phay', 'product', $menu->ulid)['results'][0]['summary'])->toBe('Máy phay đứng');
});

it('says a page moved after its item was added, so the link followed by itself', function (): void {
    [$menu, $moved, $before, $category, $draft, $binned] = msIn(1, function (): array {
        $menu = app(SaveMenu::class)->handle(null, 'Menu chính');
        $moved = msPage('Đã dời');
        $before = msPage('Dời trước');
        $category = msCategory('Chuyên mục');
        $draft = msPage('Ảnh nháp dời ở', 'draft');
        $binned = msPage('Ống trong thùng rác ở');
        Redirect::query()->create(['locale' => 'vi', 'from_path' => '/cu-truoc', 'to_path' => '/moi-truoc', 'entry_id' => $before->id, 'created_at' => now()->subDays(2), 'updated_at' => now()->subDays(2)]);
        foreach ([['entry', $moved->id], ['entry', $before->id], ['taxonomy', $category->id], ['entry', $draft->id], ['entry', $binned->id]] as [$type, $id]) {
            msLink($menu, $type, $id)->forceFill(['created_at' => now()->subDay()])->save();
        }
        Redirect::query()->create(['locale' => 'vi', 'from_path' => '/cu', 'to_path' => '/moi', 'entry_id' => $moved->id]);
        // moved too, but not live: the row draws no chip, so the count must not take them
        Redirect::query()->create(['locale' => 'vi', 'from_path' => '/nhap-cu', 'to_path' => '/nhap-moi', 'entry_id' => $draft->id]);
        Redirect::query()->create(['locale' => 'vi', 'from_path' => '/rac-cu', 'to_path' => '/rac-moi', 'entry_id' => $binned->id]);
        $binned->delete();

        return [$menu, $moved, $before, $category, $draft, $binned];
    });
    msIn(2, fn () => Redirect::query()->create(['locale' => 'vi', 'from_path' => '/b', 'to_path' => '/c', 'entry_id' => $before->id]));

    $sources = collect(msCall($this->editor, 'load', $menu->ulid)['menu']['items'])->pluck('source')->keyBy('ref');

    expect($sources[$moved->ulid]['moved'])->toBeTrue()
        ->and($sources[$before->ulid]['moved'])->toBeFalse()
        ->and($sources[$category->ulid]['moved'])->toBeFalse()
        ->and($sources[$draft->ulid]['moved'])->toBeFalse()
        ->and($sources[$binned->ulid]['moved'])->toBeFalse();
});

it('gives the screen the icons, the source edit screens and the site address it draws with', function (): void {
    $data = msIn(1, function (): array {
        $page = Livewire::actingAs($this->editor->fresh())->test(MenusIndex::class);

        return array_combine($keys = ['icons', 'kinds', 'edit', 'siteUrl', 'main', 'siteName'], array_map(fn (string $key): mixed => $page->viewData($key), $keys));
    });

    $names = array_merge(...array_values(MenusIndex::ICON_GROUPS));
    expect(array_keys(StorefrontIcons::GLYPHS))->toContain(...$names)
        ->and(array_column($data['icons'], 'group'))->toBe(array_map(fn (string $g): string => __('menus.icon_group_'.$g), array_keys(MenusIndex::ICON_GROUPS)))
        ->and(array_column($data['icons'][0]['icons'], 'name'))->toBe(MenusIndex::ICON_GROUPS['common'])
        ->and($data['icons'][0]['icons'][0])->toBe(['name' => 'home', 'label' => __('menus.icon_home'), 'words' => __('menus.icon_kw_home'), 'kw' => MenuIconGuess::keywordTexts('home')])
        ->and($data['icons'][0]['icons'][0]['kw'])->toContain('trang chủ nhà home')
        ->and($data['kinds'])->toBe(MenuIconGuess::KIND)
        ->and($data['edit']['entry'])->toEndWith('/admin/content/__REF__/edit')
        ->and($data['edit']['product'])->toEndWith('/admin/catalog/__REF__/edit')
        ->and($data['siteUrl'])->toBe('/')
        ->and($data['main'])->toBe('vi')
        ->and($data['siteName'])->not->toBe('');
});

it('puts one sprite symbol in the screen for every icon the picker offers', function (): void {
    $html = msIn(1, fn (): string => Livewire::actingAs($this->editor->fresh())->test(MenusIndex::class)->html());

    $names = array_unique(array_merge(...array_values(MenusIndex::ICON_GROUPS)));
    preg_match_all('#<symbol id="mn-ic-([a-z0-9-]+)"#', $html, $symbols);

    expect($symbols[1])->toHaveCount(count($names))
        ->and(array_diff($names, $symbols[1]))->toBe([]);
});

it('wires every call the screen script makes to a public method of the component', function (): void {
    $script = (string) file_get_contents(resource_path('js/admin-menus.js'));
    preg_match_all('/\$wire\.([a-zA-Z]+)\(/', $script, $found);
    $calls = array_values(array_unique($found[1]));

    expect($calls)->toContain('load', 'saveDraft', 'assign', 'follow', 'createMenu', 'renameMenu', 'copyMenu', 'copyItem', 'deleteMenu', 'restore', 'setAutoAdd', 'search', 'selfCheck');
    foreach ($calls as $method) {
        expect((new ReflectionMethod(MenusIndex::class, $method))->isPublic())->toBeTrue();
    }
});

it('saves "no icon" for an item through the screen and gives it back as it was chosen', function (): void {
    $menu = msIn(1, fn () => app(SaveMenu::class)->handle(null, 'Menu chính'));
    $loaded = msCall($this->editor, 'load', $menu->ulid);
    $saved = msCall($this->editor, 'saveDraft', $menu->ulid, [
        'version' => $loaded['menu']['version'],
        'tree' => [['key' => 'new:1', 'parent' => null]],
        'creates' => [['key' => 'new:1', 'link' => ['type' => 'special', 'key' => 'home'], 'labels' => ['vi' => 'Trang chủ'], 'options' => ['icon' => 'none']]],
    ]);
    expect($saved['ok'])->toBeTrue();

    $key = $saved['keys']['new:1'];
    $row = fn (array $screen): array => collect($screen['menu']['items'])->firstWhere('key', $key);
    $reloaded = msCall($this->editor, 'load', $menu->ulid);
    expect($row($reloaded)['options']['icon'])->toBe('none');

    $unset = msCall($this->editor, 'saveDraft', $menu->ulid, ['version' => $reloaded['menu']['version'], 'tree' => [['key' => $key, 'parent' => null]], 'updates' => [['key' => $key, 'options' => ['icon' => null]]]]);
    expect($unset['ok'])->toBeTrue()
        ->and($row(msCall($this->editor, 'load', $menu->ulid))['options']['icon'])->toBeNull();

    $bad = msCall($this->editor, 'saveDraft', $menu->ulid, ['version' => $unset['version'], 'tree' => [['key' => $key, 'parent' => null]], 'updates' => [['key' => $key, 'options' => ['icon' => 'bogus']]]]);
    expect($bad)->toMatchArray(['ok' => false, 'reason' => 'option_invalid']);
});

/** Opens a support session for $user on site 1 and hands its session to every Livewire test request (they skip StartSession). */
function msSupport(User $user): void
{
    $session = app('session')->driver();
    request()->setLaravelSession($session);
    auth()->login($user);
    app(SupportSession::class)->start($user, $user, 1, 'Kiểm tra', now()->addMinutes(30));
    app()->rebinding('request', function ($app, Request $request) use ($session): void {
        if (! $request->hasSession()) {
            $request->setLaravelSession($session);
        }
    });
}

it('only lets support staff look: every change is refused during a support session, and the screen says so', function (): void {
    [$menu, $item, $trashed] = msIn(1, function (): array {
        $menu = app(SaveMenu::class)->handle(null, 'Menu chính');
        $item = msLink($menu, 'entry', msPage('Giới thiệu')->id, null, 'Giới thiệu');
        $trashed = msLink($menu, 'entry', msPage('Tin cũ')->id, null, 'Tin cũ');
        $trashed->delete();
        MenuAssignment::query()->updateOrCreate(['region_key' => 'primary', 'locale' => 'vi'], ['menu_id' => $menu->id, 'same_as_region' => null]);

        return [$menu, $item, $trashed];
    });
    $editor = $this->editor->fresh();
    $version = msCall($editor, 'load', $menu->ulid)['menu']['version'];
    msSupport($editor);
    $refused = ['ok' => false, 'reason' => 'support_session', 'message' => __('menus.reason_support_session')];

    foreach ([
        ['createMenu', 'Menu mới'],
        ['saveDraft', $menu->ulid, ['version' => $version, 'tree' => []]],
        ['renameMenu', $menu->ulid, 'Tên khác', $version],
        ['copyMenu', $menu->ulid],
        ['copyItem', $menu->ulid, $item->ulid, $version],
        ['deleteMenu', $menu->ulid, true],
        ['restore', $menu->ulid, $trashed->ulid],
        ['setAutoAdd', $menu->ulid, true, $version],
        ['assign', 'footer', 'vi', $menu->ulid],
        ['follow', 'handheld', 'vi'],
        ['clearArea', 'primary', 'vi'],
    ] as $call) {
        expect(msCall($editor, ...$call))->toBe($refused);
    }
    // looking still works
    expect(msCall($editor, 'load', $menu->ulid)['ok'])->toBeTrue()
        ->and(msCall($editor, 'search', 'gioi', 'page', $menu->ulid)['ok'])->toBeTrue()
        ->and(msCall($editor, 'selfCheck', $menu->ulid)['ok'])->toBeTrue()
        ->and(msCall($editor, 'load', $menu->ulid)['menu']['version'])->toBe($version);

    msIn(1, fn () => expect(Menu::query()->count())->toBe(1)
        ->and(Menu::query()->value('name'))->toBe('Menu chính')
        ->and(Menu::query()->value('meta')['auto_add_pages'] ?? false)->toBeFalse()
        ->and(MenuItem::query()->where('menu_id', $menu->id)->count())->toBe(1)
        ->and(MenuAssignment::query()->where('region_key', 'primary')->value('menu_id'))->toBe($menu->id)
        ->and(MenuAssignment::query()->whereIn('region_key', ['footer', 'handheld'])->exists())->toBeFalse());

    msIn(1, fn () => Livewire::actingAs($editor)->test(MenusIndex::class)
        ->assertSee(__('menus.ui_support_banner'))
        ->assertViewHas('support', true));
});

it('changes menus as before when no support session is open, and the screen shows no support note', function (): void {
    expect(msCall($this->editor, 'createMenu', 'Menu mới')['ok'])->toBeTrue();

    msIn(1, fn () => Livewire::actingAs($this->editor->fresh())->test(MenusIndex::class)
        ->assertDontSee(__('menus.ui_support_banner'))
        ->assertViewHas('support', false));
});

it('keeps the words on the language list button at every width, as the board draws it', function (): void {
    $html = (string) $this->actingAs($this->editor->fresh())->get('http://a.test/admin/menus')->assertOk()->getContent();

    $tip = e(__('menus.ui_langs_tip'));
    expect(preg_match('/aria-label="'.preg_quote($tip, '/').'"[^>]*>(.*?)<\/button>/s', $html, $button))->toBe(1)
        // The words wrap inside the button when it is narrow; no width hides them.
        ->and(preg_match('/<span class="([^"]*)">'.preg_quote(e(__('menus.ui_langs')), '/').'<\/span>/', $button[1], $words))->toBe(1)
        ->and($words[1])->not->toContain('hidden');
});

it('refuses to delete the only menu in plain words', function (): void {
    app()->setLocale('vi');
    $menu = msIn(1, fn () => app(SaveMenu::class)->handle(null, 'Menu chính'));

    expect(msCall($this->editor, 'deleteMenu', $menu->ulid, true))->toBe(['ok' => false, 'reason' => 'menu_last', 'message' => 'Website cần ít nhất một trình đơn.']);
    msIn(1, fn () => expect(Menu::query()->count())->toBe(1));
});

it('tells how many levels a menu takes in a place, leaving out large panels where the place opens them', function (): void {
    [$menu, $foreign] = [msIn(1, function (): Menu {
        $menu = app(SaveMenu::class)->handle(null, 'Menu chính');
        $top = msLink($menu, 'entry', msPage('Một')->id, null, 'Một');
        $top->forceFill(['meta' => ['mega' => ['type' => 'columns', 'columns' => 3]]])->save();
        $child = msLink($menu, 'entry', msPage('Hai')->id, $top, 'Hai');
        msLink($menu, 'entry', msPage('Ba')->id, $child, 'Ba');

        return $menu;
    }), msIn(2, fn () => app(SaveMenu::class)->handle(null, 'Menu B'))];
    $areas = array_keys(MenuAreas::all());
    $panels = array_values(array_filter($areas, MenuAreas::mega(...)))[0];
    $plain = array_values(array_filter($areas, fn (string $a): bool => ! MenuAreas::mega($a)))[0];

    expect(msCall($this->editor, 'areaFit', $plain, $menu->ulid))->toBe(['ok' => true, 'deep' => 3])
        ->and(msCall($this->editor, 'areaFit', $panels, $menu->ulid))->toBe(['ok' => true, 'deep' => 1])
        ->and(msCall($this->editor, 'areaFit', 'sidebar', $menu->ulid))->toMatchArray(['ok' => false, 'reason' => 'input_invalid'])
        ->and(msCall($this->editor, 'areaFit', $plain, $foreign->ulid))->toMatchArray(['ok' => false, 'reason' => 'item_invalid']);
});

it('draws the expired badge, hidden parent, deep place and last menu states with the words of the design', function (): void {
    msIn(1, fn () => app(SaveMenu::class)->handle(null, 'Menu chính'));

    $this->actingAs($this->editor->fresh())->get('http://a.test/admin/menus')->assertOk()
        ->assertSee(['Nhãn hết hạn', 'Ẩn theo mục cha'])
        ->assertSee('Nhãn đã hết hạn nên khách không còn thấy — bấm sửa mục để gỡ hoặc đặt hạn mới')
        ->assertSee('Mục cha đang ẩn nên mục này cũng không hiển thị')
        ->assertSeeHtml(['badgeExpired(r.it)', 'r.underHidden', 'setArea(a, l', 'm.delWhy']);
    msIn(1, fn () => Livewire::actingAs($this->editor->fresh())->test(MenusIndex::class)->assertViewHas('zone', 'Asia/Ho_Chi_Minh'));
});

it('does not call the footer empty where it lists the main menu’s links', function (?array $footer, bool $empty): void {
    $menu = msIn(1, fn () => app(SaveMenu::class)->handle(null, 'Menu chính'));
    msCall($this->editor, 'assign', 'primary', 'vi', $menu->ulid);
    if ($footer !== null) {
        msIn(1, fn () => SiteSetting::query()->create(['group_name' => 'storefront', 'key' => 'footer', 'value' => $footer]));
    }

    $areas = collect(msCall($this->editor, 'selfCheck', $menu->ulid)['issues'])->where('code', 'area_empty')->pluck('area')->all();

    expect(in_array('footer', $areas, true))->toBe($empty);
})->with([
    'the classic footer' => [null, false],
    'a rich footer that falls back' => [['columns_fallback' => 'primary'], false],
    'a rich footer that does not' => [['about' => 'Cũ'], true],
    'the classic footer of a website that only saved its places' => [['factories' => [['key' => 'kho', 'title' => 'Kho']], 'places_only' => true], false],
]);
