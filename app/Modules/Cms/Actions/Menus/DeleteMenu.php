<?php

declare(strict_types=1);

namespace App\Modules\Cms\Actions\Menus;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Cms\Exceptions\MenuChangeRejectedException;
use App\Modules\Cms\Models\Menu;
use App\Modules\Cms\Support\MenuBlockPlaces;
use App\Modules\Identity\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Delete a menu with its items and assignments (foreign keys cascade). A menu the website still
 * shows somewhere, in an area or in a block (MenuBlockPlaces), is kept unless the caller confirms — the
 * region would otherwise fall back to the default-language menu or show nothing, and the block lose its
 * list, which should never happen by accident. A menu only a post shows has a refusal of its own: the
 * menus screen does not know of it, and asks then. The website's last menu is never deleted, confirmed or not.
 */
final readonly class DeleteMenu
{
    public function __construct(private MenuBlockPlaces $blocks) {}

    /**
     * @throws AuthorizationException
     * @throws MenuChangeRejectedException
     */
    public function handle(User $actor, Menu $menu, bool $evenIfAssigned = false): void
    {
        Gate::forUser($actor)->authorize('delete', $menu);

        // read before the menus are locked: on a website with very many posts it takes a moment
        $inPost = ! $evenIfAssigned && $this->blocks->inPost($menu->ulid);

        DB::transaction(function () use ($menu, $evenIfAssigned, $inPost): void {
            // Every menu of the website is locked, in one order, before looking for another one: two
            // deletes at once take turns, and the second no longer sees what the first removed.
            $others = Menu::query()->orderBy('id')->lockForUpdate()->pluck('id')->reject(fn (mixed $id): bool => $id === $menu->id);
            if ($others->isEmpty()) {
                throw new MenuChangeRejectedException('menu_last');
            }
            if (! $evenIfAssigned && ($menu->assignments()->exists() || isset($this->blocks->all()[strtoupper($menu->ulid)]))) {
                throw new MenuChangeRejectedException('menu_in_use');
            }
            if ($inPost) {
                throw new MenuChangeRejectedException('menu_in_post');
            }

            $menu->delete();
        });

        Audit::record('cms.menu.deleted', [
            'auditable_type' => Menu::class,
            'auditable_id' => $menu->id,
            'meta' => ['handle' => $menu->handle, 'name' => $menu->name],
        ]);
    }
}
