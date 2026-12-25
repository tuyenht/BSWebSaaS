<?php

use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Tenancy\Registry\FeatureRegistry;
use App\Modules\Tenancy\Registry\ModuleCatalog;

/*
 * The registries a custom role is validated against. A role's permission ceiling (INV-R1) is
 * "the permissions of the modules this site is entitled to", so every tenant permission must be
 * OWNED by at least one module — an orphan permission would silently fall outside every ceiling.
 * Implications (INV-R5) must name real permissions and hold for the shipped templates too, or the
 * normalizer would make a custom role differ from the template it was forked from.
 */

it('gives every tenant permission an owning module (no orphan outside every ceiling)', function (): void {
    $prefixes = array_filter(array_column(ModuleCatalog::all(), 'permission_prefix'));

    $orphans = array_values(array_filter(
        PermissionRegistry::TENANT_PERMISSIONS,
        fn (string $permission): bool => ! in_array(PermissionRegistry::prefixOf($permission), $prefixes, true),
    ));

    expect($orphans)->toBe([]);
});

it('only implies real tenant permissions', function (): void {
    foreach (PermissionRegistry::IMPLIES as $permission => $implied) {
        expect(PermissionRegistry::TENANT_PERMISSIONS)->toContain($permission);
        foreach ($implied as $required) {
            expect(PermissionRegistry::TENANT_PERMISSIONS)->toContain($required);
        }
    }
});

it('closes a permission set under its implications', function (): void {
    expect(PermissionRegistry::withImplied(['catalog.manage', 'entries.edit.any']))
        ->toEqualCanonicalizing(['catalog.manage', 'catalog.view', 'entries.edit.any', 'entries.view']);
});

it('lets whoever manages domains also see them', function (): void {
    expect(PermissionRegistry::TENANT_PERMISSIONS)->toContain('domains.view')
        ->and(PermissionRegistry::withImplied(['domains.manage']))->toEqualCanonicalizing(['domains.manage', 'domains.view']);
});

it('grants the read-only domains permission to editor and viewer, not to author or contributor', function (): void {
    $templates = PermissionRegistry::tenantRoleTemplates('corporate');
    $holds = function (string $name) use ($templates): bool {
        $permissions = $templates[$name]['permissions'] === '*' ? PermissionRegistry::TENANT_PERMISSIONS : $templates[$name]['permissions'];

        return in_array('domains.view', $permissions, true);
    };

    expect($holds('owner'))->toBeTrue()
        ->and($holds('admin'))->toBeTrue()
        ->and($holds('editor'))->toBeTrue()
        ->and($holds('viewer'))->toBeTrue()
        ->and($holds('author'))->toBeFalse()
        ->and($holds('contributor'))->toBeFalse()
        ->and(in_array('domains.manage', $templates['editor']['permissions'], true))->toBeFalse()
        ->and(in_array('domains.manage', $templates['viewer']['permissions'], true))->toBeFalse();
});

it('ships every role template already closed under implication', function (): void {
    foreach (PermissionRegistry::tenantRoleTemplates('corporate') as $name => $template) {
        $permissions = $template['permissions'] === '*' ? PermissionRegistry::TENANT_PERMISSIONS : $template['permissions'];

        expect(PermissionRegistry::withImplied($permissions))->toEqualCanonicalizing($permissions, "template [{$name}] is not closed");
    }
});

it('reserves every template and platform role name', function (): void {
    expect(PermissionRegistry::reservedRoleNames())
        ->toContain('owner', 'admin', 'editor', 'author', 'contributor', 'viewer', 'super_admin', 'support', 'billing');
});

it('registers custom roles as a boolean feature that is off by default', function (): void {
    expect(FeatureRegistry::has('rbac.custom_roles'))->toBeTrue()
        ->and(FeatureRegistry::all()['rbac.custom_roles']['kind'])->toBe('boolean')
        ->and(FeatureRegistry::default('rbac.custom_roles'))->toBeFalse();
});

it('gives the folder and delete-for-good media rights to the owner and the website admin only', function (): void {
    $templates = PermissionRegistry::tenantRoleTemplates('corporate');
    $holders = fn (string $permission): array => array_keys(array_filter(
        $templates,
        fn (array $t): bool => in_array($permission, $t['permissions'] === '*' ? PermissionRegistry::TENANT_PERMISSIONS : $t['permissions'], true),
    ));

    expect($holders('media.folders'))->toBe(['owner', 'admin'])
        ->and($holders('media.purge'))->toBe(['owner', 'admin'])
        ->and(PermissionRegistry::withImplied(['media.folders']))->toEqualCanonicalizing(['media.folders', 'media.view'])
        ->and(PermissionRegistry::withImplied(['media.purge']))->toEqualCanonicalizing(['media.purge', 'media.delete.any', 'media.view']);
});

it('gives the website\'s activity log to the owner and the website admin only, as part of its settings', function (): void {
    $templates = PermissionRegistry::tenantRoleTemplates('corporate');
    $holders = array_keys(array_filter(
        $templates,
        fn (array $t): bool => in_array('activity.view', $t['permissions'] === '*' ? PermissionRegistry::TENANT_PERMISSIONS : $t['permissions'], true),
    ));

    expect($holders)->toBe(['owner', 'admin'])
        ->and(PermissionRegistry::prefixOf('activity.view'))->toBe('settings')
        ->and(PermissionRegistry::withImplied(['activity.view']))->toBe(['activity.view']);
});

it('keeps every implication list closed, so one level of withImplied is enough', function (): void {
    foreach (array_keys(PermissionRegistry::IMPLIES) as $permission) {
        $once = PermissionRegistry::withImplied([$permission]);

        expect(PermissionRegistry::withImplied($once))->toEqualCanonicalizing($once, "[{$permission}] implies a permission that implies more");
    }
});

it('gives the block library right to the owner, the website admin and the editor only', function (): void {
    $templates = PermissionRegistry::tenantRoleTemplates('corporate');
    $holders = array_keys(array_filter(
        $templates,
        fn (array $t): bool => in_array('blocks.manage', $t['permissions'] === '*' ? PermissionRegistry::TENANT_PERMISSIONS : $t['permissions'], true),
    ));

    expect($holders)->toBe(['owner', 'admin', 'editor'])
        ->and(PermissionRegistry::TENANT_PERMISSIONS)->toContain('blocks.manage')
        ->and(collect(ModuleCatalog::all())->firstWhere('key', 'blocks')['permission_prefix'] ?? null)->toBe('blocks');
});

it('gives paying for the website to the owner only: the website admin does not take it', function (): void {
    $templates = PermissionRegistry::tenantRoleTemplates('corporate');
    $holders = array_keys(array_filter(
        $templates,
        fn (array $t): bool => in_array('billing.manage', $t['permissions'] === '*' ? PermissionRegistry::TENANT_PERMISSIONS : $t['permissions'], true),
    ));
    $admin = $templates['admin']['permissions'];

    expect($holders)->toBe(['owner'])
        ->and(PermissionRegistry::TENANT_PERMISSIONS)->toContain('billing.manage')
        // the admin still takes every other tenant permission, a new one included
        ->and($admin)->toBe(array_values(array_diff(PermissionRegistry::TENANT_PERMISSIONS, ['billing.manage'])))
        ->and(collect(ModuleCatalog::all())->firstWhere('key', 'billing')['permission_prefix'] ?? null)->toBe('billing');
});

it('lets support read customers\' billing without changing it, and the billing role do both', function (): void {
    $roles = PermissionRegistry::platformRoles();

    expect(PermissionRegistry::PLATFORM_PERMISSIONS)->toContain('platform.billing.view')
        ->and($roles['support']['permissions'])->toContain('platform.billing.view')->not->toContain('platform.billing.manage')
        ->and($roles['billing']['permissions'])->toContain('platform.billing.view')->toContain('platform.billing.manage');
});

it('lets the billing and support staff handle the requests for more AI words or images, by a right of its own', function (): void {
    $roles = PermissionRegistry::platformRoles();

    expect(PermissionRegistry::PLATFORM_PERMISSIONS)->toContain('platform.ai.requests')
        ->and($roles['support']['permissions'])->toContain('platform.ai.requests')
        ->and($roles['billing']['permissions'])->toContain('platform.ai.requests')
        ->and(PermissionRegistry::withImplied(['platform.ai.view']))->not->toContain('platform.ai.requests');
});

it('lets the billing and support staff read the AI console, and only the administrators change it', function (): void {
    $roles = PermissionRegistry::platformRoles();

    expect(PermissionRegistry::PLATFORM_PERMISSIONS)->toContain('platform.ai.view')->toContain('platform.ai.manage');
    foreach (['support', 'billing'] as $role) {
        expect($roles[$role]['permissions'])->toContain('platform.ai.view')->not->toContain('platform.ai.manage');
    }
});
