<?php

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Cms\Actions\Menus\ApplyMenuDraft;
use App\Modules\Cms\Actions\Menus\AssignMenu;
use App\Modules\Cms\Actions\Menus\DeleteMenu;
use App\Modules\Cms\Actions\Menus\DeleteMenuItem;
use App\Modules\Cms\Actions\Menus\DuplicateMenu;
use App\Modules\Cms\Actions\Menus\DuplicateMenuItem;
use App\Modules\Cms\Actions\Menus\MoveMenuItem;
use App\Modules\Cms\Actions\Menus\RestoreMenuItem;
use App\Modules\Cms\Actions\Menus\SaveMenu;
use App\Modules\Cms\Actions\Menus\SaveMenuItem;
use App\Modules\Cms\Actions\Menus\SetMenuAutoAdd;
use App\Modules\Cms\Data\MenuItemData;
use App\Modules\Cms\Exceptions\MenuChangeRejectedException;
use App\Modules\Cms\Models\ContentBlock;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Menu;
use App\Modules\Cms\Models\MenuAssignment;
use App\Modules\Cms\Models\MenuItem;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Navigation\MenuGroupCodes;
use App\Modules\Cms\Navigation\MenuResolver;
use App\Modules\Cms\Navigation\MenuVersion;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Models\SiteSetting;
use Illuminate\Support\Facades\DB;

/*
 * The menu write path behind the Menus screen (design.md §13, model-B): menus, items with their
 * target and per-language labels, moving items in the tree, and binding a menu to a
 * (region × language). The data rules hold whoever calls: a target must exist on this site, an
 * external link must be safe, the tree stays within five levels and never loops, deleting an item
 * takes its branch with it, and a menu still shown somewhere is not deleted by accident.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy(); // sites 1 (a.test) / 2 (b.test), Vietnamese default
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity');
    $this->editor = menuEditor(1);
});

/** Someone who may manage site 1's menus (made outside the site's context). */
function menuManager(): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'menu-manager', ['menus.manage']));
    app(TeamContext::class)->forget();

    return $user->fresh() ?? $user;
}

/** Run inside site 1. */
function inSiteOne(Closure $callback): mixed
{
    return app(Tenancy::class)->enter(1, $callback);
}

/** Why a menu change was refused, or null when it went through. */
function menuRefusal(Closure $change): ?string
{
    try {
        $change();
    } catch (MenuChangeRejectedException $e) {
        return $e->reason;
    }

    return null;
}

function newMenu(string $name = 'Menu chính'): Menu
{
    return app(SaveMenu::class)->handle(null, $name);
}

function addItem(Menu $menu, MenuItemData $data): MenuItem
{
    return app(SaveMenuItem::class)->handle(test()->editor, $menu, null, $data);
}

function homeLink(string $label = 'Trang chủ', ?MenuItem $parent = null): MenuItemData
{
    return new MenuItemData(linkType: 'dynamic', dynamicKey: 'home', labels: ['vi' => $label], parent: $parent);
}

it('creates a menu with a stable handle and renames it without changing that handle', function (): void {
    inSiteOne(function (): void {
        $first = newMenu('Menu chính');
        $second = newMenu('Menu chính');

        expect($first->handle)->toBe('menu-chinh')
            ->and($second->handle)->toBe('menu-chinh-2');

        $renamed = app(SaveMenu::class)->handle($first, 'Menu đầu trang');
        expect($renamed->name)->toBe('Menu đầu trang')->and($renamed->handle)->toBe('menu-chinh');

        expect(menuRefusal(fn () => newMenu('   ')))->toBe('name_invalid')
            ->and(menuRefusal(fn () => newMenu(str_repeat('a', 121))))->toBe('name_invalid')
            ->and(menuRefusal(fn () => app(SaveMenu::class)->handle(null, 'Menu tiếng Anh', ['en'])))->toBe('locale_invalid');
    });
});

it('adds every kind of link, each pointing at something that exists on this site', function (): void {
    inSiteOne(function (): void {
        $menu = newMenu();
        $page = Entry::query()->create(['type' => 'page', 'status' => 'published', 'published_at' => now()]);
        $news = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);

        addItem($menu, homeLink());
        addItem($menu, new MenuItemData(linkType: 'entry', targetId: $page->id, labels: ['vi' => 'Giới thiệu']));
        addItem($menu, new MenuItemData(linkType: 'taxonomy', targetId: $news->id, labels: []));
        addItem($menu, new MenuItemData(linkType: 'url', url: 'https://zalo.me/0900000000', labels: ['vi' => 'Zalo'], newTab: true));

        $items = $menu->items()->orderBy('position')->get();
        expect($items->pluck('link_type')->all())->toBe(['dynamic', 'entry', 'taxonomy', 'url'])
            ->and($items->pluck('position')->all())->toBe([0, 1, 2, 3])
            ->and($items[1]->routable_type)->toBe('entry')
            ->and($items[3]->meta['target'] ?? null)->toBe('_blank');
    });
});

it('refuses a link that goes nowhere or somewhere unsafe', function (MenuItemData $data, string $reason): void {
    $foreignCategory = app(Tenancy::class)->enter(2, fn () => Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0])->id);

    inSiteOne(function () use ($data, $reason, $foreignCategory): void {
        $menu = newMenu();
        if ($data->targetId === -1) {
            $data = new MenuItemData(linkType: 'taxonomy', targetId: $foreignCategory);
        }

        expect(menuRefusal(fn () => addItem($menu, $data)))->toBe($reason)
            ->and($menu->items()->count())->toBe(0);
    });
})->with([
    'script link' => [new MenuItemData(linkType: 'url', url: 'javascript:alert(1)'), 'url_invalid'],
    'data link' => [new MenuItemData(linkType: 'url', url: 'data:text/html,hi'), 'url_invalid'],
    'empty link' => [new MenuItemData(linkType: 'url', url: '  '), 'url_invalid'],
    'unknown computed link' => [new MenuItemData(linkType: 'dynamic', dynamicKey: 'wishlist'), 'target_invalid'],
    'unknown kind' => [new MenuItemData(linkType: 'banner', targetId: 1), 'target_invalid'],
    'missing page' => [new MenuItemData(linkType: 'entry', targetId: 999999), 'target_invalid'],
    'missing product' => [new MenuItemData(linkType: 'product', targetId: 999999), 'target_invalid'],
    "another site's category" => [new MenuItemData(linkType: 'taxonomy', targetId: -1), 'target_invalid'],
]);

it('keeps a label per editing language; an empty label falls back to the target name', function (): void {
    inSiteOne(function (): void {
        SiteLocale::query()->create(['locale' => 'en', 'is_default' => false, 'enabled' => true, 'is_public' => true]);
        $menu = newMenu();
        $item = addItem($menu, new MenuItemData(linkType: 'dynamic', dynamicKey: 'home', labels: ['vi' => 'Trang chủ', 'en' => 'Home']));

        expect($item->translations()->orderBy('locale')->pluck('label', 'locale')->all())->toBe(['en' => 'Home', 'vi' => 'Trang chủ']);

        app(SaveMenuItem::class)->handle(test()->editor, $menu, $item, new MenuItemData(linkType: 'dynamic', dynamicKey: 'home', labels: ['vi' => 'Trang nhà', 'en' => '']));
        expect($item->translations()->pluck('label', 'locale')->all())->toBe(['vi' => 'Trang nhà']);

        expect(menuRefusal(fn () => addItem($menu, homeLink(str_repeat('x', 256)))))->toBe('label_invalid')
            ->and(menuRefusal(fn () => addItem($menu, new MenuItemData(linkType: 'dynamic', dynamicKey: 'home', labels: ['ja' => 'ホーム']))))->toBe('locale_invalid');
    });
});

it('turns opening in a new tab on and off', function (): void {
    inSiteOne(function (): void {
        $menu = newMenu();
        $item = addItem($menu, new MenuItemData(linkType: 'url', url: '/lien-he', newTab: true));
        app(SaveMenuItem::class)->handle(test()->editor, $menu, $item, new MenuItemData(linkType: 'url', url: '/lien-he', newTab: false));

        expect($item->refresh()->meta)->not->toHaveKey('target');
    });
});

it('moves an item within and across branches and renumbers the siblings', function (): void {
    inSiteOne(function (): void {
        $menu = newMenu();
        $a = addItem($menu, homeLink('A'));
        $b = addItem($menu, homeLink('B'));
        $c = addItem($menu, homeLink('C'));

        app(MoveMenuItem::class)->handle(test()->editor, $c, null, 0);
        expect($menu->items()->whereNull('parent_id')->orderBy('position')->get()->map(fn (MenuItem $i) => $i->translationFor('vi')?->label)->all())
            ->toBe(['C', 'A', 'B']);

        app(MoveMenuItem::class)->handle(test()->editor, $b, $a, 0);
        expect($b->refresh()->parent_id)->toBe($a->id)->and($b->position)->toBe(0)
            ->and($menu->items()->whereNull('parent_id')->orderBy('position')->pluck('position')->all())->toBe([0, 1]);
    });
});

it('never lets the tree loop or grow past five levels', function (): void {
    inSiteOne(function (): void {
        $menu = newMenu();
        $level = [addItem($menu, homeLink('1'))];
        for ($depth = 2; $depth <= 5; $depth++) {
            $level[] = addItem($menu, homeLink((string) $depth, end($level)));
        }
        $other = newMenu('Menu chân trang');
        $foreignParent = addItem($other, homeLink('X'));

        expect(menuRefusal(fn () => addItem($menu, homeLink('6', $level[4]))))->toBe('depth_exceeded')
            ->and(menuRefusal(fn () => app(MoveMenuItem::class)->handle(test()->editor, $level[0], $level[2], 0)))->toBe('parent_invalid')
            ->and(menuRefusal(fn () => app(MoveMenuItem::class)->handle(test()->editor, $level[1], $level[1], 0)))->toBe('parent_invalid')
            ->and(menuRefusal(fn () => app(MoveMenuItem::class)->handle(test()->editor, $level[1], $foreignParent, 0)))->toBe('parent_invalid')
            ->and(menuRefusal(fn () => addItem($menu, homeLink('Y', $foreignParent))))->toBe('parent_invalid');

        // The branch under level 2 is four levels tall: it fits under a top-level item (levels 2–5)
        // but not under a second-level one (levels 3–6).
        $root = addItem($menu, homeLink('R'));
        $rootChild = addItem($menu, homeLink('R1', $root));
        expect(menuRefusal(fn () => app(MoveMenuItem::class)->handle(test()->editor, $level[1], $root, 1)))->toBeNull()
            ->and(menuRefusal(fn () => app(MoveMenuItem::class)->handle(test()->editor, $level[1], $rootChild, 0)))->toBe('depth_exceeded');
    });
});

it('deletes an item together with its whole branch', function (): void {
    inSiteOne(function (): void {
        $menu = newMenu();
        $parent = addItem($menu, homeLink('Cha'));
        $child = addItem($menu, homeLink('Con', $parent));
        addItem($menu, homeLink('Cháu', $child));
        $sibling = addItem($menu, homeLink('Bên cạnh'));

        expect(app(DeleteMenuItem::class)->handle(test()->editor, $parent))->toBe(3)
            ->and($menu->items()->pluck('id')->all())->toBe([$sibling->id])
            ->and($sibling->refresh()->position)->toBe(0);
    });
});

it('binds a menu to a region per language, and the website shows it', function (): void {
    $actor = menuManager();

    inSiteOne(function () use ($actor): void {
        $menu = newMenu();
        addItem($menu, homeLink());
        $footer = newMenu('Menu chân trang');

        app(AssignMenu::class)->handle($actor, 'primary', 'vi', $menu);
        expect(app(MenuResolver::class)->resolve('primary', 'vi', 'vi', '/')[0]['label'])->toBe('Trang chủ');

        app(AssignMenu::class)->handle($actor, 'primary', 'vi', $footer);
        expect(MenuAssignment::query()->where('region_key', 'primary')->pluck('menu_id')->all())->toBe([$footer->id]);

        app(AssignMenu::class)->handle($actor, 'primary', 'vi', null);
        expect(MenuAssignment::query()->count())->toBe(0);

        expect(menuRefusal(fn () => app(AssignMenu::class)->handle($actor, 'Primary Menu!', 'vi', $menu)))->toBe('region_invalid')
            ->and(menuRefusal(fn () => app(AssignMenu::class)->handle($actor, 'primary', 'en', $menu)))->toBe('locale_invalid');
    });
});

it('keeps a menu a block of the website shows unless the deletion is confirmed', function (Closure $place, ?string $refusal): void {
    menuManager();

    inSiteOne(function () use ($place, $refusal): void {
        $menu = newMenu();
        newMenu('Menu khác');
        $place(['blocks' => [['type' => 'hero_slider', 'props' => ['slides' => [['heading' => 'Một']], 'cat_from' => 'menu', 'cat_menu' => strtolower($menu->ulid)]]]]);

        $refusal !== null
            ? expect(menuRefusal(fn () => app(DeleteMenu::class)->handle(test()->editor, $menu)))->toBe($refusal)
            : app(DeleteMenu::class)->handle(test()->editor, $menu);
        expect(Menu::query()->whereKey($menu->id)->exists())->toBe($refusal !== null);
        app(DeleteMenu::class)->handle(test()->editor, $menu, evenIfAssigned: true);
    });
})->with([
    'a page' => [fn (array $body) => menuBlockEntry('page', $body), 'menu_in_use'],
    'a post' => [fn (array $body) => menuBlockEntry('post', $body), 'menu_in_post'],
    'a post in the Trash' => [fn (array $body) => menuBlockEntry('post', $body)->delete(), null],
    'a page in the Trash' => [fn (array $body) => menuBlockEntry('page', $body)->delete(), null],
    'a hidden block' => [fn (array $body) => menuBlockEntry('page', ['blocks' => [['disabled' => true] + $body['blocks'][0]]]), null],
    'a slider that lists the categories' => [fn (array $body) => menuBlockEntry('page', ['blocks' => [array_replace_recursive($body['blocks'][0], ['props' => ['cat_from' => 'cats']])]]), null],
    'a shared block' => [fn (array $body) => ContentBlock::query()->create(['key' => 'bang-anh', 'name' => 'Băng ảnh', 'region' => 'inline', 'status' => 'published'])->translations()->create(['locale' => 'vi', 'body' => $body]), 'menu_in_use'],
    'the band of a category' => [fn (array $body) => Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0, 'meta' => ['layout_blocks' => ['after_list' => ['vi' => $body]]]]), 'menu_in_use'],
    'the band of every list' => [fn (array $body) => SiteSetting::query()->create(['group_name' => 'storefront', 'key' => 'layout_blocks', 'value' => ['after_list' => ['vi' => $body]]]), 'menu_in_use'],
]);

/** @param  array<string, mixed>  $body */
function menuBlockEntry(string $type, array $body): Entry
{
    $entry = Entry::query()->create(['type' => $type, 'status' => 'published', 'published_at' => now()]);
    $entry->translations()->create(['locale' => 'vi', 'title' => 'Trang chủ', 'slug' => 'mbe-'.$entry->id, 'status' => 'published', 'body' => $body]);

    return $entry;
}

it('keeps a menu that is still shown unless the deletion is confirmed', function (): void {
    $actor = menuManager();

    inSiteOne(function () use ($actor): void {
        $menu = newMenu();
        addItem($menu, homeLink());
        app(AssignMenu::class)->handle($actor, 'primary', 'vi', $menu);
        newMenu('Menu chân trang');

        expect(menuRefusal(fn () => app(DeleteMenu::class)->handle(test()->editor, $menu)))->toBe('menu_in_use')
            ->and(Menu::query()->count())->toBe(2);

        app(DeleteMenu::class)->handle(test()->editor, $menu, evenIfAssigned: true);
        expect(Menu::query()->count())->toBe(1)
            ->and(MenuItem::query()->count())->toBe(0)
            ->and(MenuAssignment::query()->count())->toBe(0);
    });
});

it('never deletes the last menu of a website, confirmed or not, and locks the menus before it counts', function (): void {
    $actor = menuManager();
    app(Tenancy::class)->enter(2, fn () => newMenu('Menu website khác'));

    inSiteOne(function () use ($actor): void {
        $menu = newMenu();
        $second = newMenu('Menu phụ');

        DB::enableQueryLog();
        app(DeleteMenu::class)->handle($actor, $second);
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();
        $lock = array_key_first(array_filter($queries, fn (string $q): bool => str_contains($q, 'from "menus"') && str_ends_with($q, 'for update')));
        $delete = array_key_first(array_filter($queries, fn (string $q): bool => str_starts_with($q, 'delete from "menus"')));
        expect($lock)->not->toBeNull()->and($delete)->toBeGreaterThan($lock);

        expect(menuRefusal(fn () => app(DeleteMenu::class)->handle($actor, $menu)))->toBe('menu_last')
            ->and(menuRefusal(fn () => app(DeleteMenu::class)->handle($actor, $menu, evenIfAssigned: true)))->toBe('menu_last')
            ->and(Menu::query()->count())->toBe(1);
    });
});

it('records every change in the audit log', function (): void {
    $actor = menuManager();

    inSiteOne(function () use ($actor): void {
        $menu = newMenu();
        $item = addItem($menu, homeLink());
        app(MoveMenuItem::class)->handle(test()->editor, $item, null, 0);
        app(AssignMenu::class)->handle($actor, 'primary', 'vi', $menu);
        app(DeleteMenuItem::class)->handle(test()->editor, $item);
    });

    expect(AuditLog::query()->where('site_id', 1)->orderBy('id')->pluck('action')->all())->toBe([
        'cms.menu.saved', 'cms.menu_item.saved', 'cms.menu_item.moved', 'cms.menu.assigned', 'cms.menu_item.deleted',
    ]);
});

it('does not reach another site', function (): void {
    $foreignMenu = app(Tenancy::class)->enter(2, fn () => newMenu()->ulid);

    inSiteOne(fn () => expect(Menu::query()->where('ulid', $foreignMenu)->exists())->toBeFalse());
});

// ---- the codes of the top-level rows, by which a footer names a group of links ----------------

/** A row as menus held them before the codes: written without the write path, so with none. */
function uncodedRow(Menu $menu, string $label, ?MenuItem $parent = null, ?int $position = null): MenuItem
{
    $position ??= MenuItem::query()->where('menu_id', $menu->id)->where('parent_id', $parent?->id)->count();
    $item = MenuItem::query()->create(['menu_id' => $menu->id, 'parent_id' => $parent?->id, 'position' => $position,
        'link_type' => 'url', 'url' => '/'.$position, 'meta' => []]);
    $item->translations()->create(['locale' => 'vi', 'label' => $label]);

    return $item->fresh() ?? $item;
}

/** An older menu with the top-level rows A, B, C, and A1 under A. @return array{0: Menu, 1: array<string, MenuItem>} */
function uncodedMenu(): array
{
    $menu = newMenu();
    $rows = [];
    foreach (['A', 'B', 'C'] as $label) {
        $rows[$label] = uncodedRow($menu, $label);
    }
    $rows['A1'] = uncodedRow($menu, 'A1', $rows['A']);

    return [$menu, $rows];
}

/** What is saved as the code of each live row, by its label. @return array<string, string|null> */
function savedCodes(Menu $menu): array
{
    return MenuItem::query()->with('translations')->where('menu_id', $menu->id)->orderBy('position')->orderBy('id')->get()
        ->mapWithKeys(fn (MenuItem $item): array => [(string) $item->translationFor('vi')?->label => $item->meta['code'] ?? null])->all();
}

/** What the website reads as the code of each top-level row, by its label. @return array<string, string> */
function readCodes(Menu $menu): array
{
    $rows = MenuItem::query()->with('translations')->where('menu_id', $menu->id)->whereNull('parent_id')->orderBy('position')->orderBy('id')->get()->keyBy('id');
    $out = [];
    foreach (MenuGroupCodes::of($rows->map(fn (MenuItem $item): array => $item->meta)->all()) as $id => $code) {
        $out[(string) $rows[$id]->translationFor('vi')?->label] = $code;
    }

    return $out;
}

/**
 * The draft the screen would send of the menu as it is: its version and its tree, top-level rows in $order.
 *
 * @param  list<string>|null  $order  ulids of the top-level rows
 * @return array{version: string, tree: list<array{key: string, parent: string|null}>}
 */
function draftOf(Menu $menu, ?array $order = null): array
{
    [$items, $labels] = app(ApplyMenuDraft::class)->read($menu->id);
    $sorted = $items->sortBy([['position', 'asc'], ['id', 'asc']]);
    $tree = [];
    foreach ($order ?? $sorted->whereNull('parent_id')->pluck('ulid')->all() as $ulid) {
        $tree[] = ['key' => $ulid, 'parent' => null];
        foreach ($sorted->where('parent_id', $sorted->firstWhere('ulid', $ulid)?->id) as $child) {
            $tree[] = ['key' => $child->ulid, 'parent' => $ulid];
        }
    }

    return ['version' => MenuVersion::of($menu->fresh() ?? $menu, $items, $labels), 'tree' => $tree];
}

it('writes down the codes the footer reads before a row moves, comes or goes', function (Closure $change, array $codes, int $next): void {
    inSiteOne(function () use ($change, $codes, $next): void {
        [$menu, $rows] = uncodedMenu();
        expect(readCodes($menu))->toBe(['A' => 'g1', 'B' => 'g2', 'C' => 'g3'])->and(savedCodes($menu))->each->toBeNull();

        $change($menu, $rows);

        expect(array_filter(savedCodes($menu)))->toBe($codes)
            ->and(readCodes($menu))->toBe($codes)
            ->and($menu->fresh()?->meta['next_group'] ?? null)->toBe($next);
    });
})->with([
    'a row moved up' => [fn (Menu $menu, array $rows) => app(MoveMenuItem::class)->handle(test()->editor, $rows['C'], null, 0),
        ['C' => 'g3', 'A' => 'g1', 'B' => 'g2'], 4],
    'a sub-row moved to the top' => [fn (Menu $menu, array $rows) => app(MoveMenuItem::class)->handle(test()->editor, $rows['A1'], null, 0),
        ['A1' => 'g4', 'A' => 'g1', 'B' => 'g2', 'C' => 'g3'], 5],
    'a row removed' => [fn (Menu $menu, array $rows) => app(DeleteMenuItem::class)->handle(test()->editor, $rows['A']),
        ['B' => 'g2', 'C' => 'g3'], 4],
    'a row added' => [fn (Menu $menu, array $rows) => addItem($menu, homeLink('D')),
        ['A' => 'g1', 'B' => 'g2', 'C' => 'g3', 'D' => 'g4'], 5],
    'a row copied' => [fn (Menu $menu, array $rows) => app(DuplicateMenuItem::class)->handle(test()->editor, $menu, $rows['A']),
        ['A' => 'g1', 'A (bản sao)' => 'g4', 'B' => 'g2', 'C' => 'g3'], 5],
    'a whole draft' => [fn (Menu $menu, array $rows) => app(ApplyMenuDraft::class)->handle(test()->editor, $menu, [
        'version' => draftOf($menu)['version'],
        'tree' => [['key' => $rows['C']->ulid, 'parent' => null], ['key' => 'new:1', 'parent' => null], ['key' => $rows['B']->ulid, 'parent' => null]],
        'creates' => [['key' => 'new:1', 'link' => ['type' => 'url', 'url' => '/moi'], 'labels' => ['vi' => 'Mới']]],
        'removes' => [$rows['A']->ulid, $rows['A1']->ulid],
    ]), ['C' => 'g3', 'Mới' => 'g4', 'B' => 'g2'], 5],
]);

it('writes down the codes of a menu a published page joins', function (): void {
    inSiteOne(function (): void {
        [$menu] = uncodedMenu();
        app(SetMenuAutoAdd::class)->handle(test()->editor, $menu, true);
        Entry::query()->create(['type' => 'page', 'status' => 'published', 'published_at' => now()]);

        expect(array_values(array_filter(savedCodes($menu))))->toBe(['g1', 'g2', 'g3', 'g4'])
            ->and($menu->fresh()?->meta)->toEqual(['auto_add_pages' => true, 'next_group' => 5]);
    });
});

it('keeps every group’s code when rows are reordered, hidden and renamed', function (): void {
    inSiteOne(function (): void {
        [$menu, $rows] = uncodedMenu();

        app(ApplyMenuDraft::class)->handle(test()->editor, $menu, [...draftOf($menu, [$rows['C']->ulid, $rows['A']->ulid, $rows['B']->ulid]), 'updates' => [
            ['key' => $rows['A']->ulid, 'options' => ['hidden' => true]],
            ['key' => $rows['B']->ulid, 'labels' => ['vi' => 'B mới'], 'options' => ['device' => 'phone']],
        ]]);

        expect(readCodes($menu))->toBe(['C' => 'g3', 'A' => 'g1', 'B mới' => 'g2'])
            ->and($rows['A']->fresh()?->meta)->toEqual(['code' => 'g1', 'hidden' => true]);

        // shown again: nothing of the earlier options is left, the code is
        app(ApplyMenuDraft::class)->handle(test()->editor, $menu, [...draftOf($menu), 'updates' => [['key' => $rows['A']->ulid, 'options' => []]]]);
        expect($rows['A']->fresh()?->meta)->toBe(['code' => 'g1']);
    });
});

it('keeps the code of a row edited from a copy read before the code was written', function (): void {
    inSiteOne(function (): void {
        [$menu, $rows] = uncodedMenu();

        $saved = app(SaveMenuItem::class)->handle(test()->editor, $menu, $rows['B'], new MenuItemData(linkType: 'url', url: '/b', newTab: true));
        expect($saved->meta)->toEqual(['code' => 'g2', 'target' => '_blank']);

        $early = $rows['C'];   // read before its code was saved
        app(SaveMenuItem::class)->handle(test()->editor, $menu, $early, new MenuItemData(linkType: 'url', url: '/c'));
        expect(readCodes($menu))->toBe(['A' => 'g1', 'B' => 'g2', 'C' => 'g3'])
            ->and($rows['C']->fresh()?->meta)->toBe(['code' => 'g3']);
    });
});

it('never gives a deleted group’s code to a new one, nor after the trash is emptied', function (): void {
    inSiteOne(function (): void {
        [$menu, $rows] = uncodedMenu();

        app(DeleteMenuItem::class)->handle(test()->editor, $rows['C']);
        addItem($menu, homeLink('D'));
        expect(savedCodes($menu)['D'])->toBe('g4');

        app(DeleteMenuItem::class)->handle(test()->editor, MenuItem::query()->where('menu_id', $menu->id)->where('meta->code', 'g4')->firstOrFail());
        MenuItem::onlyTrashed()->where('menu_id', $menu->id)->where('site_id', 1)->forceDelete();
        addItem($menu, homeLink('E'));

        expect(readCodes($menu))->toBe(['A' => 'g1', 'B' => 'g2', 'E' => 'g5'])
            ->and($menu->fresh()?->meta)->toBe(['next_group' => 6]);
    });
});

it('gives a copied row a code of its own, and the rows copied with it none', function (): void {
    inSiteOne(function (): void {
        [$menu, $rows] = uncodedMenu();
        app(MoveMenuItem::class)->handle(test()->editor, $rows['B'], $rows['A'], 0);   // B keeps g2 under A

        app(DuplicateMenuItem::class)->handle(test()->editor, $menu, $rows['A']);

        expect(readCodes($menu))->toBe(['A' => 'g1', 'A (bản sao)' => 'g4', 'C' => 'g3'])
            ->and(MenuItem::query()->where('menu_id', $menu->id)->where('meta->code', 'g2')->pluck('id')->all())->toBe([$rows['B']->id]);
    });
});

it('keeps the codes and the next number in a menu copied for another language', function (): void {
    inSiteOne(function (): void {
        [$menu, $rows] = uncodedMenu();
        app(DeleteMenuItem::class)->handle(test()->editor, $rows['A']);
        addItem($menu, homeLink('D'));

        $copy = app(DuplicateMenu::class)->handle(test()->editor, $menu);

        expect(savedCodes($copy))->toBe(['B' => 'g2', 'C' => 'g3', 'D' => 'g4'])
            ->and($copy->fresh()?->meta)->toBe(['next_group' => 5]);

        addItem($copy, homeLink('E'));
        expect(readCodes($copy)['E'])->toBe('g5')
            ->and(readCodes($menu))->toBe(['B' => 'g2', 'C' => 'g3', 'D' => 'g4']);

        // one copied before its rows had codes reads the same ones as the original
        [$older] = uncodedMenu();
        expect(readCodes(app(DuplicateMenu::class)->handle(test()->editor, $older)))->toBe(readCodes($older));
    });
});

it('gives a restored group its code back, and a new one when another row holds it', function (): void {
    inSiteOne(function (): void {
        [$menu, $rows] = uncodedMenu();
        app(DeleteMenuItem::class)->handle(test()->editor, $rows['A']);
        app(RestoreMenuItem::class)->handle(test()->editor, $rows['A']);
        expect(readCodes($menu))->toBe(['A' => 'g1', 'B' => 'g2', 'C' => 'g3']);

        // a row that came without the write path, and reads as the group in the trash
        app(DeleteMenuItem::class)->handle(test()->editor, $rows['A']);
        uncodedRow($menu, 'X', position: -1);
        expect(readCodes($menu))->toBe(['X' => 'g1', 'B' => 'g2', 'C' => 'g3']);

        // back above X: the code stays with the row the footer shows now
        app(RestoreMenuItem::class)->handle(test()->editor, $rows['A']);
        expect(readCodes($menu))->toBe(['A' => 'g4', 'X' => 'g1', 'B' => 'g2', 'C' => 'g3'])
            ->and(savedCodes($menu))->toMatchArray(['A' => 'g4', 'X' => 'g1']);
    });
});

it('gives a group moved under another its code back when it returns to the top', function (): void {
    inSiteOne(function (): void {
        [$menu, $rows] = uncodedMenu();

        app(MoveMenuItem::class)->handle(test()->editor, $rows['B'], $rows['A'], 0);
        addItem($menu, homeLink('D'));
        expect(readCodes($menu))->toBe(['A' => 'g1', 'C' => 'g3', 'D' => 'g4']);

        app(MoveMenuItem::class)->handle(test()->editor, $rows['B'], null, 0);
        expect(readCodes($menu))->toBe(['B' => 'g2', 'A' => 'g1', 'C' => 'g3', 'D' => 'g4']);
    });
});

it('does not refuse the first save of an older menu as stale, nor the one right after it', function (): void {
    inSiteOne(function (): void {
        [$menu, $rows] = uncodedMenu();
        $draft = draftOf($menu);

        $first = app(ApplyMenuDraft::class)->handle(test()->editor, $menu, $draft);
        expect($first['version'])->toBe(draftOf($menu)['version'])->not->toBe($draft['version']);

        // the same copy of the menu and the token the save answered
        app(ApplyMenuDraft::class)->handle(test()->editor, $menu, ['version' => $first['version'], 'tree' => $draft['tree']]);
        expect(draftOf($menu)['version'])->toBe($first['version']);   // nothing left to write

        [$other, $others] = uncodedMenu();
        app(DuplicateMenuItem::class)->handle(test()->editor, $other, $others['A'], draftOf($other)['version']);
        expect(readCodes($other))->toHaveCount(4);
    });
});

it('writes no code when the change is refused or nobody changes the menu', function (): void {
    $actor = menuManager();

    inSiteOne(function () use ($actor): void {
        [$menu, $rows] = uncodedMenu();
        app(AssignMenu::class)->handle($actor, 'primary', 'vi', $menu);

        $stale = [...draftOf($menu), 'version' => 'older'];
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(MenuResolver::class)->resolve('primary', 'vi', 'vi');
        expect(menuRefusal(fn () => app(ApplyMenuDraft::class)->handle(test()->editor, $menu, $stale)))->toBe('draft_stale')
            ->and(menuRefusal(fn () => app(MoveMenuItem::class)->handle(test()->editor, $rows['A'], $rows['A1'], 0)))->toBe('parent_invalid');
        $sent = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        // none was sent at all: a refusal takes back what was written before it, which the rows alone would not show
        expect($sent)->not->toBeEmpty()
            ->and(array_filter($sent, fn (string $sql): bool => preg_match('/^\s*(insert|update|delete)\b/i', $sql) === 1))->toBe([])
            ->and(savedCodes($menu))->each->toBeNull()
            ->and($menu->fresh()?->meta)->toBe([]);
    });
});

it('turns auto-add on and off without losing the next number, even from a copy of the menu read earlier', function (): void {
    inSiteOne(function (): void {
        [$menu] = uncodedMenu();
        $early = $menu->fresh() ?? $menu;
        addItem($menu, homeLink('D'));

        app(SetMenuAutoAdd::class)->handle(test()->editor, $early, true);
        expect($menu->fresh()?->meta)->toEqual(['auto_add_pages' => true, 'next_group' => 5]);

        app(SetMenuAutoAdd::class)->handle(test()->editor, $menu, false);
        expect($menu->fresh()?->meta)->toBe(['next_group' => 5]);
    });
});

it('writes the codes of a menu in the same number of queries however many rows it has', function (): void {
    $queries = fn (int $rows): int => inSiteOne(function () use ($rows): int {
        $menu = newMenu('Menu '.$rows);
        for ($i = 0; $i < $rows; $i++) {
            uncodedRow($menu, 'Mục '.$i);
        }
        $draft = draftOf($menu);
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(ApplyMenuDraft::class)->handle(test()->editor, $menu, $draft);
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();
        expect(array_filter(savedCodes($menu)))->toHaveCount($rows);

        return $count;
    });

    $queries(1);   // what is read once per process is read here
    $few = $queries(3);
    expect($queries(60))->toBe($few);
});
