<?php

use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use Dom\HTMLDocument;

/*
 * The side menus (and the brand links) warm their page when the pointer rests on them or the link takes
 * keyboard focus (data-nav-warm, resources/js/admin-nav-warm.js), so a page change often finds its page
 * already loaded. They stay plain wire:navigate: Livewire's own hover cache (wire:navigate.hover) keeps a
 * page 30 s and would show a list fetched before a save. Only links whose page reads without writing may
 * be warmed: a hover is a real GET. Every page the menus point to is read-only on GET (opening a list, a
 * blank editor, a settings frame writes nothing). The entry of the page being shown is not warmed: after a
 * click the pointer rests on that very entry of the new page, and a warm-up there would fetch the page it
 * is already on.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
});

/** @return list<string> each menu or brand link's navigate attributes plus «data-nav-warm» when it has it, and «(current)» for the current entry */
function menuNavigateAttributes(string $html, string $sidebarId): array
{
    $doc = HTMLDocument::createFromString($html, LIBXML_NOERROR);
    $links = [...iterator_to_array($doc->querySelectorAll('#'.$sidebarId.' a[href]')), ...iterator_to_array($doc->querySelectorAll('a[data-nav-title]'))];

    $found = [];
    foreach ($links as $link) {
        $attributes = [];
        foreach ($link->attributes as $attribute) {
            if (str_starts_with($attribute->name, 'wire:navigate') || $attribute->name === 'data-nav-warm') {
                $attributes[] = $attribute->name;
            }
        }
        // a menu link that does not navigate through Livewire (none today) would show as an empty entry
        $found[] = $attributes === [] ? '(none) '.$link->getAttribute('href') : implode(' ', $attributes).($link->getAttribute('aria-current') === 'page' ? ' (current)' : '');
    }

    return $found;
}

it('warms every website side-menu link on hover, with plain wire:navigate', function (): void {
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'editor', ['entries.view', 'entries.create', 'media.view', 'forms.view']));
    $html = (string) $this->actingAs($user->fresh())->get('http://a.test/admin/content')->assertOk()->getContent();

    $found = menuNavigateAttributes($html, 'admin-sidebar');

    expect(count($found))->toBeGreaterThanOrEqual(4)
        ->and(array_diff($found, ['wire:navigate data-nav-warm', 'wire:navigate (current)']))->toBe([])
        ->and(array_count_values($found)['wire:navigate (current)'] ?? 0)->toBeLessThanOrEqual(1);
});

it('warms every console side-menu link on hover, with plain wire:navigate', function (): void {
    $operator = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $operator->assignRole('super_admin'));
    app(PlatformAccess::class)->forgetMemo();
    $html = (string) $this->actingAs($operator->fresh())->get('http://'.config('tenancy.platform_host').'/sites')
        ->assertOk()->assertSee('id="platform-sidebar"', false)->getContent();

    $found = menuNavigateAttributes($html, 'platform-sidebar');

    expect(count($found))->toBeGreaterThanOrEqual(5)
        ->and(array_diff($found, ['wire:navigate data-nav-warm', 'wire:navigate (current)']))->toBe([])
        ->and(array_count_values($found)['wire:navigate (current)'] ?? 0)->toBeLessThanOrEqual(1);
});
