<?php

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Livewire\Menus\Index as MenusIndex;
use App\Modules\Cms\Actions\Menus\SaveMenu;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use Livewire\Livewire;

/*
 * The page and post editors and the menus screen send each repeated icon's drawing once per answer,
 * like the long lists: every icon keeps its own <svg> and points at one shared copy (<use>) kept at the
 * end of the screen. The side menu and the top bar are left as they are: they come with every page
 * opened, a copy there would save no byte once compressed, and a page swapped in from the menu
 * (wire:navigate) draws them whole again.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    app()->setLocale('vi');
});

function esOwner(): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'owner', PermissionRegistry::TENANT_PERMISSIONS));

    return $user->fresh() ?? $user;
}

/**
 * Every <use href="#…"> of the HTML finds the element it names in the same HTML; returns how many
 * point at a shared copy (lmi-…). A bound :href (the menus' own icon set, the search's) is not read.
 */
function esResolves(string $html): int
{
    preg_match_all('/<use\s+href="#([^"]+)"/', $html, $uses);
    preg_match_all('/\sid="([^"]+)"/', $html, $ids);
    expect(array_values(array_diff(array_unique($uses[1]), $ids[1])))->toBe([]);

    return count(array_filter($uses[1], static fn (string $id): bool => str_starts_with($id, 'lmi-')));
}

/** The page outside <main>: the side menu, the top bar and what the layout adds around the screen. */
function esShell(string $html): string
{
    $from = strpos($html, '<main');
    $to = strpos($html, '</main>');
    expect($from)->toBeInt()->and($to)->toBeInt();

    return substr($html, 0, (int) $from).substr($html, (int) $to);
}

it('opens the page and post editors and the menus screen with every icon drawn, the shared copies inside the screen', function (string $path): void {
    $owner = esOwner();

    foreach ([[], ['X-Livewire-Navigate' => '1']] as $headers) {
        $html = (string) $this->actingAs($owner)->get('http://a.test'.$path, $headers)->assertOk()->getContent();

        expect(esResolves($html))->toBeGreaterThan(20);
        $shell = esShell($html);
        // the side menu and the top bar keep their own drawings
        expect($shell)->not->toContain('lmi-')
            ->and(preg_match_all('/<svg\b[^>]*>\s*<path d="/', $shell))->toBeGreaterThan(20);
    }
})->with([
    'pages' => '/admin/content/create?section=pages',
    'posts' => '/admin/content/create?section=posts',
    'menus' => '/admin/menus',
]);

it('draws the shell whole on a screen with no shared copies, opened or swapped in from the menu', function (): void {
    $owner = esOwner();

    foreach ([[], ['X-Livewire-Navigate' => '1']] as $headers) {
        $html = (string) $this->actingAs($owner)->get('http://a.test/admin', $headers)->assertOk()->getContent();

        expect(esResolves($html))->toBe(0)
            ->and($html)->not->toContain('lmi-')
            ->and(preg_match_all('/<svg\b[^>]*>\s*<path d="/', esShell($html)))->toBeGreaterThan(20);
    }
});

it('sends with each answer of the editors and the menus screen the copies its own icons point at', function (string $component, array $query): void {
    $owner = esOwner();

    app(Tenancy::class)->enter(1, function () use ($owner, $component, $query): void {
        $page = Livewire::withQueryParams($query)->actingAs($owner)->test($component);
        $first = esResolves($page->html());
        expect($first)->toBeGreaterThan(20)
            ->and(substr_count($page->html(), '<defs>'))->toBe(1);

        $again = $page->call('$refresh');
        expect(esResolves($again->html()))->toBe($first)
            ->and(substr_count($again->html(), '<defs>'))->toBe(1);
    });
})->with([
    'pages' => [Editor::class, ['section' => 'pages']],
    'posts' => [Editor::class, ['section' => 'posts']],
    'menus' => [MenusIndex::class, []],
]);

it('sends after a block is added and removed on the page editor the copies its icons then point at, no other', function (): void {
    $owner = esOwner();

    app(Tenancy::class)->enter(1, function () use ($owner): void {
        $page = Livewire::withQueryParams(['section' => 'pages'])->actingAs($owner)->test(Editor::class);
        $sprite = fn (string $html): string => (string) preg_replace('/^.*(<svg aria-hidden="true" focusable="false"[^>]*><defs>.*?<\/defs><\/svg>).*$/s', '$1', $html);
        $empty = $sprite($page->html());

        $added = $page->call('addBlock', 'richtext')->assertHasNoErrors();
        $withBlock = $added->html();
        expect($added->get('blocks'))->toHaveCount(1)
            ->and(esResolves($withBlock))->toBeGreaterThan(20)
            ->and(substr_count($withBlock, '<defs>'))->toBe(1)
            ->and($sprite($withBlock))->not->toBe($empty);
        // every copy the answer sends is one of its own icons: nothing is sent that no icon points at
        preg_match_all('/<path id="(lmi-[0-9a-f]{10})"/', $withBlock, $defs);
        preg_match_all('/<use href="#(lmi-[0-9a-f]{10})"/', $withBlock, $uses);
        expect(array_values(array_diff($defs[1], $uses[1])))->toBe([]);

        $removed = $added->call('removeBlock', 0);
        expect($removed->get('blocks'))->toBe([])
            ->and(esResolves($removed->html()))->toBeGreaterThan(20)
            ->and($sprite($removed->html()))->toBe($empty);
    });
});

it('keeps the menus screen\'s own icon set whole on every answer, an icon chosen in the picker saved with it', function (): void {
    $owner = esOwner();

    app(Tenancy::class)->enter(1, function () use ($owner): void {
        $screen = Livewire::actingAs($owner)->test(MenusIndex::class);
        $set = fn (string $html): string => (string) preg_replace('/^.*?(<svg class="hidden" aria-hidden="true">.*?<\/svg>).*$/s', '$1', $html);
        $first = $set($screen->html());
        $names = array_unique(array_merge(...array_values(MenusIndex::ICON_GROUPS)));
        expect(substr_count($first, '<symbol id="mn-ic-'))->toBe(count($names))
            ->and($first)->not->toContain('lmi-');

        $menu = app(SaveMenu::class)->handle(null, 'Menu chính');
        $answer = static function (mixed $returned) use (&$out): bool {
            $out = $returned;

            return true;
        };
        $out = null;
        $screen->call('load', $menu->ulid)->assertReturned($answer);
        $loaded = $out;
        $saved = $screen->call('saveDraft', $menu->ulid, [
            'version' => $loaded['menu']['version'],
            'tree' => [['key' => 'new:1', 'parent' => null]],
            'creates' => [['key' => 'new:1', 'link' => ['type' => 'special', 'key' => 'home'], 'labels' => ['vi' => 'Trang chủ'], 'options' => ['icon' => $names[0]]]],
        ]);
        $saved->assertReturned($answer);
        expect($out['ok'] ?? null)->toBeTrue()
            ->and(esResolves($saved->html()))->toBeGreaterThan(20)
            ->and($set($saved->html()))->toBe($first);
    });
});
