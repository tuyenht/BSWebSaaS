<?php

declare(strict_types=1);

namespace App\Modules\Cms\Navigation;

use App\Modules\Cms\Models\MenuItem;

/**
 * The groups of links a menu area shows, by their codes (MenuGroupCodes), for each language: those of the
 * menu a visitor of that language gets there (MenuResolver). Writes nothing.
 */
final readonly class AreaGroups
{
    public function __construct(private MenuResolver $menus) {}

    /**
     * @param  list<string>  $locales
     * @return array<string, list<string>> language → the codes in the menu's order, the hidden groups left out; a language without a menu is not there
     */
    public function of(string $region, array $locales, string $default): array
    {
        $menus = $this->menus->menusIn($region, $locales, $default);
        $metas = [];
        if ($menus !== []) {
            foreach (MenuItem::query()->whereIn('menu_id', array_unique(array_values($menus)))->whereNull('parent_id')
                ->orderBy('position')->orderBy('id')->get(['id', 'menu_id', 'meta']) as $row) {
                $metas[$row->menu_id][$row->id] = $row->meta;
            }
        }

        return array_map(static function (int $menu) use ($metas): array {
            $rows = $metas[$menu] ?? [];
            $shown = array_filter($rows, static fn (?array $meta): bool => ($meta['hidden'] ?? false) !== true);

            return array_values(array_intersect_key(MenuGroupCodes::of($rows), $shown));
        }, $menus);
    }
}
