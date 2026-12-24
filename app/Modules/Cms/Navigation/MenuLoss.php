<?php

declare(strict_types=1);

namespace App\Modules\Cms\Navigation;

use App\Modules\Cms\Models\MenuAssignment;
use App\Modules\Cms\Models\MenuItem;
use Illuminate\Database\Eloquent\Collection;

/**
 * What visitors stop seeing in the menus when categories go and nothing takes their links: the
 * website drops an item that leads nowhere together with everything under it (MenuResolver). Only
 * menus bound to a region count, of every language; an item the editor hid is not shown, nor is
 * anything under it. An item whose own target is already offline is still counted: the number may
 * then be one more than the website shows now, never one less.
 */
final class MenuLoss
{
    /**
     * items: the lost items that point at what goes; below: every other shown item under a lost one.
     *
     * @param  list<int>  $gone  category ids
     * @return array{items: int, below: int}
     */
    public function of(array $gone): array
    {
        $shownMenus = MenuItem::query()
            ->where('routable_type', 'taxonomy')
            ->whereIn('routable_id', $gone)
            ->whereIn('menu_id', MenuAssignment::query()->whereNotNull('menu_id')->select('menu_id'))
            ->select('menu_id');

        $tree = MenuItem::query()
            ->whereIn('menu_id', $shownMenus)
            ->get(['id', 'menu_id', 'parent_id', 'routable_type', 'routable_id', 'meta'])
            ->groupBy(fn (MenuItem $item): int => $item->parent_id ?? 0);

        $loss = ['items' => 0, 'below' => 0];
        $this->walk($tree->all(), array_flip($gone), 0, 0, false, $loss);

        return $loss;
    }

    /**
     * @param  array<int, Collection<int, MenuItem>>  $tree  parent id (0 = top) → its items
     * @param  array<int, int>  $gone  keyed by category id
     * @param  array{items: int, below: int}  $loss
     */
    private function walk(array $tree, array $gone, int $parentId, int $depth, bool $underLost, array &$loss): void
    {
        if ($depth >= MenuRules::MAX_DEPTH) {
            return;
        }

        foreach ($tree[$parentId] ?? [] as $item) {
            // hidden, or its target was removed for good: shows nothing already
            if (($item->meta['hidden'] ?? false) === true || ($item->routable_type !== null && $item->routable_id === null)) {
                continue;
            }

            $points = $item->routable_type === 'taxonomy' && isset($gone[$item->routable_id]);
            if ($points) {
                $loss['items']++;
            } elseif ($underLost) {
                $loss['below']++;
            }

            $this->walk($tree, $gone, $item->id, $depth + 1, $underLost || $points, $loss);
        }
    }
}
