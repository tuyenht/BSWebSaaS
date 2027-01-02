<?php

use App\Modules\Cms\Actions\Menus\DeleteMenuItem;
use App\Modules\Cms\Models\Menu;
use App\Modules\Cms\Models\MenuItem;
use App\Modules\Cms\Navigation\MenuGroupCodes;
use App\Modules\Media\Support\MediaKey;
use App\Modules\Provisioning\Actions\SeedAnVinhContent;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Support\Facades\Storage;
use Tests\Fixtures\StorefrontCards;

/*
 * The commands that fill a website add the menu items it lacks each time they run. On a menu staff changed
 * since, the groups of links keep the codes a footer names them by, and an item added again takes the code
 * of no group that was deleted.
 */

beforeEach(function (): void {
    StorefrontCards::reset();
    StorefrontCards::pinMediaConfig('static');
    Storage::fake(MediaKey::disk());
    $this->siteId = StorefrontCards::site('Mẫu', 'mau.platform.test');
});

function seededMenu(Closure $callback): mixed
{
    return app(Tenancy::class)->enter(test()->siteId, fn (): mixed => $callback(Menu::query()->where('handle', 'main-vi')->sole()));
}

/** @return array<string, string> the code the website reads for each group, by its label in the menu's order */
function seededMenuCodes(): array
{
    return seededMenu(function (Menu $menu): array {
        $rows = MenuItem::query()->with('translations')->where('menu_id', $menu->id)->whereNull('parent_id')->orderBy('position')->orderBy('id')->get()->keyBy('id');
        $codes = MenuGroupCodes::of($rows->map(fn (MenuItem $row): array => $row->meta)->all());

        return $rows->mapWithKeys(fn (MenuItem $row): array => [(string) $row->translationFor('vi')?->label => $codes[$row->id]])->all();
    });
}

it('gives an item it adds again a code no group had, and the others keep theirs', function (Closure $seed, string $label): void {
    $seed();
    // as a menu made before its groups had codes
    seededMenu(function (Menu $menu): void {
        MenuItem::query()->where('menu_id', $menu->id)->update(['meta' => '{}']);
        $menu->forceFill(['meta' => []])->save();
    });
    $codes = seededMenuCodes();
    expect($codes)->toHaveKey($label);

    $editor = menuEditor($this->siteId);
    seededMenu(function (Menu $menu) use ($editor, $label): void {
        $gone = MenuItem::query()->where('menu_id', $menu->id)->whereHas('translations', fn ($query) => $query->where('label', $label))->sole();
        app(DeleteMenuItem::class)->handle($editor, $gone);
        MenuItem::onlyTrashed()->where('site_id', $menu->site_id)->where('menu_id', $menu->id)->forceDelete();
    });
    $seed();

    $now = seededMenuCodes();
    expect($now)->toEqual([...$codes, $label => 'g'.(count($codes) + 1)])
        ->and(seededMenu(fn (Menu $menu): mixed => $menu->meta['next_group'] ?? null))->toBe(count($codes) + 2);

    // nothing is missing now: one more run changes no code
    $seed();
    expect(seededMenuCodes())->toBe($now);
})->with([
    'the website itself' => [fn () => StorefrontCards::site('Mẫu', 'mau.platform.test'), 'Trang chủ'],
    'the sample content, a category' => [fn () => seededMenu(fn () => app(SeedAnVinhContent::class)->handle()), 'Sản phẩm'],
    'the sample content, a page' => [fn () => seededMenu(fn () => app(SeedAnVinhContent::class)->handle()), 'Giới thiệu'],
    'the measured website' => [fn () => test()->artisan('site:seed-measurement', ['--host' => 'mau.platform.test'])->assertSuccessful(), 'Dịch vụ'],
]);

it('keeps the codes of a menu of before when the sample content moves the news to its end', function (): void {
    seededMenu(function (Menu $menu): void {
        MenuItem::query()->where('menu_id', $menu->id)->update(['meta' => '{}']);
        $menu->forceFill(['meta' => []])->save();
        MenuItem::query()->create(['menu_id' => $menu->id, 'position' => 2, 'link_type' => 'url', 'url' => 'https://doi-tac.example/'])
            ->translations()->create(['locale' => 'vi', 'label' => 'Đối tác ngoài']);
    });
    $codes = seededMenuCodes();
    expect($codes)->toBe(['Trang chủ' => 'g1', 'Tin tức' => 'g2', 'Đối tác ngoài' => 'g3']);

    seededMenu(fn () => app(SeedAnVinhContent::class)->handle());

    $now = seededMenuCodes();
    expect(array_intersect_key($now, $codes))->toEqual($codes)
        ->and(array_key_last($now))->toBe('Tin tức')
        ->and(array_unique($now))->toBe($now);
});
