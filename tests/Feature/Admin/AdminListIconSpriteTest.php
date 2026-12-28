<?php

use App\Modules\Admin\Livewire\Catalog\Index as CatalogIndex;
use App\Modules\Admin\Livewire\Users\Index as UsersIndex;
use App\Modules\Catalog\Models\Product;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * The long admin lists (products, members) send each icon's drawing once per answer: every icon keeps
 * its own <svg> (size, colour, aria-hidden) and points at one shared copy with <use>, the copies kept in
 * one hidden <svg> at the end of the list. Each answer carries the copies its own icons point at, so a
 * page opened from the menu and an answer that adds rows draw every icon.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    enableMembers();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    DB::connection('pgsql_admin')->table('site_modules')->insert([
        ['site_id' => 1, 'module_key' => 'catalog', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()],
    ]);
});

/**
 * Checks one answer of a list: one shared copy per drawing, every <use> finds its copy, no drawing
 * written out twice outside the parts the page keeps from earlier answers (wire:ignore) and the row
 * menus' kit. Returns how many icons point at a copy.
 */
function spriteCheck(string $html): int
{
    expect(substr_count($html, '<defs>'))->toBe(1);
    preg_match('/<svg aria-hidden="true" focusable="false" width="0" height="0" style="position:absolute" wire:key="lmi-[0-9a-f]{32}"><defs>(.*?)<\/defs><\/svg>/', $html, $sprite);
    expect($sprite)->not->toBeEmpty();
    preg_match_all('/<path id="(lmi-[0-9a-f]{10})" d="([^"]*)"\/>/', $sprite[1], $copies);
    $ids = $copies[1];
    expect($ids)->not->toBeEmpty()
        ->and(array_unique($ids))->toHaveCount(count($ids))
        ->and(array_unique($copies[2]))->toHaveCount(count($copies[2]));

    preg_match_all('/<svg\b[^>]*><use href="#([^"]+)"\/><\/svg>/', $html, $uses);
    expect(array_diff(array_unique($uses[1]), $ids))->toBe([])
        // every copy is used, and more than once (a drawing used once stays in its own icon)
        ->and(array_diff($ids, $uses[1]))->toBe([]);
    foreach (array_count_values($uses[1]) as $n) {
        expect($n)->toBeGreaterThan(1);
    }

    // outside the parts the page keeps, no icon drawing is written out next to a copy of it or twice
    $open = preg_replace('/<(div|span)\b(?=[^>]*\swire:ignore[\s>=])[^>]*>.*?<\/\1>|<template data-lm-kit=.*$/s', '', $html) ?? '';
    preg_match_all('/<svg\b[^>]*>\s*<path d="([^"]*)"\s*\/>\s*<\/svg>/', $open, $whole);
    expect(array_intersect($whole[1], $copies[2]))->toBe([])
        ->and(array_unique($whole[1]))->toHaveCount(count($whole[1]));

    return count($uses[1]);
}

it('draws each icon of the products list once, and an answer that adds rows brings the copies its icons need', function (): void {
    $user = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($user): void {
        grantRole($user, 'cat-admin', ['catalog.view', 'catalog.manage']);
        foreach (range(1, 14) as $i) {
            $product = Product::query()->create(['status' => 'published', 'sku' => "SP-{$i}", 'price' => 1000 * $i, 'stock' => $i]);
            $product->translations()->create(['locale' => 'vi', 'name' => "Sản phẩm {$i}", 'slug' => "san-pham-{$i}"]);
        }

        $page = Livewire::withQueryParams(['per_page' => 10])->actingAs($user->fresh())->test(CatalogIndex::class);
        expect($page->viewData('rows'))->toHaveCount(10);
        $ten = spriteCheck($page->html());

        $more = $page->call('setPerPage', 20);
        expect($more->viewData('rows'))->toHaveCount(14);
        expect(spriteCheck($more->html()))->toBeGreaterThan($ten);
    });
});

it('draws each icon of the members list once', function (): void {
    DB::connection('pgsql_admin')->statement('truncate users restart identity cascade');
    $tpl = PermissionRegistry::tenantRoleTemplates('corporate')['owner'];
    $owner = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($tpl, $owner): void {
        $role = Role::findOrCreate('owner', PermissionRegistry::GUARD);
        $role->forceFill(['level' => $tpl['level'], 'is_system' => true])->save();
        $role->syncPermissions(PermissionRegistry::TENANT_PERMISSIONS);
        $owner->assignRole($role);
        foreach (range(1, 6) as $i) {
            $member = User::factory()->create();
            $member->assignRole(Role::findOrCreate('editor', PermissionRegistry::GUARD));
        }

        spriteCheck(Livewire::actingAs($owner->fresh())->test(UsersIndex::class)->html());
    });
});
