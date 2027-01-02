<?php

declare(strict_types=1);

namespace App\Modules\Cms\Actions\Menus\Concerns;

use App\Modules\Cms\Exceptions\MenuChangeRejectedException;
use App\Modules\Cms\Models\Menu;
use App\Modules\Cms\Models\MenuItem;
use App\Modules\Cms\Navigation\MenuGroupCodes;
use App\Modules\Cms\Navigation\MenuGroupMatch;
use App\Modules\Cms\Navigation\MenuRules;
use App\Modules\Shared\Support\Cast;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Shared steps of the actions that change a menu's tree. Callers run inside a transaction.
 *
 * A footer names a group of links by the code of its top-level row (MenuGroupCodes). So an action that
 * adds, moves, removes or restores rows calls settleCodes() before its change and codeNewGroups() after
 * it, both under the menu lock: no group changes its code, and a number once given is never given again
 * (`menus.meta.next_group`, which outlives the rows). Both write nothing when nothing is to be written.
 * One that writes all the rows anew does it through replaceRows().
 */
trait EditsMenuTree
{
    /** Serialise tree edits per menu: two editors moving items at once must not interleave. */
    private function lockMenu(int $menuId): void
    {
        Menu::query()->whereKey($menuId)->lockForUpdate()->value('id');
    }

    /** Refuse a change that would take the menu past its item cap (call it under the menu lock). */
    private function ensureRoom(int $menuId, int $adding): void
    {
        if (! $this->hasRoom($menuId, $adding)) {
            throw new MenuChangeRejectedException('menu_full');
        }
    }

    private function hasRoom(int $menuId, int $adding): bool
    {
        return MenuItem::query()->where('menu_id', $menuId)->count() + $adding <= MenuRules::ITEMS_MAX;
    }

    /**
     * Before the change: save on each top-level row the code it is read by now, which its place may
     * decide until then.
     *
     * @return array<int, string> the code of every top-level row by its id, for codeNewGroups()
     */
    private function settleCodes(int $menuId): array
    {
        $site = 0;
        $stored = [];
        foreach (MenuItem::query()->where('menu_id', $menuId)->whereNull('parent_id')->orderBy('position')->orderBy('id')->get(['id', 'site_id', 'meta']) as $row) {
            $site = $row->site_id;
            $stored[$row->id] = $row->meta;
        }
        $codes = MenuGroupCodes::of($stored);
        $this->writeCodes($site, $menuId, array_filter($codes, static fn (string $code, int $id): bool => ($stored[$id]['code'] ?? null) !== $code, ARRAY_FILTER_USE_BOTH));

        return $codes;
    }

    /**
     * After the change: a top-level row without a code, or with one another row holds, gets the next
     * number never given in this menu, the rows in its trash and under other rows counted.
     *
     * @param  array<int, string>  $held  what settleCodes() returned: these rows keep their code whoever comes before them now
     */
    private function codeNewGroups(int $menuId, array $held): void
    {
        $menu = Menu::query()->whereKey($menuId)->firstOrFail(['id', 'site_id', 'meta']);
        $given = $menu->meta['next_group'] ?? null;
        $given = is_int($given) && $given > 0 ? $given : 1;

        $rows = MenuItem::withTrashed()->where('menu_id', $menuId)
            ->where(static fn ($query) => $query->whereNull('parent_id')->orWhereRaw("jsonb_typeof(meta->'code') = 'string'"))
            ->orderBy('position')->orderBy('id')
            ->selectRaw("id, parent_id, deleted_at, case when jsonb_typeof(meta->'code') = 'string' then meta->>'code' end as code")
            ->toBase()->get();
        $next = $given;
        $top = [];
        foreach ($rows as $row) {
            $code = is_string($row->code) ? $row->code : null;
            $next = max($next, MenuGroupCodes::number($code) + 1);
            if ($row->parent_id === null && $row->deleted_at === null) {
                $top[Cast::int($row->id)] = ['code' => $code];
            }
        }

        $saved = MenuGroupCodes::saved(array_replace(array_intersect_key($held, $top), $top));
        $new = [];
        foreach (array_keys(array_diff_key($top, $saved)) as $id) {
            $new[$id] = 'g'.$next++;
        }
        $this->writeCodes($menu->site_id, $menuId, $new);
        if ($next !== $given) {
            $menu->forceFill(['meta' => [...$menu->meta ?? [], 'next_group' => $next]])->save();
        }
    }

    /**
     * Delete every row of the menu for good, its trash included, and let $write put the new ones. A group keeps its
     * code when one new row is it beyond doubt (MenuGroupMatch), whether it was shown, trashed or under another row.
     * Where two old groups, shown or trashed, are as like a row as each other, the row gets a number never given in
     * this menu, as every other row does (a row exactly like both takes the code of one, a shown one first): a footer
     * that shows no links is better than one that shows the wrong ones.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $write
     * @return TResult
     */
    private function replaceRows(int $menuId, Closure $write): mixed
    {
        $this->lockMenu($menuId);
        $held = $this->settleCodes($menuId);
        $this->codeNewGroups($menuId, $held);   // the next number is saved while the rows it counts are there
        $site = Menu::query()->whereKey($menuId)->firstOrFail(['id', 'site_id'])->site_id;
        $before = $this->rowsWithLabels($menuId);
        // forceDelete() skips the model's scopes, hence the explicit site
        MenuItem::query()->where('site_id', $site)->where('menu_id', $menuId)->forceDelete();

        $result = $write();

        $now = $this->rowsWithLabels($menuId);
        $new = MenuGroupMatch::describe($now, array_keys(array_filter($now, static fn (MenuItem $row): bool => $row->parent_id === null)));
        $metas = array_map(static fn (MenuItem $row): mixed => $row->meta, $before);
        $saved = MenuGroupCodes::saved(array_replace(array_intersect_key($metas, $held), $metas));   // the shown groups hold theirs first
        // shown and trashed groups in one pass: a weak likeness to a shown one must not beat an exact one in the trash
        $pairs = MenuGroupMatch::pairs(MenuGroupMatch::describe($before, array_keys($saved)), $new);
        $codes = array_map(static fn (int $was): string => $saved[$was], $pairs);
        $this->writeCodes($site, $menuId, $codes);
        $this->codeNewGroups($menuId, $codes);

        return $result;
    }

    /** @return array<int, MenuItem> every row of the menu by its id, those in the trash too, in the menu's order */
    private function rowsWithLabels(int $menuId): array
    {
        $rows = [];
        foreach (MenuItem::withTrashed()->with('translations')->where('menu_id', $menuId)->orderBy('position')->orderBy('id')
            ->get(['id', 'site_id', 'parent_id', 'link_type', 'routable_type', 'routable_id', 'url', 'dynamic_key', 'meta', 'deleted_at']) as $row) {
            $rows[$row->id] = $row;
        }

        return $rows;
    }

    /**
     * One statement for all rows; the rest of each row's options stays as it is.
     *
     * @param  array<int, string>  $codes  row id → code
     */
    private function writeCodes(int $siteId, int $menuId, array $codes): void
    {
        if ($codes === []) {
            return;
        }
        // a row whose options were never set holds an empty list, which takes no key
        DB::update(
            "update menu_items set updated_at = now(),
                 meta = (case when jsonb_typeof(menu_items.meta) = 'object' then menu_items.meta else '{}'::jsonb end) || jsonb_build_object('code', v.code)
             from jsonb_each_text(?::jsonb) as v(id, code)
             where menu_items.id = v.id::bigint and menu_items.site_id = ? and menu_items.menu_id = ?",
            [json_encode((object) $codes, JSON_THROW_ON_ERROR), $siteId, $menuId],
        );
    }

    /**
     * Number the children of one parent 0..n in the given order (by current position when none
     * is given), so positions never keep gaps or duplicates.
     *
     * @param  list<int>|null  $order
     */
    private function renumber(int $menuId, ?int $parentId, ?array $order = null): void
    {
        $order ??= array_map(static fn (mixed $id): int => Cast::int($id), MenuItem::query()
            ->where('menu_id', $menuId)
            ->when($parentId === null, fn ($query) => $query->whereNull('parent_id'), fn ($query) => $query->where('parent_id', $parentId))
            ->orderBy('position')->orderBy('id')
            ->pluck('id')->all());

        foreach (array_values($order) as $position => $id) {
            MenuItem::query()->whereKey($id)->update(['parent_id' => $parentId, 'position' => $position]);
        }
    }
}
