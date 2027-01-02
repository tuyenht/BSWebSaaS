<?php

use App\Modules\Cms\Actions\Menus\DeleteMenuItem;
use App\Modules\Cms\Actions\Menus\MoveMenuItem;
use App\Modules\Cms\Models\Menu;
use App\Modules\Cms\Models\MenuAssignment;
use App\Modules\Cms\Models\MenuItem;
use App\Modules\Cms\Navigation\MenuGroupCodes;
use Tests\Fixtures\ContentPacks;
use Tests\Fixtures\StorefrontCards;

/*
 * site:load-content writes a menu's rows anew, and a footer names a group of links by the code of its row:
 * a group that is still in the pack keeps its code wherever the pack puts it now, and the code of a group
 * that is gone is given to no other.
 */

beforeEach(function (): void {
    StorefrontCards::reset();
    StorefrontCards::pinMediaConfig();
    $this->folder = ContentPacks::use();
    $this->siteId = ContentPacks::site();
});

afterEach(fn () => ContentPacks::cleanup());

/** Run $callback in the site with the menu its main area shows. */
function packMenu(Closure $callback): mixed
{
    return ContentPacks::in(test()->siteId, fn (): mixed => $callback(Menu::query()->findOrFail(
        MenuAssignment::query()->where('region_key', 'primary')->where('locale', 'vi')->value('menu_id'))));
}

/** @return array<string, string> the code the website reads for each group, by its label in the menu's order */
function packMenuCodes(): array
{
    return packMenu(function (Menu $menu): array {
        $rows = MenuItem::query()->with('translations')->where('menu_id', $menu->id)->whereNull('parent_id')->orderBy('position')->orderBy('id')->get()->keyBy('id');
        $codes = MenuGroupCodes::of($rows->map(fn (MenuItem $row): array => $row->meta)->all());

        return $rows->mapWithKeys(fn (MenuItem $row): array => [(string) $row->translationFor('vi')?->label => $codes[$row->id]])->all();
    });
}

/** The menu's group called $label. */
function packMenuRow(Menu $menu, string $label): MenuItem
{
    return MenuItem::query()->where('menu_id', $menu->id)->whereHas('translations', fn ($query) => $query->where('label', $label))->firstOrFail();
}

/** Forget what the write path saved, as in a menu loaded before its groups had codes. */
function packMenuOfBefore(): void
{
    packMenu(function (Menu $menu): void {
        MenuItem::query()->where('menu_id', $menu->id)->update(['meta' => '{}']);
        $menu->forceFill(['meta' => []])->save();
    });
}

/**
 * Load the pack again with other items in the menu.
 *
 * @param  Closure(list<array<string, mixed>>): list<array<string, mixed>>  $change
 * @param  list<string>  $force
 */
function packMenuReload(Closure $change, array $force = []): void
{
    ContentPacks::item(test()->folder, 'menus.json', 'menu:primary', fn (array $menu): array => ['items' => $change($menu['items'])] + $menu);
    [$exit, $output] = ContentPacks::load('demo-co', $force);
    expect($exit)->toBe(0, $output);
}

/** @return array<string, mixed> a label that goes nowhere unless $url is given, with one link under it */
function packMenuGroup(string $label, string $under, string $url = '#'): array
{
    return ['label' => ['vi' => $label], 'url' => $url, 'children' => [['label' => ['vi' => $under], 'url' => 'https://doi-tac.example/'.$under]]];
}

it('keeps each group’s code when the pack puts a new group between them', function (bool $older): void {
    ContentPacks::load();
    if ($older) {
        packMenuOfBefore();
    }
    $codes = packMenuCodes();
    expect(array_keys($codes))->toBe(['Trang chủ', 'Giới thiệu', 'Dịch vụ', 'Tin tức', 'Liên hệ'])->and(array_values($codes))->toEqualCanonicalizing(['g1', 'g2', 'g3', 'g4', 'g5']);

    packMenuReload(function (array $items): array {
        array_splice($items, 1, 0, [['label' => ['vi' => 'Nhóm mới'], 'url' => 'https://doi-tac.example/']]);

        return $items;
    });

    expect(packMenuCodes())->toBe(['Trang chủ' => $codes['Trang chủ'], 'Nhóm mới' => 'g6', ...array_slice($codes, 1)])
        ->and(packMenu(fn (Menu $menu): mixed => $menu->meta['next_group'] ?? null))->toBe(7);
})->with(['codes saved' => false, 'a menu loaded before the codes' => true]);

it('gives the code of a group the pack drops to no other, in this load or a later one', function (bool $older): void {
    ContentPacks::load();
    if ($older) {
        packMenuOfBefore();
    }
    $codes = packMenuCodes();

    packMenuReload(fn (array $items): array => [...array_slice($items, 0, 4), ['label' => ['vi' => 'Nhóm mới'], 'url' => 'https://doi-tac.example/']]);
    expect(packMenuCodes())->toBe([...array_slice($codes, 0, 4), 'Nhóm mới' => 'g6']);

    packMenuReload(fn (array $items): array => [['label' => ['vi' => 'Nhóm sau'], 'url' => 'https://doi-tac.example/sau'], $items[3], $items[0]]);
    expect(packMenuCodes())->toBe(['Nhóm sau' => 'g7', 'Tin tức' => $codes['Tin tức'], 'Trang chủ' => $codes['Trang chủ']]);
})->with(['codes saved' => false, 'a menu loaded before the codes' => true]);

it('keeps the codes of groups renamed, led elsewhere, or that lead nowhere', function (): void {
    packMenuReload(fn (array $items): array => [$items[0], $items[1], packMenuGroup('Hỗ trợ', 'bao-hanh'), packMenuGroup('Chính sách', 'doi-tra'), packMenuGroup('Khác', 'khac')]);
    expect($codes = packMenuCodes())->toHaveCount(5);

    packMenuReload(fn (array $items): array => [
        packMenuGroup('Tuyển dụng', 'viec-lam'),
        ['label' => ['vi' => 'Quy định']] + $items[3],
        packMenuGroup('Hỗ trợ', 'huong-dan'),
        ['label' => ['vi' => 'Về chúng tôi']] + $items[1],
        ['label' => ['vi' => 'Trang chủ'], 'url' => 'https://doi-tac.example/'],
    ]);

    expect(packMenuCodes())->toEqual(['Quy định' => $codes['Chính sách'], 'Hỗ trợ' => $codes['Hỗ trợ'], 'Về chúng tôi' => $codes['Giới thiệu'], 'Trang chủ' => $codes['Trang chủ'],
        'Tuyển dụng' => 'g'.(max(array_map(MenuGroupCodes::number(...), $codes)) + 1)]);
});

it('gives the code of a group to no other that takes its link', function (): void {
    $link = 'https://doi-tac.example/nhom';
    packMenuReload(fn (array $items): array => [$items[0], packMenuGroup('Sản phẩm', 'ghe', $link), packMenuGroup('Hỗ trợ', 'bao-hanh', $link.'-2')]);
    $codes = packMenuCodes();

    packMenuReload(fn (array $items): array => [$items[0], packMenuGroup('Khuyến mãi', 'giam-gia', $link), packMenuGroup('Sản phẩm', 'ghe', $link.'-moi'), packMenuGroup('Về chúng tôi', 'lich-su', $link.'-2')]);

    $next = max(array_map(MenuGroupCodes::number(...), $codes)) + 1;
    expect(packMenuCodes())->toBe(['Trang chủ' => $codes['Trang chủ'], 'Khuyến mãi' => 'g'.$next, 'Sản phẩm' => $codes['Sản phẩm'], 'Về chúng tôi' => 'g'.($next + 1)]);
});

it('gives a group its code back when a forced load brings it back from the trash or from under another', function (): void {
    ContentPacks::load();
    $codes = packMenuCodes();
    $editor = menuEditor($this->siteId);
    packMenu(function (Menu $menu) use ($editor): void {
        app(DeleteMenuItem::class)->handle($editor, packMenuRow($menu, 'Giới thiệu'));
        app(MoveMenuItem::class)->handle($editor, packMenuRow($menu, 'Tin tức'), packMenuRow($menu, 'Dịch vụ'), 0);
    });
    expect(packMenuCodes())->toBe(array_diff_key($codes, ['Giới thiệu' => 0, 'Tin tức' => 0]));

    packMenuReload(fn (array $items): array => array_reverse($items), ['menu:primary']);

    expect(packMenuCodes())->toBe(array_reverse($codes));
});

it('finds nothing to change in a menu whose codes alone were saved', function (): void {
    ContentPacks::load();
    packMenuOfBefore();
    $editor = menuEditor($this->siteId);
    packMenu(fn (Menu $menu) => app(MoveMenuItem::class)->handle($editor, packMenuRow($menu, 'Trang chủ'), null, 0));

    [, $output] = ContentPacks::run();
    expect(ContentPacks::verdict($output, 'menu:primary'))->toBe('unchanged');
});

it('takes the exact group in the trash before a shown one that is only alike', function (): void {
    $link = 'https://doi-tac.example/nhom';
    packMenuReload(fn (array $items): array => [$items[0], packMenuGroup('Hỗ trợ', 'moi'), packMenuGroup('Khác', 'cu', $link)]);
    $codes = packMenuCodes();
    $editor = menuEditor($this->siteId);
    // two groups of one name: the one with «cu» goes to the trash, the one with «moi» stays
    packMenu(function (Menu $menu) use ($editor): void {
        $old = packMenuRow($menu, 'Khác');
        $old->translationFor('vi')->update(['label' => 'Hỗ trợ']);
        app(DeleteMenuItem::class)->handle($editor, $old);
    });

    packMenuReload(fn (array $items): array => [$items[0], packMenuGroup('Hỗ trợ', 'cu', $link)], ['menu:primary']);

    expect(packMenuCodes()['Hỗ trợ'])->toBe($codes['Khác']);
});
