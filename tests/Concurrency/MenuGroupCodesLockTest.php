<?php

use App\Modules\Cms\Actions\Menus\SaveMenu;
use App\Modules\Cms\Actions\Menus\SaveMenuItem;
use App\Modules\Cms\Data\MenuItemData;
use App\Modules\Cms\Models\Menu;
use App\Modules\Cms\Models\MenuItem;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * A new top-level item of a menu gets the next number never given in it, read and written under the menu's
 * lock: of two editors adding one at once, the second waits for the first and then counts its number too.
 *
 * PHP runs one statement at a time, so the race is staged on two real connections: the first item is added on
 * pgsql_admin and stays uncommitted while the second is added on the app connection with a short lock_timeout.
 * Without the lock the second would not see the first's number and would take the same one.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy(); // sites 1 (a.test) / 2 (b.test)
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    $this->editor = menuEditor(1);
    $this->menuId = app(Tenancy::class)->enter(1, fn (): int => app(SaveMenu::class)->handle(null, 'Menu chính')->id);
});

/** Add a top-level item on $connection, in site 1, then run $then before it is committed. */
function addGroupOn(string $connection, string $label, ?Closure $then = null): void
{
    $previous = DB::getDefaultConnection();
    DB::setDefaultConnection($connection);

    try {
        app(Tenancy::class)->enter(1, function () use ($connection, $label, $then): void {
            DB::statement("set local lock_timeout = '300ms'");
            app(SaveMenuItem::class)->handle(User::on($connection)->findOrFail(test()->editor->id), Menu::query()->findOrFail(test()->menuId), null,
                new MenuItemData(linkType: 'dynamic', dynamicKey: 'home', labels: ['vi' => $label]));
            if ($then !== null) {
                $then();
            }
        });
    } finally {
        DB::setDefaultConnection($previous);
    }
}

it('makes a second editor’s new group wait for the first one’s, and gives it another code', function (): void {
    addGroupOn('pgsql', 'A');

    $meanwhile = null;
    addGroupOn('pgsql_admin', 'B', function () use (&$meanwhile): void {
        try {
            addGroupOn('pgsql', 'C');
        } catch (QueryException $e) {
            $meanwhile = (string) $e->getCode();
        }
    });
    addGroupOn('pgsql', 'C');

    expect($meanwhile)->toBe('55P03');   // gave up waiting for the lock
    app(Tenancy::class)->enter(1, function (): void {
        $codes = MenuItem::query()->with('translations')->where('menu_id', test()->menuId)->orderBy('position')->orderBy('id')->get()
            ->mapWithKeys(fn (MenuItem $item): array => [(string) $item->translationFor('vi')?->label => $item->meta['code'] ?? null])->all();
        expect($codes)->toBe(['A' => 'g1', 'B' => 'g2', 'C' => 'g3'])
            ->and(Menu::query()->findOrFail(test()->menuId)->meta)->toBe(['next_group' => 4]);
    });
});
