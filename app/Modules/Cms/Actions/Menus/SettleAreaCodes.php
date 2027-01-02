<?php

declare(strict_types=1);

namespace App\Modules\Cms\Actions\Menus;

use App\Modules\Cms\Actions\Menus\Concerns\EditsMenuTree;
use App\Modules\Cms\Models\Menu;
use App\Modules\Cms\Navigation\MenuResolver;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Writes down the code each group of links of a menu area is read by now (MenuGroupCodes), in the menu of
 * every language, with the next number to give: from then on a header or footer that names a group keeps
 * that group, whatever becomes of the rows around it. Changes no link and no look. Called inside the
 * transaction of the save that names the groups, whose writer has asked for its own permission. Takes the
 * locks of the menus one after the other by their id, and never the website's settings lock, which that
 * save holds already.
 */
final readonly class SettleAreaCodes
{
    use EditsMenuTree;

    public function __construct(private MenuResolver $menus) {}

    /**
     * @param  list<string>  $locales
     * @return array<string, list<string>> language → the codes of its menu in the area, the hidden groups' too; a language without a menu is not there
     */
    public function handle(string $region, array $locales, string $default): array
    {
        // outside a transaction the menu locks would hold nothing
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Menu group codes are settled inside the transaction of the save that names them.');
        }
        $menus = $this->menus->menusIn($region, $locales, $default);
        $ids = array_values(array_unique($menus));
        sort($ids);
        $codes = [];
        foreach ($ids as $id) {
            // deleted since the areas were read: a menu that is gone has no groups
            if (Menu::query()->whereKey($id)->lockForUpdate()->value('id') === null) {
                $codes[$id] = [];

                continue;
            }
            $held = $this->settleCodes($id);
            $this->codeNewGroups($id, $held);
            $codes[$id] = array_values($held);
        }

        return array_map(static fn (int $id): array => $codes[$id], $menus);
    }
}
