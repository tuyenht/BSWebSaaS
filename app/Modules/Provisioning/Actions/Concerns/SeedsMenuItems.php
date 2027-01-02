<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Actions\Concerns;

use App\Modules\Cms\Actions\Menus\Concerns\EditsMenuTree;
use App\Modules\Cms\Models\Menu;
use App\Modules\Cms\Models\MenuItem;

/**
 * Put a menu item in place when the menu has none with its target. Run again on a menu staff changed, it
 * neither duplicates nor brings back an item they moved to the trash, and an item it adds takes the code of
 * no other group, a deleted one's included (EditsMenuTree). Callers run inside a transaction.
 */
trait SeedsMenuItems
{
    use EditsMenuTree;

    /**
     * @param  array<string, int|string>  $target  the columns that say what the item leads to
     * @param  array<string, int|null>  $place  where it goes when it is added
     */
    private function seedMenuItem(Menu $menu, array $target, array $place): MenuItem
    {
        $this->lockMenu($menu->id);
        $item = MenuItem::withTrashed()->where('menu_id', $menu->id)->where($target)->first();
        if ($item !== null) {
            return $item;
        }
        $codes = $this->settleCodes($menu->id);
        $item = MenuItem::query()->create(['menu_id' => $menu->id, ...$target, ...$place]);
        $this->codeNewGroups($menu->id, $codes);

        return $item;
    }
}
